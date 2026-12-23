<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use InvalidArgumentException;

final class WebhookRequestFactory
{
    /**
     * Map only allowed fields from the raw T-Bank payload to the DTO.
     * Unknown fields (CardId, Pan, ExpDate, RebillId, ...) are ignored for the DTO
     * but remain in the raw payload for Token verification and Inbox storage.
     */
    public function create(array $rawPayload): WebhookRequest
    {
        $data = [];

        foreach (WebhookRequest::ALLOWED_FIELDS as $field) {
            if (array_key_exists($field, $rawPayload)) {
                $data[$field] = $rawPayload[$field];
            }
        }

        return new WebhookRequest(
            $data['PaymentId'] ?? null,
            $data['Status'] ?? null,
            $data['Success'] ?? null,
            $data['OrderId'] ?? null,
            $data['Token'] ?? null,
            $data['Amount'] ?? null,
            $data['TerminalKey'] ?? null,
            $data['ErrorCode'] ?? null,
        );
    }

    /**
     * Validate that the JSON body is an object of the expected form,
     * not a scalar, null or list.
     */
    public static function validateJson(string $json): array
    {
        $data = json_decode($json, true);

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException('Invalid JSON payload');
        }

        if (!is_array($data)) {
            throw new InvalidArgumentException('Payload must be a JSON object');
        }

        return $data;
    }
}
