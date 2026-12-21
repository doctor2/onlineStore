# AI Project Context --- onlineStore

> Living context note for coding agents.\
> Last grounded snapshot: payment refactor commit
> `c1cfe78eeba3eceeb7a30bedfd8b3833d1fba1cd` (2026-12-19).

## 1. Project purpose

An online store implemented with Symfony/PHP. The current development
focus includes order lifecycle, payment processing through T-Bank
acquiring, Doctrine persistence, asynchronous messaging and Docker-based
development/testing.

## 2. Stack and environment known from project work

The following details were established in previous project work. Verify
them against the checked-out branch before relying on version-specific
behavior:

-   PHP 8.3
-   Symfony 7.2
-   Doctrine ORM / DBAL and Doctrine Migrations
-   Symfony Messenger
-   MySQL 8
-   Docker Compose
-   PHP container name: `php`
-   The local MySQL service has previously been exposed on host port
    `3307`; inside Docker use the configured service/port, not an
    assumed host port.
-   The application has used Redis/Messenger infrastructure.
-   T-Bank acquiring is the payment provider.

Do not infer exact current package versions, service names, environment
variables, Messenger transports or test commands from this note. Read
`composer.json`, Docker Compose files and configuration when needed.

## 3. Important development rule

For PHP application commands, enter the PHP container first:

``` bash
docker exec -it php bash
```

Run Composer, PHPUnit, Symfony console, static analysis and formatting
commands inside that container. Discover the exact commands from
`composer.json` and configuration rather than inventing them.

## 4. Payment domain overview

The intended aggregate structure is:

``` text
Order 1 ───── N Payment 1 ───── N Transaction

WebhookInbox stores incoming T-Bank notifications for durable,
idempotent processing.
```

Responsibilities:

-   `Order`: business order and fulfilment lifecycle.
-   `Payment`: one customer payment attempt for an Order.
-   `Transaction`: one concrete T-Bank Init operation.
-   `WebhookInbox`: durable record of provider notifications.

Do not collapse these entities into one status field. Order, Payment,
Transaction Init operation and T-Bank payment status represent different
lifecycles.

Detailed payment rules and the outstanding implementation checklist are
in `PAYMENT_SYSTEM_HANDOFF.md`. That file is the source of truth for
payment work.

## 5. Payment architecture decisions

-   `CART -> PENDING` only when the user submits a valid order/payment
    form.
-   Failed payment does not move Order back to CART.
-   One Order may have multiple Payment attempts.
-   A retry after definitive failure creates a new Payment, new
    `paymentIntentId`, new Transaction and new unique T-Bank `OrderId`.
-   Unknown Init outcome must be recovered using the same Transaction
    and T-Bank OrderId. Never blindly issue a second Init.
-   T-Bank mode is one-stage: `PayType = O`.
-   `AUTHORIZED` is intermediate; verified `CONFIRMED` completes Payment
    and marks Order `PAID`.
-   Current web contract expects a synchronous Init response with
    `PaymentURL`; do not move Init to an async Messenger transport
    without redesigning that contract.
-   Webhooks and recovery must be idempotent, concurrency-safe and
    fenced against stale workers.

## 6. Agent workflow for this repository

At the start of a task:

1.  Read this file and the relevant domain handoff file.
2.  Check `git status` and current branch/commit.
3.  Compare current code with the revision referenced by the handoff.
4.  Inspect only the files and call paths relevant to the requested
    change.
5.  Do not repeat a broad architecture discovery if the handoff already
    answers the question.
6.  If the code contradicts the handoff, trust the current code as
    implementation evidence, explain the discrepancy, and update the
    handoff after verification.
7.  Avoid unrelated refactoring.
8.  Preserve existing behavior unless a documented decision explicitly
    changes it.

After a task:

1.  Update the relevant context document if architecture, state
    transitions, integration contracts or test commands changed.
2.  Record the new commit hash and date.
3.  Mark checklist items as fixed only after code and tests support that
    claim.
4.  Report exact test commands and results.
5.  State what was not tested.

## 7. How to keep context useful

Keep this file short and stable. Put detailed domain-specific rules in
separate documents, for example:

-   `docs/ai/PAYMENT_SYSTEM_HANDOFF.md`
-   `docs/ai/ORDER_DOMAIN.md`
-   `docs/ai/TESTING.md`

Do not copy the full payment implementation checklist into every prompt.
Point the agent to this context file and the relevant domain document.

When other major subsystems are documented, add a short link here rather
than expanding this file into a full architecture specification.

## 8. Scope and confidence

This note is not a full architecture map of the entire repository. The
technology stack above comes from prior project context; the payment
details are grounded in the reviewed commit. The agent must verify the
current repository state before making changes.
