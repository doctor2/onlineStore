<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

class PaymentRequest
{
    private string $terminalKey;
    private int $amount;
    private string $orderId;
    private string $description;
    private CustomerData $data;
    private string $paymentMethod;
    private string $successURL;
    private string $failURL;
    private ?string $notificationURL = null;
    private ReceiptData $receipt;
    private string $token;

    public function __construct(string $terminalKey, string $merchantPass, int $amount, string $orderId, string $description, string $successURL, string $failURL, ?string $notificationURL = null)
    {
        $this->terminalKey = $terminalKey;
        $this->amount = $amount;
        $this->orderId = $orderId;
        $this->description = $description;
        $this->data = new CustomerData(); // Инициализируем класс данных о клиенте
        $this->paymentMethod = 'CreditCard'; // Устанавливаем метод оплаты по умолчанию
        $this->successURL = $successURL;
        $this->failURL = $failURL;
        $this->notificationURL = $notificationURL;
        $this->receipt = new ReceiptData(); // Инициализируем класс квитанции
        $this->token = $this->getToken($merchantPass);
    }

    public function setCustomerData(?string $email, ?string $phone): void
    {
        $this->data->setEmail($email);
        $this->data->setPhone($phone);
    }

    public function setReceiptData(string $email, string $phone, string $taxation, $items): void
    {
        $this->receipt->setEmail($email);
        $this->receipt->setPhone($phone);
        $this->receipt->setTaxation($taxation);
        foreach ($items as $item) {
            $this->receipt->addItem($item);
        }
    }

    private function getToken(string $merchantPass): string
    {
        // Формируем параметры подписи из всех топ-уровневых полей запроса,
        // исключая Token, Data (вложенный объект) и Receipt (вложенный объект),
        // добавляя Password. Состав параметров совпадает с toArray().
        $params = [
            'TerminalKey' => $this->terminalKey,
            'Amount' => $this->amount,
            'OrderId' => $this->orderId,
            'Description' => $this->description,
            'PayType' => 'O',
            'PaymentMethod' => $this->paymentMethod,
            'SuccessURL' => $this->successURL,
            'FailURL' => $this->failURL,
        ];

        if ($this->notificationURL !== null) {
            $params['NotificationURL'] = $this->notificationURL;
        }

        $params['Password'] = $merchantPass;

        ksort($params);

        return hash('sha256', implode('', array_values($params)));
    }

    public function toArray(): array
    {
        $data = [
            'TerminalKey' => $this->terminalKey,
            'Amount' => $this->amount,
            'OrderId' => $this->orderId,
            'Description' => $this->description,
            'Token' => $this->token,
            'PayType' => 'O',
            'Data' => $this->data->toArray(),
            'PaymentMethod' => $this->paymentMethod,
            'SuccessURL' => $this->successURL,
            'FailURL' => $this->failURL,
            'Receipt' => $this->receipt->toArray(),
        ];

        if ($this->notificationURL !== null) {
            $data['NotificationURL'] = $this->notificationURL;
        }

        return $data;
    }
}
