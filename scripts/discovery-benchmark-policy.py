import math

POLICY_VERSION = "discovery-v10"
RELEASE_TIERS = ("baseline", "growth")
CAPACITY_TIERS = ("scale", "stress")
# (acceptable, excellent, stretch) origin TTFB p95 in milliseconds.
TARGETS = {
    "homepage": (200, 100, 50),
    "browse": (250, 150, 75),
    "structured": (300, 150, 75),
    "text": (350, 200, 100),
    "fuzzy": (500, 250, 150),
    "nearby": (350, 200, 100),
    "cold": (600, 350, 200),
}
SCENARIO_KINDS = {
    **{name + "-browse": "browse" for name in ("majlis", "institusi", "penceramah", "rujukan", "tempat")},
    **{name + "-search": "text" for name in ("majlis", "institusi", "penceramah", "rujukan", "tempat")},
    "majlis-arabic": "text",
    "majlis-jawi": "text",
    **{name + "-typo": "fuzzy" for name in ("majlis", "institusi", "penceramah", "rujukan", "tempat")},
    "majlis-page-2": "browse",
    "homepage": "homepage",
    "majlis-structured": "structured",
    "majlis-nearby": "nearby",
}
SCHEDULE_CASE_COUNT = sum(name.startswith("majlis-") for name in SCENARIO_KINDS)
# Release trial contractual load; do not reduce these bounds.
RELEASE_REQUESTS_PER_CASE = 100
RELEASE_WRITE_BATCHES = RELEASE_REQUESTS_PER_CASE // 3
RELEASE_WORKERS = 4
RELEASE_REQUEST_TIMEOUT_SECONDS = 30
RELEASE_DURATION_LIMIT_SECONDS = 1500
# Comparator PostgreSQL sessions use PGOPTIONS statement_timeout=25000.
STATEMENT_TIMEOUT_MS = 25000
STATEMENT_TIMEOUT_GRACE_MS = 5000
PHP_EXECUTION_TIMEOUT_SECONDS = 30
PHP_TIMEOUT_EVIDENCE_GRACE_SECONDS = 5
# Mixed load includes invalidations and cold requests; full HTTP completion
# is distinct from browser search completion (which includes rendering).
MIXED_TTFB_LIMIT_MS = 600
MIXED_HTTP_LIMIT_MS = 1000
REGRESSION_ABSOLUTE_MS = 50
REGRESSION_RELATIVE = 0.20
CONTROLLED_MIN_REPETITIONS = 3
CONTROLLED_RUNNER_CLASSES = ("controlled_local", "controlled_self_hosted")
CONTROLLED_HARDWARE_KEYS = ("cpu_count", "cpu", "memory", "disk", "platform")
CONTROLLED_RUNTIME_KEYS = ("php", "frankenphp", "frankenphp_sha256", "app_server", "cache")


def valid_controlled_runner(runner_class, github_actions, runner_environment, runner_name):
    if runner_class == "controlled_local":
        return github_actions is False and runner_environment in (None, "") and runner_name in (None, "")
    if runner_class == "controlled_self_hosted":
        return github_actions is True and runner_environment == "self-hosted" and isinstance(runner_name, str) and bool(runner_name.strip())
    return False


def complete_metadata(values, keys):
    return isinstance(values, dict) and all(key in values and values[key] not in (None, "", [], {}) for key in keys)


CONTROLLED_REQUIREMENTS = {
    "policy_version": POLICY_VERSION,
    "runner_classes": list(CONTROLLED_RUNNER_CLASSES),
    "hosted_runner": False,
    "hardware": list(CONTROLLED_HARDWARE_KEYS),
    "runtime": list(CONTROLLED_RUNTIME_KEYS),
    "runner_identity": "recorded Actions environment and runner name, or explicit non-Actions local execution",
    "repetitions": f">= {CONTROLLED_MIN_REPETITIONS} strict complete repetitions",
    "repetition_summaries": "distinct hash-bound summaries and raw workload evidence independently replayed for every repetition",
    "baseline_revision": "exact pinned comparator revision",
    "candidate_revision": "exact candidate revision",
    "tier": "exact release tier",
    "performance_budgets": {
        "p95_ms": MIXED_HTTP_LIMIT_MS,
        "ttfb_p95_ms": MIXED_TTFB_LIMIT_MS,
        "material_regression": "max(50ms, 20% of baseline)",
    },
}


def budgets_for(scenario, mode):
    kind = SCENARIO_KINDS[scenario]
    if mode not in ("cold", "warm"):
        raise ValueError("Unknown cache profile")
    values = TARGETS["cold" if mode == "cold" else kind]
    return dict(zip(("acceptable", "excellent", "stretch"), values))


def valid_latency(value):
    return type(value) in (int, float) and math.isfinite(value) and value >= 0


def materially_regressed(before, after):
    if not valid_latency(before) or not valid_latency(after):
        raise ValueError("Invalid latency")
    return after - before > max(REGRESSION_ABSOLUTE_MS, REGRESSION_RELATIVE * before)
