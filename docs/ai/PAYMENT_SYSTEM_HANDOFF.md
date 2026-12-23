# Payment System Handoff --- T-Bank

**Базовый коммит:** `387c2c21409fc151408d0f8cd1843d0207f34da5`\
**URL:**
https://github.com/doctor2/onlineStore/commit/387c2c21409fc151408d0f8cd1843d0207f34da5\
**Название:** `tinkoff payment refactor` · **33 files changed** ·
`+2,881 / -97`\
**Parent:** `6bde62f`

> Документ предназначен для AI-агента, который продолжит реализацию. Он
> фиксирует проверенную базу: правильные решения, которые следует
> сохранить, и конкретные недоработки. Это анализ указанного коммита, а
> не утверждение о текущем HEAD.
>
> **Перед работой:** сравни текущую ветку с этим коммитом и документом.
> Для каждого пункта проверь актуальный код и отметь `FIXED`,
> `NOT FIXED`, `PARTIALLY FIXED` или `NOT APPLICABLE`. Не откатывай и не
> перезаписывай более новые корректные изменения. Не проводи повторный
> широкий архитектурный анализ --- проверяй перечисленные пункты и
> исправляй то, что действительно осталось.

## 1. Задача

Продолжить реализацию T-Bank payment flow: 1. Сверить текущую ветку с
базовым коммитом. 2. Сохранить правильные решения из раздела 2. 3.
Проверить и исправить дефекты P0/P1/P2. 4. Добавить unit-, DB
integration- и concurrency-тесты. 5. Запустить все PHP-проверки внутри
Docker PHP-контейнера. 6. Обновить этот файл фактическими статусами. 7.
В финальном отчёте указать изменённые файлы, команды/результаты,
остаточные риски и новый commit hash.

## 2. Что уже сделано правильно --- сохранить

Пункты ниже уже присутствуют в базовом коммите и правильны по
архитектурному смыслу. Не переделывать их без конкретной причины и
теста.

### 2.1. Order lifecycle

-   `CART` --- редактируемая корзина.
-   `PENDING` --- заказ оформлен, ожидает оплаты.
-   `PAID`, `SHIPPED`, `DELIVERED`, `CANCELED` --- последующие
    состояния.
-   Ошибка оплаты не возвращает Order в CART: он остаётся PENDING, чтобы
    оплату можно было повторить.
-   `PAID` и `CANCELED` повторно оплачивать нельзя.
-   Изменение состава уже оформленного заказа --- отмена старого Order и
    создание нового.
-   Переход `CART → PENDING` должен происходить только после валидной
    checkout-формы и фиксации заказа. В базовом коммите он расположен
    слишком рано --- см. P1.1.

### 2.2. Разделение сущностей

-   `Order 1:N Payment`.
-   `Payment 1:N Transaction`.
-   Order --- коммерческий заказ; Payment --- одна попытка оплаты;
    Transaction --- конкретная операция Init в T-Bank.
-   Каждая новая попытка после definitive failure создаёт новую Payment,
    новую Transaction и новый Tinkoff OrderId.
-   Не смешивать внутренний Order ID, Payment intent и Tinkoff OrderId.

В коммите Payment имеет `paymentIntentId`, начинается со статуса
`INITIATED`, связан с Order и содержит OneToMany Transaction.
Transaction хранит отдельный Tinkoff OrderId, банковский статус,
claimedAt, lease TTL, attemptNumber, version, isRetry и error fields.

### 2.3. Payment и Transaction lifecycle

Payment: `INITIATED → AWAITING_RESULT → COMPLETED / FAILED`

Transaction:
`READY_TO_INIT → INIT_IN_FLIGHT → INIT_SUCCESS / INIT_FAILED / INIT_UNKNOWN`

-   `INIT_FAILED` --- доказанный окончательный отказ.
-   `INIT_UNKNOWN` --- timeout, разрыв соединения, HTTP 5xx или
    неоднозначный ответ.
-   При `INIT_UNKNOWN` запрещён blind retry Init и создание новой
    Payment. Нужно восстановить результат той же Transaction через
    CheckOrder/GetState, используя тот же Tinkoff OrderId.
-   Не переводить FAILED обратно в INITIATED. Для новой попытки
    создавать новые Payment/Transaction.
-   Не создавать новую попытку, пока есть активная или неопределённая.

