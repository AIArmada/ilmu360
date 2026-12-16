#!/usr/bin/env python3
import json
import math
import re
import runpy
import sys
from pathlib import Path

POLICY = runpy.run_path(str(Path(__file__).with_name("discovery-benchmark-policy.py")))
SCHEDULE_CASE_COUNT = POLICY["SCHEDULE_CASE_COUNT"]
EXPECTED_SCENARIOS = set(POLICY["SCENARIO_KINDS"])
SCHEDULE_SCENARIOS = {name for name in POLICY["SCENARIO_KINDS"] if name.startswith("majlis-")}
STATEMENT_TIMEOUT_PATTERN = re.compile(
    r"canceling statement due to statement timeout",
    re.IGNORECASE,
)
HEX_40 = re.compile(r"^[0-9a-f]{40}$")
HEX_64 = re.compile(r"^[0-9a-f]{64}$")
FAILURE_SAMPLE_KEYS = {
    "case", "status", "elapsed_ms", "ttfb_ms", "wire_body_bytes", "error", "schedule_content",
}


def _finite(value):
    return type(value) in (int, float) and math.isfinite(value) and value >= 0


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
            requests = row.get("requests")
            if (not isinstance(counts, dict) or set(counts) != {"valid", "invalid", "empty"}
                    or any(type(value) is not int or value < 0 for value in counts.values())
                    or type(requests) is not int or sum(counts.values()) != requests):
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


def valid_schedule_telemetry(telemetry, expected):
    return (isinstance(telemetry, dict) and telemetry.get("accepted") is True
            and type(expected) is int and expected > 0
            and all(type(telemetry.get(key)) is int and telemetry[key] == value
                    for key, value in (("expected", expected), ("observed", expected),
                                       ("invalid", 0), ("empty_or_incomplete", 0))))


def verify_provenance(provenance, *, baseline_revision, candidate_revision,
                      expected_comparison_kind="normalized",
                      expected_commerce_revision=None,
                      expected_lock_sha256=None,
                      expected_package_lock_sha256=None,
                      expected_migrations_sha256=None):
    errors = []
    if not isinstance(provenance, dict) or not provenance:
        return ["Missing or malformed dependency provenance"]
    comparison_kind = provenance.get("comparison_kind")
    if comparison_kind != expected_comparison_kind:
        errors.append(f"Unexpected dependency comparison kind [{comparison_kind}]")
    if not isinstance(baseline_revision, str) or HEX_40.match(baseline_revision) is None:
        errors.append("Missing or invalid baseline revision")
    if not isinstance(candidate_revision, str) or HEX_40.match(candidate_revision) is None:
        errors.append("Missing or invalid candidate revision")
    if baseline_revision == candidate_revision:
        errors.append("Baseline and candidate revisions must differ")
    provenance_baseline = provenance.get("baseline_application_revision")
    provenance_candidate = provenance.get("candidate_application_revision")
    if expected_comparison_kind == "candidate_profile":
        if provenance_baseline is not None or provenance.get("baseline_original_commerce_revision") is not None:
            errors.append("Candidate profile provenance must not claim a baseline checkout")
    else:
        if provenance_baseline != baseline_revision:
            errors.append("Provenance baseline revision does not match baseline trial")
        if not isinstance(provenance.get("baseline_original_commerce_revision"), str) or HEX_40.match(provenance["baseline_original_commerce_revision"]) is None:
            errors.append("Invalid baseline Commerce revision provenance")
        if provenance.get("baseline_original_commerce_revision") != provenance.get("shared_commerce_revision"):
            errors.append("Baseline Commerce provenance does not match shared Commerce revision")
    if provenance_candidate != candidate_revision:
        errors.append("Provenance candidate revision does not match candidate trial")
    if provenance.get("baseline_adjustment") != "none":
        errors.append("Comparator provenance requires baseline_adjustment=none")
    shared_commerce = provenance.get("shared_commerce_revision")
    if not isinstance(shared_commerce, str) or HEX_40.match(shared_commerce) is None:
        errors.append("Invalid shared Commerce revision provenance")
    elif expected_commerce_revision is not None and shared_commerce != expected_commerce_revision:
        errors.append("Shared Commerce revision does not match pinned revision")
    lock_sha = provenance.get("composer_lock_sha256")
    package_lock_sha = provenance.get("package_lock_sha256")
    if not isinstance(lock_sha, str) or HEX_64.match(lock_sha) is None:
        errors.append("Invalid composer.lock provenance hash")
    elif expected_lock_sha256 is not None and lock_sha != expected_lock_sha256:
        errors.append("composer.lock provenance hash does not match candidate lock")
    if not isinstance(package_lock_sha, str) or HEX_64.match(package_lock_sha) is None:
        errors.append("Invalid package-lock.json provenance hash")
    elif expected_package_lock_sha256 is not None and package_lock_sha != expected_package_lock_sha256:
        errors.append("package-lock.json provenance hash does not match candidate lock")
    paths = provenance.get("shared_path_packages")
    if (not isinstance(paths, dict) or not paths
            or "aiarmada/filament-commerce-support" not in paths
            or any(not isinstance(name, str) or not isinstance(path, str) or not path for name, path in paths.items())):
        errors.append("Invalid shared Composer path package provenance")
    candidate_migrations = provenance.get("candidate_migrations_sha256")
    if not isinstance(candidate_migrations, str) or HEX_64.match(candidate_migrations) is None:
        errors.append("Invalid candidate schema migration provenance hash")
    elif expected_migrations_sha256 is not None and candidate_migrations != expected_migrations_sha256:
        errors.append("Candidate schema migration provenance does not match candidate migrations")
    if expected_comparison_kind == "candidate_profile":
        if provenance.get("baseline_migrations_sha256") is not None:
            errors.append("Candidate profile provenance must not claim baseline migrations")
    else:
        baseline_migrations = provenance.get("baseline_migrations_sha256")
        if not isinstance(baseline_migrations, str) or HEX_64.match(baseline_migrations) is None:
            errors.append("Invalid baseline schema migration provenance hash")
        elif candidate_migrations != baseline_migrations:
            errors.append("Comparator and candidate schema migration provenance differ")
    return errors


