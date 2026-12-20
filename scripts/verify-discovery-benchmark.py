#!/usr/bin/env python3
import json
import math
import re
import runpy
import sys
from datetime import datetime, timezone
from pathlib import Path

POLICY = runpy.run_path(str(Path(__file__).with_name("discovery-benchmark-policy.py")))
SCHEDULE_CASE_COUNT = POLICY["SCHEDULE_CASE_COUNT"]
EXPECTED_SCENARIOS = set(POLICY["SCENARIO_KINDS"])
SCHEDULE_SCENARIOS = {name for name in POLICY["SCENARIO_KINDS"] if name.startswith("majlis-")}
BENCHMARK = runpy.run_path(str(Path(__file__).with_name("benchmark-public-discovery.py")))
CASE_URIS = {case["id"]: BENCHMARK["case_path"](case) for case in BENCHMARK["discovery_cases"]()}
STATEMENT_TIMEOUT_PATTERN = re.compile(
    r"canceling statement due to statement timeout",
    re.IGNORECASE,
)
PHP_TIMEOUT_PATTERN = re.compile(
    r'testing\.ERROR: Maximum execution time of 30 seconds exceeded \{"exception":"\[object\] \(Symfony\\\\Component\\\\ErrorHandler\\\\Error\\\\FatalError\(code: 0\): Maximum execution time of 30 seconds exceeded at ',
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
        errors.append("Shared Commerce revision does not match resolved revision")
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


TIMEOUT_URIS = {
    "majlis-nearby": "/majlis?lat=3.15&lng=101.55&radius_km=25&sort=distance&filters_panel=closed",
    "rujukan-search": "/rujukan?search=Riyadhus+Salihin",
    "rujukan-typo": "/rujukan?search=salihn",
}
PHP_TIMEOUT_URIS = {
    "institusi-typo": "/institusi?search=masjd",
    "majlis-typo": "/majlis?search=magrib",
}


def comparator_response_timeout(case, tier, timeout):
    if tier == "growth" and case in PHP_TIMEOUT_URIS and timeout == POLICY["PHP_EXECUTION_TIMEOUT_SECONDS"]:
        return timeout + POLICY["PHP_TIMEOUT_EVIDENCE_GRACE_SECONDS"]
    return timeout


def eligible_timeout_sample(sample, tier, timeout):
    if not isinstance(sample, dict) or set(sample) != FAILURE_SAMPLE_KEYS:
        return False
    case = sample.get("case")
    if not isinstance(case, str) or not _finite(timeout):
        return False
    allowed = {"majlis-nearby"} if tier == "baseline" else set(TIMEOUT_URIS) if tier == "growth" else set()
    elapsed = sample.get("elapsed_ms")
    if tier == "growth" and case in PHP_TIMEOUT_URIS:
        minimum = POLICY["PHP_EXECUTION_TIMEOUT_SECONDS"] * 1000
        maximum = (POLICY["PHP_EXECUTION_TIMEOUT_SECONDS"] + POLICY["PHP_TIMEOUT_EVIDENCE_GRACE_SECONDS"]) * 1000
        valid_deadline = timeout == POLICY["PHP_EXECUTION_TIMEOUT_SECONDS"]
    else:
        minimum = POLICY["STATEMENT_TIMEOUT_MS"]
        maximum = timeout * 1000 + POLICY["STATEMENT_TIMEOUT_GRACE_MS"]
        valid_deadline = case in allowed
    return (
        valid_deadline and type(sample.get("status")) is int and sample["status"] == 500
        and _finite(elapsed) and minimum <= elapsed <= maximum
        and sample.get("ttfb_ms") is None
        and type(sample.get("wire_body_bytes")) is int and sample["wire_body_bytes"] == 0
        and sample.get("error") is None
        and sample.get("schedule_content") == ("invalid" if case.startswith("majlis-") else None)
    )


def scoped_timeout_evidence(record, tier, timeout, lines):
    if not isinstance(record, dict) or set(record) != {"sample", "request_id", "log_start", "log_end"}:
        return None
    sample = record["sample"]
    request_id = record["request_id"]
    start, end = record["log_start"], record["log_end"]
    if (not eligible_timeout_sample(sample, tier, timeout)
            or not isinstance(request_id, str) or not re.fullmatch(r"[a-f0-9]{32}", request_id)
            or type(start) is not int or type(end) is not int or not 0 <= start < end <= len(lines)):
        return None
    segment = lines[start:end]
    accesses = []
    restarts = []
    for index, line in enumerate(segment):
        try:
            entry = json.loads(line)
        except ValueError:
            continue
        if not isinstance(entry, dict):
            continue
        if str(entry.get("logger", "")).startswith("http.log.access"):
            accesses.append((index, entry))
        elif (entry.get("logger") == "frankenphp"
              and entry.get("msg") == "unexpected termination, restarting"
              and type(entry.get("exit_status")) is int and entry["exit_status"] == 255
              and isinstance(entry.get("worker"), str)
              and entry["worker"].endswith("/ilmu360-baseline/public/frankenphp-worker.php")):
            restarts.append((index, entry))
    if len(accesses) != 1:
        return None
    access_index, entry = accesses[0]
    request = entry.get("request")
    if not isinstance(request, dict) or not isinstance(request.get("headers"), dict):
        return None
    headers = {key.lower(): value for key, value in request["headers"].items()}
    case = sample["case"]
    expected_uri = PHP_TIMEOUT_URIS.get(case) or TIMEOUT_URIS.get(case)
    if (type(entry.get("status")) is not int or entry["status"] != 500
            or request.get("method") != "GET" or request.get("uri") != expected_uri
            or headers.get("x-discovery-request-id") != [request_id]):
        return None
    duration = entry.get("duration")
    access_ts = entry.get("ts")
    if (not _finite(duration) or not _finite(access_ts)
            or abs(duration * 1000 - sample["elapsed_ms"]) > 1000):
        return None
    if case in PHP_TIMEOUT_URIS:
        fatal_indices = [i for i, line in enumerate(segment) if PHP_TIMEOUT_PATTERN.search(line)]
        if (len(fatal_indices) != 1 or fatal_indices[0] >= access_index
                or len(restarts) != 1 or restarts[0][0] <= access_index
                or not POLICY["PHP_EXECUTION_TIMEOUT_SECONDS"] <= duration <= comparator_response_timeout(case, tier, timeout)
                or abs(duration * 1000 - sample["elapsed_ms"]) > 1000):
            return None
        restart_ts = restarts[0][1].get("ts")
        if not _finite(restart_ts) or not 0 <= restart_ts - access_ts <= 2:
            return None
        return "php_execution_timeout", access_ts
    application_errors = [(index, line) for index, line in enumerate(segment) if " testing.ERROR: " in line]
    if len(application_errors) != 1:
        return None
    error_index, error = application_errors[0]
    if (error_index >= access_index or "SQLSTATE[57014]" not in error
            or not STATEMENT_TIMEOUT_PATTERN.search(error) or not statement_timeout_shape(case, error)
            or duration * 1000 < POLICY["STATEMENT_TIMEOUT_MS"]):
        return None
    return "statement_timeout", access_ts


def statement_timeout_shape(case, sql):
    sql = sql.lower()
    if case == "rujukan-search":
        return 'from "references"' in sql and 'reference_author_link' in sql and ' ilike ' in sql
    if case == "rujukan-typo":
        return 'from "references"' in sql and 'word_similarity(' in sql
    if case == "majlis-nearby":
        return 'nearby_addressables' in sql and 'st_dwithin(' in sql
    return False


def scoped_concurrent_timeout(record, tier, timeout, lines):
    if not isinstance(record, dict) or set(record) != {"sample", "request_id", "log_start", "log_end", "round", "batch"}:
        return None
    sample = record["sample"]
    start, end = record["log_start"], record["log_end"]
    batch = record["batch"]
    if (not eligible_timeout_sample(sample, tier, timeout)
            or sample["case"] not in TIMEOUT_URIS
            or type(record["round"]) is not int or not 1 <= record["round"] <= POLICY["RELEASE_REQUESTS_PER_CASE"]
            or type(start) is not int or type(end) is not int or not 0 <= start < end <= len(lines)
            or not isinstance(batch, list) or not 1 <= len(batch) <= POLICY["RELEASE_WORKERS"]):
        return None
    by_id = {}
    cases = set()
    for row in batch:
        if not isinstance(row, dict) or set(row) != {"request_id", "sample"}:
            return None
        request_id, item = row["request_id"], row["sample"]
        if (not isinstance(request_id, str) or not re.fullmatch(r"[a-f0-9]{32}", request_id)
                or request_id in by_id or not isinstance(item, dict) or set(item) != FAILURE_SAMPLE_KEYS
                or not isinstance(item.get("case"), str) or item["case"] not in EXPECTED_SCENARIOS or item["case"] in cases
                or type(item.get("status")) is not int or item["status"] not in (200, 500)
                or not _finite(item.get("elapsed_ms"))):
            return None
        if item["status"] == 200 and (item["error"] is not None or not _finite(item["ttfb_ms"])
                                     or item["ttfb_ms"] > item["elapsed_ms"]
                                     or item["elapsed_ms"] > timeout * 1000
                                     or type(item["wire_body_bytes"]) is not int or item["wire_body_bytes"] <= 0
                                     or item["schedule_content"] != ("valid" if item["case"] in SCHEDULE_SCENARIOS else None)):
            return None
        cases.add(item["case"])
        by_id[request_id] = item
    if ([item for item in by_id.values() if item["status"] != 200] != [sample]
            or not isinstance(record["request_id"], str) or by_id.get(record["request_id"]) != sample):
        return None
    accesses = {}
    application_errors = []
    for index, line in enumerate(lines[start:end]):
        if " testing.ERROR: " in line:
            application_errors.append((index, line))
        try:
            entry = json.loads(line)
        except ValueError:
            continue
        if not isinstance(entry, dict) or not str(entry.get("logger", "")).startswith("http.log.access"):
            continue
        request = entry.get("request")
        if not isinstance(request, dict) or not isinstance(request.get("headers"), dict):
            return None
        headers = {key.lower(): value for key, value in request["headers"].items()}
        request_ids = headers.get("x-discovery-request-id")
        if not isinstance(request_ids, list) or len(request_ids) != 1 or not isinstance(request_ids[0], str):
            return None
        request_id = request_ids[0]
        if (request_id not in by_id or request_id in accesses
                or type(entry.get("status")) is not int or entry["status"] != by_id[request_id]["status"]
                or request.get("method") != "GET" or request.get("uri") != CASE_URIS[by_id[request_id]["case"]]
                or not _finite(entry.get("duration")) or not _finite(entry.get("ts"))
                or abs(entry["duration"] * 1000 - by_id[request_id]["elapsed_ms"]) > 1000):
            return None
        accesses[request_id] = (index, entry)
    if set(accesses) != set(by_id) or len(application_errors) != 1:
        return None
    index, access = accesses[record["request_id"]]
    error_index, error = application_errors[0]
    if (error_index >= index or "SQLSTATE[57014]" not in error or not STATEMENT_TIMEOUT_PATTERN.search(error)
            or not statement_timeout_shape(sample["case"], error)
            or access["request"].get("uri") != TIMEOUT_URIS[sample["case"]]
            or not _finite(access.get("duration")) or not _finite(access.get("ts"))
            or access["duration"] * 1000 < POLICY["STATEMENT_TIMEOUT_MS"]
            or abs(access["duration"] * 1000 - sample["elapsed_ms"]) > 1000):
        return None
    return access["ts"]


def statement_timeout_postgres_evidence(case, access_ts, postgres_log):
    lines = postgres_log.splitlines() if isinstance(postgres_log, str) else []
    matches = []
    for index, line in enumerate(lines[:-1]):
        match = re.fullmatch(r"(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d+) UTC \[(\d+)\] ERROR:\s+canceling statement due to statement timeout", line.strip())
        if not match:
            continue
        timestamp, pid = match.groups()
        try:
            timestamp_seconds = datetime.fromisoformat(timestamp).replace(tzinfo=timezone.utc).timestamp()
        except ValueError:
            continue
        statement = lines[index + 1]
        if (statement.startswith(f"{timestamp} UTC [{pid}] STATEMENT:")
                and abs(access_ts - timestamp_seconds) <= 2
                and statement_timeout_shape(case, statement)):
            matches.append(line.strip())
    return matches[0] if len(matches) == 1 else None


def classify_workload_timeout(report, server_log="", postgres_log=""):
    errors = []
    report = report if isinstance(report, dict) else {}
    tier = report.get("tier")
    timeout = report.get("request_timeout_seconds")
    duration = report.get("duration_limit_seconds")
    requests = report.get("requests_per_case")
    if (report.get("complete") is not False or tier not in POLICY["RELEASE_TIERS"]
            or type(requests) is not int or requests != POLICY["RELEASE_REQUESTS_PER_CASE"]
            or type(report.get("workers")) is not int or report["workers"] != POLICY["RELEASE_WORKERS"]
            or not _finite(timeout) or timeout < POLICY["RELEASE_REQUEST_TIMEOUT_SECONDS"]
            or not _finite(duration) or duration < POLICY["RELEASE_DURATION_LIMIT_SECONDS"]):
        errors.append("Comparator timeout exception requires the contractual release trial configuration")
    records = report.get("comparator_timeouts")
    lines = server_log.splitlines() if isinstance(server_log, str) else []
    concurrent_records = report.get("comparator_concurrent_timeouts")
    if not isinstance(records, list) or not isinstance(concurrent_records, list):
        errors.append("Malformed comparator timeout evidence")
        records = records if isinstance(records, list) else []
        concurrent_records = concurrent_records if isinstance(concurrent_records, list) else []
    if not records and not concurrent_records:
        errors.append("Missing request-scoped comparator timeout evidence")
    samples = []
    excluded = set()
    timeout_kinds = {}
    previous_end = 0
    ids = set()
    first_pass_pg_lines = set()
    for record in records:
        evidence = scoped_timeout_evidence(record, tier, timeout, lines)
        if evidence is None:
            errors.append("Comparator timeout lacks matching sequential request and application error evidence")
            continue
        kind, access_ts = evidence
        sample = record["sample"]
        name = sample["case"]
        if kind == "statement_timeout":
            pg_line = statement_timeout_postgres_evidence(name, access_ts, postgres_log)
            if pg_line is None or pg_line in first_pass_pg_lines:
                errors.append("First-pass comparator timeout lacks distinct correlated PostgreSQL evidence")
                continue
            first_pass_pg_lines.add(pg_line)
        if name in excluded or record["request_id"] in ids or record["log_start"] < previous_end:
            errors.append("Duplicate or overlapping comparator timeout evidence")
        previous_end = record["log_end"]
        ids.add(record["request_id"])
        excluded.add(name)
        timeout_kinds[name] = kind
        samples.append(sample)
    first_excluded = set(excluded)
    concurrent_rounds = {}
    concurrent_samples = []
    concurrent_pg_lines = set()
    previous_round = 0
    for record in concurrent_records:
        access_ts = scoped_concurrent_timeout(record, tier, timeout, lines)
        if access_ts is None:
            errors.append("Concurrent comparator timeout lacks unique request, batch, and application error evidence")
            continue
        sample = record["sample"]
        name = sample["case"]
        pg_line = statement_timeout_postgres_evidence(name, access_ts, postgres_log)
        batch_ids = {row["request_id"] for row in record["batch"]}
        if (name in excluded or ids & batch_ids or record["log_start"] < previous_end
                or record["round"] < previous_round or any(row["sample"]["case"] in excluded for row in record["batch"])
                or pg_line is None or pg_line in concurrent_pg_lines or pg_line in first_pass_pg_lines):
            errors.append("Concurrent comparator timeout has duplicate, overlapping or unmatched independent PostgreSQL evidence")
            continue
        ids.update(batch_ids)
        previous_end = record["log_end"]
        previous_round = record["round"]
        concurrent_pg_lines.add(pg_line)
        excluded.add(name)
        timeout_kinds[name] = "statement_timeout"
        concurrent_rounds[name] = record["round"]
        concurrent_samples.append(sample)
    first = (samples or concurrent_samples or [{}])[0]
    phase = "first_pass" if samples else "concurrent"
    if (not samples and not concurrent_samples or report.get("first_pass_failures") != samples
            or report.get("failure") != {"phase": phase, "reason": "http_error", "sample": first}):
        errors.append("Comparator terminal result does not match its classified failure records")

    expected = POLICY["RELEASE_REQUESTS_PER_CASE"]
    expected_total = expected * len(EXPECTED_SCENARIOS)
    matched = EXPECTED_SCENARIOS - excluded
    concurrent_expected = {name: concurrent_rounds.get(name, expected) for name in EXPECTED_SCENARIOS - first_excluded}
    completed_expected = sum(concurrent_expected.values())
    first_pass = report.get("first_pass")
    concurrent = report.get("concurrent")
    if (not isinstance(first_pass, dict) or set(first_pass) != EXPECTED_SCENARIOS
            or not isinstance(concurrent, dict) or set(concurrent) != set(concurrent_expected)
            or report.get("expected_concurrent_requests") != expected_total
            or report.get("completed_concurrent_requests") != completed_expected
            or report.get("missing_concurrent_requests") != expected_total - completed_expected):
        errors.append("Comparator must complete every unaffected scenario and retain all partial failed-scenario requests")
    else:
        for group, rows in (("first_pass", first_pass), ("concurrent", concurrent)):
            for name, row in rows.items():
                count = 1 if group == "first_pass" else concurrent_expected[name]
                failed = int(name in (first_excluded if group == "first_pass" else concurrent_rounds))
                statuses = ({"500": 1, **({"200": count - 1} if count > 1 else {})} if failed else {"200": count})
                content = {"valid": count - failed, "invalid": failed, "empty": 0} if name in SCHEDULE_SCENARIOS else None
                if (not isinstance(row, dict) or type(row.get("requests")) is not int or row["requests"] != count
                        or type(row.get("errors")) is not int or row["errors"] != failed
                        or row.get("status_counts") != statuses or row.get("schedule_content") != content
                        or (count > failed and (any(not _finite(row.get(metric)) for metric in ("p95_ms", "ttfb_p95_ms"))
                                               or type(row.get("wire_body_bytes_min")) is not int or row["wire_body_bytes_min"] <= 0))
                        or (count == failed and row.get("wire_body_bytes_min") is not None)):
                    errors.append(f"Invalid comparator HTTP evidence for {group}/{name}")
    workload = report.get("mixed_workload")
    batches = POLICY["RELEASE_WRITE_BATCHES"]
    if (not isinstance(workload, dict)
            or any(type(workload.get(key)) is not int or workload[key] != value for key, value in (
                ("expected_write_batches", batches), ("completed_write_batches", batches),
                ("successful_write_batches", batches), ("committed_writes_in_successful_batches", 2 * batches)))
            or not isinstance(workload.get("batches"), list) or len(workload["batches"]) != batches
            or any(not isinstance(batch, dict) or batch.get("success") is not True
                   or type(batch.get("committed_writes")) is not int or batch["committed_writes"] != 2
                   for batch in workload["batches"])):
        errors.append("Comparator timeout exception requires the complete successful mixed write workload")
    postgres_lines = [{"source": "baseline-postgres.log", "line": line[:500]}
                      for line in sorted(first_pass_pg_lines | concurrent_pg_lines)]
    eligible = not errors
    kinds = set(timeout_kinds.values())
    classification = next(iter(kinds)) if len(kinds) == 1 else "mixed_execution_timeouts"
    return {
        "eligible": eligible,
        "classification": classification if eligible else "invalid",
        "typed": eligible,
        "evidence": {
            "phase": phase,
            "reason": "http_error",
            "scenario": first.get("case"),
            "status": first.get("status"),
            "elapsed_ms": first.get("elapsed_ms"),
            "error": first.get("error"),
            "excluded_scenarios": sorted(excluded),
            "matched_scenarios": sorted(matched),
            "timeout_kinds": timeout_kinds,
            "statement_timeout_lines": postgres_lines[:5],
            "scoped_records": records,
            "concurrent_scoped_records": concurrent_records,
            "concurrent_exclusion_rounds": concurrent_rounds,
            "concurrent_postgres_lines": sorted(concurrent_pg_lines),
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
