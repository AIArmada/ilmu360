#!/usr/bin/env python3
import hashlib
import json
import math
import os
import pathlib
import runpy
import subprocess
import sys
from datetime import datetime


TIERS = runpy.run_path(str(pathlib.Path(__file__).with_name("benchmark-public-discovery.py")))["TIERS"]
SCHEDULE_EVIDENCE = runpy.run_path(str(pathlib.Path(__file__).with_name("verify-discovery-benchmark.py")))
POLICY = runpy.run_path(str(pathlib.Path(__file__).with_name("discovery-benchmark-policy.py")))

EXPECTED_SCENARIOS = set(POLICY["SCENARIO_KINDS"])
SCHEDULE_SCENARIOS = set(SCHEDULE_EVIDENCE["SCHEDULE_SCENARIOS"])
METADATA_FIELDS = (
    "tier",
    "fixture_report",
    "workers",
    "requests_per_case",
    "duration_limit_seconds",
    "request_timeout_seconds",
    "client_platform",
)
PROCESS_RESULT_KEYS = (
    "baseline_exit",
    "baseline_workload_exit",
    "baseline_checks_exit",
    "baseline_content_exit",
    "baseline_semantic_capture_exit",
    "candidate_exit",
    "candidate_workload_exit",
    "candidate_checks_exit",
    "candidate_semantic_capture_exit",
    "parity_exit",
    "diagnostics_exit",
)


def _finite(value):
    return type(value) in (int, float) and math.isfinite(value) and value >= 0


def _valid_clock(value):
    if not isinstance(value, str) or not value:
        return False
    try:
        return datetime.fromisoformat(value).utcoffset() is not None
    except ValueError:
        return False


def _load_log(path):
    try:
        return pathlib.Path(path).read_text(encoding="utf-8", errors="replace")
    except OSError:
        return ""


def _report_metadata_errors(report, label):
    errors = []
    if not isinstance(report, dict) or not report:
        return [f"{label}: missing or malformed HTTP workload report"]
    tier = report.get("tier")
    fixture = report.get("fixture_report")
    if (not isinstance(tier, str) or tier not in TIERS or not isinstance(fixture, dict)
            or fixture.get("counts") != TIERS[tier]):
        errors.append(f"{label}: invalid fixture tier counts")
    if not isinstance(fixture, dict) or not isinstance(fixture.get("environment"), dict) or not fixture["environment"]:
        errors.append(f"{label}: missing fixture environment")
    if not isinstance(fixture, dict) or not _valid_clock(fixture.get("reference_clock")):
        errors.append(f"{label}: invalid fixture reference clock")
    if not isinstance(report.get("revision"), str) or not report["revision"]:
        errors.append(f"{label}: missing revision")
    if not isinstance(report.get("client_platform"), str) or not report["client_platform"]:
        errors.append(f"{label}: missing client platform")
    workers = report.get("workers")
    if type(workers) is not int or not 1 <= workers <= 64:
        errors.append(f"{label}: invalid worker count")
    for field, maximum in (("request_timeout_seconds", 120), ("duration_limit_seconds", 86400)):
        value = report.get(field)
        if type(value) not in (int, float) or not math.isfinite(value) or not 0 < value <= maximum:
            errors.append(f"{label}: invalid {field}")
    requests = report.get("requests_per_case")
    if type(requests) is not int or requests < 1:
        errors.append(f"{label}: invalid request count")
    if type(report.get("complete")) is not bool:
        errors.append(f"{label}: invalid complete flag")
    return errors


def _complete_trial_errors(report, label):
    errors = []
    tier = report.get("tier")
    release_tier = tier in POLICY["RELEASE_TIERS"]
    requests = report.get("requests_per_case")
    workers = report.get("workers")
    timeout = report.get("request_timeout_seconds")
    duration = report.get("duration_limit_seconds")
    if release_tier:
        if requests != POLICY["RELEASE_REQUESTS_PER_CASE"]:
            errors.append(f"{label}: release trial requires {POLICY['RELEASE_REQUESTS_PER_CASE']} requests per case")
        if type(workers) is not int or workers < POLICY["RELEASE_WORKERS"]:
            errors.append(f"{label}: release trial requires at least {POLICY['RELEASE_WORKERS']} workers")
        if type(timeout) not in (int, float) or not math.isfinite(timeout) or timeout < POLICY["RELEASE_REQUEST_TIMEOUT_SECONDS"]:
            errors.append(f"{label}: release request timeout was reduced")
        if type(duration) not in (int, float) or not math.isfinite(duration) or duration < POLICY["RELEASE_DURATION_LIMIT_SECONDS"]:
            errors.append(f"{label}: release duration limit was reduced")
    if report.get("complete") is not True:
        errors.append(f"{label}: incomplete trial")
    if report.get("failure") is not None or any(report.get(key, []) != [] for key in (
        "first_pass_failures", "comparator_timeouts", "comparator_concurrent_timeouts",
    )):
        errors.append(f"{label}: complete trial contains contradictory failure evidence")
    if type(requests) is not int or requests < 1:
        errors.append(f"{label}: invalid request count")
        return errors
    expected_total = requests * len(EXPECTED_SCENARIOS)
    if any(type(report.get(key)) is not int or report[key] != value for key, value in (
        ("expected_concurrent_requests", expected_total),
        ("completed_concurrent_requests", expected_total),
        ("missing_concurrent_requests", 0),
    )):
        errors.append(f"{label}: incorrect total request count")
    workload = report.get("mixed_workload")
    if not isinstance(workload, dict):
        errors.append(f"{label}: malformed mixed write workload")
        workload = {}
    expected_writes = requests // 3
    if expected_writes < 1 or any(workload.get(key) != expected_writes for key in (
        "expected_write_batches", "completed_write_batches", "successful_write_batches"
    )) or workload.get("committed_writes_in_successful_batches") != 2 * expected_writes:
        errors.append(f"{label}: incomplete mixed write workload")
    batches = workload.get("batches", [])
    if not isinstance(batches, list) or len(batches) != expected_writes or any(
        not isinstance(batch, dict) or batch.get("success") is not True
        or type(batch.get("committed_writes")) is not int or batch["committed_writes"] != 2
        for batch in batches
    ):
        errors.append(f"{label}: invalid individual write evidence")
    for group, expected in (("first_pass", 1), ("concurrent", requests)):
        samples = report.get(group)
        if not isinstance(samples, dict):
            errors.append(f"{label}: malformed {group} scenario collection")
            continue
        if set(samples) != EXPECTED_SCENARIOS:
            errors.append(f"{label}: {group} scenario coverage mismatch")
        for name, row in samples.items():
            if not isinstance(row, dict):
                errors.append(f"{label}: {group}/{name} malformed HTTP row")
                continue
            if (type(row.get("errors")) is not int or row["errors"] != 0
                    or type(row.get("requests")) is not int or row["requests"] != expected
                    or row.get("status_counts") != {"200": expected}):
                errors.append(f"{label}: {group}/{name} invalid HTTP evidence")
            if (type(row.get("wire_body_bytes_min")) is not int or row["wire_body_bytes_min"] <= 0):
                errors.append(f"{label}: {group}/{name} missing nonempty response evidence")
            if group == "concurrent" and (not _finite(row.get("p95_ms")) or not _finite(row.get("ttfb_p95_ms"))):
                errors.append(f"{label}: {group}/{name} invalid latency metric")
    return errors