def _validate_failure_summary(report, sample):
    errors = []
    phase = report["failure"].get("phase")
    requests = report["requests_per_case"]
    expected_total = requests * len(EXPECTED_SCENARIOS)
    first_pass = report.get("first_pass")
    concurrent = report.get("concurrent")
    if not isinstance(first_pass, dict) or not isinstance(concurrent, dict):
        return ["Baseline failure trial summaries are missing or malformed"]
    if type(report.get("expected_concurrent_requests")) is not int or report["expected_concurrent_requests"] != expected_total:
        errors.append("Baseline failure trial expected request count is invalid")
    completed = report.get("completed_concurrent_requests")
    missing = report.get("missing_concurrent_requests")
    if (type(completed) is not int or completed < 0 or completed > expected_total
            or type(missing) is not int or missing != expected_total - completed):
        errors.append("Baseline failure trial concurrent request accounting is inconsistent")
    if set(first_pass) - EXPECTED_SCENARIOS or set(concurrent) - EXPECTED_SCENARIOS:
        errors.append("Baseline failure trial contains an unknown scenario")

    failure_case = sample.get("case")
    for group, rows in (("first_pass", first_pass), ("concurrent", concurrent)):
        observed = 0
        for name, row in rows.items():
            if not isinstance(row, dict):
                errors.append(f"Baseline failure trial {group}/{name} summary is malformed")
                continue
            count = row.get("requests")
            failures = row.get("errors")
            statuses = row.get("status_counts")
            if (type(count) is not int or count < 0 or type(failures) is not int
                    or failures < 0 or failures > count or not isinstance(statuses, dict)
                    or any(not isinstance(code, str) or not code.isdigit() or type(value) is not int
                           or value < 0 for code, value in statuses.items())
                    or sum(statuses.values()) != count):
                errors.append(f"Baseline failure trial {group}/{name} HTTP counts are malformed")
                continue
            expected_failures = int(group == phase and name == failure_case)
            expected_statuses = {}
            if count > expected_failures:
                expected_statuses["200"] = count - expected_failures
            if expected_failures:
                expected_statuses["500"] = expected_failures
            if (count < 1 or count > (1 if group == "first_pass" else requests)
                    or failures != expected_failures or statuses != expected_statuses):
                errors.append(f"Baseline failure trial {group}/{name} contains unrelated or inconsistent HTTP failures")
            if count > expected_failures and (not _finite(row.get("p95_ms")) or not _finite(row.get("ttfb_p95_ms"))):
                errors.append(f"Baseline failure trial {group}/{name} successful latency evidence is invalid")
            content = row.get("schedule_content")
            if name.startswith("majlis-"):
                if (not isinstance(content, dict) or set(content) != {"valid", "invalid", "empty"}
                        or any(type(value) is not int or value < 0 for value in content.values())
                        or content != {"valid": count - expected_failures, "invalid": expected_failures, "empty": 0}):
                    errors.append(f"Baseline failure trial {group}/{name} content counts are malformed or invalid")
            elif content is not None:
                errors.append(f"Baseline failure trial {group}/{name} unexpected content counts")
            observed += count
        if group == "concurrent" and observed != completed:
            errors.append("Baseline failure trial completed concurrent requests do not match summaries")
        if group == "first_pass" and any(row.get("requests") != 1 for row in rows.values() if isinstance(row, dict)):
            errors.append("Baseline failure trial first-pass sample counts are inconsistent")

    if phase == "first_pass":
        if concurrent != {} or completed != 0 or missing != expected_total:
            errors.append("Baseline first-pass failure must not contain concurrent workload evidence")
        if not isinstance(first_pass.get(failure_case), dict):
            errors.append("Baseline failure sample is absent from first-pass summary")
        else:
            row = first_pass[failure_case]
            if row.get("errors") != 1 or row.get("status_counts", {}).get("500") != 1:
                errors.append("Baseline failure sample is inconsistent with first-pass summary")
        for name, row in first_pass.items():
            if name == failure_case:
                continue
            if (not isinstance(row, dict) or row.get("errors") != 0
                    or row.get("status_counts") != {"200": 1}):
                errors.append(f"Baseline first-pass failure contains unrelated failed scenario {name}")
        failures = report.get("first_pass_failures")
        if failures != [sample]:
            errors.append("Baseline first-pass failure evidence must contain exactly the classified timeout")
    elif phase == "concurrent":
        if set(first_pass) != EXPECTED_SCENARIOS or any(
            not isinstance(row, dict) or row.get("requests") != 1 or row.get("errors") != 0
            or row.get("status_counts") != {"200": 1}
            for row in first_pass.values()
        ):
            errors.append("Baseline concurrent failure lacks a complete successful first pass")
        if report.get("first_pass_failures") not in ([], {}):
            errors.append("Baseline concurrent failure unexpectedly records first-pass failures")
        if completed < 1 or not isinstance(concurrent.get(failure_case), dict):
            errors.append("Baseline concurrent failure is inconsistent with concurrent evidence")
        else:
            row = concurrent[failure_case]
            if row.get("errors", 0) < 1 or row.get("status_counts", {}).get("500", 0) < 1:
                errors.append("Baseline concurrent failure sample is absent from concurrent summary")
    else:
        errors.append("Baseline failure phase is missing or invalid")

    workload = report.get("mixed_workload")
    if not isinstance(workload, dict):
        errors.append("Baseline failure trial mixed write workload is malformed")
        return errors
    expected_batches = requests // 3
    if workload.get("expected_write_batches") != expected_batches:
        errors.append("Baseline failure trial expected write batch count is invalid")
    completed_batches = workload.get("completed_write_batches")
    successful_batches = workload.get("successful_write_batches")
    batches = workload.get("batches")
    if (type(completed_batches) is not int or completed_batches < 0 or completed_batches > expected_batches
            or not isinstance(batches, list) or len(batches) != completed_batches):
        errors.append("Baseline failure trial completed write batches are malformed")
        batches = batches if isinstance(batches, list) else []
    observed_success = 0
    committed = 0
    for batch in batches:
        if (not isinstance(batch, dict) or type(batch.get("success")) is not bool
                or type(batch.get("committed_writes")) is not int
                or batch.get("committed_writes") != (2 if batch["success"] else 0)):
            errors.append("Baseline failure trial individual write evidence is malformed")
            continue
        if batch["success"]:
            observed_success += 1
            committed += 2
    if (type(successful_batches) is not int or successful_batches != observed_success
            or workload.get("committed_writes_in_successful_batches") != committed):
        errors.append("Baseline failure trial write accounting is inconsistent")
    if observed_success != completed_batches:
        errors.append("Baseline failure trial includes a failed write batch")
    if phase == "first_pass" and (completed_batches != 0 or batches != []):
        errors.append("Baseline first-pass failure contains unexpected write batch evidence")
    return errors