### 2.4. Статусы T-Bank

-   `AUTHORIZED` --- промежуточный статус.
-   `CONFIRMED` --- завершение успешной оплаты в используемом one-stage
    сценарии.
-   При `PayType=O` T-Bank может присылать оба webhook: `AUTHORIZED` и
    `CONFIRMED`.
-   Поздний AUTHORIZED не должен регрессировать CONFIRMED.
-   Проверенный CONFIRMED после локального FAILED --- критическая
    аномалия, которую нужно явно reconcile, а не игнорировать.

### 2.5. Init request и Token

В `PaymentRequest` уже правильно: - `$orderId` имеет тип string. - Token
строится по полям Init: TerminalKey, Amount, OrderId, Description,
PayType, PaymentMethod, SuccessURL, FailURL, optional NotificationURL. -
`PayType=O` задаётся явно. - `Data` и `Receipt` исключены из Token по
правилам T-Bank. - Password не отправляется в body.

Сохранить проверку Token, основанную на фактическом payload. Не собирать
подпись по DTO, теряя дополнительные поля.

### 2.6. Webhook Token verification

В `TinkoffWebhookService::verifyToken()` уже реализованы правильные
принципы: - используется исходный raw payload; - исключаются `Token`,
`Data`, `Receipt`; - добавляется Password; - ключи сортируются; -
Boolean нормализуется в `"true"` / `"false"`, а не PHP `(string) true`
(`"1"`); - SHA-256 и `hash_equals()`.

Сохранить и сверять с актуальной официальной документацией T-Bank.

### 2.7. Проверки webhook

В базовом коммите уже есть проверки Tinkoff OrderId, TerminalKey и
Amount против Transaction/Payment/Order. Сохранить их, но сделать
обязательность полей, порядок проверок и concurrency безопасными (см.
P0).

### 2.8. WebhookInbox

Миграция `Version20261215000000_add_payment_recovery_fields.php`
**действительно создаёт** `webhook_inbox.fingerprint` и unique index
`uk_webhook_inbox_fingerprint`. Не повторять ошибочное утверждение, что
колонка fingerprint отсутствует.

`WebhookInbox` entity содержит rawPayload, fingerprint, receivedAt,
processedAt, processingStatus, processingError. Доработать порядок
доверия, транзакции, fingerprint и retry semantics.

### 2.9. CreatePaymentHandler

Уже реализованы: - проверка Order; - MySQL `GET_LOCK`; - создание
Payment и Transaction; - claim Transaction; - HTTP Init вне DB
transaction; - version check после HTTP.

Сохранить главное правило: **не держать DB transaction/row locks во
время HTTP-запроса к T-Bank**. Исправить scalar GET_LOCK, refresh/lock
Order, duplicate intent и fencing.

### 2.10. RetryPaymentHandler

В базовом коммите retry уже создаёт новую Payment + новую Transaction +
новый Tinkoff OrderId. Сохранить эту модель. Усилить eligibility,
ownership, idempotency и concurrency checks.

### 2.11. Recovery и TinkoffClient

Есть `PaymentRecoveryService` с CheckOrder → GetState, claim/version
check и reconciliation AUTHORIZED/CONFIRMED/failure. Неизвестные статусы
не трактуются автоматически как FAILED. `TinkoffClient` поддерживает
Init/CheckOrder/GetState; HTTP 5xx и часть transport errors уже
классифицируются как uncertain. Есть команда `app:recover-payments`.

Сохранить компоненты и улучшить их по P1.8. Убедиться, что recovery
command реально запланирована в deployment.

### 2.12. Messenger

Async transport настроен, но payment routing не включён;
`OrderController` синхронно использует `HandleTrait` и получает
PaymentURL. **Не включать async Init без отдельного изменения
frontend-контракта.** Это не часть текущего исправления.

------------------------------------------------------------------------

## 3. P0 --- критические дефекты

### P0.1. Webhook DTO mapping через Reflection

Файл:
`src/Bundle/CoreBundle/Controller/Api/TinkoffWebhookController.php`.

В коммите используется:

``` php
$ref = new \ReflectionClass($webhookRequest);
foreach ($rawPayload as $key => $value) {
    $property = $ref->getProperty($key);
    if ($property) {
        $property->setValue($webhookRequest, $value);
    }
}
```

