# Agent 10 — Communications, Feedback, GitHubIssues and Ai

Scope: [file inventory](10.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. Historical fixes remain separate from lead-auditor findings.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

### A10-001

**Remove obsolete currency configuration branch from USD budget** — Medium; READY for implementation. Source evidence at `188c4eceb5a7a9d6df4bbb73705820ae7f7a0517`.

`app/Features/Ai/Services/AiBudgetPolicy.php` — `decide`

Evidence: c108b2a removed ai.usage_tracking.currency from config/ai.php and removed the configurable currency label from RecordAiUsageAction, which now writes USD explicitly. AiBudgetPolicy::decide still reads that removed config key and returns unsupported_budget_currency; tests/Feature/AiBudgetPolicyTest.php still artificially sets the obsolete key and expects that reason. This is dead contract/leftover behavior from the previous implementation, not an independent budget bypass.

Implementation: remove the obsolete currency-config guard from decide and remove/update its obsolete test. Search the actual PR tree for remaining ai.usage_tracking.currency, AI_USAGE_TRACKING_CURRENCY and unsupported_budget_currency references; remove only obsolete references. Keep the usage-tracking enabled guard, USD ledger filtering, pricing currency validation, budget amount validation, reservation locking and all meaningful tests. Do not allow non-USD pricing to be treated as USD. Do not introduce an alias or fallback config.

Tests: preserve USD usage log assertions and existing tests proving non-USD ledger rows are excluded and non-USD pricing is rejected. Run AiBudgetPolicyTest and AiUsageLoggingTest.

Implementation agent: record commit, commands/results and blockers here. Independent lead-auditor approval is pending.

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.