def classify_workload_timeout(report, server_log="", postgres_log=""):
    errors = []
    report = report if isinstance(report, dict) else {}
    if report.get("complete") is not False:
        errors.append("Baseline report does not record an incomplete trial")
    if report.get("tier") not in POLICY["RELEASE_TIERS"]:
        errors.append("Baseline timeout exception is limited to release tiers")
    if report.get("requests_per_case") != POLICY["RELEASE_REQUESTS_PER_CASE"]:
        errors.append("Baseline timeout exception requires the contractual release request count")
    workers = report.get("workers")
    if type(workers) is not int or workers < POLICY["RELEASE_WORKERS"]:
        errors.append("Baseline timeout exception requires the release worker count")
    timeout = report.get("request_timeout_seconds")
    if type(timeout) not in (int, float) or not math.isfinite(timeout) or timeout < POLICY["RELEASE_REQUEST_TIMEOUT_SECONDS"]:
        errors.append("Baseline timeout exception requires the release request timeout")
    duration = report.get("duration_limit_seconds")
    if type(duration) not in (int, float) or not math.isfinite(duration) or duration < POLICY["RELEASE_DURATION_LIMIT_SECONDS"]:
        errors.append("Baseline timeout exception requires the release duration limit")
    failure = report.get("failure")
    if not isinstance(failure, dict):
        errors.append("Baseline failure is missing or malformed")
        failure = {}
    if failure.get("reason") != "http_error":
        errors.append("Only an evidenced HTTP workload failure may be classified as a statement timeout")
    if failure.get("phase") not in ("first_pass", "concurrent"):
        errors.append("Baseline failure phase is missing or invalid")
    sample = failure.get("sample")
    if not isinstance(sample, dict):
        errors.append("Baseline failure sample is missing or malformed")
        sample = {}
    if set(sample) != FAILURE_SAMPLE_KEYS:
        errors.append("Baseline failure sample schema is missing or malformed")
    if sample.get("status") != 500:
        errors.append("Only an HTTP 500 workload failure is eligible for the comparator timeout exception")
    if sample.get("case") not in EXPECTED_SCENARIOS:
        errors.append("Baseline failure sample scenario is missing or unknown")
    elapsed = sample.get("elapsed_ms")
    if not _finite(elapsed) or elapsed < POLICY["STATEMENT_TIMEOUT_MS"]:
        errors.append("Baseline failure elapsed time is inconsistent with the configured statement timeout")
    elif type(timeout) in (int, float) and math.isfinite(timeout) and elapsed > timeout * 1000 + POLICY["STATEMENT_TIMEOUT_GRACE_MS"]:
        errors.append("Baseline failure elapsed time exceeds the configured request timeout window")
    if sample.get("ttfb_ms") is not None:
        errors.append("Baseline HTTP 500 failure evidence must not contain a successful TTFB")
    if type(sample.get("wire_body_bytes")) is not int or sample.get("wire_body_bytes") != 0:
        errors.append("Baseline HTTP 500 failure evidence must not contain a response body")
    if sample.get("error") is not None:
        errors.append("Baseline HTTP 500 failure evidence must be an HTTP response failure, not a transport error")
    expected_content = "invalid" if isinstance(sample.get("case"), str) and sample["case"].startswith("majlis-") else None
    if sample.get("schedule_content") != expected_content:
        errors.append("Baseline HTTP 500 failure content classification is inconsistent")
    if not errors:
        errors.extend(_validate_failure_summary(report, sample))

    postgres_lines = []
    if isinstance(postgres_log, str):
        for line in postgres_log.splitlines():
            if STATEMENT_TIMEOUT_PATTERN.search(line):
                postgres_lines.append({"source": "baseline-postgres.log", "line": line.strip()[:500]})
                if len(postgres_lines) >= 5:
                    break
    server_lines = []
    if isinstance(server_log, str):
        for line in server_log.splitlines():
            if STATEMENT_TIMEOUT_PATTERN.search(line):
                server_lines.append({"source": "baseline-server.log", "line": line.strip()[:500]})
                if len(server_lines) >= 5:
                    break
    if not postgres_lines:
        errors.append("Independent PostgreSQL statement-timeout evidence is missing from baseline-postgres.log")
    if not server_lines:
        errors.append("Comparator application statement-timeout evidence is missing from baseline-server.log")
    eligible = not errors
    return {
        "eligible": eligible,
        "classification": "statement_timeout" if eligible else "invalid",
        "typed": eligible,
        "evidence": {
            "phase": failure.get("phase"),
            "reason": failure.get("reason"),
            "scenario": sample.get("case"),
            "status": sample.get("status"),
            "elapsed_ms": sample.get("elapsed_ms"),
            "error": sample.get("error"),
            "statement_timeout_lines": postgres_lines,
            "server_log_lines": server_lines,
        },
        "errors": errors,
    }


