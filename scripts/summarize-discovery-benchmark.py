#!/usr/bin/env python3
import json
import math
import pathlib
import runpy
import sys
from datetime import datetime


TIERS = runpy.run_path(str(pathlib.Path(__file__).with_name("benchmark-public-discovery.py")))["TIERS"]
SCHEDULE_EVIDENCE = runpy.run_path(str(pathlib.Path(__file__).with_name("verify-discovery-benchmark.py")))
POLICY = runpy.run_path(str(pathlib.Path(__file__).with_name("discovery-benchmark-policy.py")))

EXPECTED_SCENARIOS = set(POLICY["SCENARIO_KINDS"])


def compare_reports(baseline, candidate, schedule_content=None, baseline_content=None):
    errors = []
    rows = {}
    requests = candidate.get("requests_per_case")
    expected = (requests + 1) * POLICY["SCHEDULE_CASE_COUNT"] if type(requests) is int else 0
    schedule_valid = SCHEDULE_EVIDENCE["valid_schedule_content"](schedule_content or {}, expected)
    if not schedule_valid:
        errors.append("Missing or invalid populated schedule content evidence")
    baseline_requests = baseline.get("requests_per_case")
    baseline_expected = (baseline_requests + 1) * POLICY["SCHEDULE_CASE_COUNT"] if type(baseline_requests) is int else 0
    baseline_content_valid = SCHEDULE_EVIDENCE["valid_schedule_content"](baseline_content or {}, baseline_expected)
    if not baseline_content_valid:
        errors.append("Missing or invalid normalized comparator schedule content evidence")
    for field in ("tier", "fixture_report", "workers", "requests_per_case", "duration_limit_seconds", "request_timeout_seconds", "client_platform"):
        if field not in baseline or baseline.get(field) != candidate.get(field):
            errors.append(f"Unmatched {field}")
    candidate_error_start = len(errors)
    for label, report in (("baseline", baseline), ("candidate", candidate)):
        if label == "candidate":
            candidate_error_start = len(errors)
        tier = report.get("tier")
        fixture = report.get("fixture_report", {})
        if not isinstance(tier, str) or tier not in TIERS or not isinstance(fixture, dict) or fixture.get("counts") != TIERS[tier]:
            errors.append(f"{label}: invalid fixture tier counts")
        if not isinstance(fixture, dict) or not isinstance(fixture.get("environment"), dict) or not fixture["environment"]:
            errors.append(f"{label}: missing fixture environment")
        try:
            if datetime.fromisoformat(fixture["reference_clock"]).utcoffset() is None:
                raise ValueError("missing offset")
        except (KeyError, TypeError, ValueError):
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
        if report.get("complete") is not True:
            errors.append(f"{label}: incomplete trial")
        requests = report.get("requests_per_case")
        if type(requests) is not int or requests < 1:
            errors.append(f"{label}: invalid request count")
            continue
        expected_total = requests * len(EXPECTED_SCENARIOS)
        if any(type(report.get(key)) is not int or report[key] != value for key, value in (
            ("expected_concurrent_requests", expected_total),
            ("completed_concurrent_requests", expected_total),
            ("missing_concurrent_requests", 0),
        )):
            errors.append(f"{label}: incorrect total request count")
        workload = report.get("mixed_workload", {})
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
            samples = report.get(group, {})
            if set(samples) != EXPECTED_SCENARIOS:
                errors.append(f"{label}: {group} scenario coverage mismatch")
            for name, row in samples.items():
                if row.get("errors") != 0 or row.get("requests") != expected or row.get("status_counts") != {"200": expected}:
                    errors.append(f"{label}: {group}/{name} invalid HTTP evidence")
    candidate_valid = schedule_valid and len(errors) == candidate_error_start
    for name in sorted(EXPECTED_SCENARIOS):
        before = baseline.get("concurrent", {}).get(name, {})
        after = candidate.get("concurrent", {}).get(name, {})
        row = {}
        for metric in ("p95_ms", "ttfb_p95_ms"):
            old, new = before.get(metric), after.get(metric)
            old_valid = type(old) in (int, float) and math.isfinite(old) and old >= 0
            new_valid = type(new) in (int, float) and math.isfinite(new) and new >= 0
            if not new_valid:
                candidate_valid = False
            if not old_valid or not new_valid:
                errors.append(f"{name}: invalid {metric}")
                if new_valid:
                    row[metric] = {"candidate": new}
                continue
            row[metric] = {"baseline": old, "candidate": new, "delta_ms": round(new - old, 3)}
        rows[name] = row
    regressions = []
    misses = []
    if candidate_valid:
        for name, row in rows.items():
            for metric, values in row.items():
                limit = POLICY["MIXED_HTTP_LIMIT_MS"] if metric == "p95_ms" else POLICY["MIXED_TTFB_LIMIT_MS"]
                if values["candidate"] > limit:
                    misses.append(f"{name}/{metric}")
    if not errors:
        for name, row in rows.items():
            for metric, values in row.items():
                if POLICY["materially_regressed"](values["baseline"], values["candidate"]):
                    regressions.append(f"{name}/{metric}")
            row["faster"] = row["p95_ms"]["candidate"] < row["p95_ms"]["baseline"]
    return {
        "policy_version": POLICY["POLICY_VERSION"],
        "tier": candidate.get("tier"),
        "release_tier": candidate.get("tier") in POLICY["RELEASE_TIERS"],
        "baseline_revision": baseline.get("revision"),
        "candidate_revision": candidate.get("revision"),
        "schedule_evidence_valid": schedule_valid,
        "baseline_content_valid": baseline_content_valid,
        "candidate_evidence_valid": candidate_valid,
        "http_and_mixed_write_evidence_valid": not errors,
        "accepted": not errors and not regressions and not misses,
        "errors": errors,
        "material_regressions": regressions if not errors else None,
        "absolute_budget_misses": misses if candidate_valid else None,
        "mixed_budgets_ms": {"p95_ms": POLICY["MIXED_HTTP_LIMIT_MS"], "ttfb_p95_ms": POLICY["MIXED_TTFB_LIMIT_MS"]},
        "scenarios": rows,
        "limitations": [
            "Mixed HTTP workload acceptance only; not full product or architecture acceptance.",
            "First pass is not a cold distribution; concurrent samples include cache invalidations.",
            "Material regression: increase strictly greater than max(50ms, 20% of baseline) on either p95 metric; all deltas retained.",
            "Baseline and Growth are release tiers; Scale and Stress characterize capacity, not identical-hardware release gates.",
            "Controlled origin TTFB, actual browser performance, correctness and operational gates are independently required."
        ],
    }