def _complete_row(row, expected_requests):
    return (
        isinstance(row, dict)
        and row.get("requests") == expected_requests
        and row.get("errors") == 0
        and row.get("status_counts") == {"200": expected_requests}
        and _finite(row.get("p95_ms"))
        and _finite(row.get("ttfb_p95_ms"))
    )


def _controlled_attestation_errors(evidence, baseline_revision, candidate_revision, tier):
    errors = []
    if not isinstance(evidence, dict) or not evidence:
        return ["Missing or malformed controlled-hardware certification evidence"]
    if evidence.get("policy_version") != POLICY["POLICY_VERSION"]:
        errors.append("Controlled certification policy version does not match the reviewed policy")
    if evidence.get("runner_class") not in POLICY["CONTROLLED_RUNNER_CLASSES"]:
        errors.append("Controlled certification requires an explicit controlled runner class; arbitrary or hosted runners are unverified")
    if evidence.get("hosted_runner") is not False:
        errors.append("Controlled certification requires explicit hosted_runner=false attestation")
    if not POLICY["valid_controlled_runner"](evidence.get("runner_class"), evidence.get("github_actions"), evidence.get("runner_environment"), evidence.get("runner_name")):
        errors.append("Controlled certification runner identity is inconsistent")
    if not POLICY["complete_metadata"](evidence.get("hardware"), POLICY["CONTROLLED_HARDWARE_KEYS"]):
        errors.append("Controlled certification requires complete recorded hardware metadata")
    if not POLICY["complete_metadata"](evidence.get("runtime"), POLICY["CONTROLLED_RUNTIME_KEYS"]):
        errors.append("Controlled certification requires complete recorded runtime metadata")
    repetitions = evidence.get("repetitions")
    completed_repetitions = evidence.get("repetitions_completed")
    if type(repetitions) is not int or repetitions < POLICY["CONTROLLED_MIN_REPETITIONS"]:
        errors.append(f"Controlled certification requires at least {POLICY['CONTROLLED_MIN_REPETITIONS']} repetitions")
    elif type(completed_repetitions) is not int or completed_repetitions != repetitions:
        errors.append("Controlled certification repetitions did not complete")
    if evidence.get("baseline_revision") != baseline_revision:
        errors.append("Controlled certification baseline revision mismatch")
    if evidence.get("candidate_revision") != candidate_revision:
        errors.append("Controlled certification candidate revision mismatch")
    if evidence.get("tier") != tier or tier not in POLICY["RELEASE_TIERS"]:
        errors.append("Controlled certification requires an exact release tier")
    summaries = evidence.get("repetition_summaries")
    if not isinstance(summaries, list) or len(summaries) != repetitions:
        errors.append("Controlled certification requires one hash-bound strict summary per completed repetition")
    else:
        for index, summary in enumerate(summaries, start=1):
            if (not isinstance(summary, dict) or summary.get("index") != index
                    or not isinstance(summary.get("latency_comparison_sha256"), str)
                    or len(summary["latency_comparison_sha256"]) != 64
                    or any(character not in "0123456789abcdef" for character in summary["latency_comparison_sha256"])
                    or summary.get("release_evidence_valid") is not True
                    or summary.get("candidate_evidence_valid") is not True
                    or summary.get("dependency_provenance_valid") is not True
                    or summary.get("semantic_parity_valid") is not True
                    or summary.get("comparator_status") != "complete"
                    or summary.get("comparison_scope") != "complete"
                    or summary.get("full_parity") is not True
                    or summary.get("objectives_status") != "within_target"
                    or summary.get("objective_misses") != []
                    or summary.get("material_regressions") != []):
                errors.append(f"Controlled certification repetition {index} strict summary is missing or failed")
    return errors


