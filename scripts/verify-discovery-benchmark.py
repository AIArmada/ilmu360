#!/usr/bin/env python3
import json
import math
import runpy
import sys
from pathlib import Path

POLICY = runpy.run_path(str(Path(__file__).with_name("discovery-benchmark-policy.py")))
SCHEDULE_CASE_COUNT = POLICY["SCHEDULE_CASE_COUNT"]
SCHEDULE_SCENARIOS = {name for name in POLICY["SCENARIO_KINDS"] if name.startswith("majlis-")}


def verify_http(lines, expected):
    observed = invalid = empty = 0
    marker = "Discovery schedule performance "
    for line in lines:
        if marker not in line:
            continue
        observed += 1
        try:
            context = json.loads(line.split(marker, 1)[1].strip())
        except ValueError:
            invalid += 1
            continue
        if not isinstance(context, dict):
            invalid += 1
            continue
        selected, hydrated = context.get("selected_count"), context.get("hydrated_count")
        if (context.get("surface") != "majlis" or context.get("engine") != "postgresql"
                or type(selected) is not int or type(hydrated) is not int
                or selected < 0 or hydrated < 0 or hydrated > selected
                or type(context.get("zero_results")) is not bool):
            invalid += 1
        elif context["zero_results"] or hydrated == 0 or hydrated != selected:
            empty += 1
    return {"accepted": expected > 0 and observed == expected and invalid == 0 and empty == 0,
            "expected": expected, "observed": observed, "invalid": invalid, "empty_or_incomplete": empty}


def verify_rendered_http(report, expected):
    if not isinstance(report, dict):
        report = {}
    observed = invalid = empty = 0
    for group in ("first_pass", "concurrent"):
        cases = report.get(group, {})
        if not isinstance(cases, dict):
            invalid += 1
            continue
        for name, row in cases.items():
            if name not in SCHEDULE_SCENARIOS:
                continue
            if not isinstance(row, dict):
                invalid += 1
                continue
            counts = row.get("schedule_content")
            if (not isinstance(counts, dict) or set(counts) != {"valid", "invalid", "empty"}
                    or any(type(value) is not int or value < 0 for value in counts.values())
                    or sum(counts.values()) != row.get("requests")):
                invalid += 1
                continue
            observed += sum(counts.values())
            invalid += counts["invalid"]
            empty += counts["empty"]
    return {"accepted": expected > 0 and observed == expected and invalid == 0 and empty == 0,
            "expected": expected, "observed": observed, "invalid": invalid, "empty_or_incomplete": empty,
            "source": "rendered-occurrence-cards"}