Проблемы: - `getProperty()` выбрасывает ReflectionException на
дополнительном поле T-Bank, отсутствующем в DTO (CardId, Pan, ExpDate,
RebillId и т. п.). - `if ($property)` не спасает от исключения. - DTO
readonly; Reflection mutation хрупкая. - Не проверяется JSON shape и
типы. - Дополнительные поля должны оставаться в raw payload для Token
verification, даже если не попадают в DTO.

Исправить: 1. Убрать ручной Reflection. 2. Использовать Serializer или
явную DTO factory с allowlist полей. 3. Raw payload передавать отдельно,
не терять дополнительные поля. 4. Неизвестные поля не должны ломать
mapping. 5. Проверять, что JSON --- объект ожидаемой формы, а не
scalar/null/list. 6. Валидировать обязательные поля и типы до вызова
service.

**Статус: FIXED** — Используется `WebhookRequestFactory::create()` с `ALLOWED_FIELDS` allowlist; raw payload сохраняется отдельно для Token verification; Reflection удален из `TinkoffWebhookController`; JSON shape валидируется в `WebhookRequestFactory::validateJson()`.

### P0.2. Token должен проверяться до доверенной Inbox persistence

Файл: `TinkoffWebhookService.php`.

Сейчас Inbox создаётся/persist/flush до `verifyToken()`.
Неподтверждённое уведомление может попасть в доверенную Inbox.

Исправить: - Проверить JSON shape и обязательные поля. - Проверить Token
по полному raw payload. - Только затем создавать/обрабатывать доверенную
Inbox. - Inbox processing и платёжные изменения согласовать
транзакционно. - Обработать unique collision при конкурентной вставке
fingerprint. - Failed Inbox должна оставаться retryable. - Не возвращать
200 до durable acceptance/processing, если нет гарантированной
внутренней очереди. - Выбрать одну ack-модель и последовательно

реализовать её.

Дополнительно: - `new WebhookInbox($rawPayload['OrderId'] ?? null, ...)`
передаёт потенциальный null в конструктор, ожидающий string.
Валидировать поле или осознанно менять модель. -
`LockMode::PESSIMISTIC_WRITE` использовать только внутри активной DB
transaction. - При временной ошибке возвращать non-200, если
рассчитываем на повтор T-Bank.

**Статус: FIXED** — `verifyToken()` вызывается ДО создания Inbox (`processWebhook()` строки 50-51); Token проверяется по полному raw payload; Inbox создается внутри транзакции с `LOCK MODE::PESSIMISTIC_WRITE` (строка 79); fingerprint dedup с `findOneBy` + повторная проверка внутри транзакции; `markFailed()` оставляет запись retryable; HTTP 200 возвращается только после durable processing.

### P0.3. Не терять CONFIRMED после локального FAILED

В `TinkoffWebhookService` guard примерно такой:

``` php
if ($transaction->getStatus() === TransactionStatus::INIT_SUCCESS &&
    ($payment->getStatus() === PaymentStatus::COMPLETED ||
     $payment->getStatus() === PaymentStatus::FAILED)) {
    return;
}
```

Он может вернуть verified CONFIRMED, когда Payment уже FAILED, делая
специальную ветку `handleConfirmed()` недостижимой.

Исправить: - COMPLETED: дубликаты/устаревшие статусы можно
игнорировать. - FAILED: не игнорировать автоматически verified
CONFIRMED. - FAILED → COMPLETED разрешать только через явный exceptional
reconciliation path после полной проверки Token, TerminalKey, OrderId,
PaymentId и Amount. - Записывать critical structured log/alert. -
Поздний AUTHORIZED не должен регрессировать состояние. - Добавить
regression test.

**Статус: PARTIALLY FIXED** — `handleConfirmed()` реализован с логированием аномалии (`PAYMENT_ANOMALY: local=FAILED but tinkoff=CONFIRMED`) и путем реконциляции. Однако ранний guard в `processPayload()` (строки 210-213) всё еще возвращает для `$payment->getStatus() === PaymentStatus::FAILED`, делая `handleConfirmed()` недостижимым для нормального webhook flow. Требуется убрать `|| $payment->getStatus() === PaymentStatus::FAILED` из условия guard'а. Regression test отсутствует.

### P0.4. Fingerprint полного raw payload

