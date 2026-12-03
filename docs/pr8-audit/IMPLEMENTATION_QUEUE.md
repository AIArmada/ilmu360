# Implementation queue

**HOLD — Wave 1 audit in progress.** READY tickets are specifications only. No agent may claim or implement until comprehensive audit completion and Wave 2 release.

Lead audit snapshot: `188c4eceb5a7a9d6df4bbb73705820ae7f7a0517`. Only confirmed findings approved by the lead auditor become READY. Existing remediation history remains in REMEDIATIONS.md. Source-level review evidence is not a claim that tests ran.

| ID | Agent | Severity | Finding | State | Specification |
|---|---|---|---|---|---|
| A09-001 | 09 | Medium | Reject vetoed saved-search creation before attribution | READY | [Specification](agents/09-findings.md#a09-001) |
| A10-001 | 10 | Medium | Remove obsolete currency configuration branch from USD budget | READY | [Specification](agents/10-findings.md#a10-001) |
| A13-001 | 13 | Medium | Make signed media URL expiration and cache lifetime consistent | READY | [Specification](agents/13-findings.md#a13-001) |
| A09-002 | 09 | Medium | Reject vetoed administrative slug redirect creation | READY | [Specification](agents/09-findings.md#a09-002) |
| A05-001 | 05 | Medium | Prevent future decision timestamps bypassing community release delay | READY | [Specification](agents/05-findings.md#a05-001) |
| A10-002 | 10 | Medium | Reject malformed successful GitHub issue creation responses | READY | [Specification](agents/10-findings.md#a10-002) |
| A10-003 | 10 | High | Enforce shared issue submission budget across HTTP and MCP | READY | [Specification](agents/10-findings.md#a10-003) |
| A09-003 | 09 | Medium | Route web saved-search deletion through attribution reversal | READY | [Specification](agents/09-findings.md#a09-003) |
| A09-004 | 09 | Medium | Validate web saved-search prefill and preserve canonical filter keys | READY | [Specification](agents/09-findings.md#a09-004) |
| A09-005 | 09 | Low | Render saved-search filter labels using the saved search context | READY | [Specification](agents/09-findings.md#a09-005) |
| A09-006 | 09 | Medium | Eliminate redundant event-card hydration during saved-search execution | READY | [Specification](agents/09-findings.md#a09-006) |
| A02-001 | 02 | High | Revalidate current public event state during cached and final card hydration | READY | [Specification](agents/02-findings.md#a02-001) |
| A04-001 | 04 | Medium | Validate referral revocation identifiers before SQL | READY | [Specification](agents/04-findings.md#a04-001--validate-referral-revocation-ids-before-sql) |
| A04-002 | 04 | Medium | Bound member referral history retrieval | READY | [Specification](agents/04-findings.md#a04-002--bound-member-referral-history-retrieval) |
| A08-001 | 08 | Medium | Reject vetoed inspiration mutations before reporting success | READY | [Specification](agents/08-findings.md#a08-001--reject-vetoed-inspiration-mutations-before-reporting-success) |
| A08-002 | 08 | Medium | Make inspiration record and media mutation failure-safe | READY | [Specification](agents/08-findings.md#a08-002--make-inspiration-record-and-media-mutation-failure-safe) |
| A08-003 | 08 | Medium | Bound public inspiration locale cache cardinality | READY | [Specification](agents/08-findings.md#a08-003--bound-public-inspiration-locale-cache-cardinality) |
| A12-001 | 12 | Low | Reject ambiguous MCP documentation preflight session identities | READY | [Specification](agents/12-findings.md#a12-001--reject-ambiguous-mcp-documentation-preflight-session-identities) |

## Workflow

READY → CLAIMED → IMPLEMENTED → REVIEWED → VERIFIED. BLOCKED or CHANGES_REQUESTED may occur at any stage. Only the lead auditor sets REVIEWED; final verification requires actual CI/test evidence at the integrated revision. Implementation agents report the exact commit, touched paths, commands, pass/fail results and deviations. The coordinator integrates without overwriting concurrent work. Keep scope limited to the ticket. No speculative refactors or backward compatibility.

## Audit checkpoint

Wave 1 remains open. File-level inventories and dated section checkpoints are the coverage record. All tickets are source-level specifications only; no production edits or regression execution in this wave.

## Implementation agent prompt

After Wave 2 release, read this queue and the linked ticket specifications. Implement only the assigned READY ticket IDs in an isolated branch/worktree from the latest PR #8 head. Respect existing architecture and canonical APIs; no backward compatibility, legacy, workarounds, leftovers or backfill. Add specified regression tests and run targeted checks where possible. Report commit SHA, verification evidence and blockers; do not mark your own changes independently reviewed or merge PR #8. If a requested fix conflicts with newer code, return it to the lead auditor.
