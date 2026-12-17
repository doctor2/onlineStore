<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Final payment schema with idempotency and transaction lifecycle';
    }

    public function up(Schema $schema): void
    {
        $payments = $schema->getTable('payments');
        if ($payments) {
            // Добавляем paymentIntentId с уникальностью в рамках Order
            $payments->addColumn('payment_intent', 'string', ['length' => 100, 'notnull' => true]);
            $payments->addUniqueIndex(['order_id', 'payment_intent'], 'uk_payment_order_intent');

            // Убираем устаревшие поля
            $payments->dropColumn('tinkoff_order_id');
            $payments->dropColumn('retry_count');
            $payments->dropColumn('max_retries');
            $payments->dropColumn('last_error_code');
            $payments->dropColumn('last_error_message');
            $payments->dropColumn('next_retry_at');
        }

        $transactions = $schema->getTable('transactions');
        if ($transactions) {
            // Tinkoff OrderId — уникальный для каждой попытки Init
            $transactions->addColumn('tinkoff_order_id', 'string', ['length' => 50, 'notnull' => false, 'unique' => true]);
            // Статус от Tinkoff (AUTHORIZED, CONFIRMED, etc.)
            $transactions->addColumn('tinkoff_status', 'string', ['length' => 50, 'notnull' => false]);
            // Время получения lease (claim)
            $transactions->addColumn('claimed_at', 'datetime_immutable', ['notnull' => false]);
            // TTL lease в секундах
            $transactions->addColumn('lease_ttl_seconds', 'integer', ['notnull' => true, 'default' => 60]);
            // externalId может быть неизвестен до ответа Init
            $transactions->changeColumn('external_id', 'string', ['length' => 50, 'notnull' => false]);
            // Убираем description если есть
            if ($transactions->hasColumn('description')) {
                $transactions->dropColumn('description');
            }
        }

        // Inbox для вебхуков Tinkoff
        if (!$schema->hasTable('webhook_inbox')) {
            $webhookInbox = $schema->createTable('webhook_inbox');
            $webhookInbox->addColumn('id', 'integer', ['autoincrement' => true]);
            $webhookInbox->addColumn('tinkoff_order_id', 'string', ['length' => 100, 'notnull' => false]);
            $webhookInbox->addColumn('tinkoff_payment_id', 'string', ['length' => 100, 'notnull' => false]);
            $webhookInbox->addColumn('tinkoff_status', 'string', ['length' => 50, 'notnull' => false]);
            $webhookInbox->addColumn('fingerprint', 'string', ['length' => 64, 'notnull' => true]);
            $webhookInbox->addColumn('raw_payload', 'json', ['notnull' => true]);
            $webhookInbox->addColumn('received_at', 'datetime_immutable', ['notnull' => true]);
            $webhookInbox->addColumn('processed_at', 'datetime_immutable', ['notnull' => false]);
            $webhookInbox->addColumn('processing_status', 'string', ['length' => 20, 'notnull' => true, 'default' => 'pending']);
            $webhookInbox->addColumn('processing_error', 'text', ['notnull' => false]);
            $webhookInbox->setPrimaryKey(['id']);
            $webhookInbox->addUniqueIndex(['fingerprint'], 'uk_webhook_inbox_fingerprint');
        }
    }

    public function down(Schema $schema): void
    {
        $payments = $schema->getTable('payments');
        if ($payments) {
            $payments->dropColumn('payment_intent');
            $payments->dropIndex('uk_payment_order_intent');
        }

        $transactions = $schema->getTable('transactions');
        if ($transactions) {
            $transactions->dropColumn('tinkoff_order_id');
            $transactions->dropColumn('tinkoff_status');
            $transactions->dropColumn('claimed_at');
            $transactions->dropColumn('lease_ttl_seconds');
        }

        $schema->dropTable('webhook_inbox');
    }
}
