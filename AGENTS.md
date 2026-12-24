# Instructions for AI coding agents

Before making changes in this repository:

1.  Read `docs/ai/AI_PROJECT_CONTEXT.md`.

2.  For payment-related work, also read
    `docs/ai/PAYMENT_SYSTEM_HANDOFF.md`.

3.  Treat these documents as the persistent project/domain handoff. Do
    not repeat broad architecture analysis already recorded there.

4.  Verify the current branch and code against the commit/revision
    recorded in the documents. The documents describe a known snapshot,
    not an unconditional guarantee about the current code.

5.  Make only changes needed for the task. Preserve documented
    architecture and business decisions unless the task explicitly
    changes them.

6.  If implementation differs from the documents, inspect the actual
    code, resolve the discrepancy, and update the documents after tests
    confirm the new behavior.

7.  Run PHP commands inside the Docker PHP container:

    ``` bash
    docker exec -it php bash
    ```

8.  Never claim tests passed without running them. Report exact
    commands, unit/integration distinction, and failures.

9.  Do not weaken/delete tests to obtain a green run.

10. Update the relevant context/handoff document whenever architecture,
    integration contracts, state transitions or test procedures change.


## Stack
- Symfony 7, PHP 8.3, Doctrine, Twig, PostgreSQL.

## Conventions
- Skinny controllers, logic kept in autowired services.
- Doctrine migrations; never use schema:update.

## Quality
- Run everything through the Makefile: make test, make stan.
- PHPStan level 8, php-cs-fixer. Zero warnings.