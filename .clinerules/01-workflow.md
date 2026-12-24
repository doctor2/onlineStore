# AI Development Workflow Rules

## 1. General principles

All non-trivial development tasks must follow
a controlled development workflow.

The workflow is managed through:
- .ai/workflows/
- Skills in .cline/skills/
- These workflow rules.

Never skip a workflow stage without explicit
human authorization.

Do not start implementation before plan approval.

## 2. Workflow stages

The standard workflow consists of:

1. Task definition
2. Research
3. Decomposition (for large tasks)
4. Planning
5. Human plan approval
6. Implementation
7. Testing
8. Code review
9. Human final approval

## 3. Task management

Every task must have its own workflow directory.

Example:

.ai/workflows/task-id/

Required files:

- task.md
- research.md
- plan.md
- implementation.md
- test-results.md
- review.md
- state.md

For large tasks, create separate directories
for subtasks inside the parent workflow.

Do not combine unrelated tasks into one workflow.

## 4. Research rules

During research:

- Study the existing project architecture.
- Identify relevant files and dependencies.
- Trace related business logic.
- Identify existing implementation patterns.
- Identify potential side effects.

Do not modify application code.

Save findings in research.md.

## 5. Decomposition rules

For large tasks:

- Divide functionality into logical subtasks.
- Define dependencies between subtasks.
- Define acceptance criteria for each subtask.
- Identify independently implementable components.
- Create a separate workflow for each subtask.

Do not create unnecessarily small subtasks.

Wait for human approval of the decomposition.

## 6. Planning rules

The plan must be based on actual project research.

Include:

- Proposed architecture.
- Files to modify.
- Implementation steps.
- Dependencies.
- Potential risks.
- Edge cases.
- Testing strategy.
- Acceptance criteria.

Save the plan in plan.md.

Stop and wait for explicit human approval.

## 7. Implementation rules

Before implementation:

- Read task.md.
- Read research.md.
- Read the approved plan.md.
- Check state.md.
- Verify explicit human approval.

During implementation:

- Follow the approved plan.
- Avoid unrelated modifications.
- Follow existing project conventions.
- Add or update tests.
- Document deviations from the plan.

Save results in implementation.md.

## 8. Testing rules

The tester must independently verify:

- Functional requirements.
- Acceptance criteria.
- Relevant automated tests.
- Regression risks.
- Edge cases.
- Static analysis where configured.

Never report tests as passed if they were not executed.

Save results in test-results.md.

If tests fail, return the task for correction.

## 9. Review rules

The reviewer must:

- Inspect actual code changes.
- Compare implementation with requirements.
- Check architecture and maintainability.
- Check security and error handling.
- Check potential regressions.
- Verify test results.

Do not approve based only on the developer report.

Save findings in review.md.

## 10. Feedback loops

When testing or review identifies problems:

1. Document the problem.
2. Identify affected files and functionality.
3. Return the task to implementation.
4. Preserve previous research and decisions.
5. Repeat relevant tests.
6. Repeat review after corrections.

Do not restart the entire workflow unnecessarily.

Maximum automatic correction attempts: 3.

After three unsuccessful attempts, stop and request human intervention.

## 11. State management

Update state.md after every completed stage.

Always record:

- Current stage.
- Completed stages.
- Pending stages.
- Current status.
- Next action.
- Blockers.
- Correction attempts.
- Human approval status.

Only record human approval after an explicit
approval message from the user.

Never infer approval from previous AI-generated text.

## 12. Safety and permissions

Never perform the following without explicit
human authorization:

- Production deployment.
- Destructive database operations.
- Deletion of important data.
- Changes to production infrastructure.
- Irreversible operations.
- Git push or merge into protected branches.

Follow Cline permission settings for terminal
commands and file modifications.

## 13. Completion criteria

A task is completed only when:

- All required implementation work is finished.
- Required tests have passed.
- Code review is approved.
- Human final approval is received.

Never mark a task as completed prematurely.

## State Integrity Rules

1. The state.md file must reflect verified actions, not assumptions or intentions.

2. A stage can be marked as completed only when its required deliverables exist and the completion criteria are satisfied.

3. Testing can be marked as completed only after the relevant tests have actually been executed and their results documented.

4. Planning and Human plan approval are separate stages.
   - Planning is completed when the plan is prepared.
   - Human plan approval is completed only after explicit human approval.

5. Never infer human approval from AI-generated content, previous plans, or silence.

6. When state.md conflicts with actual project files, workflow artifacts, or execution results:
   - Identify the discrepancy.
   - Verify the available evidence.
   - Correct the state only when the actual status can be established.
   - If the correct status cannot be established, stop and request human clarification.

7. Do not mark a stage as completed merely because its corresponding document exists.
