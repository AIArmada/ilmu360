#!/usr/bin/env python3
import collections
import json
import math
import pathlib
import sys

DIRECTORIES = {"institusi", "penceramah", "rujukan", "tempat"}
SURFACE = DIRECTORIES | {"majlis", "event_parent"}
CACHE = {"hit", "resolver_miss", "disabled", "transaction_bypass", "generation_unavailable", "payload_unavailable", "lock_unavailable", "read_failed"}
FIELDS = {
    "Discovery schedule performance": {"surface": {"majlis"}, "engine": {"postgresql"}, "selection_ms": "duration", "hydration_ms": "duration", "selected_count": "count", "hydrated_count": "count", "zero_results": "bool"},
    "Discovery directory result": {"surface": DIRECTORIES, "result_ms": "duration", "total": "count", "card_count": "count", "zero_results": "bool"},
    "Discovery directory page performance": {"surface": DIRECTORIES, "engine": {"postgresql"}, "page_query_ms": "duration", "count_ms": "duration", "selection_with_root_hydration_ms": "optional_duration", "eager_hydration_ms": "optional_duration", "hydrated_count": "count", "total": "count", "count_executed": "bool", "zero_results": "bool"},
    "Discovery directory card facts performance": {"surface": DIRECTORIES, "card_facts_ms": "duration", "card_count": "count"},
    "Discovery cache outcome": {"outcome": CACHE},
    "Discovery directory candidate performance": {"surface": DIRECTORIES - {"tempat"}, "mode": {"direct", "fuzzy"}, "engine": {"postgresql", "typesense", "other_scout"}, "routing_reason": {"local_selected", "remote_selected", "remote_error", "remote_empty"}, "candidate_ms": "duration", "candidate_count": "count", "fallback": "bool", "zero_candidates": "bool"},
    "Discovery parent selection performance": {"surface": {"event_parent"}, "engine": {"postgresql", "typesense"}, "routing_reason": {"structured_or_owner", "database_configured", "remote_unavailable", "remote_error", "remote_selected"}, "selection_ms": "duration", "fallback": "bool", "zero_results": "bool"},
    "Discovery parent hydration performance": {"surface": {"event_parent"}, "hydration_ms": "duration", "selected_count": "count", "hydrated_count": "count"},
}


def valid(value, rule):
    if isinstance(rule, set):
        return isinstance(value, str) and value in rule
    if rule == "count":
        return type(value) is int and value >= 0
    if rule == "bool":
        return type(value) is bool
    if rule == "optional_duration" and value is None:
        return True
    return type(value) in (int, float) and math.isfinite(value) and value >= 0


def verify(lines):
    counts = collections.Counter()
    errors = collections.Counter()
    for line in lines:
        try:
            row = json.loads(line)
        except (ValueError, TypeError):
            continue
        if not isinstance(row, dict):
            continue
        message = row.get("message")
        if not isinstance(message, str) or message not in FIELDS:
            continue
        fields = FIELDS[message]
        context = row.get("context")
        if not isinstance(context, dict) or set(context) != set(fields) or not all(valid(context[key], rule) for key, rule in fields.items()):
            errors[message] += 1
            continue
        if ("total" in context and context.get("zero_results") != (context["total"] == 0)
                or "candidate_count" in context and context["zero_candidates"] != (context["candidate_count"] == 0)):
            errors[message] += 1
            continue
        counts[(message, context.get("surface", context.get("outcome", "")))] += 1
    required = {("Discovery schedule performance", "majlis")} | {("Discovery directory result", surface) for surface in DIRECTORIES}
    missing = sorted(required - counts.keys())
    cache_observed = any(message == "Discovery cache outcome" for message, _ in counts)
    return {
        "accepted": not errors and not missing and cache_observed,
        "invalid_payload_counts": dict(errors),
        "missing_required_events": [list(item) for item in missing],
        "cache_observed": cache_observed,
        "observations": [{"event": message, "scope": scope, "count": count} for (message, scope), count in sorted(counts.items())],
        "limitations": ["Foundational-data persistent-worker browse diagnostic; not a four-tier workload or complete routing/fallback proof.", "Only exact recognized event contexts are checked; unrelated logs are not exported by this report."],
    }


def main():
    source, destination = map(pathlib.Path, sys.argv[1:])
    with source.open(encoding="utf-8", errors="replace") as lines:
        report = verify(lines)
    destination.write_text(json.dumps(report, indent=2) + "\n")
    print(json.dumps(report, indent=2))
    return int(not report["accepted"])


if __name__ == "__main__":
    sys.exit(main())