def load_evidence(path):
    try:
        data = json.loads(Path(path).read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def valid_schedule_content(content, expected):
    return (isinstance(content, dict) and content.get("accepted") is True
            and type(expected) is int and expected > 0
            and all(type(content.get(key)) is int and content[key] == value
                    for key, value in (("expected", expected), ("observed", expected),
                                       ("invalid", 0), ("empty_or_incomplete", 0))))


def finalize_profile(report, content):
    samples = report.get("samples_per_scenario")
    expected = samples * 2 * SCHEDULE_CASE_COUNT if type(samples) is int else 0
    valid = valid_schedule_content(content, expected)
    report["schedule_evidence_valid"] = valid
    report["accepted"] = report.get("accepted") is True and valid
    if not valid:
        report.setdefault("errors", []).append("Missing or invalid populated schedule content evidence")
    return report


def compare_semantics(baseline, candidate, baseline_revision, candidate_revision):
    baseline = baseline if isinstance(baseline, dict) else {}
    candidate = candidate if isinstance(candidate, dict) else {}
    errors = []
    mismatches = []
    for label, report, revision in (("baseline", baseline, baseline_revision), ("candidate", candidate, candidate_revision)):
        if report.get("revision") != revision or report.get("errors") not in ({}, []):
            errors.append(f"{label}: incomplete or wrong revision")
        cases = report.get("cases")
        if not isinstance(cases, dict) or set(cases) != SCHEDULE_SCENARIOS:
            errors.append(f"{label}: missing schedule scenarios")
            continue
        for name, case in cases.items():
            if not isinstance(case, dict):
                errors.append(f"{label}/{name}: malformed result")
                continue
            page = 2 if name == "majlis-page-2" else 1
            total = case.get("total")
            rows = case.get("rows")
            if (type(total) is not int or total <= (page - 1) * 12
                    or case.get("page") != page or case.get("per_page") != 12
                    or not isinstance(rows, list) or len(rows) != min(12, total - (page - 1) * 12)):
                errors.append(f"{label}/{name}: invalid total or page")
                continue
            if any(not isinstance(row, dict)
                   or set(row) != {"event_id", "occurrence_id", "title", "starts_at", "ends_at", "session_ids",
                                   "effective_venue_id", "effective_distance_km"}
                   or (row.get("effective_venue_id") is not None and (not isinstance(row["effective_venue_id"], str) or not row["effective_venue_id"]))
                   or (name == "majlis-nearby" and (type(row.get("effective_distance_km")) not in (int, float)
                       or not math.isfinite(row["effective_distance_km"]) or not 0 <= row["effective_distance_km"] <= 25.000001))
                   or (name != "majlis-nearby" and row.get("effective_distance_km") is not None)
                   or any(not isinstance(row.get(key), str) or not row[key] for key in ("event_id", "occurrence_id", "starts_at"))
                   or not isinstance(row.get("title"), str)
                   or (row.get("ends_at") is not None and not isinstance(row["ends_at"], str))
                   or not isinstance(row.get("session_ids"), list)
                   or any(not isinstance(session, str) or not session for session in row["session_ids"])
                   for row in rows):
                errors.append(f"{label}/{name}: invalid hydrated identities or facts")
                continue
            if len({row["occurrence_id"] for row in rows}) != len(rows):
                errors.append(f"{label}/{name}: duplicate occurrence identity")
    if not baseline.get("reference_clock") or baseline.get("reference_clock") != candidate.get("reference_clock"):
        errors.append("Unmatched semantic fixture clock")
    if candidate.get("nearby_native_distance_verified") is not True:
        errors.append("Candidate native nearby distance proof missing")
    oracle = candidate.get("nearby_oracle")
    nearby = candidate.get("cases")
    nearby = nearby.get("majlis-nearby") if isinstance(nearby, dict) else None
    total = nearby.get("total") if isinstance(nearby, dict) else None
    if (not isinstance(oracle, dict) or oracle.get("verified") is not True
            or type(total) is not int or total <= 12
            or type(oracle.get("total")) is not int or oracle["total"] != total
            or type(oracle.get("pages")) is not int or oracle["pages"] != 2
            or type(oracle.get("verified_rows")) is not int or oracle["verified_rows"] != min(24, total)):
        errors.append("Candidate exhaustive nearby total and two-page oracle proof missing")
    if isinstance(oracle, dict) and isinstance(nearby, dict):
        ordered = oracle.get("ordered_occurrence_ids")
        first_page = nearby.get("rows")
        if (not isinstance(ordered, list) or type(total) is not int or len(ordered) != min(24, total)
                or any(not isinstance(item, str) or not item for item in ordered)
                or len(set(ordered)) != len(ordered)
                or not isinstance(first_page, list) or any(not isinstance(row, dict) for row in first_page)
                or ordered[:12] != [row.get("occurrence_id") for row in first_page]):
            errors.append("Candidate nearby oracle ordered identities missing or inconsistent")
    international = candidate.get("international_nearby_oracle")
    if (not isinstance(international, dict) or international.get("verified") is not True
            or international.get("country_code") != "SG" or international.get("rollback_verified") is not True
            or any(type(international.get(key)) is not int or international[key] <= 0
                   for key in ("moved_venue_addresses", "cross_country_occurrences", "total"))
            or international["total"] <= 12 or international.get("pages") != 2
            or international.get("verified_rows") != min(24, international["total"])
            or type(international.get("first_page_ms")) not in (int, float)
            or not math.isfinite(international["first_page_ms"]) or international["first_page_ms"] < 0):
        errors.append("Candidate rollback-only international nearby oracle missing")
    baseline_cases = baseline.get("cases")
    candidate_cases = candidate.get("cases")
    baseline_cases = baseline_cases if isinstance(baseline_cases, dict) else {}
    candidate_cases = candidate_cases if isinstance(candidate_cases, dict) else {}
    comparable = set(baseline_cases) & set(candidate_cases) & SCHEDULE_SCENARIOS
    mismatches = sorted(name for name in comparable if baseline_cases[name] != candidate_cases[name])
    return {"accepted": not errors and not mismatches, "errors": errors, "mismatches": mismatches,
            "compared_cases": sorted(comparable),
            "baseline_native_distance_available": baseline.get("nearby_native_distance_verified") is True,
            "candidate_nearby_oracle": oracle,
            "candidate_international_nearby_oracle": international,
            "baseline_revision": baseline_revision, "candidate_revision": candidate_revision,
            "expected_cases": sorted(SCHEDULE_SCENARIOS)}


def main():
    mode, source, output, *extra = sys.argv[1:]
    if mode == "http":
        with Path(source).open(encoding="utf-8", errors="replace") as lines:
            report = verify_http(lines, int(extra[0]))
    elif mode == "rendered-http":
        report = verify_rendered_http(load_evidence(source), int(extra[0]))
    elif mode == "finalize-profile":
        report = finalize_profile(load_evidence(source), load_evidence(extra[0]))
    elif mode == "parity":
        report = compare_semantics(load_evidence(source), load_evidence(extra[0]), extra[1], extra[2])
    else:
        raise ValueError("Unknown evidence mode")
    Path(output).write_text(json.dumps(report, indent=2) + "\n")
    print(json.dumps(report, indent=2))
    return int(not report["accepted"])

if __name__ == "__main__":
    raise SystemExit(main())