def _strict_repetition(result, evidence):
    return (
        isinstance(result, dict)
        and result.get("policy_version") == POLICY["POLICY_VERSION"]
        and all(result.get(field) is True for field in (
            "release_evidence_valid", "candidate_evidence_valid", "candidate_release_evidence_valid",
            "candidate_semantic_evidence_valid", "baseline_evidence_valid", "baseline_semantic_evidence_valid",
            "dependency_provenance_valid", "semantic_parity_valid", "process_evidence_valid",
            "schedule_evidence_valid", "candidate_telemetry_valid", "baseline_content_valid",
            "comparator_evidence_valid", "http_and_mixed_write_evidence_valid", "full_parity",
        ))
        and result.get("semantic_parity_scope") == "complete"
        and result.get("comparator_status") == "complete"
        and result.get("comparison_scope") == "complete"
        and result.get("objectives_status") == "within_target"
        and all(result.get(field) == [] for field in ("objective_misses", "material_regressions", "errors", "diagnostic_errors"))
        and all(result.get(field) == evidence.get(field) for field in ("baseline_revision", "candidate_revision", "tier"))
    )


def _recompute_controlled_repetition(root, expected, expected_fixture):
    load = lambda name: SCHEDULE_EVIDENCE["load_evidence"](root / name)
    baseline = load("baseline-http.json")
    candidate = load("candidate-http.json")
    fixture = load("fixture.json")
    diagnostics = _plan_diagnostics(root)
    if not fixture or fixture != expected_fixture:
        diagnostics.append("Controlled repetition fixture does not match the exact seeded fixture")
    semantic = SCHEDULE_EVIDENCE["compare_semantics"](
        load("baseline-schedule-parity.json"), load("candidate-schedule-parity.json"),
        expected.get("baseline_revision"), expected.get("candidate_revision"),
    )
    if semantic != load("schedule-parity.json"):
        diagnostics.append("Controlled repetition semantic evidence does not match raw captures")
    baseline_content = SCHEDULE_EVIDENCE["verify_rendered_http"](baseline, (POLICY["RELEASE_REQUESTS_PER_CASE"] + 1) * POLICY["SCHEDULE_CASE_COUNT"])
    candidate_content = SCHEDULE_EVIDENCE["verify_rendered_http"](candidate, (POLICY["RELEASE_REQUESTS_PER_CASE"] + 1) * POLICY["SCHEDULE_CASE_COUNT"])
    telemetry = SCHEDULE_EVIDENCE["verify_http"](
        _load_log(root / "candidate-server.log").splitlines(),
        (POLICY["RELEASE_REQUESTS_PER_CASE"] + 1) * POLICY["SCHEDULE_CASE_COUNT"],
    )
    for name, actual in (("baseline-schedule-content.json", baseline_content),
                         ("candidate-schedule-content.json", candidate_content),
                         ("candidate-schedule-telemetry.json", telemetry)):
        if actual != load(name):
            diagnostics.append(f"Controlled repetition {name} does not match raw evidence")
    return compare_reports(
        baseline, candidate, candidate_content, baseline_content, candidate_telemetry=telemetry,
        semantic_parity=semantic, provenance=load("dependency-provenance.json"),
        baseline_logs={"server": _load_log(root / "baseline-server.log"), "postgres": _load_log(root / "baseline-postgres.log")},
        process_results=load("result.json"), diagnostic_errors=diagnostics,
        expected=expected, expected_fixture=expected_fixture,
    )


def _controlled_repetition_file_errors(root, evidence, expected=None, expected_fixture=None):
    if not isinstance(root, pathlib.Path) or not root.is_dir():
        return ["Controlled certification requires raw repetition files"]
    if not isinstance(expected, dict) or not expected_fixture:
        return ["Controlled certification requires exact dependency and fixture expectations"]
    errors = []
    summaries = evidence.get("repetition_summaries") if isinstance(evidence, dict) else None
    if not isinstance(summaries, list):
        return ["Controlled certification repetition files are missing"]
    observed = {"latency-comparison.json": set(), "baseline-http.json": set(), "candidate-http.json": set()}
    for summary in summaries:
        if not isinstance(summary, dict) or type(summary.get("index")) is not int:
            continue
        folder = root / "repetitions" / str(summary["index"])
        index = summary["index"]
        hashes = {}
        for name, previous in observed.items():
            digest = _sha256(folder / name)
            if digest is None:
                errors.append(f"Controlled certification repetition {index} missing {name}")
            elif digest in previous:
                errors.append(f"Controlled certification repetition {index} duplicates {name}")
            else:
                previous.add(digest)
            hashes[name] = digest
        if hashes["latency-comparison.json"] != summary.get("latency_comparison_sha256"):
            errors.append(f"Controlled certification repetition {index} evidence hash mismatch")
            continue
        repeat = SCHEDULE_EVIDENCE["load_evidence"](folder / "latency-comparison.json")
        if not _strict_repetition(repeat, evidence):
            errors.append(f"Controlled certification repetition {index} strict evidence failed")
            continue
        recomputed = _recompute_controlled_repetition(folder, expected, expected_fixture)
        if not _strict_repetition(recomputed, evidence) or repeat != recomputed:
            errors.append(f"Controlled certification repetition {index} raw evidence replay failed")
    return errors