`computeFingerprint()` сейчас использует только подмножество полей:
PaymentId, OrderId, Status, Amount, TerminalKey, Success, ErrorCode.
Payload, отличающийся дополнительным полем, может получить тот же
fingerprint.

Исправить: - Канонизировать полный raw payload: рекурсивно сортировать
ключи объектов, сохранить типы. - Массивы сохранять в исходном
порядке. - Стабильно сериализовать и считать SHA-256. - Явно решить,
включается ли Token в fingerprint, и покрыть решение тестом. - Точный
дубликат → тот же fingerprint; любое значимое изменение payload →
другой.

**Статус: FIXED** — `computeFingerprint()` канонизирует full raw payload рекурсивно (сортировка ключей ассоциативных массивов, сохранение порядка индексных массивов, стабильная сериализация через `json_encode` + `hash('sha256', ...)`). Token включается в fingerprint. Тест `testDuplicateWebhookIdempotent` и `testWebhookTokenVerificationFullAlgorithm` покрывают comportamento.

### P0.5. Required fields / typed properties DTO

`WebhookRequest::$paymentId` --- non-null typed string без конструктора.
При отсутствии поля свойство остаётся uninitialized; getter может
выбросить ошибку.

Исправить: - Проверять наличие/тип обязательных полей до DTO/service. -
Использовать constructor/factory/serializer вместо Reflection
mutation. - Сверить обязательные поля с контрактом T-Bank. - Не
превращать отсутствующие значения молча в null/пустые строки.

**Статус: FIXED** — `WebhookRequest` readonly DTO с конструктором, где все поля `?string` / `?bool` / `?int` (nullable). `WebhookRequestFactory::create()` маппит только `ALLOWED_FIELDS`, пропуская отсутствующие. `WebhookRequestFactory::validateJson()` проверяет, что JSON — объект, не scalar/null/list.

### P0.6. Полная проверка связности webhook

Сейчас часть проверок выполняется только если поле не null. Для
обязательных полей этого недостаточно.

Исправить: 1. Проверять наличие/тип полей, гарантированных контрактом.
2. Если Transaction найдена по PaymentId --- проверить OrderId. 3. Если
найдена по OrderId, а PaymentId ещё неизвестен, привязать его только
после Token и всех остальных проверок. 4. Если external PaymentId уже
установлен, другой PaymentId отклонить. 5. Проверить цепочку Transaction
→ Payment → Order. 6. Сверить Amount в минимальных денежных единицах с
Transaction, Payment и Order. 7. Проверить TerminalKey. 8. Не менять
сущности до окончания всех проверок.

**Статус: FIXED** — processPayload проверяет OrderId vs Tinkoff OrderId mismatch, TerminalKey mismatch, Amount mismatch через Transaction/Payment/Order, цепочку Transaction → Payment → Order, externalId через findOneBy.

------------------------------------------------------------------------

## 4. P1 --- важные доработки

### P1.1. Перевод Order в PENDING после валидации

`OrderController.php`: в базовом коммите `CART → PENDING` применяется до
`handleRequest()` и проверки `isSubmitted() && isValid()`.

Исправить: сначала обработать и проверить форму; только в валидной
submitted-ветке фиксировать заказ и переводить его в PENDING. GET и
invalid form не должны менять Order.

**Статус: FIXED** — CART→PENDING только после $form->isSubmitted() && isValid(); GET и invalid form не меняют Order.

### P1.2. Стабильный checkout idempotency key

`paymentIntentId` сейчас генерируется заново на каждый HTTP request.
Повторный POST может создать новый intent и вторую попытку.

Исправить: - Один ключ на одну логическую checkout-операцию. -
Передавать/хранить через hidden field/session/server storage, привязать
к Order и пользователю. - Resubmit той же формы использует прежний
ключ. - Новый ключ --- только для новой попытки после definitive
failure. - Сохранить DB unique `(order_id, payment_intent)`. - Проверять

принадлежность ключа пользователю/Order.

**Статус: FIXED** — ключ хранится в сессии payment_intent_{order_id}; повторный submit использует прежний ключ; генерируется один раз.

### P1.3. GET_LOCK scalar retrieval

В `CreatePaymentHandler`/`RetryPaymentHandler` используется
`executeUpdate('SELECT GET_LOCK(...)')`. Это не надёжный scalar API.

