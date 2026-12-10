# Public discovery scope audit — 236 historical commits

Audited range: `db90f269864c2eb9a2fb134d4e4a82ebe065f5ac` → `6f7f4201f65f599beb2e15d9c9bb62dec4f30fdf`. Approved plan: [initial planning commit](https://github.com/AIArmada/ilmu360/commit/90426e5); current plan and living ledger: [public-discovery-modernization.md](public-discovery-modernization.md).

## Method and result

Reviewed all 158 PR commits in chronological order, including individual commit metadata and changed-file inventories. Inspected higher-risk patches directly: Quality workflow changes, venue creation and eligibility, Commerce pin/matched-dependency provenance, strict mixed HTTP gate and controlled cold/warm benchmark. This is a scope and sequencing audit, not a claim of exhaustive per-line correctness review or acceptance-test completion. Primary category below is the principal work performed; mixed-purpose commits can serve additional waves. No unrelated product module or speculative production projection identified in the reviewed inventories. No production schema change or source-data backfill was identified. No evidence of intentional weakening of normal Quality gates: 77c7504 adds PostGIS verification, d294930 increases Pint verbosity, 9d64a5c adds asset measurement. No unrelated upgrade of dependency manifests or locks identified; b7b19b3 specifically pins the merged Commerce Octane fix, and matched-source comparisons record original baseline provenance. The matched-dependency baseline must not be described as an untouched historical deployment baseline.

## Findings and disposition

| Finding | Commit evidence | Scope disposition |
| --- | --- | --- |
| Frontend ran before W0/W1 closure |  ced041c, 2b1abb9, 16532e4, 4e1cc08, 410f41e | W2 explicitly allows parallel work; retain, track separately. Freeze further unrelated frontend expansion during W0/W1 stabilization. |
| Cache work increasingly labeled W0–1 | 3609ccc, de65cd1, 2d45ed2, dd9e320, f242942, af8255f, 6a435b1, 8deeaf5, c591ac3, 387f49f, 6f7f420 | W3 consistency and cache recovery, except demonstrated current-reader correctness defects. Keep fixes and test coverage; do not use incomplete W3 per-entity invalidation as a reason to delay W1 source completion. W0 still must inventory all writers; final privacy and writer correctness gates remain binding. |
| Remote safety preparation ahead of W5 | 5d62ff1, deb5eec, 8ed5d4e | Related to W1 fail-closed safety and R26, but full remote transport, readiness, aliases, durable publication and activation belong to W5; no activation. |
| Venue writer changes could appear unrelated | 90cf0ce, 1f05b48 | Directly connected to canonical visibility and invalidation. Inspected patches: quick-add remains pending, public scope added, write persistence consolidated; retain. |
| Benchmarks consumed many revisions | bb0af50 through 301535e | Harness, fixture, actual worker diagnostics, backup/restore and failure evidence are necessary W0/W1 work. Avoid redundant overlapping jobs; freeze a candidate for measurement. |
| Relative gate vs ultimate budgets | da8eb48, e48b0de | Plan W1 explicitly requires all five surfaces faster and green corpus; strict 14-scenario relative HTTP p95 is an additional conservative implementation gate. Controlled 100/250ms origin TTFB and final SQL/scale budgets are distinct. No gate may be silently weakened; report misses and use evidence to trigger W4 design comparison, not claim W1 performance passed. |
| Writer lock order and area-only paths | 4986809, 6f7f420 | Track title locks, relation/address-only and bulk mutation coverage in W3, with W0 inventory and immediate current-reader security defects remaining in scope. Do not start speculative generic package changes without demonstrated ownership and evidence. |

## Execution boundary from this audit

- First restore integrated Quality on the audited source, retain all existing checks, and record complete four-tier baseline/candidate measurement and plan evidence on a fixed application/Commerce revision. Do not repeatedly edit normalized SQL solely to chase benchmark noise. If actual evidence remains incomplete, label it incomplete.
- W0 close only after required PG19/PostGIS environment verification, reproducible baseline, instrumentation and signed-off filter/sort semantics plus writer inventory. External Herd, staging and production remain access-dependent; synthetic evidence cannot substitute.
- W1 track source implementation and semantic verification separately from relative performance acceptance. Keep the exact approved W1 exit gate and all release thresholds. The approved R1/W4 decision allows testing minimal normalized/hybrid/flat alternatives when normalized performance is inadequate; do not declare W1 accepted or change criteria to make it green. W4 is a benchmark decision, not authority to deploy a projection.
- W2/W3 retain existing work and close their own gates later. Only fix current-reader correctness regressions, failing CI or concrete W0/W1 acceptance blockers before the frozen measurement. Do not add parallel implementations, compatibility shims, legacy paths, historical backfills, production writes, deployment or merge.
- Latest Quality at audited head [48256414310](https://github.com/AIArmada/ilmu360/actions/runs/48256414310): all 12 Pest shards, static checks, browser, seeder and namespace contracts passed; [targeted Commerce integration](https://github.com/AIArmada/ilmu360/actions/runs/48256414310/job/148139522010) failed on the new address test. Both application factories attach a primary address in afterCreating; the test called SavePrimaryAddressAction with a null expected address. Fix the regression fixture using factory make followed by normal model save without afterCreating callbacks; leave production writer semantics and assertions unchanged. Latest-head verification still required.
- Matched mixed run [48254730893](https://github.com/AIArmada/ilmu360/actions/runs/48254730893) baseline failed, other tiers still running at audit time. Controlled run [48254744633](https://github.com/AIArmada/ilmu360/actions/runs/48254744633) baseline/growth/scale failed, stress still running. These are not evidence of accepted W0/W1 or the latest application revision.

## Commit inventory

| # | Commit | Primary scope | Subject |
| ---: | --- | --- | --- |
| 1 | [90426e5](https://github.com/AIArmada/ilmu360/commit/90426e514bf38a71768161f0c4f272de9d87b4b1) | Plan / cross-wave | docs: establish complete public discovery performance implementation plan |
| 2 | [214409b](https://github.com/AIArmada/ilmu360/commit/214409b2155076193b697b7d4bed35f5c52c3c41) | W1 — query correctness | fix: move discovery health probes off the HTTP request path |
| 3 | [98fd0af](https://github.com/AIArmada/ilmu360/commit/98fd0af1101cf6c4210b6a80a948a8f8abe25ad1) | W1 — query correctness | fix: refresh health observations before their expiry |
| 4 | [b34a7ea](https://github.com/AIArmada/ilmu360/commit/b34a7ea1cedaf9aecc37f322deb4f52a992bf9a6) | W1 — query correctness | perf: decouple public directory page selection from exact totals |
| 5 | [1292cfc](https://github.com/AIArmada/ilmu360/commit/1292cfc201cd1dd3082f592b16c9e8bbd8a5b496) | W1 — query correctness | perf: aggregate reference directory facts and filter upcoming speakers in SQL |
| 6 | [ae60872](https://github.com/AIArmada/ilmu360/commit/ae608728ae4b369d9091c84bdc693cac5de0d116) | W1 — query correctness | fix: apply direct schedule sorting before occurrence pagination |
| 7 | [5a9b11e](https://github.com/AIArmada/ilmu360/commit/5a9b11ee16026ac37c2116424c7bdb82577aabc2) | W1 — query correctness | fix: enforce clean discovery cutover and resolve CI findings |
| 8 | [c0513d6](https://github.com/AIArmada/ilmu360/commit/c0513d6009a2870ddd73e633a104a30993420f23) | W1 — query correctness | fix: preserve scalar discovery boundary and spherical distance semantics |
| 9 | [ff81b3a](https://github.com/AIArmada/ilmu360/commit/ff81b3ac62b1a02e49a1f1ca0093fd7c3fe1ce8d) | W1 — query correctness | perf: cut over non-geographic fuzzy discovery to paginated SQL |
| 10 | [2e39fd2](https://github.com/AIArmada/ilmu360/commit/2e39fd21ff3bed1b2c072e9a3e4535027000c18e) | W1 — query correctness | fix: keep owner SQL fragments typed at the query boundary |
| 11 | [896f249](https://github.com/AIArmada/ilmu360/commit/896f249b931373a3f68002855fca7bfaf0e71678) | W1 — query correctness | perf: paginate nearby public occurrences through canonical SQL discovery |
| 12 | [c7a1673](https://github.com/AIArmada/ilmu360/commit/c7a1673b3dcee59bccb978dc826c958352581b56) | W3 — cache and consistency | Enforce global discovery cache admission at persistence boundary |
| 13 | [e371258](https://github.com/AIArmada/ilmu360/commit/e37125811953ebef0518722ac159ae184010d01c) | W1 — query correctness | Correct occurrence hydration list type and spatial formatting |
| 14 | [ced041c](https://github.com/AIArmada/ilmu360/commit/ced041ce7958b14034d0b5a17428b71245b77ab2) | W2 — frontend | perf: replace homepage discovery form with canonical search navigation |
| 15 | [3609ccc](https://github.com/AIArmada/ilmu360/commit/3609ccc62ffcfac1adaebe725f087297caed687f) | W3 — cache and consistency | perf: make discovery cache fills nonblocking and revision checked |
| 16 | [19177cd](https://github.com/AIArmada/ilmu360/commit/19177cd3840638f3e9aaa1fd9cf8e4245e0c4878) | W2 — frontend | perf: bound catalog search inputs and request rates |
| 17 | [ad7ec3d](https://github.com/AIArmada/ilmu360/commit/ad7ec3d60812984fb4f9291b1f53e937e05b727f) | W0 — evidence | perf: retain four-tier public discovery HTTP benchmark harness |
| 18 | [f8749d0](https://github.com/AIArmada/ilmu360/commit/f8749d0c0c59443ce8df85d0c1df732410ebd867) | W1 — query correctness | perf: route structured event discovery to authoritative postgres |
| 19 | [2b1abb9](https://github.com/AIArmada/ilmu360/commit/2b1abb945677cb552039a2f66c916f5f6c44aae1) | W2 — frontend | perf: isolate form assets from lightweight public directory shells |
| 20 | [eb24316](https://github.com/AIArmada/ilmu360/commit/eb243168f4dce40ab9a24cc31a6c2dd067b45d90) | W1 — query correctness | fix: enforce canonical event request bounds and evening shortcut contract |
| 21 | [eb64ad6](https://github.com/AIArmada/ilmu360/commit/eb64ad670a703298e57283ca4a8762b219568768) | W1 — query correctness | fix: require whole-word spans for event fuzzy title matches |
| 22 | [5b7c247](https://github.com/AIArmada/ilmu360/commit/5b7c247e82892c06063653ebb2a68dfc5c8a0e89) | W1 — query correctness | Scope institution discovery and redact directory search fallback logs |
| 23 | [791b0a3](https://github.com/AIArmada/ilmu360/commit/791b0a3dcff5c58cc4781c6e23b6eddbd0212ff1) | W3 — cache and consistency | Isolate public directory search caches and remote engine owner scopes |
| 24 | [83d3963](https://github.com/AIArmada/ilmu360/commit/83d396385da6fb8740390ec872e49963653265c2) | W1 — query correctness | Apply structured directory criteria before search selection |
| 25 | [7585ac7](https://github.com/AIArmada/ilmu360/commit/7585ac7fda011d4035cb08a01f322d09ae0a2b04) | W1 — query correctness | Keep person discovery on its canonical database reader |
| 26 | [a3bd0b8](https://github.com/AIArmada/ilmu360/commit/a3bd0b80a8643f81908fa2370215f7f4a3a93be9) | W0 — evidence | Add discovery database proof and schedule performance instrumentation |
| 27 | [fcd7f29](https://github.com/AIArmada/ilmu360/commit/fcd7f2953e6d111083c36581954bc2b81de99c8c) | W3 — cache and consistency | Honor current discovery generations and resolution-time expiry |
| 28 | [fcbdfc4](https://github.com/AIArmada/ilmu360/commit/fcbdfc4657dc99925ace5c2a5908daf8cd111360) | Plan / cross-wave | Fix discovery quality checks and canonical test signatures |
| 29 | [d59c69d](https://github.com/AIArmada/ilmu360/commit/d59c69db51c843a919c003bfa05a6e09b7c2a385) | Plan / cross-wave | Bound discovery facets, clear worker memo and split public CSS |
| 30 | [42b20c2](https://github.com/AIArmada/ilmu360/commit/42b20c2033c964b6532e5dffdaa531c8a4f2a341) | W0 — evidence | Remove raw search values from discovery product telemetry |
| 31 | [5d62ff1](https://github.com/AIArmada/ilmu360/commit/5d62ff1dbbcb3c1b632afdedc6601d4d9640b7e1) | W5 — remote safety preparation | Constrain Typesense retries and document release evidence gates |
| 32 | [bccbe81](https://github.com/AIArmada/ilmu360/commit/bccbe810cd65b53c20b3a42ed12f45559b1a76fd) | W2 — frontend | Correct remaining discovery Rector and member spacing issues |
| 33 | [af4f67b](https://github.com/AIArmada/ilmu360/commit/af4f67b8e9882ca608b7afb9a01fb8b315ccea97) | W1 — query correctness | Paginate direct local directory searches entirely in PostgreSQL |
| 34 | [e8839da](https://github.com/AIArmada/ilmu360/commit/e8839da3b774ab9f1110cf6c7e7a62a5ed18b715) | W3 — cache and consistency | Isolate owner homepage counts and surface failed cache generations |
| 35 | [deb5eec](https://github.com/AIArmada/ilmu360/commit/deb5eecaad231065af90dae3c07b87c86985b86b) | W5 — remote safety preparation | Bound remote candidate pages and reject mismatched Scout transports |
| 36 | [77c7504](https://github.com/AIArmada/ilmu360/commit/77c7504d17d245ed4994a33e2581d25d0a9bc5f1) | W0 — evidence | Verify PostgreSQL 19 PostGIS discovery contract in full CI |
| 37 | [d481991](https://github.com/AIArmada/ilmu360/commit/d481991fd601c710fbe3ffeba5f0215501ed0c2d) | W1 — query correctness | Correct full-suite discovery regressions and style |
| 38 | [8ed5d4e](https://github.com/AIArmada/ilmu360/commit/8ed5d4ebc3575bcac525bdc8ebdbc582ac37ae09) | W5 — remote safety preparation | Separate remote discovery candidates from local result caches |
| 39 | [c0174fa](https://github.com/AIArmada/ilmu360/commit/c0174fa3f4e3e52044b2e518b3e28a5343402810) | W1 — query correctness | Resolve fuzzy fallback after authoritative occurrence filters |
| 40 | [003f263](https://github.com/AIArmada/ilmu360/commit/003f263cb28a2a1b7c8bd801c1240bf6131a2564) | W1 — query correctness | Consolidate and instrument canonical SQL directory pagination |
| 41 | [ae95c25](https://github.com/AIArmada/ilmu360/commit/ae95c258866340493fa27e24c5d6a2e76ed9d75b) | W2 — frontend | Isolate workspace form accessibility assets from public navigation |
| 42 | [fcdf6ee](https://github.com/AIArmada/ilmu360/commit/fcdf6ee92c73022b1a37cb31076fc97808d0ab1c) | W2 — frontend | Centralize Majlis filter state and remove the Filament sort schema |
| 43 | [1c39a2d](https://github.com/AIArmada/ilmu360/commit/1c39a2d6e72fb1e161f0c9f691ddb7a9a151fb00) | W3 — cache and consistency | Expire default schedule cache at the earliest occurrence transition |
| 44 | [bf5e2bf](https://github.com/AIArmada/ilmu360/commit/bf5e2bfaca808fe4c0d2ca4c9f14a3e8024a223f) | W3 — cache and consistency | Address discovery CI style feedback without suppressions |
| 45 | [36e3554](https://github.com/AIArmada/ilmu360/commit/36e3554d2ee788b0b914af1822b03063d98000be) | W3 — cache and consistency | fix: align temporal discovery query regression and quality checks |
| 46 | [1583564](https://github.com/AIArmada/ilmu360/commit/1583564edb6743357e54ba70ec88935348339eb9) | W3 — cache and consistency | fix: expire featured homepage selections at effective occurrence end |
| 47 | [d294930](https://github.com/AIArmada/ilmu360/commit/d294930bef7b925b8a98639d170060ff61617dc6) | W1 — query correctness | fix: honor explicit parent-event fuzzy search ordering |
| 48 | [3b144d2](https://github.com/AIArmada/ilmu360/commit/3b144d234c74c36ea1de60565733132b5d87169f) | W3 — cache and consistency | fix: remove parent discovery cache with unproven temporal validity |
| 49 | [905a3c8](https://github.com/AIArmada/ilmu360/commit/905a3c878ddb21df29c320c8da85136c2dbc66ef) | W0 — evidence | perf: add guarded four-tier discovery fixture generator |
| 50 | [d428573](https://github.com/AIArmada/ilmu360/commit/d428573822127a4d3439e8593ba02c64b84a309f) | W1 — query correctness | test: preserve stale discovery hydration regression after cache removal |
| 51 | [9d64a5c](https://github.com/AIArmada/ilmu360/commit/9d64a5c5b6291a602c7105d3e599bf3f2a1102e2) | W2 — frontend | perf: capture public browser asset and snapshot payloads in CI |
| 52 | [1351c6f](https://github.com/AIArmada/ilmu360/commit/1351c6f45db540aff2cb115d24513237939f2c49) | W3 — cache and consistency | fix: isolate discovery generations from volatile payload storage |
| 53 | [bb0af50](https://github.com/AIArmada/ilmu360/commit/bb0af50ba0122119212585b13d4541c274b7240f) | W0 — evidence | perf: run opt-in four-tier baseline and candidate comparisons in CI |
| 54 | [0185cd4](https://github.com/AIArmada/ilmu360/commit/0185cd4152809151576bb2697d1922779d23bf03) | W1 — query correctness | perf: rotate public directory order on immutable UUID hashes |
| 55 | [48446f0](https://github.com/AIArmada/ilmu360/commit/48446f0774d8136954b5e70ee8d5cc361a1a36b2) | W0 — evidence | fix: use canonical addressing geography tables in benchmark fixtures |
| 56 | [e3a3de7](https://github.com/AIArmada/ilmu360/commit/e3a3de7ca49ed1ef0ce25a662a47d9286986d090) | W1 — query correctness | fix: make directory rotation SQL literal and satisfy Pint |
| 57 | [01de117](https://github.com/AIArmada/ilmu360/commit/01de1170fbe1843b54484a577bf608585046108c) | W3 — cache and consistency | test: verify durable discovery generations across actual Redis restart |
| 58 | [16532e4](https://github.com/AIArmada/ilmu360/commit/16532e48278c6ccd1251b83005077519021280ce) | W2 — frontend | perf: replace public event Filament filters with native bounded lookup controls |
| 59 | [0ecb773](https://github.com/AIArmada/ilmu360/commit/0ecb7736204c04794f47d6e422025d10d794a4c8) | W2 — frontend | test: make nearby discovery fixtures deterministic |
| 60 | [de65cd1](https://github.com/AIArmada/ilmu360/commit/de65cd1fad7c61ac67c58d16777bd4c9e4324233) | W3 — cache and consistency | fix: isolate discovery cache publication from uncommitted event writes |
| 61 | [cc980d4](https://github.com/AIArmada/ilmu360/commit/cc980d4ead310e345447dd8dc0974051a7fe30cc) | W2 — frontend | fix: migrate native event filter tests and preserve translated controls |
| 62 | [11d3f68](https://github.com/AIArmada/ilmu360/commit/11d3f680765304e1d749e53b2a1a5cd8f1effc0d) | W0 — evidence | test: capture actual PostgreSQL discovery execution plans |
| 63 | [7f77058](https://github.com/AIArmada/ilmu360/commit/7f7705876536d595c1652e873316080acb72f15d) | W3 — cache and consistency | test: assert transactional discovery generation semantics |
| 64 | [0d606a9](https://github.com/AIArmada/ilmu360/commit/0d606a98c4d423f34004dcee578c8d222d1feafa) | W0 — evidence | Bound discovery benchmark scheduling and preserve incomplete HTTP evidence |
| 65 | [2cb473f](https://github.com/AIArmada/ilmu360/commit/2cb473fc45a665777eac91c65d0b749013a81a0a) | W0 — evidence | Hard-limit each comparison HTTP phase without skipping plan diagnostics |
| 66 | [fa27522](https://github.com/AIArmada/ilmu360/commit/fa27522012eb5f74d51e4eaeec2cddb6f1089124) | W0 — evidence | Test benchmark completeness, failure reporting and partial response handling |
| 67 | [050aad4](https://github.com/AIArmada/ilmu360/commit/050aad41291ada20ac45b42288697ff22bef085b) | W0 — evidence | Reserve diagnostic time and verify benchmark contracts before loading fixtures |
| 68 | [7446178](https://github.com/AIArmada/ilmu360/commit/74461781c7def67054f55587fc90655341229e08) | W0 — evidence | Document bounded benchmark diagnostics and incomplete-sample acceptance rules |
| 69 | [24f6463](https://github.com/AIArmada/ilmu360/commit/24f6463c44425d8d92c69adf141e4d022f8ba0c6) | W0 — evidence | Record verified predecessor CI and benchmark timeout remediation in the ledger |
| 70 | [877a8cf](https://github.com/AIArmada/ilmu360/commit/877a8cf0b05b9990b2b5fb167b496077796374be) | W1 — query correctness | Move venue fuzzy eligibility and deterministic ranking into PostgreSQL |
| 71 | [41462be](https://github.com/AIArmada/ilmu360/commit/41462be277d6cd6d26a430191e8c62f0556c1e83) | W1 — query correctness | Paginate scoped fuzzy venues directly in SQL and delete ID materialization path |
| 72 | [ef5117d](https://github.com/AIArmada/ilmu360/commit/ef5117da3cd83a0fd01b513cbfbfa7e34bc28ed8) | W1 — query correctness | Replace speaker PHP fuzzy scoring with scoped PostgreSQL ranking |
| 73 | [f9d8812](https://github.com/AIArmada/ilmu360/commit/f9d8812e73bb37e489e0d78f4621a9c8fe09ec7a) | W1 — query correctness | Apply speaker directory filters before SQL fuzzy pagination and explicit name sorting |
| 74 | [711455a](https://github.com/AIArmada/ilmu360/commit/711455a5741e7be9d845bea1b9ab6fee670be836) | W1 — query correctness | Rank institution names and alternative names in PostgreSQL without PHP candidate scans |
| 75 | [d2acd1e](https://github.com/AIArmada/ilmu360/commit/d2acd1e9f7ee3879a260e54d9de5dca36fdb0a1f) | W1 — query correctness | Use filtered SQL page selection for local institution fuzzy discovery |
| 76 | [a26866c](https://github.com/AIArmada/ilmu360/commit/a26866c15ef9d1578397d2d08f7595e4cc5492a9) | W1 — query correctness | Replace reference PHP fuzzy scans with scoped PostgreSQL title and author relevance |
| 77 | [923277f](https://github.com/AIArmada/ilmu360/commit/923277fcf190750cd6ae5f68752e96d58c8053f4) | W1 — query correctness | Paginate PostgreSQL fuzzy reference results directly under followed and public scope |
| 78 | [b8c3fcb](https://github.com/AIArmada/ilmu360/commit/b8c3fcb05e04a1ef93f5391d0572b81f2e944346) | W1 — query correctness | Quote PostgreSQL reference identifiers in fuzzy ranking expressions |
| 79 | [caef146](https://github.com/AIArmada/ilmu360/commit/caef146d24f57d1ad8a9225312c48614b77b0bea) | W1 — query correctness | Paginate frontend directory APIs directly through typed PostgreSQL discovery adapters |
| 80 | [b8a4154](https://github.com/AIArmada/ilmu360/commit/b8a4154b2632b03ae247b2365f14df1e5fe0f27b) | W1 — query correctness | Keep directory query adapters internal to feature implementations |
| 81 | [c48330d](https://github.com/AIArmada/ilmu360/commit/c48330dbaf483df54ff6decf11fb40f971c56214) | W1 — query correctness | Enforce public author eligibility and multiword fuzzy relevance |
| 82 | [d756231](https://github.com/AIArmada/ilmu360/commit/d756231b28f03fe5f1c2aff9994683291364eb66) | W1 — query correctness | Apply current author and ancestor visibility to public reference search |
| 83 | [250f274](https://github.com/AIArmada/ilmu360/commit/250f274113859d216f4a2338ad67ec8edafc0b01) | W1 — query correctness | Page institution and speaker rotation through disjoint SQL rank ranges |
| 84 | [17821e2](https://github.com/AIArmada/ilmu360/commit/17821e272a20c95065d8c0912f7630b43af4ff1f) | W1 — query correctness | Expose stable rank continuation seeds and use range pagination in directory APIs |
| 85 | [d074e6d](https://github.com/AIArmada/ilmu360/commit/d074e6d8c7f85f3546fb967023dc5c4525e52ab4) | W1 — query correctness | Delete superseded PHP fuzzy scoring and test the canonical SQL ranking policy |
| 86 | [b08ed3b](https://github.com/AIArmada/ilmu360/commit/b08ed3b2f102f032a6692405ae1681ff351f6ff0) | W1 — query correctness | Consolidate same-address area predicates without bypassing owner scopes |
| 87 | [c1c0cf4](https://github.com/AIArmada/ilmu360/commit/c1c0cf4372a1c4b57271220c3e8fc9ce50c27108) | W1 — query correctness | Record Wave 1 implementation and outstanding verification gates |
| 88 | [b30d89e](https://github.com/AIArmada/ilmu360/commit/b30d89ed53bd7bf599ded5fa49b6f8a1776b8715) | W1 — query correctness | Fix Wave 1 static contracts and reported formatting |
| 89 | [2e30d66](https://github.com/AIArmada/ilmu360/commit/2e30d661be91ed14b6c9bb0249972ce07fb242b0) | W1 — query correctness | Avoid duplicate eager hydration on rotated directory pages until index proof |
| 90 | [5e3aa28](https://github.com/AIArmada/ilmu360/commit/5e3aa284acf1db4d773b2699b3b620dc8335c9c3) | W0 — evidence | Add Wave 0 golden recall corpus and measured rank-index experiment |
| 91 | [9da6910](https://github.com/AIArmada/ilmu360/commit/9da691090770038b09c290c18713a42285d348ee) | W1 — query correctness | Normalize fuzzy ID lists explicitly and correct residual Pint spacing |
| 92 | [0b91338](https://github.com/AIArmada/ilmu360/commit/0b9133884c082962a907796c6fba18040e95e3d1) | W0 — evidence | Correct false-positive benchmark plan capture and record artifact-derived results |
| 93 | [19b3be5](https://github.com/AIArmada/ilmu360/commit/19b3be538396ec280367e277fc3b4425db37f0eb) | W1 — query correctness | Simplify event primary address predicates and correlate all selected areas in one existence query |
| 94 | [208945b](https://github.com/AIArmada/ilmu360/commit/208945bada92a2b899a30c725cd091c235339736) | Plan / cross-wave | Record geography predicate contract and outstanding wave gates |
| 95 | [1db8363](https://github.com/AIArmada/ilmu360/commit/1db83639a9640524aeef59ad9b9c220b8699cb17) | W1 — query correctness | Remove repeated correlated author scans from reference keyword selection |
| 96 | [b3f8e11](https://github.com/AIArmada/ilmu360/commit/b3f8e11de4ed4293a5e09d669a59c9f0eab5e61b) | W1 — query correctness | Enforce bounded discovery offsets and expose accessible numbered pagination |
| 97 | [ce4b385](https://github.com/AIArmada/ilmu360/commit/ce4b3852c9b875739e0f537c685f5b93c6e64320) | W1 — query correctness | Keep related event search matching inside authoritative PostgreSQL subqueries |
| 98 | [58cccb9](https://github.com/AIArmada/ilmu360/commit/58cccb945ce9c52aca11212e9226d5b7f73c6703) | W1 — query correctness | Apply exact pagination Pint and Rector corrections |
| 99 | [0b6e409](https://github.com/AIArmada/ilmu360/commit/0b6e409a10c514ab60ab6c05aab7ef45b7d89c77) | W1 — query correctness | Resolve SQL-selection expression static contracts and Rector nullable checks |
| 100 | [6227c14](https://github.com/AIArmada/ilmu360/commit/6227c149c71da15611ee037525811eac59030de4) | Plan / cross-wave | Record measured Wave 0–1 evidence and lock hierarchy and same-address contracts |
| 101 | [8d48d42](https://github.com/AIArmada/ilmu360/commit/8d48d42ff3e3a22238cdf184c6995ed1d17bc575) | W1 — query correctness | Remove duplicate parent occurrence checks and admit actual Majlis default cache criteria |
| 102 | [4e1cc08](https://github.com/AIArmada/ilmu360/commit/4e1cc088c28d5b027816c68e836718175665dcc4) | W2 — frontend | Isolate Majlis results and open native filters without a Livewire request |
| 103 | [2d45ed2](https://github.com/AIArmada/ilmu360/commit/2d45ed2e64205eda33922a36a78eaa1118023491) | W3 — cache and consistency | Invalidate reference search and listing revisions on author visibility changes |
| 104 | [410f41e](https://github.com/AIArmada/ilmu360/commit/410f41e8283f845fe87c4bc3d54bcdf13e020120) | W2 — frontend | Batch independent Majlis facets with a bounded explicit apply action |
| 105 | [909223b](https://github.com/AIArmada/ilmu360/commit/909223b958d26f7a0ff981ca446dbd9b74b2f9b1) | Plan / cross-wave | Remove obsolete panel callers and record Wave 0–3 measured evidence and remaining gates |
| 106 | [d998b9d](https://github.com/AIArmada/ilmu360/commit/d998b9d8416464631144ffe4a89c7a0658fecfdd) | W3 — cache and consistency | Fix author observer formatting and record quality evidence |
| 107 | [dd9e320](https://github.com/AIArmada/ilmu360/commit/dd9e320e3f6688024480b258d66514e9007ab1ec) | W3 — cache and consistency | Move author invalidation into domain action and cover status writers |
| 108 | [4dac0a9](https://github.com/AIArmada/ilmu360/commit/4dac0a94de0e5a989bfdb63585dc92c7539d78ee) | W0 — evidence | Measure rank index write cost and filtered keyset traversal |
| 109 | [5f34b6d](https://github.com/AIArmada/ilmu360/commit/5f34b6d012913a4a5056824531a61764bfc7d037) | W1 — query correctness | Enforce public event people eligibility before discovery matching |
| 110 | [b99c537](https://github.com/AIArmada/ilmu360/commit/b99c537344e7f64025fce72dcfbfed48b322b4e8) | W1 — query correctness | Select public schedule title candidates as a PostgreSQL set |
| 111 | [1224f9e](https://github.com/AIArmada/ilmu360/commit/1224f9eb947ea15dd85e1b7905a4811c1b02ddb3) | W0 — evidence | Verify disposable PostgreSQL discovery backup and restore |
| 112 | [8f48ff5](https://github.com/AIArmada/ilmu360/commit/8f48ff5f11f605eed11544a6d11304c137a0ffbd) | W0 — evidence | Fail benchmark restore step when verification fails |
| 113 | [e1a8244](https://github.com/AIArmada/ilmu360/commit/e1a8244c4cd9c8193a117c6b6fe178eda6971849) | W1 — query correctness | Add scoped directory keyset continuation beyond numbered offsets |
| 114 | [353f387](https://github.com/AIArmada/ilmu360/commit/353f387df8161b5750bfbb8ede50a0a89ec3f480) | W1 — query correctness | Use typed schedule candidate predicate and verify API cursor transport |
| 115 | [0d2d5a5](https://github.com/AIArmada/ilmu360/commit/0d2d5a512e232cc705a0a895d14d2fb933d957d0) | W0 — evidence | Benchmark PostgreSQL discovery with Octane and canonical concurrent writes |
| 116 | [abe5e5e](https://github.com/AIArmada/ilmu360/commit/abe5e5ebb5ebd159548d8f9bbf835f9c1bef5a7a) | W1 — query correctness | Align public search fixtures with canonical involvement visibility |
| 117 | [8638e8c](https://github.com/AIArmada/ilmu360/commit/8638e8c3480489f0a124559c974ce31cdba1f367) | W0 — evidence | Capture pinned discovery writer declarations and source candidates |
| 118 | [4e2aed9](https://github.com/AIArmada/ilmu360/commit/4e2aed9d063b434b2bb9744c52637c09409ce70a) | W0 — evidence | Sample benchmark database connections and verify fixture restoration |
| 119 | [ba1d032](https://github.com/AIArmada/ilmu360/commit/ba1d0321f63893a424ddb9d03481cde2e7cedc9d) | W0 — evidence | Correct Octane benchmark startup and rank traversal SQL delimiters |
| 120 | [8c31e51](https://github.com/AIArmada/ilmu360/commit/8c31e5113e66bc9b631856dfaff75596af0640db) | W1 — query correctness | Continue rotated web directory browsing beyond numbered page bounds |
| 121 | [0c7f638](https://github.com/AIArmada/ilmu360/commit/0c7f638f85a1c1e72c784a3fd65a5722b70b1219) | W0 — evidence | Route benchmark requests explicitly through persistent Octane workers |
| 122 | [6e9c0b5](https://github.com/AIArmada/ilmu360/commit/6e9c0b59060ac200303399f1b2d844536c6d45b2) | W1 — query correctness | Share public speaker occurrence eligibility across directory reads |
| 123 | [8cf95a0](https://github.com/AIArmada/ilmu360/commit/8cf95a0a60de8f0a7f7f4beae20c0554bc663205) | W0 — evidence | Record verified rank traversal and diagnose Octane request failure |
| 124 | [b44523a](https://github.com/AIArmada/ilmu360/commit/b44523a26da1b642ce480245ba4269ebb0af89bf) | W1 — query correctness | Remove session-specific directory rotation and preserve daily seeds |
| 125 | [a42449e](https://github.com/AIArmada/ilmu360/commit/a42449e5ab31f96823f6d75c40ecd8557d8b0569) | W0 — evidence | Decouple Octane diagnosis from authenticated runtime retrieval |
| 126 | [90cf0ce](https://github.com/AIArmada/ilmu360/commit/90cf0cee8673dcf9f551d673b85354bde314e78e) | W1 — query correctness | Restore venue creation status and discovery lifecycle |
| 127 | [46887c3](https://github.com/AIArmada/ilmu360/commit/46887c303f892595e2cf7d0e4306afb6d5b6d79c) | W1 — query correctness | Separate eligible occurrence and session text candidate scans |
| 128 | [ffc372a](https://github.com/AIArmada/ilmu360/commit/ffc372a2ba5d9529aacacd998503e05fe2a20c8d) | W1 — query correctness | Fix venue regression assertion and record Octane failure evidence |
| 129 | [ad87a8e](https://github.com/AIArmada/ilmu360/commit/ad87a8ec67c71336c93dfc7cdb1ee6c752b27d59) | W0 — evidence | Link Commerce Octane lifecycle remediation and verification gates |
| 130 | [daf1b20](https://github.com/AIArmada/ilmu360/commit/daf1b20cd63ca8bbf4f4ab1bd4069b1a2698e0b6) | W0 — evidence | Verify exact Octane companion fix with matched discovery benchmark sources |
| 131 | [1f05b48](https://github.com/AIArmada/ilmu360/commit/1f05b4847afdc863ef88ef50395507594307a9f9) | W1 — query correctness | Unify venue creation and enforce public directory visibility |
| 132 | [d071fa5](https://github.com/AIArmada/ilmu360/commit/d071fa562b1c9a932843c30fcc3ffce2d8b00106) | W1 — query correctness | Migrate remaining institution test to canonical daily rank |
| 133 | [5e88692](https://github.com/AIArmada/ilmu360/commit/5e886925b593142a80d69e0baf05bc9d760fa8d7) | W0 — evidence | Prove persisted navigation refresh across real Octane requests |
| 134 | [00f6f26](https://github.com/AIArmada/ilmu360/commit/00f6f2641a581d60a604b31e82e72c85a8b9db9f) | W0 — evidence | Record passing real Octane companion acceptance evidence |
| 135 | [b7b19b3](https://github.com/AIArmada/ilmu360/commit/b7b19b373c29e58bb2283bef25512d8855d194cc) | W0 — evidence | Integrate merged Commerce Octane fix with matched dependency provenance |
| 136 | [0bc6ab6](https://github.com/AIArmada/ilmu360/commit/0bc6ab6588f22506870c1362749ffaea877b5934) | W1 — query correctness | Constrain public reference authorship hydration to current visibility |
| 137 | [9101082](https://github.com/AIArmada/ilmu360/commit/9101082094928142f1fc84d5e98f6ba225552084) | W1 — query correctness | Apply canonical public authorship on detail and trim duplicate search predicates |
| 138 | [a1088b0](https://github.com/AIArmada/ilmu360/commit/a1088b063575b917371fbde71a4b7a5db88d2140) | W1 — query correctness | Use bounded ordered rank ranges for numbered directory pages |
| 139 | [7b5ecd0](https://github.com/AIArmada/ilmu360/commit/7b5ecd0d282c7a21dc35a5dc090eda4e36d9b36f) | W1 — query correctness | Revalidate public reference event counts and card facts |
| 140 | [123551e](https://github.com/AIArmada/ilmu360/commit/123551e457ce54ee42187deebc99173d227150d3) | W1 — query correctness | Align directory facts and key-person matching with public eligibility |
| 141 | [389bfba](https://github.com/AIArmada/ilmu360/commit/389bfba944c4247aec40bed4a7c92d7954d05513) | W1 — query correctness | Materialize each inherited author candidate set once per search pattern |
| 142 | [8b6e84d](https://github.com/AIArmada/ilmu360/commit/8b6e84df0a1213e15c22c24532bedd3739a2f176) | W1 — query correctness | Remove unnecessary parent search deduplication and quote reference identifier |
| 143 | [f242942](https://github.com/AIArmada/ilmu360/commit/f24294229d1352f600d5d50a0dc0cb5a1a23fff9) | W3 — cache and consistency | Invalidate institution aliases transactionally and simplify name matching |
| 144 | [af8255f](https://github.com/AIArmada/ilmu360/commit/af8255f6f8e2574d38266241b7b0fdce0b949437) | W3 — cache and consistency | Close canonical contributor bulk invalidation and avoid recursive writer dependencies |
| 145 | [6a435b1](https://github.com/AIArmada/ilmu360/commit/6a435b1b7bedb820bc571c2657d99e42f48a6a6f) | W3 — cache and consistency | Make reference discovery generations transactional across model and bulk writers |
| 146 | [8deeaf5](https://github.com/AIArmada/ilmu360/commit/8deeaf51a3be2b796b8ae1f33e82cc1cb5e79229) | W3 — cache and consistency | Cover delegated event involvement and schedule mutations transactionally |
| 147 | [da8eb48](https://github.com/AIArmada/ilmu360/commit/da8eb48de83eb47adc92801d4acf35c9415d7685) | W0 — evidence | Enforce explicit matched HTTP performance acceptance after benchmark evidence upload |
| 148 | [1ae8f69](https://github.com/AIArmada/ilmu360/commit/1ae8f69e1cf10c11f5fa2e689df7b467a867c616) | W1 — query correctness | Decouple direct event search relation candidate sets from parent rows |
| 149 | [c591ac3](https://github.com/AIArmada/ilmu360/commit/c591ac3858546c187d5a99ad2a90128608164ba4) | W3 — cache and consistency | Keep existing person search projection and alias invalidation atomic |
| 150 | [309d0c4](https://github.com/AIArmada/ilmu360/commit/309d0c4f90fa6b4985b4ce6cd9dcebfbad4f6396) | W1 — query correctness | Use set-based geographic candidates with canonical primary precedence |
| 151 | [dd17492](https://github.com/AIArmada/ilmu360/commit/dd1749270849db3e95e6c73771e099c1ad6d53d3) | W1 — query correctness | Resolve integrated discovery PHPStan Pint and Rector failures |
| 152 | [e72c23e](https://github.com/AIArmada/ilmu360/commit/e72c23e95c1a3d2cdd5ac6aac465d7381f73fc9c) | W1 — query correctness | Repair integrated test fixtures and eliminate duplicate wrap hydration |
| 153 | [e48b0de](https://github.com/AIArmada/ilmu360/commit/e48b0deabb2a0a5799994b3197e72684ca80b617) | W0 — evidence | Measure controlled application-cache cold and warm origin latency independently |
| 154 | [4986809](https://github.com/AIArmada/ilmu360/commit/4986809ab5d85d3fc3178cd002dc69590836cb59) | Plan / cross-wave | Record full application check evidence and title lock-order audit |
| 155 | [168665b](https://github.com/AIArmada/ilmu360/commit/168665b4e339cfb1a112bad4ed7f26999450bc91) | W1 — query correctness | Replace large OR subplans with union semijoins and fix isolated fixture root |
| 156 | [301535e](https://github.com/AIArmada/ilmu360/commit/301535eaca02ff1151ea4d59604ccea0fbaf3e35) | W0 — evidence | Retain interrupted query plans and complete multilingual diagnostic coverage |
| 157 | [387f49f](https://github.com/AIArmada/ilmu360/commit/387f49ffdd3a7887ed3aee782cc71fbd41484523) | W3 — cache and consistency | Invalidate institution and venue root discovery revisions transactionally |
| 158 | [6f7f420](https://github.com/AIArmada/ilmu360/commit/6f7f4201f65f599beb2e15d9c9bb62dec4f30fdf) | W3 — cache and consistency | fix: invalidate discovery generations within address mutations |


## Extension audit — commits 159–236

Fixed reviewed head: `d15ca2c82bb3b8a9f40ba3dbcc9629825e72dde7`; GitHub compare from `6f7f4201f65f599beb2e15d9c9bb62dec4f30fdf` reports 78 ahead, 0 behind. Resolved every ancestor from head through ~78 and confirmed the previous audit endpoint; reviewed all 78 individual commit messages and changed-file inventories plus the aggregate changed paths (entire PR 323 files), and selected high-risk diffs and current source. Combined with the prior 158-commit audit this covers all 236 historical commits at scope/inventory level. This is not a line-by-line correctness certification of all 236 patches.

**Verdict:** no identified unrelated product module or dependency upgrade; W0 inventory/evidence, W1 SQL changes, W2 font/layout work, W3 invalidations, W5 offline safety and W4 experimentation fit the approved plan. But W4 **adoption sequencing was materially wrong**. `cde39c183` correctly chose experimentation after normalized misses; `0a7be8d31` declared adoption based on empty projection measurements and `e12ed812c` deleted the normalized reader before valid populated concurrent growth/scale acceptance. The adoption/confirmation ledger claims in 216/218/231/233 are not release evidence; 235–236 corrected the benchmark. `6cbd683cf` claims fenced processing, but claim-token checks fence outbox acknowledgement, not actual publication; current projection service invokes separate read/upsert/delete/upsert operations with no single per-event transaction/serialization boundary, and sourceRevision observes root/occurrence timestamps but not every related mutation. Treat as outstanding correctness risk. `b7376a16a` allows additive candidate-only migrations while prohibiting edits/deletions to baseline migration files; retain test isolation but do not interpret this as proof of migration safety. W5 safety commits remain in scope, further W5 implementation deferred per R28. W2 detail page and font work remains aligned with asset boundary; avoid unrelated visual redesign. Rank indexes in 232 need full index/write-cost verification. Keep all valid correctness fixes; do not revert wholesale, silently bless the experiment, or introduce permanent parallel runtime paths.

Primary-category count for the extension (mixed commits can serve other waves): Cross 3; W0 28; W1 7; W3 4; W2 3; W5 3; W4 30. All prior 158 classifications preserved above. See [authoritative realignment](public-discovery-modernization.md#authoritative-realignment--outcome-first-architecture-second-2026-12-10) for executable priorities and corrected populated baseline evidence.

| # | Commit | Primary scope | Disposition / work |
| ---: | --- | --- | --- |
| 159 | [4861d20da](https://github.com/AIArmada/ilmu360/commit/4861d20da) | Cross | Previous scope audit and address regression fixture |
| 160 | [81661bbd0](https://github.com/AIArmada/ilmu360/commit/81661bbd0) | W0 | Benchmark query reconciliation and field contracts |
| 161 | [7a1f2002e](https://github.com/AIArmada/ilmu360/commit/7a1f2002e) | W0 | Writer inventory and caller evidence |
| 162 | [3035f6f5b](https://github.com/AIArmada/ilmu360/commit/3035f6f5b) | W0 | Unicode paths in writer inventory |
| 163 | [296106a30](https://github.com/AIArmada/ilmu360/commit/296106a30) | W0 | Parent routing and directory hydration measurement |
| 164 | [bd281768b](https://github.com/AIArmada/ilmu360/commit/bd281768b) | W0 | Octane request memo reset contract |
| 165 | [4e6f892a3](https://github.com/AIArmada/ilmu360/commit/4e6f892a3) | W0 | Four-tier evidence and address writer audit |
| 166 | [9bbfc9d62](https://github.com/AIArmada/ilmu360/commit/9bbfc9d62) | W0 | Event and engagement writer tracing |
| 167 | [25abee388](https://github.com/AIArmada/ilmu360/commit/25abee388) | W0 | Editorial moderation and writer fan-out |
| 168 | [5515a9e30](https://github.com/AIArmada/ilmu360/commit/5515a9e30) | W0 | Directory writers and card-fact timing |
| 169 | [cfaa4519d](https://github.com/AIArmada/ilmu360/commit/cfaa4519d) | W0 | PostGIS prerequisites across CI shards |
| 170 | [0c1cb483b](https://github.com/AIArmada/ilmu360/commit/0c1cb483b) | W0 | Scale evidence and cache outcomes |
| 171 | [3b3470bbb](https://github.com/AIArmada/ilmu360/commit/3b3470bbb) | W0 | Directory routing observation |
| 172 | [4d69fb55c](https://github.com/AIArmada/ilmu360/commit/4d69fb55c) | W0 | Explicit disabled-PostGIS characterization |
| 173 | [c826d9854](https://github.com/AIArmada/ilmu360/commit/c826d9854) | W0 | Deletion, contributor and event extension boundaries |
| 174 | [7569aaa98](https://github.com/AIArmada/ilmu360/commit/7569aaa98) | W0 | Writer evidence and final result instrumentation |
| 175 | [9f4e567e6](https://github.com/AIArmada/ilmu360/commit/9f4e567e6) | W0 | Diagnostic formatting and nonempty corpus results |
| 176 | [9058197e5](https://github.com/AIArmada/ilmu360/commit/9058197e5) | W0 | All criteria normalization characterization |
| 177 | [9b0eeaadf](https://github.com/AIArmada/ilmu360/commit/9b0eeaadf) | W0 | Persistent-worker telemetry gate |
| 178 | [a15dde72b](https://github.com/AIArmada/ilmu360/commit/a15dde72b) | W0 | Record telemetry and normalize assertions |
| 179 | [85fd13019](https://github.com/AIArmada/ilmu360/commit/85fd13019) | W0 | Pinned Commerce inventory and extension coverage |
| 180 | [42db97782](https://github.com/AIArmada/ilmu360/commit/42db97782) | W0 | Bridge rollback and cleanup delegates |
| 181 | [a16fd3166](https://github.com/AIArmada/ilmu360/commit/a16fd3166) | W0 | Matched benchmark integrity |
| 182 | [8921e5d9b](https://github.com/AIArmada/ilmu360/commit/8921e5d9b) | W0 | Frozen temporal behavior and stress evidence |
| 183 | [a46a64fc3](https://github.com/AIArmada/ilmu360/commit/a46a64fc3) | W1 | Bound homepage collection totals |
| 184 | [3d1abb2fe](https://github.com/AIArmada/ilmu360/commit/3d1abb2fe) | W1 | Parent/occurrence sort tails |
| 185 | [98f95b639](https://github.com/AIArmada/ilmu360/commit/98f95b639) | W1 | Sort parity evidence and fuzzy semantics |
| 186 | [d26bc4bb0](https://github.com/AIArmada/ilmu360/commit/d26bc4bb0) | W1 | Set-based institution fuzzy alias scoring |
| 187 | [1cddaff8b](https://github.com/AIArmada/ilmu360/commit/1cddaff8b) | W3 | Assignment-only/geography-clear invalidation |
| 188 | [2c9d2cef2](https://github.com/AIArmada/ilmu360/commit/2c9d2cef2) | W2 | Self-host subsetted fonts |
| 189 | [c8044e773](https://github.com/AIArmada/ilmu360/commit/c8044e773) | W2 | Public detail layouts; preserve functionality |
| 190 | [dc57fc17b](https://github.com/AIArmada/ilmu360/commit/dc57fc17b) | W1 | Institution fuzzy test style |
| 191 | [9ac42981a](https://github.com/AIArmada/ilmu360/commit/9ac42981a) | W3 | Generation bumps on event relations |
| 192 | [a2bb1c6bc](https://github.com/AIArmada/ilmu360/commit/a2bb1c6bc) | W5 | Shared search circuit breaker; offline safety only |
| 193 | [c23fbe36e](https://github.com/AIArmada/ilmu360/commit/c23fbe36e) | W5 | Register breaker cache writer |
| 194 | [cdf89bc0f](https://github.com/AIArmada/ilmu360/commit/cdf89bc0f) | W5 | Record remote outcomes; defer activation |
| 195 | [a5b90be7c](https://github.com/AIArmada/ilmu360/commit/a5b90be7c) | W3 | Association generation bumps |
| 196 | [871322ab7](https://github.com/AIArmada/ilmu360/commit/871322ab7) | W3 | Record association generation evidence |
| 197 | [022dfb4c2](https://github.com/AIArmada/ilmu360/commit/022dfb4c2) | Cross | Review fixes across relation transactions, sort, breaker and fonts |
| 198 | [5eec66b66](https://github.com/AIArmada/ilmu360/commit/5eec66b66) | Cross | Integrated style and resolver fixture |
| 199 | [45b41fb4d](https://github.com/AIArmada/ilmu360/commit/45b41fb4d) | W2 | Series layout style |
| 200 | [cde39c183](https://github.com/AIArmada/ilmu360/commit/cde39c183) | W4 | Select hybrid experiment, not adoption |
| 201 | [3bfdba8ec](https://github.com/AIArmada/ilmu360/commit/3bfdba8ec) | W4 | Shadow projection implementation; experimental |
| 202 | [a3f6baee2](https://github.com/AIArmada/ilmu360/commit/a3f6baee2) | W4 | Shadow projector remediation |
| 203 | [6cbd683cf](https://github.com/AIArmada/ilmu360/commit/6cbd683cf) | W4 | Outbox lease/claim implementation; fencing unproven |
| 204 | [060c8203d](https://github.com/AIArmada/ilmu360/commit/060c8203d) | W4 | Register outbox command |
| 205 | [5f48e62a8](https://github.com/AIArmada/ilmu360/commit/5f48e62a8) | W4 | Chunked derived initialization; scalability open |
| 206 | [a8eb80511](https://github.com/AIArmada/ilmu360/commit/a8eb80511) | W4 | Exploratory populated growth plan evidence |
| 207 | [6e74dc266](https://github.com/AIArmada/ilmu360/commit/6e74dc266) | W4 | Audience, link and role facets |
| 208 | [66d894a3a](https://github.com/AIArmada/ilmu360/commit/66d894a3a) | W4 | Key-people and reference-author facets |
| 209 | [d70ca111b](https://github.com/AIArmada/ilmu360/commit/d70ca111b) | W4 | Experimental read integration with transitional normalized path |
| 210 | [9ddb1a1e3](https://github.com/AIArmada/ilmu360/commit/9ddb1a1e3) | W4 | Exploratory growth reader timings |
| 211 | [ae897d55a](https://github.com/AIArmada/ilmu360/commit/ae897d55a) | W4 | Prayer and absolute clock parity |
| 212 | [742d3a3ec](https://github.com/AIArmada/ilmu360/commit/742d3a3ec) | W4 | Indirect fan-out from address/root saves |
| 213 | [b7376a16a](https://github.com/AIArmada/ilmu360/commit/b7376a16a) | W4 | Permit candidate-added migrations for comparison |
| 214 | [edc65b361](https://github.com/AIArmada/ilmu360/commit/edc65b361) | W4 | Delete fan-out |
| 215 | [4c320611c](https://github.com/AIArmada/ilmu360/commit/4c320611c) | W4 | Delete fan-out evidence |
| 216 | [0a7be8d31](https://github.com/AIArmada/ilmu360/commit/0a7be8d31) | W4 | Premature adoption claim; withdrawn |
| 217 | [e12ed812c](https://github.com/AIArmada/ilmu360/commit/e12ed812c) | W4 | Premature normalized-path deletion; release blocked |
| 218 | [a6222d64c](https://github.com/AIArmada/ilmu360/commit/a6222d64c) | W4 | Record premature cutover; superseded as acceptance |
| 219 | [f5865773e](https://github.com/AIArmada/ilmu360/commit/f5865773e) | W4 | Projection style fixes |
| 220 | [a174650a2](https://github.com/AIArmada/ilmu360/commit/a174650a2) | W4 | Key-people sync observer |
| 221 | [882596d5a](https://github.com/AIArmada/ilmu360/commit/882596d5a) | W4 | Classification/reference sync observer |
| 222 | [8f7e56de5](https://github.com/AIArmada/ilmu360/commit/8f7e56de5) | W4 | Time-expression sync and absolute prayer semantics |
| 223 | [d05fcc59b](https://github.com/AIArmada/ilmu360/commit/d05fcc59b) | W4 | Array event-format filter |
| 224 | [01c008b91](https://github.com/AIArmada/ilmu360/commit/01c008b91) | W4 | Public active location precedence and sync |
| 225 | [a7e0f671c](https://github.com/AIArmada/ilmu360/commit/a7e0f671c) | W4 | Projection SQL-shape test; not semantic or latency proof |
| 226 | [e0f6763c3](https://github.com/AIArmada/ilmu360/commit/e0f6763c3) | W4 | Deterministic prayer/clock fixtures |
| 227 | [40b5c8c5c](https://github.com/AIArmada/ilmu360/commit/40b5c8c5c) | W4 | Record staleness fixes |
| 228 | [f67c095e4](https://github.com/AIArmada/ilmu360/commit/f67c095e4) | W0 | PostGIS provisioning for Commerce CI |
| 229 | [fc8a73ae8](https://github.com/AIArmada/ilmu360/commit/fc8a73ae8) | W0 | PostGIS provisioning for browser CI |
| 230 | [793956735](https://github.com/AIArmada/ilmu360/commit/793956735) | W0 | Record predecessor Quality green |
| 231 | [48d203b85](https://github.com/AIArmada/ilmu360/commit/48d203b85) | W4 | Record invalid post-cutover timing; withdrawn |
| 232 | [683eeb58a](https://github.com/AIArmada/ilmu360/commit/683eeb58a) | W1 | Rank expression indexes, trigram alignment and batched addresses |
| 233 | [7bd08c533](https://github.com/AIArmada/ilmu360/commit/7bd08c533) | W1 | Record directory optimization; larger-tier evidence incomplete |
| 234 | [99964c8cf](https://github.com/AIArmada/ilmu360/commit/99964c8cf) | W4 | Deterministic nearby parity |
| 235 | [a1bb45d93](https://github.com/AIArmada/ilmu360/commit/a1bb45d93) | W0 | Initialize synthetic projection, identity and hydration gate |
| 236 | [d15ca2c82](https://github.com/AIArmada/ilmu360/commit/d15ca2c82) | W0 | Bind content verification to benchmark acceptance |