def _controlled_strict_errors(comparison_scope, objective_misses, material_regressions,
                              semantic_full_parity, release_evidence_valid):
    errors = []
    if comparison_scope != "complete":
        errors.append("Controlled certification requires a complete matched comparator")
    if objective_misses:
        errors.append("Controlled certification missed existing performance objectives")
    if material_regressions:
        errors.append("Controlled certification detected material regressions")
    if not semantic_full_parity:
        errors.append("Controlled certification requires complete semantic parity evidence")
    if not release_evidence_valid:
        errors.append("Controlled certification requires valid candidate, comparator and semantic release evidence")
    return errors


def compare_reports(baseline, candidate, candidate_content=None, baseline_content=None, *,
                    candidate_telemetry=None, semantic_parity=None, provenance=None,
                    baseline_logs=None, process_results=None, diagnostic_errors=(),
                    expected=None, expected_fixture=None, controlled=False,
                    controlled_evidence=None, controlled_repetition_root=None):
    errors = []
    candidate_errors = []
    baseline_errors = []
    diagnostic_errors = list(diagnostic_errors or [])

    expected = expected if isinstance(expected, dict) else {}
    provenance = provenance if isinstance(provenance, dict) else {}
    baseline = baseline if isinstance(baseline, dict) else {}
    candidate = candidate if isinstance(candidate, dict) else {}
    baseline_logs = baseline_logs if isinstance(baseline_logs, dict) else {}

    expected_baseline_revision = expected.get("baseline_revision") or provenance.get("baseline_application_revision")
    expected_candidate_revision = expected.get("candidate_revision") or provenance.get("candidate_application_revision")
    expected_comparison_kind = expected.get("comparison_kind", "normalized")

    provenance_errors = SCHEDULE_EVIDENCE["verify_provenance"](
        provenance,
        baseline_revision=expected_baseline_revision,
        candidate_revision=expected_candidate_revision,
        expected_comparison_kind=expected_comparison_kind,
        expected_commerce_revision=expected.get("commerce_revision"),
        expected_lock_sha256=expected.get("composer_lock_sha256"),
        expected_package_lock_sha256=expected.get("package_lock_sha256"),
        expected_migrations_sha256=expected.get("migrations_sha256"),
    )
    provenance_valid = not provenance_errors

    candidate_errors.extend(_report_metadata_errors(candidate, "candidate"))
    baseline_errors.extend(_report_metadata_errors(baseline, "baseline"))
    candidate_header_valid = not candidate_errors
    baseline_header_valid = not baseline_errors

    if expected_candidate_revision is not None and candidate.get("revision") != expected_candidate_revision:
        candidate_errors.append("candidate: revision does not match exact dependency provenance")
    if expected_baseline_revision is not None and baseline_header_valid and baseline.get("revision") != expected_baseline_revision:
        baseline_errors.append("baseline: revision does not match exact dependency provenance")

    if isinstance(expected_fixture, dict) and expected_fixture:
        if candidate_header_valid and candidate.get("fixture_report") != expected_fixture:
            candidate_errors.append("candidate: fixture report does not match the exact seeded fixture")
        if baseline_header_valid and baseline.get("fixture_report") != expected_fixture:
            baseline_errors.append("baseline: fixture report does not match the exact seeded fixture")

    metadata_mismatch_errors = []
    if baseline_header_valid and candidate_header_valid:
        for field in METADATA_FIELDS:
            if baseline.get(field) != candidate.get(field):
                metadata_mismatch_errors.append(f"Unmatched {field}")
        if metadata_mismatch_errors:
            baseline_errors.extend(metadata_mismatch_errors)

    schedule_evidence_valid = False
    candidate_telemetry_valid = False
    if candidate_header_valid:
        candidate_errors.extend(_complete_trial_errors(candidate, "candidate"))
        candidate_requests = candidate.get("requests_per_case")
        candidate_expected = (candidate_requests + 1) * POLICY["SCHEDULE_CASE_COUNT"] if type(candidate_requests) is int else 0
        schedule_evidence_valid = SCHEDULE_EVIDENCE["valid_schedule_content"](candidate_content or {}, candidate_expected)
        if not schedule_evidence_valid:
            candidate_errors.append("candidate: missing or invalid populated schedule content evidence")
        candidate_telemetry_valid = SCHEDULE_EVIDENCE["valid_schedule_telemetry"](candidate_telemetry or {}, candidate_expected)
        if not candidate_telemetry_valid:
            candidate_errors.append("candidate: missing or invalid schedule telemetry evidence")

    baseline_content_valid = False
    baseline_complete = False
    baseline_evidence_valid = False
    comparator_status = "invalid"
    comparator_evidence_valid = False
    comparator_failure = None

    if baseline_header_valid and not metadata_mismatch_errors:
        if baseline.get("complete") is True:
            baseline_complete = True
            baseline_errors.extend(_complete_trial_errors(baseline, "baseline"))
            baseline_requests = baseline.get("requests_per_case")
            baseline_expected = (baseline_requests + 1) * POLICY["SCHEDULE_CASE_COUNT"] if type(baseline_requests) is int else 0
            baseline_content_valid = SCHEDULE_EVIDENCE["valid_schedule_content"](baseline_content or {}, baseline_expected)
            if not baseline_content_valid:
                baseline_errors.append("baseline: missing or invalid populated schedule content evidence")
            if not baseline_errors:
                baseline_evidence_valid = True
                comparator_status = "complete"
                comparator_evidence_valid = True
        elif baseline.get("complete") is False:
            classification = SCHEDULE_EVIDENCE["classify_workload_timeout"](
                baseline,
                baseline_logs.get("server", ""),
                baseline_logs.get("postgres", ""),
            )
            comparator_failure = classification
            if classification["eligible"]:
                baseline_evidence_valid = True
                comparator_status = "unavailable_workload_timeout"
                comparator_evidence_valid = True
            else:
                baseline_errors.extend(f"baseline: {error}" for error in classification["errors"])

    process_valid = False
    process_schema_valid = (
        isinstance(process_results, dict)
        and bool(process_results)
        and all(key in process_results for key in PROCESS_RESULT_KEYS)
        and all(type(process_results.get(key)) is int for key in PROCESS_RESULT_KEYS)
    )
    if process_schema_valid:
        process_valid = True
        for key in ("candidate_exit", "candidate_workload_exit", "candidate_checks_exit", "candidate_semantic_capture_exit"):
            if process_results[key] != 0:
                candidate_errors.append(f"candidate: non-zero process result {key}={process_results[key]}")
        if process_results["parity_exit"] != 0:
            errors.append("semantic parity verifier reported non-zero exit")
        if process_results["diagnostics_exit"] != 0:
            errors.append("execution plan diagnostics failed")
        if process_results["baseline_checks_exit"] != 0:
            baseline_errors.append("baseline: infrastructure checks failed during the comparator trial")
            baseline_evidence_valid = False
            comparator_status = "invalid"
            comparator_evidence_valid = False
        if process_results["baseline_semantic_capture_exit"] not in (0, 1):
            baseline_errors.append("baseline: semantic capture process did not complete")
            baseline_evidence_valid = False
        if comparator_status == "complete":
            if any(process_results[key] != 0 for key in ("baseline_exit", "baseline_workload_exit", "baseline_content_exit")):
                baseline_errors.append("baseline: complete report has non-zero benchmark process result")
                baseline_evidence_valid = False
                comparator_status = "invalid"
                comparator_evidence_valid = False
        elif comparator_status == "unavailable_workload_timeout":
            if process_results["baseline_workload_exit"] != 1 or process_results["baseline_exit"] == 0:
                baseline_errors.append("baseline: incomplete timeout report has inconsistent benchmark process result")
                baseline_evidence_valid = False
                comparator_status = "invalid"
                comparator_evidence_valid = False
        if comparator_status == "unavailable_workload_timeout" and process_results["baseline_checks_exit"] != 0:
            baseline_evidence_valid = False
            comparator_status = "invalid"
            comparator_evidence_valid = False
        if comparator_status == "complete" and baseline_errors:
            baseline_evidence_valid = False
            comparator_status = "invalid"
            comparator_evidence_valid = False
    else:
        candidate_errors.append("Missing or malformed benchmark process result")
        baseline_errors.append("baseline: missing or malformed benchmark process result")
        baseline_evidence_valid = False
        comparator_status = "invalid"
        comparator_evidence_valid = False

    baseline_errors = list(dict.fromkeys(baseline_errors))
    if baseline_errors:
        baseline_evidence_valid = False
        comparator_status = "invalid"
        comparator_evidence_valid = False

    semantic_errors = []
    candidate_semantic_valid = False
    baseline_semantic_valid = False
    semantic_parity_valid = False
    semantic_full_parity = False
    semantic_scope = "invalid"
    if not isinstance(semantic_parity, dict) or not semantic_parity:
        semantic_errors.append("Missing or malformed semantic parity evidence")
    else:
        semantic_scope = semantic_parity.get("comparison_scope", "invalid")
        verified_cases = semantic_parity.get("candidate_verified_cases")
        candidate_semantic_valid = (
            semantic_parity.get("candidate_semantic_evidence_valid") is True
            and isinstance(verified_cases, list)
            and set(verified_cases) == SCHEDULE_SCENARIOS
        )
        baseline_semantic_valid = semantic_parity.get("baseline_semantic_evidence_valid") is True
        semantic_parity_valid = (
            semantic_parity.get("semantic_parity_valid") is True
            and semantic_parity.get("accepted") is True
            and candidate_semantic_valid
            and baseline_semantic_valid
            and semantic_parity.get("mismatches") == []
            and semantic_parity.get("errors") == []
            and semantic_scope in ("complete", "candidate_oracle_plus_valid_baseline_cases")
        )
        semantic_full_parity = semantic_parity_valid and semantic_scope == "complete"
        if not semantic_parity_valid:
            semantic_errors.extend(semantic_parity.get("errors") or ["Semantic parity evidence is invalid"])

    candidate_trial_valid = not candidate_errors and schedule_evidence_valid and candidate_telemetry_valid
    candidate_release_evidence_valid = (
        candidate_trial_valid
        and candidate_semantic_valid
        and provenance_valid
        and not diagnostic_errors
        and not provenance_errors
    )
    release_evidence_valid = (
        candidate_trial_valid
        and semantic_parity_valid
        and provenance_valid
        and baseline_evidence_valid
        and comparator_evidence_valid
        and not metadata_mismatch_errors
        and not errors
        and not diagnostic_errors
        and not provenance_errors
    )
    errors.extend(candidate_errors)
    errors.extend(baseline_errors)
    errors.extend(provenance_errors)
    errors.extend(semantic_errors)
    errors.extend(diagnostic_errors)
    errors = list(dict.fromkeys(errors))

    candidate_requests = candidate.get("requests_per_case") if type(candidate.get("requests_per_case")) is int else 0
    candidate_metrics_valid = candidate_trial_valid
    candidate_concurrent = candidate.get("concurrent") if isinstance(candidate.get("concurrent"), dict) else {}
    baseline_concurrent = baseline.get("concurrent") if isinstance(baseline.get("concurrent"), dict) else {}

    rows = {}
    material_regressions = []
    objective_misses = []
    objective_miss_details = []
    not_comparable = []
    compared_metric_count = 0

    for name in sorted(EXPECTED_SCENARIOS):
        row = {}
        candidate_row = candidate_concurrent.get(name)
        for metric in ("p95_ms", "ttfb_p95_ms"):
            candidate_value = candidate_row.get(metric) if candidate_metrics_valid and isinstance(candidate_row, dict) else None
            if not _finite(candidate_value):
                candidate_value = None
            baseline_value = None
            comparable = False
            reason = None
            if not candidate_metrics_valid or candidate_value is None:
                reason = "candidate_invalid"
            elif comparator_status == "complete":
                base_row = baseline_concurrent.get(name)
                if _complete_row(base_row, candidate_requests) and _finite(base_row.get(metric)):
                    baseline_value = base_row[metric]
                    comparable = True
                else:
                    reason = "baseline_metric_invalid"
            elif comparator_status == "unavailable_workload_timeout":
                base_row = baseline_concurrent.get(name)
                if _complete_row(base_row, candidate_requests) and _finite(base_row.get(metric)):
                    baseline_value = base_row[metric]
                    comparable = True
                else:
                    reason = "baseline_unavailable_workload_timeout"
            else:
                reason = "baseline_invalid"
            if comparable and baseline_value is not None and candidate_value is not None:
                compared_metric_count += 1
                delta = round(candidate_value - baseline_value, 3)
                row[metric] = {
                    "baseline": baseline_value,
                    "candidate": candidate_value,
                    "delta_ms": delta,
                    "comparable": True,
                }
                if POLICY["materially_regressed"](baseline_value, candidate_value):
                    material_regressions.append(f"{name}/{metric}")
            else:
                row[metric] = {
                    "candidate": candidate_value,
                    "comparable": False,
                    "reason": reason or "not_comparable",
                }
                not_comparable.append({"scenario": name, "metric": metric, "reason": reason or "not_comparable"})
            limit = POLICY["MIXED_HTTP_LIMIT_MS"] if metric == "p95_ms" else POLICY["MIXED_TTFB_LIMIT_MS"]
            if candidate_metrics_valid and candidate_value is not None and candidate_value > limit:
                miss = f"{name}/{metric}"
                objective_misses.append(miss)
                objective_miss_details.append({
                    "scenario": name,
                    "metric": metric,
                    "candidate_ms": candidate_value,
                    "limit_ms": limit,
                })
        if row.get("p95_ms", {}).get("comparable") and row.get("ttfb_p95_ms", {}).get("comparable"):
            row["faster"] = row["p95_ms"]["candidate"] < row["p95_ms"]["baseline"]
        rows[name] = row

    if not candidate_trial_valid or not baseline_evidence_valid:
        comparison_scope = "invalid"
    elif comparator_status == "complete":
        comparison_scope = "complete"
    elif compared_metric_count > 0:
        comparison_scope = "matched_cases_only"
    else:
        comparison_scope = "not_comparable"

    full_parity = comparison_scope == "complete" and semantic_full_parity
    objectives_status = "invalid_candidate" if not candidate_trial_valid else ("missed" if objective_misses else "within_target")
    if compared_metric_count == 0 or not candidate_metrics_valid or comparator_status not in ("complete", "unavailable_workload_timeout"):
        material_regressions = None
        absolute_budget_misses = objective_misses if candidate_trial_valid else None
    else:
        absolute_budget_misses = objective_misses

    if candidate.get("tier") in POLICY["RELEASE_TIERS"] and material_regressions:
        release_evidence_valid = False
        errors.append("Material performance regression in valid matched scenarios: " + ", ".join(material_regressions))

    if controlled is True:
        attestation_errors = _controlled_attestation_errors(
            controlled_evidence,
            expected_baseline_revision,
            expected_candidate_revision,
            candidate.get("tier"),
        )
        if not attestation_errors:
            attestation_errors = _controlled_repetition_file_errors(controlled_repetition_root, controlled_evidence, expected, expected_fixture)
        if attestation_errors:
            controlled_certification = {
                "performed": False,
                "status": "unverified",
                "accepted": False,
                "errors": attestation_errors,
                "requirements": POLICY["CONTROLLED_REQUIREMENTS"],
                "reason": "Controlled-hardware certification evidence is missing or does not establish an explicitly controlled runner.",
                "evidence": controlled_evidence if isinstance(controlled_evidence, dict) else None,
            }
        else:
            strict_errors = _controlled_strict_errors(
                comparison_scope,
                objective_misses if candidate_trial_valid else ["candidate_invalid"],
                material_regressions or [],
                semantic_full_parity,
                release_evidence_valid,
            )
            controlled_certification = {
                "performed": True,
                "status": "certified" if not strict_errors else "failed",
                "accepted": not strict_errors,
                "errors": strict_errors,
                "requirements": POLICY["CONTROLLED_REQUIREMENTS"],
                "evidence": controlled_evidence if isinstance(controlled_evidence, dict) else None,
            }
    else:
        controlled_certification = {
            "performed": False,
            "status": "unverified",
            "accepted": False,
            "errors": [],
            "reason": "Controlled-hardware performance certification was not performed; hosted CI reports objectives only.",
            "requirements": POLICY["CONTROLLED_REQUIREMENTS"],
        }

    return {
        "policy_version": POLICY["POLICY_VERSION"],
        "tier": candidate.get("tier"),
        "release_tier": candidate.get("tier") in POLICY["RELEASE_TIERS"],
        "baseline_revision": baseline.get("revision"),
        "candidate_revision": candidate.get("revision"),
        "dependency_provenance_valid": provenance_valid,
        "process_evidence_valid": process_valid,
        "candidate_evidence_valid": candidate_trial_valid,
        "candidate_release_evidence_valid": candidate_release_evidence_valid,
        "candidate_semantic_evidence_valid": candidate_semantic_valid,
        "baseline_evidence_valid": baseline_evidence_valid,
        "baseline_semantic_evidence_valid": baseline_semantic_valid,
        "semantic_parity_valid": semantic_parity_valid,
        "semantic_parity_scope": semantic_scope,
        "semantic_parity": semantic_parity if isinstance(semantic_parity, dict) else None,
        "schedule_evidence_valid": schedule_evidence_valid,
        "candidate_telemetry_valid": candidate_telemetry_valid,
        "baseline_content_valid": baseline_content_valid,
        "http_and_mixed_write_evidence_valid": candidate_trial_valid,
        "comparator_status": comparator_status,
        "comparator_evidence_valid": comparator_evidence_valid,
        "comparator_failure": comparator_failure,
        "comparison_scope": comparison_scope,
        "full_parity": full_parity,
        "release_evidence_valid": release_evidence_valid,
        "objectives_status": objectives_status,
        "objective_misses": objective_misses if candidate_trial_valid else None,
        "objective_miss_details": objective_miss_details if candidate_trial_valid else None,
        "absolute_budget_misses": absolute_budget_misses,
        "material_regressions": material_regressions,
        "not_comparable": not_comparable,
        "scenarios": rows,
        "mixed_budgets_ms": {"p95_ms": POLICY["MIXED_HTTP_LIMIT_MS"], "ttfb_p95_ms": POLICY["MIXED_TTFB_LIMIT_MS"]},
        "controlled_certification": controlled_certification,
        "errors": errors,
        "diagnostic_errors": diagnostic_errors,
        "limitations": [
            "Mixed HTTP workload release evidence is separate from performance objectives on variable GitHub-hosted runners.",
            "First pass is not a cold distribution; concurrent samples include invalidations.",
            "Material regression: increase strictly greater than max(50ms, 20% of baseline) on either p95 metric; all deltas retained.",
            "Unavailable comparator metrics are explicitly not comparable; no speedup or full parity is claimed.",
            "Baseline and Growth are release tiers; Scale and Stress characterize capacity, not identical-hardware release gates.",
            "Controlled hardware performance certification is unverified unless recorded separately with explicit hardware, runtime and repetitions.",
        ],
    }