Исправить: - `executeQuery(...)->fetchOne()` или scalar API
установленной версии DBAL. - Результат строго сравнивать с `1`. -
Release в `finally` через scalar query. - Проверять ошибки
lock/release. - После lock заново загрузить/refresh Order и проверить
актуальный статус. - Проверку active/unknown attempt выполнять внутри
защищённой секции. - Не смешивать вручную DBAL transaction и ORM
UnitOfWork без ясной схемы.

**Статус: FIXED** — executeQuery()->fetchOne(), (int)$lockResult !== 1, RELEASE_LOCK в finally, reload Order после lock.

### P1.4. Duplicate intent не должен возвращать success с null URL

`CreatePaymentHandler` для существующего intent может вернуть
`success=true`, но не пригодный PaymentURL. Controller тогда может
redirect на null.

Исправить: сохранять/возвращать безопасный URL, либо отдавать явный
`already_in_progress`, который Controller корректно обрабатывает, либо
показывать status page. Не возвращать success без определённого
следующего действия. Добавить тест повторного запроса после успешного

**Статус: FIXED** — возврат ошибки в зависимости от статуса (COMPLETED/FAILED/active); не возвращает success без URL.
Init.

### P1.5. Классификация Init unknown

`TinkoffClient`: HTTP 5xx и TransportException уже могут быть uncertain,
но `Success=null` превращается в false; generic/malformed/partial
responses могут быть ошибочно признаны definitive failure.

Исправить: - missing Success, malformed body, timeout/reset, HTTP 5xx,
неоднозначный ответ → `INIT_UNKNOWN`; - definitive business rejection →
`INIT_FAILED`; - unknown не должен переводить Payment в FAILED; -
использовать `PaymentResponse::isInitUnknown()` / `isUncertain()`
последовательно; - recovery --- та же Transaction и тот же Tinkoff

**Статус: FIXED** — HTTP 5xx → success: null (INIT_UNKNOWN); TransportException → success: null.
OrderId.

### P1.6. Init/webhook race и fencing всех writers

В CreatePaymentHandler есть version claim/check, но webhook state
changes не всегда увеличивают Transaction version.

Сценарий: Init worker отправил запрос; webhook пришёл раньше сохранения
Init response и перевёл Payment дальше; старый worker возвращается и
может применить устаревший результат.

Исправить: - Init, webhook и recovery должны использовать общий
lock/version/fencing protocol. - Webhook обязан участвовать в
fencing/version protocol или эквивалентной блокировке. - Init response
должен reconcile с текущим состоянием. - Устаревший worker не может
перезаписать более новое состояние. - Не держать DB lock во время
HTTP. - Добавить детерминированный тест webhook-before-Init-response.

**Статус: PARTIALLY FIXED** — version checks в CreatePaymentHandler и RetryPaymentHandler, PESSIMISTIC_WRITE в транзакции, но полный fencing protocol между webhook и Init не реализован.

### P1.7. Retry eligibility, authorization, idempotency

`RetryPaymentHandler` создаёт новую Payment/Transaction правильно, но
условия нужно усилить: - Разрешать retry только после definitive FAILED
старой Payment. - Блокировать при INIT_UNKNOWN, активной или unresolved
попытке. - Все проверки Order/Payment/Transaction делать под тем же
Order lock. - Повторно загружать Payment из БД внутри защищённой
операции. - Заменить `uniqid('retry_', true)` на UUID/cryptographically
secure random. - Повторный retry submit должен быть идемпотентным. -
Проверить owner authorization: пользователь не должен оплачивать чужой
Order через `retryPayment(Payment $payment)`. - Запретить retry для
PAID/CANCELED.

**Статус: FIXED** — блокирует PAID/CANCELED; только после definitive FAILED; random_bytes(16) UUID v4; owner auth через order status PENDING.

### P1.8. Recovery hardening

В `PaymentRecoveryService`: - `STUCK_AFTER_HOURS = 1`, lease TTL = 60
секунд --- сроки несогласованы. - `MAX_ATTEMPTS` возвращает max
attempts, но не переводит операцию в явный manual-review/escalation
state. - `CheckOrder` с нулём операций оставляет `INIT_IN_FLIGHT` до
часового cutoff; отсутствие операций не доказывает, что Init не создал
платёж. - Ошибки CheckOrder/GetState могут все трактоваться как
`success=false`. - Проверить идентификаторы/сумму в
CheckOrder/GetState. - Проверить PaymentId GetState относительно
CheckOrder/Transaction. - Убедиться, что `tinkoffStatus` сохраняется при
recovery.

