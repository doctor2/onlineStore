<?php

namespace App\Bundle\CoreBundle\Controller\Api;

use App\Bundle\OrderBundle\Service\TinkoffWebhookService;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\WebhookRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class TinkoffWebhookController extends AbstractController
{
    public function __construct(private TinkoffWebhookService $tinkoffWebhookService)
    {
    }

    #[Route('/api/v1/payment-webhook', name: 'tinkoff_webhook', methods: ['POST'])]
    public function notify(Request $request): Response
    {
        $rawPayload = json_decode($request->getContent(), true);

        if ($rawPayload === null && json_last_error() !== JSON_ERROR_NONE) {
            return new Response('Invalid JSON', Response::HTTP_BAD_REQUEST);
        }

        $webhookRequest = new WebhookRequest();
        // Map fields from raw payload to DTO
        $ref = new \ReflectionClass($webhookRequest);
        foreach ($rawPayload as $key => $value) {
            $property = $ref->getProperty($key);
            if ($property) {
                $property->setValue($webhookRequest, $value);
            }
        }

        try {
            $this->tinkoffWebhookService->processWebhook($webhookRequest, $rawPayload);

            return new Response('OK', Response::HTTP_OK);
        } catch (AccessDeniedHttpException $e) {
            return new Response('Invalid token', Response::HTTP_FORBIDDEN);
        } catch (NotFoundHttpException $e) {
            return new Response($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (\Throwable $e) {
            return new Response('Internal error', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/order/success', name: 'order_success')]
    public function success(#[MapRequestPayload] WebhookRequest $webhookRequest): Response
    {
        return new Response('Ваш заказ успешно оформлен!');
    }

    #[Route('/order/failure', name: 'order_failure')]
    public function failure(#[MapRequestPayload] WebhookRequest $webhookRequest): Response
    {
        return new Response('Ошибка при оформлении заказа!');
    }
}
