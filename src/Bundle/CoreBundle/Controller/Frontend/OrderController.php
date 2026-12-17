<?php

namespace App\Bundle\CoreBundle\Controller\Frontend;


use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Enum\OrderStatus;
use App\Bundle\OrderBundle\Entity\Enum\OrderStatusTransitions;
use App\Bundle\OrderBundle\Message\Payment\CreatePaymentMessage;
use App\Bundle\OrderBundle\Message\Payment\RetryPaymentMessage;
use App\Bundle\OrderBundle\Message\ShippingAddress\CreateShippingAddressMessage;
use App\Bundle\OrderBundle\Message\ShippingAddress\UpdateShippingAddressMessage;
use App\Bundle\OrderBundle\Form\OrderType;
use App\Bundle\OrderBundle\Form\ShippingAddressType;
use App\Bundle\OrderBundle\Service\GetOrderCartService;
use App\Abstraction\StateMachine\StateMachineInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class OrderController extends AbstractController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $messageBus, private StateMachineInterface $stateMachine)
    {
        $this->messageBus = $messageBus;
    }

    #[Route('/order/new/shipping-address', name: 'order_shipping_address')]
    public function createShippingAddress(Request $request, GetOrderCartService $getOrderCartService, AuthorizationCheckerInterface $authChecker): Response
    {
        if (!$authChecker->isGranted('NEW_SHIPPING_ADDRESS')) {
            return $this->redirectToRoute('cart');
        }
        $orderCart = $getOrderCartService->getOrderCart($this->getUser());

        $createAddressMessage = new CreateShippingAddressMessage($this->getUser(), $orderCart);
        $form = $this->createForm(ShippingAddressType::class, $createAddressMessage);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->messageBus->dispatch($createAddressMessage);

            return $this->redirectToRoute('order_payment', ['id' => $orderCart->getId()]);
        }

        return $this->render('order/shipping_address/create.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/order/{id}/shipping-address/edit', name: 'order_edit_shipping_address')]
    public function editShippingAddress(?Order $orderCart, Request $request, AuthorizationCheckerInterface $authChecker): Response
    {
        if (!$authChecker->isGranted('EDIT_SHIPPING_ADDRESS', $orderCart)) {
            return $this->redirectToRoute('cart');
        }

        $updateAddressMessage = new UpdateShippingAddressMessage($orderCart->getShippingAddress());
        $form = $this->createForm(ShippingAddressType::class, $updateAddressMessage);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->messageBus->dispatch($updateAddressMessage);

            $this->addFlash('success', 'Адрес доставки успешно сохранен.');

            return $this->redirectToRoute('order_payment', ['id' => $orderCart->getId()]);
        }

        return $this->render('order/shipping_address/edit.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/order/{id}/payment', name: 'order_payment')]
    public function payment(?Order $orderCart, Request $request, AuthorizationCheckerInterface $authChecker): Response
    {
        if (!$authChecker->isGranted('EDIT_SHIPPING_ADDRESS', $orderCart)) {
            return $this->redirectToRoute('cart');
        }

        // Запрет оплаты уже оплаченного или отменённого заказа
        if ($orderCart->getStatus() === OrderStatus::PAID->value || $orderCart->getStatus() === OrderStatus::CANCELED->value) {
            return $this->redirectToRoute('cart');
        }

        // Перевод заказа в PENDING перед началом платежной операции
        if ($orderCart->getStatus() === OrderStatus::CART->value) {
            $this->stateMachine->apply($orderCart, OrderStatusTransitions::GRAPH, OrderStatusTransitions::TRANSITION_PENDING);
        }

        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        $paymentIntentId = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));

        $createPaymentMessage = new CreatePaymentMessage($orderCart->getId(), $paymentIntentId);
        $form = $this->createForm(OrderType::class, $createPaymentMessage);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $paymentResponse = $this->handle($createPaymentMessage);

            if ($paymentResponse->isSuccess()){
                return $this->redirect($paymentResponse->getPaymentUrl());
            } else {
                $this->addFlash('error', $paymentResponse->getErrorMessage());
            }
        }

        return $this->render('order/payment.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/payment/{paymentId}/retry', name: 'payment_retry')]
    public function retryPayment(Payment $payment): Response
    {
        $paymentResponse = $this->handle(new RetryPaymentMessage($payment));

        if ($paymentResponse->isSuccess()){
            return $this->redirect($paymentResponse->getPaymentUrl());
        }

        $this->addFlash('error', $paymentResponse->getErrorMessage());

        return $this->redirectToRoute('cart');

    }
}