def _sha256(path):
    try:
        return hashlib.sha256(pathlib.Path(path).read_bytes()).hexdigest()
    except OSError:
        return None


def _migrations_sha256(root):
    root_path = pathlib.Path(root).resolve()
    directory = root_path / "database" / "migrations"
    try:
        files = sorted(path for path in directory.rglob("*") if path.is_file())
    except OSError:
        return None
    if not files:
        return None
    digest = hashlib.sha256()
    for path in files:
        digest.update(path.relative_to(root_path).as_posix().encode())
        digest.update(b"\0")
        digest.update(path.read_bytes())
        digest.update(b"\0")
    return digest.hexdigest()


def _plan_diagnostics(root):
    errors = []
    required_diagnostics = os.environ.get("DISCOVERY_DIAGNOSTICS") == "true"
    scenarios_path = root / "scenarios.tsv"
    expected = set()
    try:
        for line in scenarios_path.read_text(encoding="utf-8").splitlines():
            if line.strip():
                expected.add(line.split("\t", 1)[0])
    except OSError:
        expected = set()
    for label in ("baseline", "candidate"):
        plan_dir = root / f"{label}-plans"
        if required_diagnostics:
            if not expected:
                errors.append(f"{label}: missing scenario manifest for required plan diagnostics")
            for scenario in sorted(expected):
                if not (plan_dir / f"{scenario}.json").is_file():
                    errors.append(f"{label}/{scenario}.json: missing required execution-plan evidence")
        for file in sorted(plan_dir.glob("*.json")) if plan_dir.is_dir() else []:
            plan = SCHEDULE_EVIDENCE["load_evidence"](file)
            try:
                if (plan.get("scenario") != file.stem
                        or plan.get("http_status") != 200
                        or not _finite(plan.get("elapsed_ms"))
                        or not _finite(plan.get("query_time_ms"))
                        or type(plan.get("query_count")) is not int or plan["query_count"] < 0
                        or type(plan.get("peak_php_bytes")) is not int or plan["peak_php_bytes"] < 0
                        or not isinstance(plan.get("plans"), list)
                        or not plan["plans"]
                        or any(not isinstance(entry, dict) for entry in plan["plans"])
                        or not isinstance(plan.get("uncompleted_queries", []), list)):
                    raise ValueError("Malformed execution plan")
            except (TypeError, ValueError) as error:
                errors.append(f"{label}/{file.name}: {error}")
    return errors