def main():
    root = pathlib.Path(sys.argv[1])
    if not root.is_dir():
        print("No benchmark directory was created.")
        return 0

    print("Discovery benchmark evidence (partial trials are not acceptance):", flush=True)
    for label in ("baseline", "candidate"):
        path = root / f"{label}-http.json"
        if not path.is_file():
            print(f"{label}: HTTP report missing", flush=True)
            continue
        report = json.loads(path.read_text(encoding="utf-8"))
        print(f"{label}: {report['revision']} complete={report['complete']} "
              f"samples={report['completed_concurrent_requests']}/{report['expected_concurrent_requests']}", flush=True)
        for scenario, row in sorted(report["concurrent"].items()):
            print(f"{label} {scenario}: requests={row['requests']} errors={row['errors']} "
                  f"p50_ms={row['p50_ms']} p95_ms={row['p95_ms']} p99_ms={row['p99_ms']} "
                  f"ttfb_p95_ms={row['ttfb_p95_ms']} statuses={json.dumps(row['status_counts'], sort_keys=True)}", flush=True)
        for file in sorted((root / f"{label}-plans").glob("*.json")):
            plan = json.loads(file.read_text(encoding="utf-8"))
            if file.name.endswith(".planner-experiment.json"):
                if not isinstance(plan.get("scenario"), str) or not isinstance(plan.get("trials"), dict):
                    raise ValueError(f"Malformed planner experiment: {file.name}")
                for name, trial in sorted(plan["trials"].items()):
                    if not isinstance(trial, dict) or type(trial.get("matches_native")) is not bool or not isinstance(trial.get("runs_ms"), list):
                        raise ValueError(f"Malformed planner trial: {file.name}/{name}")
                    print(f"{label} planner experiment {plan['scenario']}/{name}: "
                          f"matches_native={trial['matches_native']} runs_ms={trial['runs_ms']} "
                          f"error={trial.get('error') is not None}", flush=True)
                continue
            print(f"{label} plan {plan['scenario']}: status={plan['http_status']} "
                  f"elapsed_ms={plan['elapsed_ms']:.3f} query_ms={plan['query_time_ms']:.3f} "
                  f"queries={plan['query_count']} peak_php_bytes={plan['peak_php_bytes']} "
                  f"plan_errors={sum('error' in entry for entry in plan['plans'])} "
                  f"uncompleted_queries={len(plan.get('uncompleted_queries', []))}", flush=True)
    baseline_path = root / "baseline-http.json"
    candidate_path = root / "candidate-http.json"
    if candidate_path.is_file():
        result = compare_reports(
            json.loads(baseline_path.read_text(encoding="utf-8")) if baseline_path.is_file() else {},
            json.loads(candidate_path.read_text(encoding="utf-8")),
            SCHEDULE_EVIDENCE["load_evidence"](root / "candidate-schedule-content.json"),
            SCHEDULE_EVIDENCE["load_evidence"](root / "baseline-schedule-content.json"),
        )
    else:
        result = {"candidate_evidence_valid": False, "http_and_mixed_write_evidence_valid": False,
                  "accepted": False, "absolute_budget_misses": None, "material_regressions": None,
                  "errors": ["Missing candidate HTTP evidence"]}
    (root / "latency-comparison.json").write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
    print("Mixed HTTP p95 comparison: " + json.dumps(result, sort_keys=True), flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