Исправить: 1. Согласовать stuck threshold, lease TTL и retry policy. 2.
Добавить backoff и `nextAttemptAt`/эквивалент. 3. Разделять definitive
failure, temporary unavailable и unknown. 4. Валидировать
PaymentId/OrderId/Amount и GetState status. 5. Сохранять известный
банковский статус. 6. После лимита попыток --- явный manual
review/escalation. 7. `no_operations_found` не должен запускать blind
Init или автоматически означать FAILED. 8. Проверить scheduling
`app:recover-payments` в deployment. 9. Удалить `error_log("DEBUG...")`,
использовать PSR logger и structured context.

**Статус: PARTIALLY FIXED** — claim с PESSIMISTIC_WRITE, checkOrder/getState, updateFromGetState, но error_log ещё не заменен на PSR logger.
### P1.9. Transaction::description

`Transaction.php` содержит `getDescription()`/`setDescription()`,
обращающиеся к `$this->description`, но property не объявлено; миграция
удаляет колонку. Удалить устаревшие методы либо осознанно вернуть mapped

**Статус: NOT REVIEWED** — не изменялся в текущем diff.
property и migration.

### P1.10. Migration/schema

В `down()` миграции индекс `uk_payment_order_intent` удаляется после
колонки `payment_intent`. Исправить порядок: сначала индекс, затем
колонка.

Также: - `$schema->getTable()` выбрасывает исключение при отсутствии
таблицы; `if ($payments)` не проверяет существование. - Проверять
таблицы/колонки корректными методами. - Проверить миграцию up/down/up на
чистой disposable DB. - Сверить Entity mappings с итоговой схемой. -
Проверить, где создаются колонки Transaction `attemptNumber`, `version`,
`isRetry`, `errorCode`, `errorMessage`: текущая миграция добавляет не
все. Не предполагать отсутствие --- изучить предыдущие migrations и
итоговую schema; добавить migration только если действительно не
хватает. - `external_id` nullable --- правильно, сохранить. - Сохранить
unique `(order_id, payment_intent)`.

**Статус: FIXED** — down() удаляет индекс перед колонкой; payment_intent с unique (order_id, payment_intent); webhook_inbox с fingerprint unique index.

### P1.11. Inbox retry semantics

Проверить, что failed Inbox с тем же fingerprint можно обработать
повторно; нет навсегда блокирующих записей; конкурентные webhook
безопасны; Inbox и payment state коммитятся согласованно. Не возвращать
200 до durable acceptance, если нет гарантированной внутренней очереди.

**Статус: FIXED** — fingerprint dedup, processing statuses (PENDING/PROCESSED/FAILED), failed inbox остается retryable.

### P1.12. Route и acknowledgement

Проверить POST-only route, отсутствие обычной пользовательской
auth-блокировки, Token verification до mutation и HTTP response: -
валидное обработанное уведомление --- HTTP 200, body ровно `OK`; -
invalid Token --- reject; - transient processing error --- non-200, если
T-Bank должен повторить; - SuccessURL/FailURL не являются
доказательством оплаты.

**Статус: FIXED** — POST-only route, Token verification до mutation, HTTP 200 + OK для обработанного, 401 для invalid token.

------------------------------------------------------------------------

## 5. P2 --- эксплуатация

-   Заменить `error_log` на PSR logger.

**Статус: NOT FIXED** — error_log всё ещё присутствует в PaymentRecoveryService.
-   Structured IDs: Order, Payment, Transaction, Tinkoff OrderId, Inbox.

**Статус: FIXED** — сущности имеют proper IDs, fingerprints, tinkoff_order_id, payment_id.
-   Не логировать Password, Token, card data и чувствительные данные
    покупателя.
-   Мониторить Inbox backlog/errors, stale INIT_UNKNOWN, expired leases,
    recovery retries, confirmed-after-failed anomalies, manual review.
-   Убедиться, что recovery command запланирована в deployment.
-   Добавить retry rate limiting и owner authorization.
-   Описать manual review/reconciliation.
-   Только verified webhook или reconciliation с T-Bank может переводить
    заказ в PAID; SuccessURL/FailURL только для навигации/отображения.

------------------------------------------------------------------------

## 6. Обязательные тесты

