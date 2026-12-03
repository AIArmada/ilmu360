# Agent 11 — Contributions, Reports and Moderation

Scope: [file inventory](11.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. No new finding is claimed here at initialization.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### Wave 1 checkpoint — Moderation

All 8 files in app/Features/Moderation inspected at `0b8c3c06b6390d72d0b9f8b4f5124cdf61ce94d6`, including global owner write, actor morph-scoped lifecycle queries, deletion iteration, model relations and bindings. Existing moderation regression names and actor usages inspected. No additional defect promoted yet. Follow up on package owner scope behavior under non-global contexts and whether the event/moderator belongsTo relations can associate a different morph with the same UUID; do not change until caller and contract evidence establishes a defect. No runtime tests run.