def _resolved_commerce_revision():
    commerce_revision = os.environ.get("COMMERCE_REVISION")
    if commerce_revision and SCHEDULE_EVIDENCE["HEX_40"].match(commerce_revision):
        return commerce_revision
    commerce = pathlib.Path(__file__).resolve().parent.parent.parent / "commerce"
    try:
        commerce_revision = subprocess.check_output(
            ["git", "-C", str(commerce), "rev-parse", "HEAD"], text=True, stderr=subprocess.DEVNULL
        ).strip()
    except (OSError, subprocess.CalledProcessError):
        return None
    return commerce_revision if SCHEDULE_EVIDENCE["HEX_40"].match(commerce_revision) else None


def _source_expectations(baseline_revision, candidate_revision):
    commerce_revision = _resolved_commerce_revision()
    return {
        "baseline_revision": baseline_revision,
        "candidate_revision": candidate_revision,
        "comparison_kind": "normalized",
        "commerce_revision": commerce_revision,
        "composer_lock_sha256": _sha256(pathlib.Path("composer.lock")),
        "package_lock_sha256": _sha256(pathlib.Path("package-lock.json")),
        "migrations_sha256": _migrations_sha256(pathlib.Path(".")),
    }


def main():
    root = pathlib.Path(sys.argv[1])
    if not root.is_dir():
        print("No benchmark directory was created.")
        return 1

    print("Discovery benchmark evidence (release evidence is classified separately from performance objectives):", flush=True)
    reports = {}
    for label in ("baseline", "candidate"):
        path = root / f"{label}-http.json"
        report = SCHEDULE_EVIDENCE["load_evidence"](path)
        reports[label] = report
        if not report:
            print(f"{label}: HTTP report missing or malformed", flush=True)
        else:
            print(f"{label}: {report.get('revision')} complete={report.get('complete')} "
                  f"samples={report.get('completed_concurrent_requests')}/{report.get('expected_concurrent_requests')}", flush=True)
            samples = report.get("concurrent")
            if isinstance(samples, dict):
                for scenario, row in sorted(samples.items()):
                    if not isinstance(row, dict):
                        continue
                    print(f"{label} {scenario}: requests={row.get('requests')} errors={row.get('errors')} "
                          f"p50_ms={row.get('p50_ms')} p95_ms={row.get('p95_ms')} p99_ms={row.get('p99_ms')} "
                          f"ttfb_p95_ms={row.get('ttfb_p95_ms')} statuses={json.dumps(row.get('status_counts'), sort_keys=True)}", flush=True)

    diagnostic_errors = _plan_diagnostics(root)
    provenance = SCHEDULE_EVIDENCE["load_evidence"](root / "dependency-provenance.json")
    process_results = SCHEDULE_EVIDENCE["load_evidence"](root / "result.json")
    if not process_results:
        diagnostic_errors.append("Missing or malformed benchmark process result")
    semantic_parity = SCHEDULE_EVIDENCE["load_evidence"](root / "schedule-parity.json")
    if not semantic_parity:
        diagnostic_errors.append("Missing or malformed semantic parity evidence")
    expected_fixture = SCHEDULE_EVIDENCE["load_evidence"](root / "fixture.json")
    if not expected_fixture:
        diagnostic_errors.append("Missing or malformed fixture report")

    baseline_revision = os.environ.get("BASELINE_REVISION") or provenance.get("baseline_application_revision")
    candidate_revision = os.environ.get("DISCOVERY_CANDIDATE_REVISION")
    if not candidate_revision:
        try:
            candidate_revision = subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip()
        except (OSError, subprocess.CalledProcessError):
            candidate_revision = provenance.get("candidate_application_revision")
    expected = _source_expectations(baseline_revision, candidate_revision)

    controlled_mode = os.environ.get("DISCOVERY_CONTROLLED_CERTIFICATION") == "true"
    controlled_evidence = SCHEDULE_EVIDENCE["load_evidence"](root / "controlled-evidence.json") if controlled_mode else None
    baseline_logs = {
        "server": _load_log(root / "baseline-server.log"),
        "postgres": _load_log(root / "baseline-postgres.log"),
    }
    result = compare_reports(
        reports["baseline"],
        reports["candidate"],
        SCHEDULE_EVIDENCE["load_evidence"](root / "candidate-schedule-content.json"),
        SCHEDULE_EVIDENCE["load_evidence"](root / "baseline-schedule-content.json"),
        candidate_telemetry=SCHEDULE_EVIDENCE["load_evidence"](root / "candidate-schedule-telemetry.json"),
        semantic_parity=semantic_parity,
        provenance=provenance,
        baseline_logs=baseline_logs,
        process_results=process_results,
        diagnostic_errors=diagnostic_errors,
        expected=expected,
        expected_fixture=expected_fixture if expected_fixture else None,
        controlled=controlled_mode,
        controlled_evidence=controlled_evidence,
        controlled_repetition_root=root,
    )
    result["diagnostic_errors"] = diagnostic_errors
    if diagnostic_errors:
        result["release_evidence_valid"] = False
        result["errors"] = list(dict.fromkeys([*result["errors"], *diagnostic_errors]))
    (root / "latency-comparison.json").write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
    print("Discovery release evidence: " + json.dumps({
        "release_evidence_valid": result["release_evidence_valid"],
        "candidate_release_evidence_valid": result["candidate_release_evidence_valid"],
        "candidate_evidence_valid": result["candidate_evidence_valid"],
        "candidate_semantic_evidence_valid": result["candidate_semantic_evidence_valid"],
        "baseline_semantic_evidence_valid": result["baseline_semantic_evidence_valid"],
        "semantic_parity_valid": result["semantic_parity_valid"],
        "comparator_status": result["comparator_status"],
        "comparison_scope": result["comparison_scope"],
        "full_parity": result["full_parity"],
        "objectives_status": result["objectives_status"],
        "objective_misses": result["objective_misses"],
        "material_regressions": result["material_regressions"],
        "controlled_certification": {
            "performed": result["controlled_certification"]["performed"],
            "status": result["controlled_certification"]["status"],
            "accepted": result["controlled_certification"]["accepted"],
        },
        "errors": result["errors"],
    }, sort_keys=True), flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