def _valid_semantic_case(name, case, label):
    errors = []
    if not isinstance(case, dict):
        return [f"{label}/{name}: malformed result"]
    page = 2 if name == "majlis-page-2" else 1
    total = case.get("total")
    rows = case.get("rows")
    if (type(total) is not int or total <= (page - 1) * 12
            or case.get("page") != page or case.get("per_page") != 12
            or not isinstance(rows, list) or len(rows) != min(12, total - (page - 1) * 12)):
        return [f"{label}/{name}: invalid total or page"]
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
        return [f"{label}/{name}: invalid hydrated identities or facts"]
    if len({row["occurrence_id"] for row in rows}) != len(rows):
        return [f"{label}/{name}: duplicate occurrence identity"]
    return errors


def _valid_candidate_oracles(candidate):
    errors = []
    oracle = candidate.get("nearby_oracle")
    cases = candidate.get("cases")
    nearby = cases.get("majlis-nearby") if isinstance(cases, dict) else None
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
    if candidate.get("nearby_native_distance_verified") is not True:
        errors.append("Candidate native nearby distance proof missing")
    return errors


def _as_error_map(value):
    if isinstance(value, dict):
        return value, True
    if value == []:
        return {}, True
    return {}, False


def compare_semantics(baseline, candidate, baseline_revision, candidate_revision):
    baseline = baseline if isinstance(baseline, dict) else {}
    candidate = candidate if isinstance(candidate, dict) else {}
    errors = []
    candidate_errors = []
    baseline_errors = []
    mismatches = []
    compared_cases = []
    unavailable_baseline_cases = []

    candidate_revision_ok = candidate.get("revision") == candidate_revision
    baseline_revision_ok = baseline.get("revision") == baseline_revision
    if not candidate_revision_ok:
        candidate_errors.append("candidate: incomplete or wrong revision")
    if not baseline_revision_ok:
        baseline_errors.append("baseline: incomplete or wrong revision")

    candidate_errors_field = candidate.get("errors")
    if candidate_errors_field not in ({}, []):
        candidate_errors.append("candidate: semantic reader recorded errors")
    baseline_reader_errors, baseline_errors_map_valid = _as_error_map(baseline.get("errors"))
    if not baseline_errors_map_valid:
        baseline_errors.append("baseline: missing or malformed semantic reader errors map")
        baseline_reader_errors = {}
    baseline_error_types, baseline_types_map_valid = _as_error_map(baseline.get("error_types"))
    if not baseline_types_map_valid:
        baseline_errors.append("baseline: missing or malformed semantic reader error types map")
        baseline_error_types = {}
    for name, message in baseline_reader_errors.items():
        error_type = baseline_error_types.get(name)
        if not isinstance(error_type, str) or not error_type:
            baseline_errors.append(f"baseline/{name}: missing typed semantic reader failure")
        if not isinstance(message, str) or not message:
            baseline_errors.append(f"baseline/{name}: malformed semantic reader failure message")
    if set(baseline_reader_errors) - SCHEDULE_SCENARIOS:
        baseline_errors.append("baseline: unexpected semantic reader error scenario")
    if set(baseline_error_types) - SCHEDULE_SCENARIOS:
        baseline_errors.append("baseline: unexpected semantic reader error type scenario")
    if set(baseline_error_types) != set(baseline_reader_errors):
        baseline_errors.append("baseline: semantic reader error types do not match recorded errors")

    baseline_clock = baseline.get("reference_clock")
    candidate_clock = candidate.get("reference_clock")
    if not isinstance(candidate_clock, str) or not candidate_clock:
        candidate_errors.append("candidate: missing semantic fixture clock")
    if not isinstance(baseline_clock, str) or not baseline_clock or baseline_clock != candidate_clock:
        errors.append("Unmatched semantic fixture clock")

    candidate_cases = candidate.get("cases")
    if not isinstance(candidate_cases, dict) or set(candidate_cases) != SCHEDULE_SCENARIOS:
        candidate_errors.append("candidate: missing semantic schedule scenarios")
        candidate_cases = candidate_cases if isinstance(candidate_cases, dict) else {}
    for name in sorted(SCHEDULE_SCENARIOS):
        if name in candidate_cases:
            candidate_errors.extend(_valid_semantic_case(name, candidate_cases[name], "candidate"))
    candidate_errors.extend(_valid_candidate_oracles(candidate))
    candidate_valid = candidate_revision_ok and not candidate_errors

    baseline_cases = baseline.get("cases")
    if not isinstance(baseline_cases, dict):
        baseline_errors.append("baseline: missing or malformed semantic schedule cases")
        baseline_cases = {}
    if set(baseline_cases) - SCHEDULE_SCENARIOS:
        baseline_errors.append("baseline: unexpected semantic schedule case")

    baseline_complete = baseline_revision_ok and not baseline_reader_errors and set(baseline_cases) == SCHEDULE_SCENARIOS
    for name in sorted(SCHEDULE_SCENARIOS):
        if name in baseline_reader_errors and name in baseline_cases:
            baseline_errors.append(f"baseline/{name}: semantic reader recorded both a result and an error")
            baseline_complete = False
        if name in baseline_cases:
            case_errors = _valid_semantic_case(name, baseline_cases[name], "baseline")
            if case_errors:
                baseline_errors.extend(case_errors)
                baseline_complete = False
                continue
            if candidate_valid and name in candidate_cases:
                if baseline_cases[name] != candidate_cases[name]:
                    mismatches.append(name)
                else:
                    compared_cases.append(name)
            continue
        if name in baseline_reader_errors:
            error_type = baseline_error_types.get(name)
            error_message = baseline_reader_errors.get(name)
            if (name == "majlis-nearby" and error_type == "statement_timeout"
                    and isinstance(error_message, str) and STATEMENT_TIMEOUT_PATTERN.search(error_message)):
                oracle_valid = (
                    candidate_valid
                    and isinstance(candidate.get("nearby_oracle"), dict)
                    and candidate["nearby_oracle"].get("verified") is True
                )
                if oracle_valid:
                    unavailable_baseline_cases.append({
                        "case": name,
                        "reason": "statement_timeout",
                        "covered_by": "candidate_exhaustive_nearby_oracle",
                    })
                else:
                    baseline_errors.append(
                        "baseline/majlis-nearby: statement timeout requires a verified independent nearby oracle"
                    )
                baseline_complete = False
                continue
            if error_type == "statement_timeout":
                baseline_errors.append(
                    f"baseline/{name}: semantic reader statement timeout requires independent authoritative expected-result oracle"
                )
                errors.append(
                    f"baseline/{name}: semantic reader statement timeout requires independent authoritative expected-result oracle"
                )
            else:
                baseline_errors.append(
                    f"baseline/{name}: reader unavailable ({error_message}); independent authoritative expected-result oracle required"
                )
                errors.append(
                    f"baseline/{name}: reader unavailable ({error_message}); independent authoritative expected-result oracle required"
                )
            baseline_complete = False
            continue
        baseline_errors.append(f"baseline/{name}: missing semantic case without typed failure")
        baseline_complete = False

    baseline_valid = baseline_revision_ok and not baseline_errors
    if mismatches:
        errors.extend(f"Semantic mismatch in {name}" for name in sorted(mismatches))

    candidate_semantic_valid = candidate_valid
    coverage = set(compared_cases)
    if unavailable_baseline_cases and candidate_valid:
        coverage.add("majlis-nearby")
    parity_covered = candidate_semantic_valid and baseline_valid and not mismatches and coverage == SCHEDULE_SCENARIOS
    if not parity_covered and candidate_valid and baseline_valid and not mismatches and not errors:
        errors.append("Semantic parity evidence does not cover every schedule scenario")
    semantic_parity_valid = parity_covered and not errors and not candidate_errors and not baseline_errors
    if baseline_complete and candidate_semantic_valid and semantic_parity_valid:
        comparison_scope = "complete"
    elif candidate_semantic_valid and baseline_valid and semantic_parity_valid and unavailable_baseline_cases:
        comparison_scope = "candidate_oracle_plus_valid_baseline_cases"
    else:
        comparison_scope = "invalid"
    all_errors = list(dict.fromkeys([*errors, *candidate_errors, *baseline_errors]))
    return {
        "accepted": semantic_parity_valid,
        "semantic_parity_valid": semantic_parity_valid,
        "candidate_semantic_evidence_valid": candidate_semantic_valid,
        "baseline_semantic_evidence_valid": baseline_valid,
        "baseline_semantic_complete": baseline_complete,
        "comparison_scope": comparison_scope,
        "errors": all_errors,
        "mismatches": sorted(mismatches),
        "compared_cases": sorted(compared_cases),
        "candidate_verified_cases": sorted(SCHEDULE_SCENARIOS) if candidate_semantic_valid else [],
        "candidate_comparison_coverage": sorted(coverage),
        "unavailable_baseline_cases": unavailable_baseline_cases,
        "candidate_nearby_oracle": candidate.get("nearby_oracle"),
        "candidate_international_nearby_oracle": candidate.get("international_nearby_oracle"),
        "baseline_revision": baseline_revision,
        "candidate_revision": candidate_revision,
        "expected_cases": sorted(SCHEDULE_SCENARIOS),
    }


def finalize_profile(report, content):
    samples = report.get("samples_per_scenario") if isinstance(report, dict) else None
    expected = samples * 2 * SCHEDULE_CASE_COUNT if type(samples) is int else 0
    valid = valid_schedule_content(content, expected)
    report = report if isinstance(report, dict) else {}
    report["schedule_evidence_valid"] = valid
    evidence_valid = report.get("evidence_valid") is True or report.get("accepted") is True
    report["evidence_valid"] = evidence_valid and valid
    report["accepted"] = report["evidence_valid"]
    report["controlled_certification"] = report.get("controlled_certification") or {
        "performed": False,
        "status": "unverified",
        "accepted": False,
        "reason": "Controlled-hardware performance certification was not performed; hosted CI reports objectives only.",
    }
    if not valid:
        report.setdefault("errors", []).append("Missing or invalid populated schedule content evidence")
    return report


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
