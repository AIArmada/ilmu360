import math

POLICY_VERSION = "discovery-v4"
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
# Mixed load includes invalidations and cold requests; full HTTP completion
# is distinct from browser search completion (which includes rendering).
MIXED_TTFB_LIMIT_MS = 600
MIXED_HTTP_LIMIT_MS = 1000
REGRESSION_ABSOLUTE_MS = 50
REGRESSION_RELATIVE = 0.20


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
