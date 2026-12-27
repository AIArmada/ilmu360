# ilmu-bench

Native Blood CLI for ilmu360°'s `discovery-v11` public discovery benchmark workload, policy verification, Prometheus metrics export, and evidence bundling.

> **Security & maturity note:** Blood (`0.0.24`) is pre-alpha and its TLS 1.3 implementation is unaudited. Use `ilmu-bench run` against **loopback HTTP** (or behind Caddy/nginx/VPC TLS termination) in disposable test environments only.

## Subcommands

| Command | Equivalent / Purpose |
|---|---|
| `ilmu-bench list-cases` | Byte-exact match for `scripts/benchmark-public-discovery.py --list-cases` (21 discovery scenarios, including Arabic/Jawi URL encodings). |
| `ilmu-bench policy` | Prints `discovery-v11` tiers, target thresholds, mixed-load budgets, and regression rule (`max(50ms, 20%)`). |
| `ilmu-bench budgets <scenario> <warm\|cold>` | Prints warm or cold latency target thresholds (acceptable / excellent / stretch ms) for a discovery scenario. |
| `ilmu-bench run ...` | Concurrent HTTP load runner with `http.Client.Reactor` keep-alive pooling, streaming TTFB measurement (`Client.open` + `read_body`), zero redirects, `gzip` decoding (`std.compress.gzip`), 12-unique-UUID `<article wire:key="schedule-occurrence-...">` HTML validation, seeded Fisher-Yates round shuffling, optional concurrent `scripts/benchmark-discovery-write.php` hook, atomic JSON checkpoints, and optional Prometheus `0.0.4` metrics output (`pkg/metrics`). |
| `ilmu-bench verify-rendered-http <report.json> <output.json> <expected>` | Parity check for `scripts/verify-discovery-benchmark.py rendered-http`. |
| `ilmu-bench verify-http <server.log> <output.json> <expected>` | Parity check for `scripts/verify-discovery-benchmark.py http`. |
| `ilmu-bench verify-telemetry <octane-diagnostic.log> <output.json>` | Parity check for `scripts/verify-discovery-telemetry.py` (all 8 exact event schemas, strict key/type checks, never leaks unknown fields). |
| `ilmu-bench compare <baseline-http.json> <candidate-http.json>` | Validates both trial reports against `discovery-v11`, checks metadata parity, prints a terminal delta table, and optionally emits structured JSON (`--output`) and Prometheus metrics (`--metrics-output`). Exits `1` on invalid evidence or blocking material regressions on release tiers. |
| `ilmu-bench bundle <evidence-dir> <output.tar.zst\|.tar.gz\|.tgz\|.tar>` | Deterministic sorted archive bundler using `pkg/tar` + `std.compress.zstd` / `std.compress.gzip`. |

## Build & Test

```sh
# Via repo scripts (from project root)
composer ilmu-bench:test
composer ilmu-bench:build
bin/ilmu-bench list-cases
bin/ilmu-bench budgets majlis-browse warm

# Or directly with Blood
cd tools/ilmu-bench
blood check
blood test
blood lint
blood build ilmu_bench.main --release -o ilmu-bench
```

`bin/ilmu-bench` runs the prebuilt `tools/ilmu-bench/ilmu-bench` binary directly, builds it on first use if `blood` is installed, and supports `bin/ilmu-bench --rebuild <args...>` to force a rebuild.

## Quick Examples

```sh
# List canonical scenarios
./ilmu-bench list-cases

# Run a disposable loopback benchmark with Prometheus histogram export
./ilmu-bench run \
  --base-url http://127.0.0.1:8099 \
  --tier baseline \
  --fixture-report /path/to/fixture.json \
  --revision "$(git rev-parse HEAD)" \
  --output /tmp/discovery/candidate-http.json \
  --metrics-output /tmp/discovery/candidate.prom \
  --confirm-disposable-environment

# Compare baseline vs candidate reports
./ilmu-bench compare /tmp/discovery/baseline-http.json /tmp/discovery/candidate-http.json \
  --output /tmp/discovery/comparison.json \
  --metrics-output /tmp/discovery/comparison.prom

# Bundle evidence directory into .tar.zst
./ilmu-bench bundle /tmp/discovery /tmp/discovery-evidence.tar.zst
```

## Scope Boundaries

- Does **not** replace or modify existing CI scripts (`scripts/benchmark-public-discovery.py`, `scripts/verify-discovery-benchmark.py`, `scripts/summarize-discovery-benchmark.py`, `.github/workflows/discovery-benchmarks.yml`).
- The pinned comparator's forensic server/Postgres timeout log classifier (`--comparator-server-log`, SQLSTATE `57014` shape matching, FrankenPHP exit-255 correlation) and controlled-hardware replay attestation remain in Python (`scripts/verify-discovery-benchmark.py` and `scripts/summarize-discovery-benchmark.py`).