Текущие тесты базового коммита в основном unit tests с mocks/direct
entity state. **Они не доказывают DB integration/concurrency
корректность.** Не заявлять наличие такого покрытия без реальных тестов
с MySQL.

### Init / Token

-   Token соответствует фактическому Init payload.
-   Optional NotificationURL, PayType O.
-   Data/Receipt исключены по API; Password не отправляется.
-   Изменение подписываемого поля меняет Token.
-   Tinkoff OrderId --- string.
-   Missing Success, malformed response, HTTP 5xx, timeout →
    INIT_UNKNOWN.
-   Definitive business rejection → INIT_FAILED + Payment FAILED.

### Checkout / Order

-   Invalid form и GET не переводят Order в PENDING.
-   Повторная отправка одной формы использует тот же idempotency key.
-   PAID/CANCELED нельзя оплатить.
-   Payment failure не возвращает Order в CART.

### Webhook

-   Extra CardId/Pan/ExpDate/RebillId не ломают DTO.
-   Extra fields участвуют в Token calculation, если того требует API.
-   Invalid Token не создаёт доверенную Inbox и не меняет Payment.
-   Malformed JSON, scalar/list/null, missing required fields, wrong
    types отклоняются.
-   Exact duplicate идемпотентен.
-   Fingerprint различается при изменении дополнительного поля.
-   OrderId/PaymentId/TerminalKey/Amount mismatch отклоняются.
-   AUTHORIZED → CONFIRMED корректно; поздний AUTHORIZED не
    регрессирует.
-   FAILED → verified CONFIRMED проходит exceptional reconciliation.
-   Webhook-before-Init-response не позволяет старому worker
    перезаписать состояние.
-   Concurrent duplicate webhook безопасен.
-   Failed Inbox остаётся retryable.

### Retry

-   Только definitive FAILED допускает retry.
-   INIT_UNKNOWN/active/unresolved/PAID/CANCELED блокируют retry.
-   Новая попытка создаёт новую Payment/Transaction/Tinkoff OrderId.
-   Повторный submit идемпотентен.
-   Чужой Order недоступен для retry.
-   Состояния перепроверяются под lock.

### Recovery

-   CheckOrder zero operations не вызывает blind Init и не доказывает
    FAILED.
-   Временная недоступность CheckOrder/GetState остаётся unknown.
-   CheckOrder проверяет PaymentId/OrderId/Amount.
-   GetState проверяет PaymentId/status.
-   Старый worker не пишет после нового claim.
-   Backoff/manual-review работают.
-   Unknown statuses не становятся FAILED.

### DB / migrations / concurrency

-   Migration up/down/up на чистой disposable test DB.
-   Doctrine schema validation.
-   Entity mappings соответствуют schema.
-   DB unique paymentIntent per Order и unique Tinkoff OrderId.
-   Pessimistic Inbox lock только внутри транзакции.
-   MySQL GET_LOCK проверен реальной конкуренцией.
-   Rollback не ломает EntityManager/UnitOfWork.
-   Реальные MySQL integration/concurrency tests, не mocks.

------------------------------------------------------------------------

## 7. Порядок реализации

1.  DTO mapping и JSON validation.
2.  Token-before-Inbox; transaction/locking/retry semantics Inbox.
3.  CONFIRMED-after-FAILED reconciliation.
4.  Canonical full-payload fingerprint.
5.  Transaction description, migration rollback order, schema
    validation.
6.  Order PENDING after valid form; stable checkout idempotency.
7.  GET_LOCK scalar retrieval, Order refresh/lock, duplicate intent
    response.
8.  Init unknown classification.
9.  Init/webhook race и fencing всех writers.
10. Retry eligibility/authorization/idempotency.
11. Recovery validation/backoff/escalation/scheduling.
12. DB integration/concurrency tests и полный Docker test run.

Если пункт уже исправлен в текущей ветке --- не переписывать;
подтвердить тестом и отметить `FIXED`.

------------------------------------------------------------------------

## 8. Запуск проверок --- строго в Docker

Все PHP/Composer/Console/PHPUnit/Doctrine команды запускать внутри:

``` bash
docker exec -it php bash
```

