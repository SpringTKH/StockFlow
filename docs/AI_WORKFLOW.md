# StockFlow AI-Assisted Development Workflow

**Review date:** 2026-11-23

1. The human reviews and approves requirements, business rules and technical
   decisions before implementation. Open decisions remain open until approved.
2. AI assists with source inspection, planning, task decomposition and proposed
   changes within the approved scope.
3. Copilot/Codex assists implementation while preserving existing work,
   following project instructions and avoiding unapproved dependencies, schema
   changes and sensitive data exposure.
4. Focused automated tests and static checks run when appropriate; commands,
   exact results, exclusions and blockers are recorded. The guarded MySQL
   test setup must not be bypassed.
5. The human reviews the execution output, code, documentation and evidence.
   AI-generated changes and test claims are not accepted without checking the
   repository state and actual results.
6. Remediation is separately authorized where needed; findings and earlier
   review history are preserved rather than rewritten.
7. Documentation and closeout summarize completed work, unresolved decisions,
   risks and the next proposed scope for human review.

AI output is assistance, not authority to expand scope, modify permissions,
invent implementation evidence, or approve its own work.