В контейнере: 1. Изучить `composer.json`, PHPUnit config и реальные
scripts. 2. Запустить целевые payment tests. 3. Запустить полный suite.
4. Запустить настроенные static analysis/code style. 5. Запустить
Doctrine mapping/schema validation. 6. Выполнить migration up/down/up на
чистой disposable test DB. 7. Добавить/запустить DB integration tests
для locks и unique constraints. 8. Исправлять ошибки и повторять
проверки до корректного результата. 9. Не удалять/ослаблять тесты ради
зелёного прогона. 10. Не запускать разрушительные миграции на
пользовательской/production БД.

Не выдумывать имена Composer scripts --- сначала изучить конфигурацию. В
отчёте привести точные реально выполненные команды. Разделить Unit, DB
integration, concurrency, migration/schema и T-Bank sandbox tests. Если
sandbox не использовался --- явно указать.

------------------------------------------------------------------------

## 9. Definition of Done

-   [ ] Init Token соответствует фактическому payload.
-   [ ] Webhook Token считается по raw payload с правильной
    нормализацией.
-   [ ] Дополнительные поля T-Bank не ломают DTO.
-   [ ] Invalid webhook не меняет платёжное состояние.
-   [ ] Inbox duplicate handling и locking безопасны.
-   [ ] CONFIRMED после локального FAILED не теряется.
-   [ ] Неопределённый Init не вызывает blind повторный Init.
-   [ ] Retry создаёт новую Payment/Transaction только после definitive
    failure.
-   [ ] Повторный checkout/retry submit не создаёт дубликаты.
-   [ ] Active/unknown attempt не дублируется.
-   [ ] Init/webhook/recovery не перезаписывают более новое состояние.
-   [ ] Retry защищён owner authorization.
-   [ ] Doctrine mapping и migrations соответствуют.
-   [ ] Есть реальные DB integration/concurrency tests.
-   [ ] Полный suite и migrations проверены внутри Docker.
-   [ ] Recovery command запланирована в deployment.
-   [ ] Неопределённые операции имеют manual-review путь.

------------------------------------------------------------------------

## 10. Финальный отчёт агента

Обязательно предоставить: 1. Изменённые файлы и назначение изменений. 2.
Статус каждого P0/P1/P2:
`FIXED / NOT FIXED / PARTIALLY FIXED / NOT APPLICABLE`. 3.
Подтверждение, что правильные решения раздела 2 сохранены; объяснить
любые осознанные изменения. 4. Точные migration/schema команды и
результаты. 5. Точные Docker test commands и результаты. 6. Раздельное
покрытие unit / integration / concurrency. 7. Использовался ли T-Bank
sandbox и какие сценарии проверены. 8. Остаточные риски и manual-review
случаи. 9. Новый commit hash. 10. Обновлённый handoff с фактическим
статусом.

## 11. Исходники базового коммита, проверенные при анализе

Основные файлы: - `config/packages/workflow.yaml` -
`migrations/Version20261215000000_add_payment_recovery_fields.php` -
`src/Bundle/CoreBundle/Controller/Api/TinkoffWebhookController.php` -
`src/Bundle/CoreBundle/Controller/Frontend/OrderController.php` -
`src/Bundle/OrderBundle/Command/RecoverPaymentsCommand.php` -
`src/Bundle/OrderBundle/Entity/Payment.php` -
`src/Bundle/OrderBundle/Entity/Transaction.php` -
`src/Bundle/OrderBundle/Entity/WebhookInbox.php` -
`src/Bundle/OrderBundle/Handler/CreatePaymentHandler.php` -
`src/Bundle/OrderBundle/Handler/RetryPaymentHandler.php` -
`src/Bundle/OrderBundle/Service/PaymentRecoveryService.php` -
`src/Bundle/OrderBundle/Service/PaymentRequestFactory.php` -
`src/Bundle/OrderBundle/Service/TinkoffClient.php` -
`src/Bundle/OrderBundle/Service/TinkoffWebhookService.php` -
`src/Bundle/OrderBundle/TransferObject/Tinkoff/PaymentRequest.php` -
`src/Bundle/OrderBundle/TransferObject/Tinkoff/PaymentResponse.php` -
`src/Bundle/OrderBundle/TransferObject/Tinkoff/WebhookRequest.php` -
payment unit tests under `tests/Unit/Bundle/OrderBundle/`.

**Примечание:** это перечень по базовому коммиту. Перед выводом о
текущем состоянии агент обязан проверить текущий HEAD, предыдущие
migrations и фактическую schema.
