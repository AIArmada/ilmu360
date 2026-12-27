import copy
from datetime import datetime, timezone
import http.client
import importlib.util
import json
import os
import pathlib
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import MagicMock, patch

spec = importlib.util.spec_from_file_location("benchmark", pathlib.Path(__file__).with_name("benchmark-public-discovery.py"))
benchmark = importlib.util.module_from_spec(spec)
spec.loader.exec_module(benchmark)
summary_spec = importlib.util.spec_from_file_location("summary", pathlib.Path(__file__).with_name("summarize-discovery-benchmark.py"))
summary = importlib.util.module_from_spec(summary_spec)
summary_spec.loader.exec_module(summary)
profile_spec = importlib.util.spec_from_file_location("profile", pathlib.Path(__file__).with_name("benchmark-discovery-cache-profile.py"))
profile = importlib.util.module_from_spec(profile_spec)
profile_spec.loader.exec_module(profile)
inventory_spec = importlib.util.spec_from_file_location("writer_inventory", pathlib.Path(__file__).with_name("inventory-discovery-writers.py"))
writer_inventory = importlib.util.module_from_spec(inventory_spec)
inventory_spec.loader.exec_module(writer_inventory)
telemetry_spec = importlib.util.spec_from_file_location("telemetry", pathlib.Path(__file__).with_name("verify-discovery-telemetry.py"))
telemetry = importlib.util.module_from_spec(telemetry_spec)
telemetry_spec.loader.exec_module(telemetry)
schedule_spec = importlib.util.spec_from_file_location("schedule_evidence", pathlib.Path(__file__).with_name("verify-discovery-benchmark.py"))
schedule_evidence = importlib.util.module_from_spec(schedule_spec)
schedule_spec.loader.exec_module(schedule_evidence)

BASE_REV = "a" * 40
CAND_REV = "b" * 40
COMMERCE_REV = "c" * 40
LOCK_HASH = "d" * 64
PACKAGE_HASH = "e" * 64
MIGRATION_HASH = "f" * 64
CLOCK = "2026-12-08T00:00:00+00:00"
STATEMENT_FIXTURES = {
    "rujukan-search": ("2026-12-16 13:00:05.828", 2183, 'select "references"."id" from "references" where "references"."title" ilike $1 and exists (select 1 from reference_contributors as reference_author_link)'),
    "rujukan-typo": ("2026-12-16 13:00:30.828", 2184, 'select "id" from "references" where word_similarity($1, lower("references"."title")) >= 0.25'),
    "majlis-nearby": ("2026-12-16 13:00:35.828", 2185, 'select count(*) from "events" inner join (select * from "addressables" as "nearby_addressables" where ST_DWithin(location, $1, $2)) as matches on true'),
}


def statement_timeout_log(scenario="majlis-nearby"):
    timestamp, pid, sql = STATEMENT_FIXTURES[scenario]
    prefix = f"{timestamp} UTC [{pid}]"
    return f"{prefix} ERROR:  canceling statement due to statement timeout\n{prefix} STATEMENT:  {sql}\n"


TIMEOUT_LOG = statement_timeout_log()
REFERENCE_TIMEOUT_LOGS = statement_timeout_log("rujukan-search") + statement_timeout_log("rujukan-typo")
UNSET = object()


def fixture(tier="baseline"):
    return {
        "tier": tier,
        "counts": benchmark.TIERS[tier],
        "environment": {"test": True},
        "reference_clock": CLOCK,
    }


def provenance(**overrides):
    data = {
        "comparison_kind": "normalized",
        "baseline_application_revision": BASE_REV,
        "candidate_application_revision": CAND_REV,
        "baseline_original_commerce_revision": COMMERCE_REV,
        "shared_commerce_revision": COMMERCE_REV,
        "baseline_adjustment": "none",
        "composer_lock_sha256": LOCK_HASH,
        "package_lock_sha256": PACKAGE_HASH,
        "candidate_migrations_sha256": MIGRATION_HASH,
        "baseline_migrations_sha256": MIGRATION_HASH,
        "shared_path_packages": {"aiarmada/filament-commerce-support": "packages/filament-commerce-support"},
    }
    data.update(overrides)
    return data


def comparison_expected(**overrides):
    data = {
        "baseline_revision": BASE_REV,
        "candidate_revision": CAND_REV,
        "comparison_kind": "normalized",
        "commerce_revision": COMMERCE_REV,
        "composer_lock_sha256": LOCK_HASH,
        "package_lock_sha256": PACKAGE_HASH,
        "migrations_sha256": MIGRATION_HASH,
    }
    data.update(overrides)
    return data


def process_results(**overrides):
    values = {key: 0 for key in summary.PROCESS_RESULT_KEYS}
    values.update(overrides)
    return values


def controlled_evidence_data(**overrides):
    evidence = {
        "policy_version": summary.POLICY["POLICY_VERSION"],
        "runner_class": "controlled_local",
        "hosted_runner": False,
        "github_actions": False,
        "runner_environment": None,
        "runner_name": None,
        "hardware": {key: "test" for key in summary.POLICY["CONTROLLED_HARDWARE_KEYS"]},
        "runtime": {key: "test" for key in summary.POLICY["CONTROLLED_RUNTIME_KEYS"]},
        "repetitions": 3,
        "repetitions_completed": 3,
        "baseline_revision": BASE_REV,
        "candidate_revision": CAND_REV,
        "tier": "baseline",
        "repetition_summaries": [
            {
                "index": index,
                "latency_comparison_sha256": f"{index}" * 64,
                "release_evidence_valid": True,
                "candidate_evidence_valid": True,
                "dependency_provenance_valid": True,
                "semantic_parity_valid": True,
                "comparator_status": "complete",
                "comparison_scope": "complete",
                "full_parity": True,
                "objectives_status": "within_target",
                "objective_misses": [],
                "material_regressions": [],
            }
            for index in range(1, 4)
        ],
    }
    evidence.update(overrides)
    if evidence["runner_class"] == "controlled_self_hosted":
        evidence.update(github_actions=True, runner_environment="self-hosted", runner_name="test-runner")
    return evidence


def schedule_content(expected=808):
    return {
        "accepted": True,
        "expected": expected,
        "observed": expected,
        "invalid": 0,
        "empty_or_incomplete": 0,
        "source": "rendered-occurrence-cards",
    }


def schedule_telemetry(expected=808):
    return {
        "accepted": True,
        "expected": expected,
        "observed": expected,
        "invalid": 0,
        "empty_or_incomplete": 0,
    }


def semantic_reports():
    row = {
        "event_id": "event",
        "occurrence_id": "occurrence",
        "title": "Title",
        "starts_at": "2026-12-09T00:00:00Z",
        "ends_at": None,
        "session_ids": [],
        "effective_venue_id": "venue",
        "effective_distance_km": None,
    }
    cases = {
        name: {
            "page": 2 if name == "majlis-page-2" else 1,
            "per_page": 12,
            "total": 24,
            "rows": [
                {
                    **row,
                    "occurrence_id": str(i),
                    "effective_distance_km": float(i) if name == "majlis-nearby" else None,
                }
                for i in range(12)
            ],
        }
        for name in schedule_evidence.SCHEDULE_SCENARIOS
    }
    baseline = {
        "revision": BASE_REV,
        "reference_clock": CLOCK,
        "errors": {},
        "error_types": {},
        "cases": copy.deepcopy(cases),
    }
    candidate = {
        "revision": CAND_REV,
        "reference_clock": CLOCK,
        "errors": {},
        "error_types": {},
        "cases": copy.deepcopy(cases),
        "nearby_native_distance_verified": True,
        "nearby_oracle": {
            "verified": True,
            "total": 24,
            "pages": 2,
            "verified_rows": 24,
            "ordered_occurrence_ids": [str(i) for i in range(24)],
        },
        "international_nearby_oracle": {
            "verified": True,
            "country_code": "SG",
            "rollback_verified": True,
            "moved_venue_addresses": 20,
            "cross_country_occurrences": 30,
            "total": 24,
            "pages": 2,
            "verified_rows": 24,
            "first_page_ms": 20.0,
        },
    }
    return baseline, candidate


def release_report(latency, revision, tier="baseline"):
    row = {
        "requests": 100,
        "errors": 0,
        "status_counts": {"200": 100},
        "p50_ms": latency,
        "p95_ms": latency,
        "p99_ms": latency,
        "ttfb_p95_ms": latency,
        "wire_body_bytes_min": 100,
    }
    first_pass = {
        name: {
            "requests": 1,
            "errors": 0,
            "status_counts": {"200": 1},
            "p50_ms": latency,
            "p95_ms": latency,
            "p99_ms": latency,
            "ttfb_p95_ms": latency,
            "wire_body_bytes_min": 100,
        }
        for name in summary.EXPECTED_SCENARIOS
    }
    batches = [{"success": True, "committed_writes": 2} for _ in range(33)]
    return {
        "revision": revision,
        "tier": tier,
        "fixture_report": fixture(tier),
        "workers": 4,
        "requests_per_case": 100,
        "duration_limit_seconds": 1500,
        "request_timeout_seconds": 30,
        "client_platform": "test",
        "complete": True,
        "expected_concurrent_requests": 2100,
        "completed_concurrent_requests": 2100,
        "missing_concurrent_requests": 0,
        "mixed_workload": {
            "expected_write_batches": 33,
            "completed_write_batches": 33,
            "successful_write_batches": 33,
            "committed_writes_in_successful_batches": 66,
            "batches": batches,
        },
        "first_pass": first_pass,
        "first_pass_failures": [],
        "comparator_timeouts": [],
        "comparator_concurrent_timeouts": [],
        "concurrent": {name: dict(row) for name in summary.EXPECTED_SCENARIOS},
    }


def write_controlled_repetitions(root, evidence, expected):
    root.mkdir(parents=True, exist_ok=True)
    current_fixture = fixture()
    (root / "fixture.json").write_text(json.dumps(current_fixture))
    baseline_semantic, candidate_semantic = semantic_reports()
    active_provenance = provenance(
        shared_commerce_revision=expected["commerce_revision"],
        baseline_original_commerce_revision=expected["commerce_revision"],
        composer_lock_sha256=expected["composer_lock_sha256"],
        package_lock_sha256=expected["package_lock_sha256"],
        candidate_migrations_sha256=expected["migrations_sha256"],
        baseline_migrations_sha256=expected["migrations_sha256"],
    )
    for index in range(1, 4):
        folder = root / "repetitions" / str(index)
        folder.mkdir(parents=True)
        baseline = release_report(100 + index, BASE_REV)
        candidate = release_report(90 + index, CAND_REV)
        for report in (baseline, candidate):
            for group in ("first_pass", "concurrent"):
                for name, row in report[group].items():
                    row["schedule_content"] = {"valid": row["requests"], "invalid": 0, "empty": 0} if name.startswith("majlis-") else None
        semantic = schedule_evidence.compare_semantics(baseline_semantic, candidate_semantic, BASE_REV, CAND_REV)
        artifacts = {
            "fixture.json": current_fixture,
            "baseline-http.json": baseline,
            "candidate-http.json": candidate,
            "baseline-schedule-content.json": schedule_content(),
            "candidate-schedule-content.json": schedule_content(),
            "candidate-schedule-telemetry.json": schedule_telemetry(),
            "baseline-schedule-parity.json": baseline_semantic,
            "candidate-schedule-parity.json": candidate_semantic,
            "schedule-parity.json": semantic,
            "dependency-provenance.json": active_provenance,
            "result.json": process_results(),
        }
        for name, value in artifacts.items():
            (folder / name).write_text(json.dumps(value))
        marker = "Discovery schedule performance " + json.dumps({
            "surface": "majlis", "engine": "postgresql", "selected_count": 12, "hydrated_count": 12, "zero_results": False,
        }) + "\n"
        (folder / "candidate-server.log").write_text(marker * 808)
        result = summary._recompute_controlled_repetition(folder, expected, current_fixture)
        payload = json.dumps(result).encode()
        (folder / "latency-comparison.json").write_bytes(payload)
        evidence["repetition_summaries"][index - 1]["latency_comparison_sha256"] = summary.hashlib.sha256(payload).hexdigest()
    return evidence


def timeout_server_log(scenario="majlis-nearby"):
    timestamp, _, sql = STATEMENT_FIXTURES[scenario]
    app_error = f"[{timestamp[:19]}] testing.ERROR: SQLSTATE[57014]: Query canceled: 7 ERROR:  canceling statement due to statement timeout (SQL: {sql})\n"
    return app_error + json.dumps({
        "logger": "http.log.access.log0",
        "status": 500, "ts": datetime.fromisoformat(timestamp).replace(tzinfo=timezone.utc).timestamp() + .01,
        "duration": 25.033,
        "request": {"method": "GET", "uri": schedule_evidence.TIMEOUT_URIS[scenario],
                    "headers": {"X-Discovery-Request-Id": ["a" * 32]}},
    }) + "\n"


def php_timeout_server_log(scenario="majlis-typo", request_id="a" * 32):
    fatal = r'[2026-12-17 06:50:35] testing.ERROR: Maximum execution time of 30 seconds exceeded {"exception":"[object] (Symfony\\Component\\ErrorHandler\\Error\\FatalError(code: 0): Maximum execution time of 30 seconds exceeded at /home/runner/work/ilmu360/ilmu360-baseline/vendor/laravel/framework/src/Illuminate/Database/Eloquent/Concerns/HasTimestamps.php:169)'
    access = {
        "level": "error", "ts": 1797490235.2169306, "logger": "http.log.access.log0",
        "msg": "handled request", "status": 500, "duration": 30.002390413,
        "request": {"method": "GET", "uri": schedule_evidence.PHP_TIMEOUT_URIS[scenario],
                    "headers": {"X-Discovery-Request-Id": [request_id]}},
    }
    restart = {
        "level": "warn", "ts": 1797490235.2367928, "logger": "frankenphp",
        "msg": "unexpected termination, restarting",
        "worker": "/home/runner/work/ilmu360/ilmu360-baseline/public/frankenphp-worker.php",
        "exit_status": 255,
    }
    return fatal + "\n" + json.dumps(access) + "\n" + json.dumps(restart) + "\n"


def timeout_report(scenario="majlis-nearby", tier="baseline", elapsed_ms=25033.0):
    report = release_report(100, BASE_REV, tier)
    for phase in ("first_pass", "concurrent"):
        for name, row in report[phase].items():
            row["ttfb_p95_ms"] = 90
            row["schedule_content"] = {"valid": row["requests"], "invalid": 0, "empty": 0} if name.startswith("majlis-") else None
    sample = {
        "case": scenario, "status": 500, "elapsed_ms": elapsed_ms, "ttfb_ms": None,
        "wire_body_bytes": 0, "error": None, "schedule_content": "invalid" if scenario.startswith("majlis-") else None,
    }
    report["first_pass"][scenario] = benchmark.summarize([sample])[scenario]
    report["concurrent"].pop(scenario)
    report.update({
        "complete": False,
        "first_pass_failures": [sample],
        "comparator_timeouts": [{"sample": sample, "request_id": "a" * 32, "log_start": 0, "log_end": 2}],
        "failure": {"phase": "first_pass", "reason": "http_error", "sample": sample},
        "completed_concurrent_requests": 2000,
        "missing_concurrent_requests": 100,
    })
    return report


def concurrent_timeout_report():
    report = timeout_report()
    report["failure"]["phase"] = "concurrent"
    return report


class BenchmarkTest(unittest.TestCase):
    def test_complete_trial_rejects_contradictory_timeout_evidence(self):
        for key, value in (
            ("failure", {"phase": "first_pass"}),
            ("first_pass_failures", [{"case": "majlis-nearby"}]),
            ("comparator_timeouts", [{"case": "majlis-nearby"}]),
            ("comparator_concurrent_timeouts", [{"case": "rujukan-search"}]),
        ):
            with self.subTest(key=key):
                report = release_report(100, BASE_REV)
                report[key] = value
                self.assertTrue(any("contradictory failure evidence" in error for error in summary._complete_trial_errors(report, "baseline")))

    def test_every_user_workload_has_a_case_and_a_budget(self):
        cases = benchmark.discovery_cases()
        ids = [case["id"] for case in cases]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertEqual(set(ids), summary.EXPECTED_SCENARIOS)
        self.assertEqual({case["id"] for case in cases if case["id"].endswith("-typo")},
                         {"majlis-typo", "institusi-typo", "penceramah-typo", "rujukan-typo", "tempat-typo"})
        self.assertEqual(sum(case["path"] == "/majlis" for case in cases), summary.POLICY["SCHEDULE_CASE_COUNT"])
        for name in ids:
            self.assertGreater(profile.policy.budgets_for(name, "warm")["acceptable"], 0)
        self.assertEqual(benchmark.case_path(next(case for case in cases if case["id"] == "homepage")), "/")
        nearby = next(case for case in cases if case["id"] == "majlis-nearby")
        self.assertIn("sort=distance", benchmark.case_path(nearby))
        self.assertIn("lat=3.15", benchmark.case_path(nearby))

    def test_incomplete_response_body_is_not_success(self):
        response = MagicMock()
        response.__enter__.return_value = response
        response.status = 200
        response.read.side_effect = http.client.IncompleteRead(b"partial", 7)
        with patch.object(benchmark.DIRECT_HTTP, "open", return_value=response):
            result = benchmark.request("http://127.0.0.1", {"id": "test", "path": "/", "query": {}}, 1)
        self.assertEqual(result["status"], 0)
        self.assertEqual(benchmark.summarize([result])["test"]["errors"], 1)

    def test_redirect_and_empty_response_are_not_success(self):
        handler = benchmark.DirectResponseHandler()
        self.assertIsNone(handler.redirect_request(None, None, 302, "Found", {}, "/"))
        redirect = benchmark.urllib.error.HTTPError("http://127.0.0.1/test", 302, "Found", {}, None)
        case = {"id": "test", "path": "/test", "query": {}}
        with patch.object(benchmark.DIRECT_HTTP, "open", side_effect=redirect):
            result = benchmark.request("http://127.0.0.1", case, 1)
        self.assertEqual(result["status"], 302)
        self.assertFalse(benchmark.successful_response(result))

        response = MagicMock()
        response.__enter__.return_value = response
        response.status = 200
        response.headers = {}
        response.read.return_value = b""
        with patch.object(benchmark.DIRECT_HTTP, "open", return_value=response):
            result = benchmark.request("http://127.0.0.1", case, 1)
        self.assertEqual(result["status"], 200)
        self.assertEqual(result["error"], "EmptyResponse")
        self.assertFalse(benchmark.successful_response(result))
        aggregate = benchmark.summarize([result])["test"]
        self.assertEqual(aggregate["errors"], 1)
        self.assertIsNone(aggregate["wire_body_bytes_min"])
        response.read.return_value = b"valid content"
        with patch.object(benchmark.DIRECT_HTTP, "open", return_value=response):
            result = benchmark.request("http://127.0.0.1", case, 1)
        self.assertTrue(benchmark.successful_response(result))
        self.assertEqual(benchmark.summarize([result])["test"]["wire_body_bytes_min"], 13)

    def test_complete_and_partial_reports_reject_empty_success_payloads(self):
        complete = release_report(100, BASE_REV)
        complete["concurrent"]["homepage"]["wire_body_bytes_min"] = 0
        self.assertTrue(any("response evidence" in error for error in summary._complete_trial_errors(complete, "baseline")))
        partial = timeout_report()
        partial["concurrent"]["homepage"]["wire_body_bytes_min"] = 0
        self.assertFalse(schedule_evidence.classify_workload_timeout(partial, timeout_server_log(), TIMEOUT_LOG)["eligible"])

    def run_trial(self, expired=False, response_status=200, mixed=False, write_success=True, fail_concurrent=False, diagnose=False):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            fixture_path = root / "fixture.json"
            fixture_path.write_text(json.dumps({"counts": benchmark.TIERS["baseline"], "environment": {"test": True}}))
            output = root / "report.json"
            arguments = ["benchmark", "--base-url", "http://127.0.0.1", "--tier", "baseline",
                         "--fixture-report", str(fixture_path), "--revision", "test", "--output", str(output),
                         "--confirm-disposable-environment", "--requests-per-case", "2", "--duration-limit", "1"]
            if diagnose:
                arguments.append("--diagnose-first-pass-errors")
            if mixed:
                arguments.extend(["--writer-checkout", str(root)])
                arguments[arguments.index("--requests-per-case") + 1] = "3"
            calls = 0

            def sample(base_url, case, timeout):
                nonlocal calls
                calls += 1
                status = 0 if fail_concurrent and calls > len(benchmark.discovery_cases()) else response_status
                return {"case": case["id"], "status": status, "elapsed_ms": 1,
                        "ttfb_ms": 1, "wire_body_bytes": 1}

            with patch.object(sys, "argv", arguments), patch.object(benchmark, "request", side_effect=sample), \
                    patch.dict(benchmark.os.environ, {"GITHUB_ACTIONS": "true", "DB_DATABASE": "ilmu360_discovery_benchmark"}), \
                    patch.object(benchmark, "write_pair", return_value={"success": write_success, "committed_writes": 2 if write_success else 0}):
                with patch.object(benchmark.time, "monotonic", side_effect=[0, 2, 2] if expired else None, return_value=0):
                    status = benchmark.main()
            self.assertFalse(pathlib.Path(str(output) + ".tmp").exists())
            return status, json.loads(output.read_text())

    def test_complete_trial_retains_requested_samples(self):
        status, report = self.run_trial()
        self.assertEqual(status, 0)
        self.assertTrue(report["complete"])
        self.assertEqual(report["expected_concurrent_requests"], 2 * len(benchmark.discovery_cases()))
        self.assertEqual(report["missing_concurrent_requests"], 0)
        self.assertEqual(len(report["concurrent"]), len(benchmark.discovery_cases()))
        self.assertTrue(all(row["requests"] == 2 for row in report["concurrent"].values()))

    def test_expired_trial_keeps_evidence_and_fails(self):
        status, report = self.run_trial(expired=True)
        self.assertEqual(status, 1)
        self.assertFalse(report["complete"])
        self.assertEqual(report["completed_concurrent_requests"], 0)
        self.assertEqual(report["missing_concurrent_requests"], 2 * len(benchmark.discovery_cases()))

    def test_http_failure_stops_before_concurrent_work_and_retains_diagnostics(self):
        status, report = self.run_trial(response_status=503)
        self.assertEqual(status, 1)
        self.assertFalse(report["complete"])
        self.assertEqual(report["completed_concurrent_requests"], 0)
        self.assertEqual(report["failure"]["phase"], "first_pass")
        self.assertEqual(report["failure"]["sample"]["status"], 503)
        self.assertEqual(len(report["first_pass"]), 1)

    def test_comparator_diagnoses_all_first_pass_failures_without_accepting_or_running_concurrently(self):
        status, report = self.run_trial(response_status=503, diagnose=True)
        self.assertEqual(status, 1)
        self.assertFalse(report["complete"])
        self.assertEqual(report["completed_concurrent_requests"], 0)
        self.assertEqual(len(report["first_pass"]), len(benchmark.discovery_cases()))
        self.assertEqual(len(report["first_pass_failures"]), len(benchmark.discovery_cases()))

    def test_growth_comparator_finishes_unaffected_reads_and_writes_after_proven_deadlines(self):
        for late_success in (False, True):
            with self.subTest(late_success=late_success), tempfile.TemporaryDirectory() as directory:
                root = pathlib.Path(directory)
                fixture_path = root / "fixture.json"
                fixture_path.write_text(json.dumps(fixture("growth")))
                output = root / "report.json"
                server_log = root / "baseline-server.log"
                server_log.touch()
                arguments = ["benchmark", "--base-url", "http://127.0.0.1", "--tier", "growth",
                             "--fixture-report", str(fixture_path), "--revision", BASE_REV, "--output", str(output),
                             "--confirm-disposable-environment", "--writer-checkout", str(root),
                             "--comparator-server-log", str(server_log), "--requests-per-case", "100", "--timeout", "30"]
                excluded = {"rujukan-search", "rujukan-typo", "majlis-typo"}
                calls = []

                def sample(base_url, case, timeout):
                    name = case["id"]
                    request_id = case.get("request_id")
                    first_pass = case.get("benchmark_phase") != "concurrent"
                    calls.append((name, first_pass, timeout))
                    if first_pass and request_id and name in excluded:
                        if name == "majlis-typo":
                            self.assertEqual(timeout, 35)
                            if late_success:
                                return {"case": name, "status": 200, "elapsed_ms": 31000.0, "ttfb_ms": 31000.0,
                                        "wire_body_bytes": 100, "error": None, "schedule_content": "valid"}
                            log = php_timeout_server_log(name, request_id)
                            elapsed = 30003.0
                        else:
                            self.assertEqual(timeout, 30)
                            log = timeout_server_log(name).replace("a" * 32, request_id)
                            elapsed = 25033.0
                        with server_log.open("a") as target:
                            target.write(log)
                        return {"case": name, "status": 500, "elapsed_ms": elapsed, "ttfb_ms": None,
                                "wire_body_bytes": 0, "error": None, "schedule_content": "invalid" if name.startswith("majlis-") else None}
                    if not first_pass:
                        self.assertEqual(timeout, 30)
                        self.assertNotIn(name, excluded)
                    return {"case": name, "status": 200, "elapsed_ms": 10.0, "ttfb_ms": 9.0,
                            "wire_body_bytes": 100, "error": None, "schedule_content": "valid" if name.startswith("majlis-") else None}

                with patch.object(sys, "argv", arguments), patch.object(benchmark, "request", side_effect=sample), \
                        patch.dict(benchmark.os.environ, {"GITHUB_ACTIONS": "true", "DB_DATABASE": "ilmu360_discovery_benchmark"}), \
                        patch.object(benchmark, "write_pair", return_value={"success": True, "committed_writes": 2}) as write:
                    status = benchmark.main()
                report = json.loads(output.read_text())
                self.assertEqual(status, 1)
                if late_success:
                    self.assertEqual(report["failure"]["reason"], "response_deadline_exceeded")
                    self.assertEqual(report["completed_concurrent_requests"], 0)
                    self.assertEqual(write.call_count, 0)
                    continue
                self.assertEqual(len(report["first_pass"]), 21)
                self.assertEqual(len(report["first_pass_failures"]), 3)
                self.assertEqual(report["completed_concurrent_requests"], 1800)
                self.assertEqual(write.call_count, 33)
                self.assertEqual(report["mixed_workload"]["committed_writes_in_successful_batches"], 66)
                result = schedule_evidence.classify_workload_timeout(report, server_log.read_text(), REFERENCE_TIMEOUT_LOGS)
                self.assertTrue(result["eligible"], result["errors"])

    def test_comparator_isolates_a_proven_concurrent_failure_and_finishes_all_other_work(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            fixture_path = root / "fixture.json"
            fixture_path.write_text(json.dumps(fixture("growth")))
            output = root / "report.json"
            server_log = root / "baseline-server.log"
            server_log.touch()
            arguments = ["benchmark", "--base-url", "http://127.0.0.1", "--tier", "growth",
                         "--fixture-report", str(fixture_path), "--revision", BASE_REV, "--output", str(output),
                         "--confirm-disposable-environment", "--writer-checkout", str(root),
                         "--comparator-server-log", str(server_log), "--requests-per-case", "100", "--timeout", "30"]
            counts = {}
            concurrent_case = "rujukan-search"
            timestamp = 1797492398.0207543
            pg = ('2026-12-17 07:26:38.016 UTC [4521] ERROR:  canceling statement due to statement timeout\n'
                  '2026-12-17 07:26:38.016 UTC [4521] STATEMENT:  select "references"."id" from "references" where "references"."title" ilike $1 and exists (select 1 from reference_contributors as reference_author_link)\n')

            def sample(base_url, case, timeout):
                name = case["id"]
                request_id = case["request_id"]
                is_concurrent = case.get("benchmark_phase") == "concurrent"
                if is_concurrent:
                    counts[name] = counts.get(name, 0) + 1
                failed = is_concurrent and name == concurrent_case and counts[name] == 40
                status = 500 if failed else 200
                elapsed = 25042.0 if failed else 10.0
                access = {"logger": "http.log.access.log0", "status": status, "duration": elapsed / 1000,
                          "ts": timestamp, "request": {"method": "GET", "uri": benchmark.case_path(case),
                                                       "headers": {"X-Discovery-Request-Id": [request_id]}}}
                error = ('[2026-12-17 07:26:38] testing.ERROR: SQLSTATE[57014]: Query canceled: 7 ERROR:  canceling statement due to statement timeout (SQL: select "references"."id" from "references" where "references"."title" ilike %riyadhus salihin% and exists (select 1 from reference_contributors as reference_author_link))\n' if failed else "")
                with server_log.open("a") as target:
                    target.write(error + json.dumps(access) + "\n")
                return {"case": name, "status": status, "elapsed_ms": elapsed, "ttfb_ms": None if failed else 9.0,
                        "wire_body_bytes": 0 if failed else 100, "error": None,
                        "schedule_content": "valid" if name.startswith("majlis-") else None}

            with patch.object(sys, "argv", arguments), patch.object(benchmark, "request", side_effect=sample), \
                    patch.dict(benchmark.os.environ, {"GITHUB_ACTIONS": "true", "DB_DATABASE": "ilmu360_discovery_benchmark"}), \
                    patch.object(benchmark, "write_pair", return_value={"success": True, "committed_writes": 2}) as write:
                status = benchmark.main()
            report = json.loads(output.read_text())
            self.assertEqual(status, 1)
            self.assertEqual(len(report["first_pass"]), 21)
            self.assertEqual(report["first_pass_failures"], [])
            self.assertEqual(report["concurrent"][concurrent_case]["requests"], 40)
            self.assertEqual(report["concurrent"][concurrent_case]["status_counts"], {"200": 39, "500": 1})
            self.assertEqual(report["completed_concurrent_requests"], 2040)
            self.assertEqual(report["missing_concurrent_requests"], 60)
            self.assertEqual(write.call_count, 33)
            self.assertTrue(all(count == 100 for name, count in counts.items() if name != concurrent_case))
            result = schedule_evidence.classify_workload_timeout(report, server_log.read_text(), pg)
            self.assertTrue(result["eligible"], result["errors"])
            self.assertEqual(result["evidence"]["concurrent_exclusion_rounds"], {concurrent_case: 40})
            self.assertFalse(schedule_evidence.classify_workload_timeout(report, server_log.read_text(), "")["eligible"])
            self.assertFalse(schedule_evidence.classify_workload_timeout(report, server_log.read_text(), pg.replace("07:26:38.016", "07:26:28.016"))["eligible"])
            record = report["comparator_concurrent_timeouts"][0]
            peer = next(row for row in record["batch"] if row["request_id"] != record["request_id"])
            log_lines = server_log.read_text().splitlines()
            access_index = next(index for index in range(record["log_start"], record["log_end"])
                                if peer["request_id"] in log_lines[index])
            access = json.loads(log_lines[access_index])
            access["request"]["uri"] = "/not-the-scheduled-scenario"
            log_lines[access_index] = json.dumps(access)
            self.assertFalse(schedule_evidence.classify_workload_timeout(report, "\n".join(log_lines), pg)["eligible"])
            invalid = copy.deepcopy(report)
            peer = next(row for row in invalid["comparator_concurrent_timeouts"][0]["batch"] if row["request_id"] != record["request_id"])
            peer["sample"]["ttfb_ms"] = peer["sample"]["elapsed_ms"] + 1
            self.assertFalse(schedule_evidence.classify_workload_timeout(invalid, server_log.read_text(), pg)["eligible"])
            # A concurrent PostgreSQL cancellation must not also prove a first-pass timeout.
            initial = timeout_report("majlis-nearby", "growth")
            combined = copy.deepcopy(report)
            initial_log = timeout_server_log("majlis-nearby")
            combined["first_pass"]["majlis-nearby"] = initial["first_pass"]["majlis-nearby"]
            combined["concurrent"].pop("majlis-nearby")
            combined["completed_concurrent_requests"] -= 100
            combined["missing_concurrent_requests"] += 100
            combined["failure"] = initial["failure"]
            combined["first_pass_failures"] = initial["first_pass_failures"]
            combined["comparator_timeouts"] = initial["comparator_timeouts"]
            combined_record = combined["comparator_concurrent_timeouts"][0]
            combined_record["log_start"] += len(initial_log.splitlines())
            combined_record["log_end"] += len(initial_log.splitlines())
            combined_log = initial_log + server_log.read_text()
            self.assertTrue(schedule_evidence.classify_workload_timeout(combined, combined_log, TIMEOUT_LOG + pg)["eligible"])
            self.assertFalse(schedule_evidence.classify_workload_timeout(combined, combined_log, pg)["eligible"])
            invalid = copy.deepcopy(report)
            invalid["concurrent"][concurrent_case]["errors"] = 0
            self.assertFalse(schedule_evidence.classify_workload_timeout(invalid, server_log.read_text(), pg)["eligible"])
            invalid = copy.deepcopy(report)
            invalid["comparator_concurrent_timeouts"][0]["round"] = 39
            self.assertFalse(schedule_evidence.classify_workload_timeout(invalid, server_log.read_text(), pg)["eligible"])
            invalid = copy.deepcopy(report)
            invalid["mixed_workload"]["successful_write_batches"] -= 1
            self.assertFalse(schedule_evidence.classify_workload_timeout(invalid, server_log.read_text(), pg)["eligible"])

    def test_concurrent_failure_stops_after_current_batch(self):
        status, report = self.run_trial(fail_concurrent=True)
        self.assertEqual(status, 1)
        self.assertFalse(report["complete"])
        self.assertEqual(report["completed_concurrent_requests"], 4)
        self.assertEqual(report["failure"]["phase"], "concurrent")
        self.assertEqual(report["failure"]["sample"]["status"], 0)

    def test_mixed_trial_requires_and_records_successful_write_batch(self):
        status, report = self.run_trial(mixed=True)
        self.assertEqual(status, 0)
        self.assertTrue(report["complete"])
        self.assertEqual(report["expected_concurrent_requests"], 3 * len(benchmark.discovery_cases()))
        self.assertEqual(report["mixed_workload"]["committed_writes_in_successful_batches"], 2)
        status, report = self.run_trial(mixed=True, write_success=False)
        self.assertEqual(status, 1)
        self.assertFalse(report["complete"])
        self.assertEqual(report["mixed_workload"]["successful_write_batches"], 0)
        self.assertEqual(report["failure"]["reason"], "write_error")


class EvidenceIntegrityTest(unittest.TestCase):
    def test_schedule_evidence_is_shared_and_rejects_empty_or_duplicate_cards(self):
        import gzip
        card = b'<article wire:key="schedule-occurrence-01900000-0000-7000-8000-000000000001">'
        page = b"".join(f'<article wire:key="schedule-occurrence-01900000-0000-7000-8000-{index:012x}">'.encode()
                        for index in range(1, 13))
        self.assertEqual(benchmark.schedule_content(page, ""), "valid")
        self.assertEqual(benchmark.schedule_content(gzip.compress(page), "gzip"), "valid")
        self.assertEqual(benchmark.schedule_content(b"<article>empty</article>", ""), "empty")
        self.assertEqual(benchmark.schedule_content(card, ""), "invalid")
        self.assertEqual(benchmark.schedule_content(page + card, ""), "invalid")
        self.assertEqual(benchmark.schedule_content(b"not a gzip stream", "gzip"), "invalid")
        self.assertEqual(benchmark.schedule_content(page.replace(b"01900000", b"--------"), ""), "empty")
        counts = {"valid": 1, "invalid": 0, "empty": 0}
        report = {group: {name: {"requests": 1, "schedule_content": dict(counts)}
                          for name in schedule_evidence.SCHEDULE_SCENARIOS}
                  for group in ("first_pass", "concurrent")}
        expected = 2 * len(schedule_evidence.SCHEDULE_SCENARIOS)
        self.assertTrue(schedule_evidence.verify_rendered_http(report, expected)["accepted"])
        report["concurrent"]["majlis-nearby"]["schedule_content"] = {"valid": 0, "invalid": 0, "empty": 1}
        self.assertFalse(schedule_evidence.verify_rendered_http(report, expected)["accepted"])
        report["concurrent"].pop("majlis-nearby")
        self.assertFalse(schedule_evidence.verify_rendered_http(report, expected)["accepted"])

    def test_requires_complete_nonempty_hydration(self):
        context = {"surface": "majlis", "engine": "postgresql", "selected_count": 12,
                   "hydrated_count": 12, "zero_results": False}

        def log(**changes):
            return "Discovery schedule performance " + json.dumps({**context, **changes})

        self.assertTrue(schedule_evidence.verify_http([log(), log()], 2)["accepted"])
        for rows in ([log()], [log(), log(selected_count=0, hydrated_count=0, zero_results=True)],
                     [log(), log(hydrated_count=0)], [log(), log(hydrated_count=11)],
                     [log(), "Discovery schedule performance invalid"]):
            self.assertFalse(schedule_evidence.verify_http(rows, 2)["accepted"])
        self.assertFalse(schedule_evidence.valid_schedule_content(schedule_content(808), 807))
        self.assertFalse(schedule_evidence.valid_schedule_telemetry(schedule_telemetry(808), 809))

    def test_provenance_requires_exact_revisions_locks_commerce_and_schema(self):
        self.assertEqual(schedule_evidence.verify_provenance(
            provenance(), baseline_revision=BASE_REV, candidate_revision=CAND_REV,
            expected_commerce_revision=COMMERCE_REV, expected_lock_sha256=LOCK_HASH,
            expected_package_lock_sha256=PACKAGE_HASH, expected_migrations_sha256=MIGRATION_HASH), [])
        cases = [
            ({"comparison_kind": "other"}, "Unexpected dependency comparison kind"),
            ({"baseline_application_revision": CAND_REV}, "Provenance baseline revision does not match"),
            ({"candidate_application_revision": BASE_REV}, "Provenance candidate revision does not match"),
            ({"baseline_adjustment": "patched"}, "baseline_adjustment=none"),
            ({"shared_commerce_revision": "9" * 40}, "Shared Commerce revision does not match"),
            ({"baseline_original_commerce_revision": "9" * 40}, "Baseline Commerce provenance does not match"),
            ({"composer_lock_sha256": "9" * 64}, "composer.lock provenance hash does not match"),
            ({"package_lock_sha256": "9" * 64}, "package-lock.json provenance hash does not match"),
            ({"candidate_migrations_sha256": "9" * 64}, "Candidate schema migration provenance does not match"),
            ({"baseline_migrations_sha256": "9" * 64}, "Comparator and candidate schema migration provenance differ"),
            ({"shared_path_packages": {}}, "Invalid shared Composer path package provenance"),
            ({"candidate_migrations_sha256": None}, "Invalid candidate schema migration provenance hash"),
        ]
        for changes, expected_message in cases:
            with self.subTest(changes=changes):
                errors = schedule_evidence.verify_provenance(
                    provenance(**changes), baseline_revision=BASE_REV, candidate_revision=CAND_REV,
                    expected_commerce_revision=COMMERCE_REV, expected_lock_sha256=LOCK_HASH,
                    expected_package_lock_sha256=PACKAGE_HASH, expected_migrations_sha256=MIGRATION_HASH)
                self.assertTrue(any(expected_message in error for error in errors), errors)
        self.assertEqual(schedule_evidence.verify_provenance(
            provenance(), baseline_revision=BASE_REV, candidate_revision=CAND_REV), [])
        self.assertTrue(schedule_evidence.verify_provenance({}, baseline_revision=BASE_REV, candidate_revision=CAND_REV))
        self.assertTrue(schedule_evidence.verify_provenance(
            provenance(baseline_application_revision=None), baseline_revision=None, candidate_revision=CAND_REV))

    def test_semantic_parity_requires_exact_order_totals_and_complete_cases(self):
        baseline, candidate = semantic_reports()
        compare = lambda: schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        result = compare()
        self.assertTrue(result["accepted"])
        self.assertTrue(result["semantic_parity_valid"])
        self.assertTrue(result["candidate_semantic_evidence_valid"])
        self.assertTrue(result["baseline_semantic_evidence_valid"])
        self.assertEqual(result["comparison_scope"], "complete")
        self.assertEqual(result["candidate_verified_cases"], sorted(schedule_evidence.SCHEDULE_SCENARIOS))
        self.assertEqual(result["errors"], [])
        candidate["nearby_oracle"]["total"] = 23
        self.assertFalse(compare()["accepted"])
        candidate["nearby_oracle"]["total"] = 24
        candidate["nearby_oracle"]["verified_rows"] = 12
        self.assertFalse(compare()["accepted"])
        candidate["nearby_oracle"]["verified_rows"] = 24
        candidate["international_nearby_oracle"]["rollback_verified"] = False
        self.assertFalse(compare()["accepted"])
        candidate["international_nearby_oracle"]["rollback_verified"] = True
        candidate["nearby_oracle"]["ordered_occurrence_ids"].reverse()
        self.assertFalse(compare()["accepted"])
        candidate["nearby_oracle"]["ordered_occurrence_ids"].reverse()
        candidate["cases"]["majlis-browse"]["rows"].reverse()
        result = compare()
        self.assertEqual(result["mismatches"], ["majlis-browse"])
        self.assertFalse(result["accepted"])
        candidate["cases"]["majlis-browse"]["rows"].reverse()
        candidate["cases"]["majlis-browse"]["total"] = 25
        self.assertFalse(compare()["accepted"])
        candidate["cases"]["majlis-browse"]["total"] = 24
        candidate["cases"]["majlis-nearby"]["rows"][0]["effective_distance_km"] = 0.1
        result = compare()
        self.assertEqual(result["mismatches"], ["majlis-nearby"])
        self.assertFalse(result["accepted"])
        candidate["cases"]["majlis-nearby"]["rows"][0]["effective_distance_km"] = 0.0
        candidate["nearby_native_distance_verified"] = False
        self.assertFalse(compare()["accepted"])
        candidate["nearby_native_distance_verified"] = True
        candidate["cases"].pop("majlis-nearby")
        self.assertFalse(compare()["accepted"])
        self.assertTrue(compare()["errors"])

    def test_semantic_evidence_rejects_malformed_case_collections_without_raising(self):
        for cases in (None, 1, [], ["majlis-browse"], "bad"):
            with self.subTest(cases=cases):
                baseline = {"revision": BASE_REV, "reference_clock": CLOCK, "errors": {}, "error_types": {}, "cases": cases}
                candidate = {"revision": CAND_REV, "reference_clock": CLOCK, "errors": {}, "cases": cases}
                result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
                self.assertFalse(result["accepted"])
                self.assertEqual(result["compared_cases"], [])
                self.assertTrue(result["errors"])

    def test_semantic_parity_accepts_typed_baseline_nearby_statement_timeout_with_candidate_oracle(self):
        baseline, candidate = semantic_reports()
        baseline["cases"].pop("majlis-nearby")
        baseline["errors"] = {"majlis-nearby": "canceling statement due to statement timeout"}
        baseline["error_types"] = {"majlis-nearby": "statement_timeout"}
        result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        self.assertTrue(result["accepted"], result["errors"])
        self.assertTrue(result["semantic_parity_valid"])
        self.assertTrue(result["candidate_semantic_evidence_valid"])
        self.assertTrue(result["baseline_semantic_evidence_valid"])
        self.assertFalse(result["baseline_semantic_complete"])
        self.assertEqual(result["comparison_scope"], "candidate_oracle_plus_valid_baseline_cases")
        self.assertEqual(result["unavailable_baseline_cases"], [{
            "case": "majlis-nearby",
            "reason": "statement_timeout",
            "covered_by": "candidate_exhaustive_nearby_oracle",
        }])
        self.assertEqual(result["errors"], [])
        # Empty PHP arrays are accepted as empty error maps.
        baseline, candidate = semantic_reports()
        baseline["errors"] = []
        baseline["error_types"] = []
        self.assertTrue(schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)["accepted"])

    def test_semantic_parity_rejects_non_nearby_baseline_timeout_and_other_reader_failures(self):
        baseline, candidate = semantic_reports()
        baseline["cases"].pop("majlis-search")
        baseline["errors"] = {"majlis-search": "canceling statement due to statement timeout"}
        baseline["error_types"] = {"majlis-search": "statement_timeout"}
        result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        self.assertFalse(result["accepted"])
        self.assertTrue(any("independent authoritative expected-result oracle" in error for error in result["errors"]))
        self.assertFalse(result["baseline_semantic_evidence_valid"])

        baseline, candidate = semantic_reports()
        baseline["cases"].pop("majlis-nearby")
        baseline["errors"] = {"majlis-nearby": "statement timeout"}
        baseline["error_types"] = {"majlis-nearby": "error"}
        result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        self.assertFalse(result["accepted"])
        self.assertTrue(any("independent authoritative expected-result oracle" in error for error in result["errors"]))

        baseline, candidate = semantic_reports()
        baseline["cases"].pop("majlis-nearby")
        baseline["errors"] = {"majlis-nearby": "statement timeout"}
        baseline["error_types"] = {}
        result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        self.assertFalse(result["accepted"])
        self.assertTrue(any("missing typed semantic reader failure" in error for error in result["errors"]))

        baseline, candidate = semantic_reports()
        baseline["cases"].pop("majlis-browse")
        result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        self.assertFalse(result["accepted"])
        self.assertTrue(any("missing semantic case" in error for error in result["errors"]))

    def test_semantic_parity_rejects_generic_query_cancellation_mislabeled_as_timeout(self):
        baseline, candidate = semantic_reports()
        baseline["cases"].pop("majlis-nearby")
        baseline["errors"] = {"majlis-nearby": "SQLSTATE[57014]: canceling statement due to user request"}
        baseline["error_types"] = {"majlis-nearby": "statement_timeout"}
        result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        self.assertFalse(result["accepted"])

    def test_semantic_parity_rejects_wrong_baseline_revision_and_malformed_error_maps(self):
        baseline, candidate = semantic_reports()
        self.assertFalse(schedule_evidence.compare_semantics(baseline, candidate, "9" * 40, CAND_REV)["accepted"])
        baseline, candidate = semantic_reports()
        baseline["revision"] = "9" * 40
        result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
        self.assertFalse(result["accepted"])
        self.assertFalse(result["baseline_semantic_evidence_valid"])
        for key, value in (("errors", None), ("errors", ["bad"]), ("error_types", None), ("error_types", 1)):
            baseline, candidate = semantic_reports()
            baseline[key] = value
            result = schedule_evidence.compare_semantics(baseline, candidate, BASE_REV, CAND_REV)
            self.assertFalse(result["accepted"])
            self.assertFalse(result["baseline_semantic_evidence_valid"])

    def test_timeout_classifier_accepts_only_typed_fully_evidenced_statement_timeout(self):
        report = timeout_report("majlis-nearby", "baseline")
        result = schedule_evidence.classify_workload_timeout(report, timeout_server_log(), TIMEOUT_LOG)
        self.assertTrue(result["eligible"], result["errors"])
        self.assertEqual(result["classification"], "statement_timeout")
        self.assertTrue(result["typed"])
        self.assertEqual(result["evidence"]["scenario"], "majlis-nearby")
        self.assertEqual(result["evidence"]["elapsed_ms"], 25033.0)
        self.assertEqual(len(result["evidence"]["statement_timeout_lines"]), 1)
        growth = timeout_report("rujukan-search", "growth")
        self.assertTrue(schedule_evidence.classify_workload_timeout(growth, timeout_server_log("rujukan-search"), statement_timeout_log("rujukan-search"))["eligible"])

    def test_growth_comparator_requires_complete_evidence_for_both_reference_timeouts(self):
        report = timeout_report("rujukan-search", "growth")
        second = timeout_report("rujukan-typo", "growth")
        sample = second["first_pass_failures"][0]
        report["first_pass"]["rujukan-typo"] = second["first_pass"]["rujukan-typo"]
        report["concurrent"].pop("rujukan-typo")
        report["first_pass_failures"].append(sample)
        report["comparator_timeouts"].append({
            "sample": sample, "request_id": "b" * 32, "log_start": 2, "log_end": 4,
        })
        report.update(completed_concurrent_requests=1900, missing_concurrent_requests=200)
        server = timeout_server_log("rujukan-search") + timeout_server_log("rujukan-typo").replace("a" * 32, "b" * 32)
        result = schedule_evidence.classify_workload_timeout(report, server, REFERENCE_TIMEOUT_LOGS)
        self.assertTrue(result["eligible"], result["errors"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, server, TIMEOUT_LOG)["eligible"])
        report["comparator_timeouts"].pop()
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, server, REFERENCE_TIMEOUT_LOGS)["eligible"])

    def test_php_execution_timeout_requires_fatal_access_and_worker_restart(self):
        for scenario in schedule_evidence.PHP_TIMEOUT_URIS:
            with self.subTest(scenario=scenario):
                report = timeout_report(scenario, "growth", 30003.0)
                report["comparator_timeouts"][0]["log_end"] = 3
                server = php_timeout_server_log(scenario)
                classify = lambda log: schedule_evidence.classify_workload_timeout(report, log, "")
                result = classify(server)
                self.assertTrue(result["eligible"], result["errors"])
                self.assertEqual(result["classification"], "php_execution_timeout")
                self.assertEqual(result["evidence"]["timeout_kinds"], {scenario: "php_execution_timeout"})
                for invalid in (server.replace("a" * 32, "b" * 32), server.replace("30 seconds exceeded", "29 seconds exceeded"),
                                server.replace('"exit_status": 255', '"exit_status": 1'),
                                server.replace("ilmu360-baseline/public", "ilmu360/public"),
                                server.replace('"duration": 30.002390413', '"duration": 1.0'),
                                "\n".join(server.splitlines()[:2]) + "\n",
                                "\n".join(server.splitlines()[1:]) + "\n"):
                    self.assertFalse(classify(invalid)["eligible"])
                transport = copy.deepcopy(report)
                transport["first_pass_failures"][0]["status"] = 0
                transport["first_pass_failures"][0]["error"] = "TimeoutError"
                self.assertFalse(schedule_evidence.classify_workload_timeout(transport, server, "")["eligible"])
                report["tier"] = "baseline"
                self.assertFalse(classify(server)["eligible"])

    def test_mixed_statement_and_php_timeout_requires_complete_matched_workload(self):
        report = timeout_report("rujukan-search", "growth")
        second = timeout_report("rujukan-typo", "growth")
        third = timeout_report("majlis-typo", "growth", 30003.0)
        for other, name, request_id, start, end in (
            (second, "rujukan-typo", "b" * 32, 2, 4),
            (third, "majlis-typo", "c" * 32, 4, 7),
        ):
            sample = other["first_pass_failures"][0]
            report["first_pass"][name] = other["first_pass"][name]
            report["concurrent"].pop(name)
            report["first_pass_failures"].append(sample)
            report["comparator_timeouts"].append({"sample": sample, "request_id": request_id, "log_start": start, "log_end": end})
            report["completed_concurrent_requests"] -= 100
            report["missing_concurrent_requests"] += 100
        server = timeout_server_log("rujukan-search") + timeout_server_log("rujukan-typo").replace("a" * 32, "b" * 32) + php_timeout_server_log(request_id="c" * 32)
        result = schedule_evidence.classify_workload_timeout(report, server, REFERENCE_TIMEOUT_LOGS)
        self.assertTrue(result["eligible"], result["errors"])
        self.assertEqual(result["classification"], "mixed_execution_timeouts")
        self.assertEqual(result["evidence"]["timeout_kinds"], {
            "rujukan-search": "statement_timeout", "rujukan-typo": "statement_timeout", "majlis-typo": "php_execution_timeout",
        })
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, server, TIMEOUT_LOG)["eligible"])
        report["mixed_workload"]["successful_write_batches"] -= 1
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, server, REFERENCE_TIMEOUT_LOGS)["eligible"])

    def test_concurrent_timeout_cannot_hide_other_failures_or_failed_writes(self):
        report = concurrent_timeout_report()
        classify = lambda: schedule_evidence.classify_workload_timeout(report, timeout_server_log(), TIMEOUT_LOG)
        self.assertFalse(classify()["eligible"])
        report = timeout_report()
        self.assertTrue(classify()["eligible"], classify()["errors"])
        report["concurrent"]["homepage"]["errors"] = 1
        report["concurrent"]["homepage"]["status_counts"] = {"200": 99, "503": 1}
        self.assertFalse(classify()["eligible"])
        report = timeout_report()
        report["mixed_workload"]["batches"][-1] = {"success": False, "committed_writes": 0}
        report["mixed_workload"].update(successful_write_batches=32, committed_writes_in_successful_batches=64)
        self.assertFalse(classify()["eligible"])

    def test_scoped_timeout_rejects_another_request_and_missing_matched_scenarios(self):
        report = timeout_report()
        classify = lambda log: schedule_evidence.classify_workload_timeout(report, log, TIMEOUT_LOG)
        self.assertFalse(classify(timeout_server_log().replace("a" * 32, "b" * 32))["eligible"])
        self.assertFalse(classify(timeout_server_log("rujukan-search"))["eligible"])
        self.assertFalse(classify(TIMEOUT_LOG)["eligible"])
        report["concurrent"].pop("homepage")
        self.assertFalse(classify(timeout_server_log())["eligible"])

    def test_timeout_classifier_rejects_missing_forged_or_malformed_evidence(self):
        invalid_reports = []
        base = timeout_report()
        report = copy.deepcopy(base)
        report.pop("failure")
        invalid_reports.append(("missing failure", report))
        report = copy.deepcopy(base)
        report["failure"] = None
        invalid_reports.append(("malformed failure", report))
        report = copy.deepcopy(base)
        report["failure"]["reason"] = "deadline"
        invalid_reports.append(("deadline", report))
        report = copy.deepcopy(base)
        report["failure"]["reason"] = "write_error"
        invalid_reports.append(("write_error", report))
        report = copy.deepcopy(base)
        report["failure"]["phase"] = None
        invalid_reports.append(("missing phase", report))
        report = copy.deepcopy(base)
        report["failure"].pop("sample")
        invalid_reports.append(("missing sample", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"] = {"case": "majlis-nearby", "status": 500, "elapsed_ms": 25033.0}
        invalid_reports.append(("malformed sample", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["extra"] = True
        invalid_reports.append(("extra sample field", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["status"] = 503
        invalid_reports.append(("non-500 status", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["status"] = 0
        invalid_reports.append(("transport status", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["elapsed_ms"] = 1000.0
        invalid_reports.append(("elapsed too short", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["elapsed_ms"] = 40000.0
        invalid_reports.append(("elapsed too long", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["ttfb_ms"] = 25000.0
        invalid_reports.append(("successful ttfb", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["wire_body_bytes"] = 10
        invalid_reports.append(("response body", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["error"] = "TimeoutError"
        invalid_reports.append(("transport error", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["schedule_content"] = "valid"
        invalid_reports.append(("wrong content classification", report))
        report = copy.deepcopy(base)
        report["failure"]["sample"]["case"] = "unknown-scenario"
        invalid_reports.append(("unknown scenario", report))
        report = copy.deepcopy(base)
        report["complete"] = True
        invalid_reports.append(("complete report", report))
        report = copy.deepcopy(base)
        report["first_pass_failures"] = []
        invalid_reports.append(("missing failure list", report))
        report = copy.deepcopy(base)
        report["first_pass"]["majlis-nearby"]["status_counts"] = {"200": 1}
        invalid_reports.append(("contradictory summary", report))
        report = copy.deepcopy(base)
        report["expected_concurrent_requests"] = 2099
        invalid_reports.append(("wrong expected total", report))
        report = copy.deepcopy(base)
        report["completed_concurrent_requests"] = 4
        report["missing_concurrent_requests"] = 2096
        invalid_reports.append(("first pass concurrent", report))
        report = copy.deepcopy(base)
        report["requests_per_case"] = 99
        invalid_reports.append(("wrong request count", report))
        report = copy.deepcopy(base)
        report["workers"] = 1
        invalid_reports.append(("wrong worker count", report))
        report = copy.deepcopy(base)
        report["request_timeout_seconds"] = 10
        invalid_reports.append(("wrong timeout", report))
        report = copy.deepcopy(base)
        report["duration_limit_seconds"] = 60
        invalid_reports.append(("wrong duration limit", report))
        report = copy.deepcopy(base)
        report["tier"] = "scale"
        invalid_reports.append(("non-release tier", report))
        report = copy.deepcopy(base)
        report["mixed_workload"]["expected_write_batches"] = 1
        invalid_reports.append(("wrong write batch count", report))
        report = copy.deepcopy(base)
        report["mixed_workload"]["batches"] = [{"success": False, "committed_writes": 0}]
        report["mixed_workload"]["completed_write_batches"] = 1
        invalid_reports.append(("first pass write evidence", report))
        report = copy.deepcopy(base)
        report["first_pass_failures"].append({"case": "homepage", "status": 503})
        invalid_reports.append(("additional first pass failure", report))
        report = copy.deepcopy(base)
        report["first_pass"]["majlis-browse"]["schedule_content"] = {"valid": 0, "invalid": 0, "empty": 1}
        invalid_reports.append(("invalid earlier successful schedule", report))
        for label, report in invalid_reports:
            with self.subTest(label=label):
                result = schedule_evidence.classify_workload_timeout(report, timeout_server_log(), TIMEOUT_LOG)
                self.assertFalse(result["eligible"], label)
                self.assertEqual(result["classification"], "invalid")
        report = timeout_report()
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, TIMEOUT_LOG, "")["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, "", "")["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, "", "unrelated log line")["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, "", TIMEOUT_LOG)["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, "SQLSTATE[57014]: user cancellation", TIMEOUT_LOG)["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(report, TIMEOUT_LOG, "SQLSTATE[57014]: user cancellation")["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(
            timeout_report(), timeout_server_log(), "ERROR:  canceling statement due to statement timeout")["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(
            timeout_report(), timeout_server_log(), TIMEOUT_LOG.replace("13:00:35.828", "13:00:25.828"))["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(
            timeout_report(), timeout_server_log(), statement_timeout_log("rujukan-typo"))["eligible"])
        self.assertFalse(schedule_evidence.classify_workload_timeout(
            timeout_report(), timeout_server_log(), TIMEOUT_LOG * 2)["eligible"])


class ComparisonTest(unittest.TestCase):
    def compare(self, baseline=UNSET, candidate=UNSET, baseline_content=UNSET, candidate_content=UNSET,
                telemetry=UNSET, semantic=UNSET, provenance_=UNSET, logs=UNSET, process=UNSET,
                diagnostic_errors=(), expected_=UNSET, fixture_=UNSET, controlled=False,
                controlled_evidence=None, controlled_root=None):
        if baseline is UNSET:
            baseline = release_report(100, BASE_REV)
        if candidate is UNSET:
            candidate = release_report(90, CAND_REV)
        tier = candidate.get("tier", "baseline") if isinstance(candidate, dict) else "baseline"
        if fixture_ is UNSET:
            fixture_ = fixture(tier if tier in benchmark.TIERS else "baseline")
        if baseline_content is UNSET:
            baseline_content = schedule_content() if baseline.get("complete") is True else {}
        if candidate_content is UNSET:
            candidate_content = schedule_content()
        if telemetry is UNSET:
            telemetry = schedule_telemetry()
        if semantic is UNSET:
            baseline_semantic, candidate_semantic = semantic_reports()
            semantic = schedule_evidence.compare_semantics(baseline_semantic, candidate_semantic, BASE_REV, CAND_REV)
        if provenance_ is UNSET:
            provenance_ = provenance()
        if logs is UNSET:
            logs = {"server": "", "postgres": ""}
        if process is UNSET:
            process = process_results()
        if expected_ is UNSET:
            expected_ = comparison_expected()
        return summary.compare_reports(
            baseline, candidate, candidate_content, baseline_content,
            candidate_telemetry=telemetry, semantic_parity=semantic, provenance=provenance_,
            baseline_logs=logs, process_results=process, diagnostic_errors=diagnostic_errors,
            expected=expected_, expected_fixture=fixture_, controlled=controlled,
            controlled_evidence=controlled_evidence, controlled_repetition_root=controlled_root,
        )

    def controlled_fixture(self, **overrides):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        root = pathlib.Path(directory.name)
        evidence = write_controlled_repetitions(root, controlled_evidence_data(**overrides), comparison_expected())
        return root, evidence

    def test_complete_valid_release_evidence_is_separate_from_unverified_controlled_certification(self):
        result = self.compare()
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertTrue(result["candidate_release_evidence_valid"])
        self.assertTrue(result["candidate_evidence_valid"])
        self.assertTrue(result["semantic_parity_valid"])
        self.assertTrue(result["full_parity"])
        self.assertEqual(result["comparison_scope"], "complete")
        self.assertEqual(result["objectives_status"], "within_target")
        self.assertEqual(result["material_regressions"], [])
        self.assertFalse(result["controlled_certification"]["performed"])
        self.assertEqual(result["controlled_certification"]["status"], "unverified")
        self.assertFalse(result["controlled_certification"]["accepted"])

    def test_comparator_statement_timeout_requires_full_matched_workload(self):
        baseline = timeout_report("majlis-nearby", "baseline")
        candidate = release_report(90, CAND_REV)
        result = self.compare(
            baseline, candidate, baseline_content={}, logs={"server": timeout_server_log(), "postgres": TIMEOUT_LOG},
            process=process_results(baseline_exit=1, baseline_workload_exit=1, baseline_content_exit=1),
            expected_=comparison_expected(), fixture_=fixture("baseline"),
        )
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertTrue(result["candidate_evidence_valid"])
        self.assertTrue(result["comparator_evidence_valid"])
        self.assertEqual(result["comparator_status"], "unavailable_workload_timeout")
        self.assertEqual(result["comparison_scope"], "matched_cases_only")
        self.assertFalse(result["full_parity"])
        self.assertEqual(len(result["not_comparable"]), 2)
        self.assertEqual(result["material_regressions"], [])
        self.assertNotIn("faster", result["scenarios"]["majlis-nearby"])
        self.assertEqual(result["objectives_status"], "within_target")
        self.assertEqual(result["controlled_certification"]["status"], "unverified")
        self.assertTrue(result["baseline_evidence_valid"])
        self.assertTrue(result["baseline_semantic_evidence_valid"])

    def test_valid_matched_scenarios_remain_regression_gates_after_first_pass_timeout(self):
        baseline = timeout_report()
        candidate = release_report(100, CAND_REV)
        options = {
            "baseline_content": {},
            "logs": {"server": timeout_server_log(), "postgres": TIMEOUT_LOG},
            "process": process_results(baseline_exit=1, baseline_workload_exit=1, baseline_content_exit=1),
        }
        result = self.compare(baseline, candidate, **options)
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertEqual(result["comparison_scope"], "matched_cases_only")
        self.assertEqual(result["material_regressions"], [])
        candidate["concurrent"]["homepage"]["ttfb_p95_ms"] = 141
        result = self.compare(baseline, candidate, **options)
        self.assertFalse(result["release_evidence_valid"])
        self.assertEqual(result["material_regressions"], ["homepage/ttfb_p95_ms"])

    def test_comparator_timeout_with_nearby_semantic_timeout_oracle_remains_functional_release_evidence(self):
        baseline = timeout_report("majlis-nearby", "baseline")
        candidate = release_report(90, CAND_REV)
        baseline_semantic, candidate_semantic = semantic_reports()
        baseline_semantic["cases"].pop("majlis-nearby")
        baseline_semantic["errors"] = {"majlis-nearby": "canceling statement due to statement timeout"}
        baseline_semantic["error_types"] = {"majlis-nearby": "statement_timeout"}
        semantic = schedule_evidence.compare_semantics(baseline_semantic, candidate_semantic, BASE_REV, CAND_REV)
        self.assertEqual(semantic["comparison_scope"], "candidate_oracle_plus_valid_baseline_cases")
        result = self.compare(
            baseline, candidate, baseline_content={}, semantic=semantic,
            logs={"server": timeout_server_log(), "postgres": TIMEOUT_LOG},
            process=process_results(baseline_exit=1, baseline_workload_exit=1, baseline_content_exit=1,
                                    baseline_semantic_capture_exit=1),
        )
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertEqual(result["semantic_parity_scope"], "candidate_oracle_plus_valid_baseline_cases")
        self.assertTrue(result["semantic_parity_valid"])
        self.assertFalse(result["full_parity"])

    def test_comparator_timeout_with_infrastructure_error_or_wrong_revision_is_rejected(self):
        baseline = timeout_report("majlis-nearby", "baseline")
        candidate = release_report(250, CAND_REV)
        for label, overrides in (
            ("checks", {"process": process_results(baseline_exit=1, baseline_workload_exit=1,
                                                    baseline_checks_exit=1, baseline_content_exit=1)}),
            ("workload exit", {"process": process_results(baseline_exit=0, baseline_workload_exit=0,
                                                          baseline_content_exit=1)}),
            ("missing process", {"process": {}}),
            ("missing log", {"logs": {"server": "", "postgres": ""}}),
            ("wrong baseline revision", {"baseline": timeout_report("majlis-nearby", "baseline") | {"revision": "9" * 40}}),
        ):
            with self.subTest(label=label):
                kwargs = {
                    "baseline": baseline, "candidate": candidate, "baseline_content": {},
                    "logs": {"server": timeout_server_log(), "postgres": TIMEOUT_LOG},
                    "process": process_results(baseline_exit=1, baseline_workload_exit=1, baseline_content_exit=1),
                }
                kwargs.update(overrides)
                result = self.compare(**kwargs)
                self.assertFalse(result["release_evidence_valid"], label)
                self.assertFalse(result["comparator_evidence_valid"])

    def test_candidate_failure_or_incomplete_evidence_fails_release(self):
        for label, changes in (
            ("incomplete report", lambda baseline, candidate: candidate.update(complete=False)),
            ("missing scenario", lambda baseline, candidate: candidate["concurrent"].pop("majlis-jawi")),
            ("http failure", lambda baseline, candidate: candidate["concurrent"]["majlis-jawi"].update(
                errors=1, status_counts={"200": 99, "500": 1})),
            ("write failure", lambda baseline, candidate: candidate["mixed_workload"].update(
                successful_write_batches=32, committed_writes_in_successful_batches=64,
                batches=[{"success": True, "committed_writes": 2}] * 32 + [{"success": False, "committed_writes": 0}])),
            ("wrong counts", lambda baseline, candidate: candidate.update(expected_concurrent_requests=2099)),
            ("wrong request count", lambda baseline, candidate: candidate.update(requests_per_case=99)),
            ("bad worker count", lambda baseline, candidate: candidate.update(workers=1)),
            ("bad timeout", lambda baseline, candidate: candidate.update(request_timeout_seconds=10)),
            ("bad duration", lambda baseline, candidate: candidate.update(duration_limit_seconds=60)),
        ):
            with self.subTest(label=label):
                candidate = release_report(90, CAND_REV)
                changes(release_report(100, BASE_REV), candidate)
                result = self.compare(candidate=candidate)
                self.assertFalse(result["release_evidence_valid"])
                self.assertFalse(result["candidate_evidence_valid"])
                self.assertTrue(result["errors"])

    def test_candidate_process_failure_and_parity_failure_fail_release(self):
        result = self.compare(process=process_results(candidate_exit=1, candidate_workload_exit=1))
        self.assertFalse(result["release_evidence_valid"])
        self.assertFalse(result["candidate_evidence_valid"])
        result = self.compare(process=process_results(parity_exit=1))
        self.assertFalse(result["release_evidence_valid"])
        self.assertTrue(any("parity verifier" in error for error in result["errors"]))
        result = self.compare(process=process_results(candidate_semantic_capture_exit=1))
        self.assertFalse(result["release_evidence_valid"])

    def test_provenance_mismatch_and_missing_evidence_fail_release(self):
        for label, kwargs in (
            ("missing provenance", {"provenance_": {}}),
            ("baseline revision", {"provenance_": provenance(baseline_application_revision="9" * 40)}),
            ("candidate revision", {"provenance_": provenance(candidate_application_revision="9" * 40)}),
            ("lock hash", {"provenance_": provenance(composer_lock_sha256="9" * 64)}),
            ("package hash", {"provenance_": provenance(package_lock_sha256="9" * 64)}),
            ("migration mismatch", {"provenance_": provenance(baseline_migrations_sha256="9" * 64)}),
            ("commerce revision", {"provenance_": provenance(shared_commerce_revision="9" * 40)}),
            ("missing candidate report", {"candidate": {}}),
            ("baseline missing", {"baseline": {}}),
            ("missing candidate content", {"candidate_content": {}}),
            ("missing candidate telemetry", {"telemetry": {}}),
            ("missing schedule parity", {"semantic": {}}),
            ("missing process", {"process": {}}),
            ("missing baseline content", {"baseline_content": {}}),
        ):
            with self.subTest(label=label):
                result = self.compare(**kwargs)
                self.assertFalse(result["release_evidence_valid"], label)

    def test_exact_fixture_and_metadata_are_required(self):
        candidate = release_report(90, CAND_REV)
        candidate["fixture_report"]["environment"] = {"tampered": True}
        result = self.compare(candidate=candidate)
        self.assertFalse(result["release_evidence_valid"])
        self.assertTrue(any("fixture" in error for error in result["errors"]))
        baseline, candidate = release_report(100, BASE_REV), release_report(90, CAND_REV)
        candidate["request_timeout_seconds"] = 60
        result = self.compare(baseline=baseline, candidate=candidate)
        self.assertFalse(result["release_evidence_valid"])
        self.assertIn("Unmatched request_timeout_seconds", result["errors"])
        baseline, candidate = release_report(100, BASE_REV), release_report(90, CAND_REV)
        candidate["fixture_report"]["counts"] = {}
        result = self.compare(baseline=baseline, candidate=candidate)
        self.assertFalse(result["release_evidence_valid"])

    def test_baseline_missing_corrupt_or_wrong_revision_is_not_accepted(self):
        candidate = release_report(90, CAND_REV)
        for label, baseline in (
            ("missing", {}),
            ("corrupt", {"revision": BASE_REV}),
            ("wrong revision", release_report(100, "9" * 40)),
        ):
            with self.subTest(label=label):
                result = self.compare(baseline=baseline, candidate=candidate)
                self.assertFalse(result["release_evidence_valid"])
                self.assertFalse(result["full_parity"])

    def test_small_regression_is_not_material_but_larger_regression_fails_hosted_gate(self):
        candidate = release_report(150, CAND_REV)
        result = self.compare(candidate=candidate)
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertEqual(result["material_regressions"], [])
        candidate = release_report(151, CAND_REV)
        result = self.compare(candidate=candidate)
        self.assertFalse(result["release_evidence_valid"])
        self.assertTrue(result["candidate_evidence_valid"])
        self.assertTrue(any("Material performance regression" in error for error in result["errors"]))
        self.assertEqual(result["material_regressions"], [
            f"{name}/{metric}" for name in sorted(summary.EXPECTED_SCENARIOS)
            for metric in ("p95_ms", "ttfb_p95_ms")
        ])
        self.assertFalse(result["scenarios"]["majlis-browse"]["faster"])
        candidate = release_report(20, CAND_REV)
        for row in candidate["concurrent"].values():
            row["ttfb_p95_ms"] = 71
        baseline = release_report(20, BASE_REV)
        for row in baseline["concurrent"].values():
            row["ttfb_p95_ms"] = 20
        result = self.compare(baseline=baseline, candidate=candidate)
        self.assertFalse(result["release_evidence_valid"])
        self.assertEqual(result["material_regressions"], [f"{name}/ttfb_p95_ms" for name in sorted(summary.EXPECTED_SCENARIOS)])

    def test_relative_threshold_scales_and_applies_to_ttfb(self):
        baseline = release_report(500, BASE_REV)
        candidate = release_report(500, CAND_REV)
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = 600
        result = self.compare(baseline=baseline, candidate=candidate)
        self.assertNotIn("majlis-typo/ttfb_p95_ms", result["material_regressions"])
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = 601
        result = self.compare(baseline=baseline, candidate=candidate)
        self.assertIn("majlis-typo/ttfb_p95_ms", result["material_regressions"])
        self.assertIn("majlis-typo/ttfb_p95_ms", result["absolute_budget_misses"])

    def test_performance_objective_misses_are_reported_but_not_hosted_hard_gate(self):
        candidate = release_report(1100, CAND_REV)
        result = self.compare(baseline=release_report(1100, BASE_REV), candidate=candidate)
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertEqual(result["objectives_status"], "missed")
        self.assertEqual(len(result["objective_misses"]), 2 * len(summary.EXPECTED_SCENARIOS))
        self.assertEqual(len(result["absolute_budget_misses"]), 2 * len(summary.EXPECTED_SCENARIOS))
        candidate = release_report(90, CAND_REV)
        baseline = release_report(90, BASE_REV)
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = 601
        baseline["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = 601
        result = self.compare(baseline=baseline, candidate=candidate)
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertEqual(result["objective_misses"], ["majlis-typo/ttfb_p95_ms"])
        self.assertEqual(result["objectives_status"], "missed")

    def test_absolute_candidate_budgets_remain_visible_with_timeout_comparator(self):
        baseline = timeout_report()
        candidate = release_report(90, CAND_REV)
        candidate["concurrent"]["majlis-nearby"]["ttfb_p95_ms"] = 601
        result = self.compare(
            baseline, candidate, baseline_content={}, logs={"server": timeout_server_log(), "postgres": TIMEOUT_LOG},
            process=process_results(baseline_exit=1, baseline_workload_exit=1, baseline_content_exit=1),
        )
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertTrue(result["candidate_evidence_valid"])
        self.assertEqual(result["objective_misses"], ["majlis-nearby/ttfb_p95_ms"])
        self.assertEqual(result["absolute_budget_misses"], ["majlis-nearby/ttfb_p95_ms"])
        self.assertEqual(result["material_regressions"], [])

    def test_incomplete_candidate_cannot_claim_absolute_or_release_acceptance(self):
        candidate = release_report(90, CAND_REV)
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = None
        result = self.compare(candidate=candidate)
        self.assertFalse(result["candidate_evidence_valid"])
        self.assertFalse(result["release_evidence_valid"])
        self.assertIsNone(result["objective_misses"])
        self.assertIsNone(result["absolute_budget_misses"])

    def test_semantic_mismatch_or_missing_semantic_parity_fails_release(self):
        baseline_semantic, candidate_semantic = semantic_reports()
        candidate_semantic["cases"]["majlis-browse"]["rows"].reverse()
        semantic = schedule_evidence.compare_semantics(baseline_semantic, candidate_semantic, BASE_REV, CAND_REV)
        result = self.compare(semantic=semantic)
        self.assertFalse(result["release_evidence_valid"])
        self.assertFalse(result["semantic_parity_valid"])
        self.assertFalse(result["full_parity"])
        self.assertTrue(result["semantic_parity"]["mismatches"])
        baseline_semantic, candidate_semantic = semantic_reports()
        baseline_semantic["cases"].pop("majlis-search")
        baseline_semantic["errors"] = {"majlis-search": "canceling statement due to statement timeout"}
        baseline_semantic["error_types"] = {"majlis-search": "statement_timeout"}
        semantic = schedule_evidence.compare_semantics(baseline_semantic, candidate_semantic, BASE_REV, CAND_REV)
        result = self.compare(semantic=semantic)
        self.assertFalse(result["release_evidence_valid"])
        self.assertFalse(result["semantic_parity_valid"])

    def test_malformed_nested_evidence_is_structurally_rejected(self):
        for field, value in (("mixed_workload", None), ("first_pass", []), ("concurrent", None), ("concurrent", {"majlis-browse": 1})):
            with self.subTest(field=field, value=value):
                candidate = release_report(90, CAND_REV)
                candidate[field] = value
                result = self.compare(candidate=candidate)
                self.assertFalse(result["release_evidence_valid"])
                self.assertFalse(result["candidate_evidence_valid"])
                self.assertTrue(result["errors"])

    def test_schedule_evidence_is_mandatory_for_comparison(self):
        result = self.compare(candidate_content={})
        self.assertFalse(result["schedule_evidence_valid"])
        self.assertFalse(result["release_evidence_valid"])
        self.assertNotIn("faster", result["scenarios"]["majlis-browse"])
        result = self.compare(telemetry={})
        self.assertFalse(result["candidate_telemetry_valid"])
        self.assertFalse(result["release_evidence_valid"])

    def test_normalized_comparator_content_is_mandatory(self):
        for invalid in ({}, {**schedule_content(), "observed": 807}, {**schedule_content(), "empty_or_incomplete": 1}):
            with self.subTest(invalid=invalid):
                baseline = release_report(100, BASE_REV)
                result = self.compare(baseline=baseline, baseline_content=invalid)
                self.assertFalse(result["release_evidence_valid"])
                self.assertFalse(result["baseline_content_valid"])
                self.assertEqual(result["comparator_status"], "invalid")

    def test_malformed_diagnostics_invalidate_release(self):
        result = self.compare(diagnostic_errors=["candidate/majlis.json: Malformed execution plan"])
        self.assertFalse(result["release_evidence_valid"])
        self.assertIn("candidate/majlis.json: Malformed execution plan", result["errors"])

    def test_controlled_strict_mode_certifies_only_explicit_complete_repeated_controlled_evidence(self):
        root, evidence = self.controlled_fixture()
        result = self.compare(controlled=True, controlled_evidence=evidence, controlled_root=root)
        self.assertTrue(result["release_evidence_valid"], result["errors"])
        self.assertTrue(result["controlled_certification"]["performed"])
        self.assertEqual(result["controlled_certification"]["status"], "certified")
        self.assertTrue(result["controlled_certification"]["accepted"])
        self.assertEqual(result["controlled_certification"]["errors"], [])

    def test_controlled_strict_mode_keeps_hosted_or_incomplete_attestation_unverified(self):
        root, base = self.controlled_fixture()
        cases = [
            None,
            {},
            {**base, "runner_class": "github_hosted"},
            {**base, "hosted_runner": True},
            {**base, "hardware": {}},
            {**base, "runtime": None},
            {**base, "repetitions": 2, "repetitions_completed": 2, "repetition_summaries": base["repetition_summaries"][:2]},
            {**base, "repetitions": 3, "repetitions_completed": 2},
            {**base, "baseline_revision": "9" * 40},
            {**base, "candidate_revision": "9" * 40},
            {**base, "tier": "growth"},
            {**base, "policy_version": "old"},
            {**base, "repetition_summaries": []},
            {**base, "repetition_summaries": base["repetition_summaries"][:2]},
            {**base, "repetition_summaries": [
                {**base["repetition_summaries"][0], "full_parity": False},
                *base["repetition_summaries"][1:],
            ]},
            {**base, "repetition_summaries": [
                {**base["repetition_summaries"][0], "latency_comparison_sha256": "bad"},
                *base["repetition_summaries"][1:],
            ]},
        ]
        for evidence in cases:
            with self.subTest(evidence=evidence):
                result = self.compare(controlled=True, controlled_evidence=evidence, controlled_root=root)
                self.assertFalse(result["controlled_certification"]["performed"])
                self.assertEqual(result["controlled_certification"]["status"], "unverified")
                self.assertFalse(result["controlled_certification"]["accepted"])
                self.assertTrue(result["controlled_certification"]["errors"])

    def test_controlled_strict_mode_rejects_objective_misses_regressions_and_incomplete_evidence(self):
        root, evidence = self.controlled_fixture(runner_class="controlled_self_hosted")
        candidate = release_report(1100, CAND_REV)
        result = self.compare(candidate=candidate, controlled=True, controlled_evidence=evidence, controlled_root=root)
        self.assertTrue(result["controlled_certification"]["performed"])
        self.assertEqual(result["controlled_certification"]["status"], "failed")
        self.assertTrue(any("missed existing performance objectives" in error for error in result["controlled_certification"]["errors"]))
        candidate = release_report(151, CAND_REV)
        result = self.compare(candidate=candidate, controlled=True, controlled_evidence=evidence, controlled_root=root)
        self.assertEqual(result["controlled_certification"]["status"], "failed")
        self.assertTrue(any("material regressions" in error for error in result["controlled_certification"]["errors"]))
        baseline = timeout_report()
        result = self.compare(
            baseline, release_report(90, CAND_REV), baseline_content={},
            logs={"server": timeout_server_log(), "postgres": TIMEOUT_LOG},
            process=process_results(baseline_exit=1, baseline_workload_exit=1, baseline_content_exit=1),
            controlled=True, controlled_evidence=evidence, controlled_root=root,
        )
        self.assertFalse(result["controlled_certification"]["accepted"])
        self.assertTrue(any("complete matched comparator" in error for error in result["controlled_certification"]["errors"]))
        baseline_semantic, candidate_semantic = semantic_reports()
        baseline_semantic["cases"].pop("majlis-nearby")
        baseline_semantic["errors"] = {"majlis-nearby": "canceling statement due to statement timeout"}
        baseline_semantic["error_types"] = {"majlis-nearby": "statement_timeout"}
        semantic = schedule_evidence.compare_semantics(baseline_semantic, candidate_semantic, BASE_REV, CAND_REV)
        result = self.compare(semantic=semantic, controlled=True, controlled_evidence=evidence, controlled_root=root)
        self.assertEqual(result["controlled_certification"]["status"], "failed")
        self.assertTrue(any("complete semantic parity" in error for error in result["controlled_certification"]["errors"]))

    def test_controlled_repetition_files_are_hash_bound_and_strict(self):
        root, evidence = self.controlled_fixture()
        verify = lambda: summary._controlled_repetition_file_errors(root, evidence, comparison_expected(), fixture())
        self.assertEqual(verify(), [])
        self.assertTrue(summary._controlled_repetition_file_errors(None, evidence, comparison_expected(), fixture()))
        first = root / "repetitions" / "1"
        second = root / "repetitions" / "2"
        shutil.copyfile(first / "baseline-http.json", second / "baseline-http.json")
        self.assertTrue(any("duplicates" in error for error in verify()))
        (second / "latency-comparison.json").unlink()
        self.assertTrue(verify())

    def test_controlled_evidence_rejects_missing_raw_evidence_and_forged_summary(self):
        root, evidence = self.controlled_fixture()
        folder = root / "repetitions" / "2"
        (folder / "candidate-server.log").unlink()
        errors = summary._controlled_repetition_file_errors(root, evidence, comparison_expected(), fixture())
        self.assertTrue(any("raw evidence replay failed" in error for error in errors))

    def test_controlled_evidence_preparation_requires_strict_repetitions_and_hosted_unverified(self):
        helper = pathlib.Path(__file__).with_name("prepare-controlled-discovery-evidence.py")
        with tempfile.TemporaryDirectory() as directory:
            output = pathlib.Path(directory)
            environment = {
                "cpu_count": 8,
                "cpu": "test cpu",
                "memory": "16 GB",
                "disk": "100 GB",
                "platform": "Linux",
                "php": "PHP 8.6",
                "frankenphp": "FrankenPHP",
                "frankenphp_sha256": "a" * 64,
                "app_server": "Octane",
                "cache": "Redis",
            }
            (output / "environment.json").write_text(json.dumps(environment) + "\n")
            environment.update(github_actions=False, runner_environment=None, runner_name=None)
            (output / "environment.json").write_text(json.dumps(environment) + "\n")
            with patch.dict(os.environ, {"COMMERCE_REVISION": COMMERCE_REV}):
                expected = summary._source_expectations(BASE_REV, CAND_REV)
                write_controlled_repetitions(output, controlled_evidence_data(), expected)
            command = [
                sys.executable, str(helper), "--output-dir", str(output), "--repetitions", "3",
                "--runner-class", "controlled_local", "--environment", str(output / "environment.json"),
                "--baseline-revision", BASE_REV, "--candidate-revision", CAND_REV, "--tier", "baseline",
            ]
            env = {key: value for key, value in os.environ.items() if key not in ("GITHUB_ACTIONS", "RUNNER_ENVIRONMENT", "RUNNER_NAME")}
            env["COMMERCE_REVISION"] = COMMERCE_REV
            success = subprocess.run(command, env=env, capture_output=True, text=True, check=False)
            self.assertEqual(success.returncode, 0, success.stderr + success.stdout)
            evidence = json.loads((output / "controlled-evidence.json").read_text())
            self.assertEqual(evidence["repetitions_completed"], 3)
            self.assertEqual(len(evidence["repetition_summaries"]), 3)
            self.assertFalse(evidence["hosted_runner"])
            self.assertEqual(evidence["hardware"]["cpu_count"], 8)
            self.assertEqual(evidence["runtime"]["php"], "PHP 8.6")
            self.assertEqual(summary._controlled_repetition_file_errors(output, evidence, expected, fixture()), [])
            local_in_actions = subprocess.run(command, env={**env, "GITHUB_ACTIONS": "true", "RUNNER_ENVIRONMENT": "self-hosted", "RUNNER_NAME": "test"}, capture_output=True, text=True, check=False)
            self.assertNotEqual(local_in_actions.returncode, 0)
            result = json.loads((output / "repetitions" / "1" / "latency-comparison.json").read_text())
            hosted = subprocess.run(command, env={**env, "RUNNER_ENVIRONMENT": "github-hosted"},
                                    capture_output=True, text=True, check=False)
            self.assertNotEqual(hosted.returncode, 0)
            (output / "repetitions" / "1" / "latency-comparison.json").write_text(
                json.dumps({**result, "objectives_status": "missed"}) + "\n"
            )
            failed = subprocess.run(command, env=env, capture_output=True, text=True, check=False)
            self.assertNotEqual(failed.returncode, 0)

    def test_summary_main_requires_fixture_plans_and_writes_structured_release_evidence(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            active_fixture = fixture("baseline")
            baseline = release_report(100, BASE_REV)
            candidate = release_report(90, CAND_REV)
            baseline_semantic, candidate_semantic = semantic_reports()
            semantic = schedule_evidence.compare_semantics(baseline_semantic, candidate_semantic, BASE_REV, CAND_REV)
            commerce = summary._resolved_commerce_revision() or COMMERCE_REV
            expected = {
                "baseline_revision": BASE_REV,
                "candidate_revision": CAND_REV,
                "comparison_kind": "normalized",
                "commerce_revision": commerce,
                "composer_lock_sha256": summary._sha256(pathlib.Path("composer.lock")),
                "package_lock_sha256": summary._sha256(pathlib.Path("package-lock.json")),
                "migrations_sha256": summary._migrations_sha256(pathlib.Path(".")),
            }
            active_provenance = provenance(
                shared_commerce_revision=commerce,
                baseline_original_commerce_revision=commerce,
                composer_lock_sha256=expected["composer_lock_sha256"],
                package_lock_sha256=expected["package_lock_sha256"],
                candidate_migrations_sha256=expected["migrations_sha256"],
                baseline_migrations_sha256=expected["migrations_sha256"],
            )
            artifacts = {
                "fixture.json": active_fixture,
                "baseline-http.json": baseline,
                "candidate-http.json": candidate,
                "baseline-schedule-content.json": schedule_content(),
                "candidate-schedule-content.json": schedule_content(),
                "candidate-schedule-telemetry.json": schedule_telemetry(),
                "dependency-provenance.json": active_provenance,
                "result.json": process_results(),
                "schedule-parity.json": semantic,
                "baseline-server.log": "",
                "baseline-postgres.log": "",
            }
            for name, value in artifacts.items():
                (root / name).write_text(json.dumps(value) + "\n")
            (root / "scenarios.tsv").write_text(
                "".join(f"{case['id']}\t{benchmark.case_path(case)}\n" for case in benchmark.discovery_cases())
            )
            env = {
                "BASELINE_REVISION": BASE_REV,
                "DISCOVERY_CANDIDATE_REVISION": CAND_REV,
                "PATH": os.environ["PATH"],
            }
            with patch.object(sys, "argv", ["summary", str(root)]), patch.dict(os.environ, env, clear=False), patch("builtins.print"):
                self.assertEqual(summary.main(), 0)
            evidence = json.loads((root / "latency-comparison.json").read_text())
            self.assertTrue(evidence["release_evidence_valid"], evidence["errors"])
            self.assertEqual(evidence["controlled_certification"]["status"], "unverified")
            plans = root / "candidate-plans"
            plans.mkdir()
            (plans / "majlis-browse.json").write_text("null\n")
            with patch.object(sys, "argv", ["summary", str(root)]), patch.dict(os.environ, env, clear=False), patch("builtins.print"):
                self.assertEqual(summary.main(), 0)
            evidence = json.loads((root / "latency-comparison.json").read_text())
            self.assertFalse(evidence["release_evidence_valid"])
            self.assertTrue(evidence["diagnostic_errors"])
            self.assertTrue(evidence["candidate_evidence_valid"])
            # Missing required plan diagnostics fail when explicitly requested.
            (plans / "majlis-browse.json").unlink()
            env["DISCOVERY_DIAGNOSTICS"] = "true"
            with patch.object(sys, "argv", ["summary", str(root)]), patch.dict(os.environ, env, clear=False), patch("builtins.print"):
                self.assertEqual(summary.main(), 0)
            evidence = json.loads((root / "latency-comparison.json").read_text())
            self.assertFalse(evidence["release_evidence_valid"])
            self.assertTrue(any("missing required execution-plan evidence" in error for error in evidence["diagnostic_errors"]))
            # Candidate and seeded fixture must match exactly.
            env["DISCOVERY_DIAGNOSTICS"] = "false"
            tampered = copy.deepcopy(candidate)
            tampered["fixture_report"]["environment"] = {"different": True}
            (root / "candidate-http.json").write_text(json.dumps(tampered) + "\n")
            with patch.object(sys, "argv", ["summary", str(root)]), patch.dict(os.environ, env, clear=False), patch("builtins.print"):
                self.assertEqual(summary.main(), 0)
            evidence = json.loads((root / "latency-comparison.json").read_text())
            self.assertFalse(evidence["release_evidence_valid"])


class CacheProfileTest(unittest.TestCase):
    def test_resets_before_every_cold_request_and_immediately_repeats(self):
        actions = []
        cases = [{"id": "majlis-browse"}]

        def request(case):
            actions.append(case["id"])
            return {"case": case["id"], "status": 200, "elapsed_ms": 60, "ttfb_ms": 50, "wire_body_bytes": 100}

        samples = profile.run_profiles(cases, lambda: actions.append("reset"), request,
                                       profile.time.monotonic() + 10, lambda samples: None, count=2)
        self.assertEqual(actions, ["reset", "majlis-browse", "majlis-browse"] * 2)
        self.assertTrue(profile.compare_profiles(samples, ["majlis-browse"], 2)["accepted"])

    def test_rejects_incomplete_and_over_budget_samples(self):
        sample = {"case": "majlis-browse", "status": 200, "elapsed_ms": 601, "ttfb_ms": 601, "wire_body_bytes": 1}
        result = profile.compare_profiles({"cold": [sample], "warm": []}, ["majlis-browse"], 1)
        self.assertFalse(result["accepted"])
        self.assertEqual(len(result["errors"]), 2)

    def test_workload_specific_targets_and_diagnostic_levels(self):
        def row(name, latency):
            return {"case": name, "status": 200, "elapsed_ms": latency, "ttfb_ms": latency, "wire_body_bytes": 1}
        scenarios = ["majlis-browse", "majlis-search", "majlis-typo"]
        cold = [row(name, 350) for name in scenarios]
        warm = [row("majlis-browse", 250), row("majlis-search", 200), row("majlis-typo", 500)]
        result = profile.compare_profiles({"cold": cold, "warm": warm}, scenarios, 1)
        self.assertTrue(result["accepted"])
        self.assertEqual(result["scenarios"]["warm"]["majlis-browse"]["target_level"], "acceptable")
        self.assertEqual(result["scenarios"]["warm"]["majlis-search"]["target_level"], "excellent")
        self.assertEqual(result["scenarios"]["cold"]["majlis-typo"]["target_level"], "excellent")
        warm[0] = row("majlis-browse", 251)
        self.assertFalse(profile.compare_profiles({"cold": cold, "warm": warm}, scenarios, 1)["accepted"])
        with self.assertRaises(KeyError):
            profile.policy.budgets_for("unknown", "warm")

    def test_profile_acceptance_includes_content_gate_and_unverified_certification(self):
        content = {"accepted": True, "expected": 4 * summary.POLICY["SCHEDULE_CASE_COUNT"],
                   "observed": 4 * summary.POLICY["SCHEDULE_CASE_COUNT"], "invalid": 0, "empty_or_incomplete": 0}
        report = {"accepted": True, "samples_per_scenario": 2, "errors": []}
        finalized = schedule_evidence.finalize_profile(dict(report, errors=[]), content)
        self.assertTrue(finalized["accepted"])
        self.assertEqual(finalized["controlled_certification"]["status"], "unverified")
        self.assertFalse(schedule_evidence.finalize_profile(dict(report, errors=[]), {})["accepted"])
        self.assertFalse(schedule_evidence.finalize_profile(dict(report, accepted=False, errors=[]), content)["accepted"])


class ShellOrchestrationTest(unittest.TestCase):
    scripts_dir = pathlib.Path(__file__).resolve().parent
    real_python = shutil.which("python3")

    def run_orchestrator(self, env_overrides=None):
        with tempfile.TemporaryDirectory() as directory:
            base = pathlib.Path(directory)
            workspace = base / "workspace"
            baseline = base / "ilmu360-baseline"
            for checkout in (workspace, baseline):
                checkout.mkdir()
                (checkout / "public").mkdir()
                (checkout / "public/frankenphp-worker.php").write_text("<?php\n")
                binary = checkout / "frankenphp"
                binary.write_text("#!/bin/sh\nsleep 300\n")
                binary.chmod(0o755)
                for arguments in (["git", "init", "-q"], ["git", "config", "user.email", "test@example.com"],
                                  ["git", "config", "user.name", "Test"], ["git", "add", "public/frankenphp-worker.php", "frankenphp"],
                                  ["git", "commit", "-qm", "fixture"]):
                    subprocess.run(arguments, cwd=checkout, check=True, capture_output=True)
            os.symlink(self.scripts_dir, workspace / "scripts")
            runner_temp = base / "runner-temp"
            output = runner_temp / "discovery"
            output.mkdir(parents=True)
            (output / "fixture.json").write_text(json.dumps(fixture("baseline")) + "\n")
            call_log = base / "calls.log"
            bin_dir = base / "bin"
            bin_dir.mkdir()
            stubs = {
                "php": """#!/usr/bin/env bash
if [[ "$*" == *"capture-discovery-schedule-parity.php"* ]]; then
    output="${!#}"
    printf '{}' > "$output"
    if [[ "$*" == *"baseline-schedule-parity.json"* ]]; then
        echo "php-parity-baseline" >> "$FAKE_CALL_LOG"
        exit "${FAKE_BASELINE_SEMANTIC_EXIT:-0}"
    fi
    echo "php-parity-candidate" >> "$FAKE_CALL_LOG"
    exit "${FAKE_CANDIDATE_SEMANTIC_EXIT:-0}"
fi
if [[ "$*" == *"artisan cache:clear"* ]]; then
    echo "php-cache-clear" >> "$FAKE_CALL_LOG"
fi
exit 0
""",
                "python3": f"""#!/usr/bin/env bash
script="$1"; shift
case "$script" in
  *benchmark-public-discovery.py)
    if [[ "$*" == *"--list-cases"* ]]; then
      exec "{self.real_python}" "$script" "$@"
    fi
    output=""
    while [[ $# -gt 0 ]]; do
      if [[ "$1" == "--output" ]]; then output="$2"; shift 2; else shift; fi
    done
    if [[ "$output" == *baseline-http.json ]]; then
      echo "benchmark-baseline" >> "$FAKE_CALL_LOG"
      echo "benchmark-baseline-pgoptions=$PGOPTIONS" >> "$FAKE_CALL_LOG"
      printf '{{}}' > "$output"
      exit "${{FAKE_BASELINE_EXIT:-0}}"
    fi
    echo "benchmark-candidate" >> "$FAKE_CALL_LOG"
    echo "benchmark-candidate-pgoptions=$PGOPTIONS" >> "$FAKE_CALL_LOG"
    printf '{{}}' > "$output"
    exit "${{FAKE_CANDIDATE_EXIT:-0}}"
    ;;
  *verify-discovery-benchmark.py)
    mode="$1"; shift
    if [[ "$mode" == "rendered-http" ]]; then
      destination="$2"
      printf '{{}}' > "$destination"
      if [[ "$destination" == *baseline* ]]; then exit "${{FAKE_BASELINE_CONTENT_EXIT:-0}}"; fi
      exit "${{FAKE_CANDIDATE_CONTENT_EXIT:-0}}"
    elif [[ "$mode" == "http" ]]; then
      printf '{{}}' > "$2"
      exit 0
    elif [[ "$mode" == "parity" ]]; then
      printf '{{}}' > "$2"
      echo "verify-parity" >> "$FAKE_CALL_LOG"
      exit "${{FAKE_PARITY_EXIT:-0}}"
    fi
    ;;
esac
exit 0
""",
                "docker": """#!/usr/bin/env bash
if [[ "$1" == "exec" ]]; then
    echo "docker-exec" >> "$FAKE_CALL_LOG"
    exit 0
fi
if [[ "$1" == "logs" ]]; then
    echo "docker-logs" >> "$FAKE_CALL_LOG"
    if [[ "${FAKE_DOCKER_LOGS_FAIL:-0}" == 1 ]]; then exit 1; fi
    printf '%s' "${FAKE_POSTGRES_LOGS:-}"
    exit 0
fi
exit 0
""",
                "psql": """#!/usr/bin/env bash
arguments="$*"
if [[ "$arguments" == *"select count(*) from persons"* ]]; then
    printf '1\\n'
    exit 0
fi
if [[ "$arguments" == *"SELECT deadlocks FROM pg_stat_database"* ]]; then
    count=0
    if grep -q '^benchmark-candidate$' "$FAKE_CALL_LOG"; then
        count="${FAKE_CANDIDATE_DEADLOCK_COUNT:-0}"
    fi
    printf '%s\\n' "$count"
    exit 0
fi
if [[ "$arguments" == *"SELECT temp_files, temp_bytes FROM pg_stat_database"* ]]; then
    if grep -q '^benchmark-candidate$' "$FAKE_CALL_LOG"; then
        printf '5,8192\\n'
    elif grep -q '^benchmark-baseline$' "$FAKE_CALL_LOG"; then
        printf '2,2048\\n'
    else
        printf '0,0\\n'
    fi
    exit 0
fi
if [[ "$arguments" == *"pg_stat_activity"* ]]; then
    printf '2026-12-16 13:00:00+00,1,1,0\\n'
    exit 0
fi
if [[ "$arguments" == *"UPDATE persons"* ]]; then
    echo "psql-reset" >> "$FAKE_CALL_LOG"
fi
exit "${FAKE_PSQL_EXIT:-0}"
""",
                "curl": "#!/usr/bin/env bash\nexit 0\n",
            }
            for name, content in stubs.items():
                path = bin_dir / name
                path.write_text(content)
                path.chmod(0o755)
            env = {
                "PATH": f"{bin_dir}:{os.environ['PATH']}",
                "GITHUB_ACTIONS": "true",
                "APP_ENV": "testing",
                "DB_DATABASE": "ilmu360_discovery_benchmark",
                "PGHOST": "127.0.0.1",
                "DB_HOST": "127.0.0.1",
                "APP_URL": "http://127.0.0.1:8099",
                "GITHUB_WORKSPACE": str(workspace),
                "RUNNER_TEMP": str(runner_temp),
                "REDIS_CONTAINER": "redis-test",
                "POSTGRES_CONTAINER": "postgres-test",
                "TIER": "baseline",
                "DISCOVERY_PROFILE_ONLY": "false",
                "DISCOVERY_DIAGNOSTICS": "false",
                "DISCOVERY_FULL_COMPARATOR_DIAGNOSTICS": "false",
                "FAKE_CALL_LOG": str(call_log),
                "FAKE_BASELINE_EXIT": "0",
                "FAKE_BASELINE_CONTENT_EXIT": "0",
                "FAKE_BASELINE_SEMANTIC_EXIT": "0",
                "FAKE_CANDIDATE_EXIT": "0",
                "FAKE_CANDIDATE_CONTENT_EXIT": "0",
                "FAKE_CANDIDATE_SEMANTIC_EXIT": "0",
                "FAKE_PARITY_EXIT": "0",
                "FAKE_DOCKER_LOGS_FAIL": "0",
                "FAKE_POSTGRES_LOGS": "",
                "PGOPTIONS": "",
            }
            env.update(env_overrides or {})
            process = subprocess.run(
                ["bash", str(self.scripts_dir / "compare-public-discovery.sh")],
                env=env, capture_output=True, text=True, check=False,
            )
            self.assertEqual(process.returncode, 0, process.stderr + process.stdout)
            result = json.loads((output / "result.json").read_text())
            self.assertEqual(json.loads((output / "baseline-temp.json").read_text()), {
                "before_files": 0, "before_bytes": 0,
                "after_files": 2, "after_bytes": 2048,
                "delta_files": 2, "delta_bytes": 2048,
            })
            self.assertEqual(json.loads((output / "candidate-temp.json").read_text()), {
                "before_files": 2, "before_bytes": 2048,
                "after_files": 5, "after_bytes": 8192,
                "delta_files": 3, "delta_bytes": 6144,
            })
            calls = call_log.read_text().splitlines() if call_log.exists() else []
            return result, calls

    def test_baseline_timeout_captures_typed_failure_resets_state_and_continues_candidate(self):
        result, calls = self.run_orchestrator({
            "FAKE_BASELINE_EXIT": "1",
            "FAKE_BASELINE_CONTENT_EXIT": "1",
            "FAKE_BASELINE_SEMANTIC_EXIT": "1",
            "FAKE_POSTGRES_LOGS": TIMEOUT_LOG,
        })
        self.assertEqual(result, {
            "baseline_exit": 1,
            "baseline_workload_exit": 1,
            "baseline_checks_exit": 0,
            "baseline_content_exit": 1,
            "baseline_semantic_capture_exit": 1,
            "candidate_exit": 0,
            "candidate_workload_exit": 0,
            "candidate_checks_exit": 0,
            "candidate_semantic_capture_exit": 0,
            "parity_exit": 0,
            "diagnostics_exit": 0,
        })
        baseline_index = calls.index("benchmark-baseline")
        candidate_index = calls.index("benchmark-candidate")
        self.assertLess(baseline_index, candidate_index)
        resets_between = [index for index, call in enumerate(calls)
                          if call == "psql-reset" and baseline_index < index < candidate_index]
        self.assertTrue(resets_between)
        self.assertIn("docker-exec", calls[baseline_index:candidate_index])
        self.assertLess(candidate_index, calls.index("php-parity-baseline"))
        self.assertLess(calls.index("php-parity-baseline"), calls.index("php-parity-candidate"))
        self.assertLess(calls.index("php-parity-candidate"), calls.index("verify-parity"))

    def test_both_trials_collect_temporary_file_logs_without_changing_timeout_budgets(self):
        result, calls = self.run_orchestrator()
        expected_options = " -c statement_timeout=25000 -c lock_timeout=10000 -c log_temp_files=0 -c log_min_error_statement=error"
        self.assertIn("benchmark-baseline-pgoptions=" + expected_options, calls)
        self.assertIn("benchmark-candidate-pgoptions=" + expected_options, calls)
        self.assertEqual(result["baseline_checks_exit"], 0)
        self.assertEqual(result["candidate_checks_exit"], 0)

    def test_candidate_failure_is_preserved_as_staged_evidence_without_hiding_collection(self):
        result, calls = self.run_orchestrator({
            "FAKE_CANDIDATE_EXIT": "1",
            "FAKE_CANDIDATE_CONTENT_EXIT": "1",
            "FAKE_CANDIDATE_SEMANTIC_EXIT": "1",
        })
        self.assertEqual(result["baseline_exit"], 0)
        self.assertEqual(result["candidate_workload_exit"], 1)
        self.assertEqual(result["candidate_checks_exit"], 1)
        self.assertEqual(result["candidate_exit"], 1)
        self.assertEqual(result["candidate_semantic_capture_exit"], 1)
        self.assertIn("benchmark-candidate", calls)
        self.assertIn("verify-parity", calls)

    def test_infrastructure_failure_is_not_collapsed_into_workload_failure(self):
        result, calls = self.run_orchestrator({"FAKE_DOCKER_LOGS_FAIL": "1"})
        self.assertEqual(result["baseline_workload_exit"], 0)
        self.assertEqual(result["baseline_content_exit"], 0)
        self.assertEqual(result["baseline_checks_exit"], 1)
        self.assertEqual(result["baseline_exit"], 1)
        self.assertEqual(result["candidate_checks_exit"], 1)
        self.assertEqual(result["candidate_exit"], 1)
        self.assertIn("benchmark-candidate", calls)
        self.assertIn("verify-parity", calls)

    def test_candidate_deadlock_count_increase_fails_independent_checks(self):
        result, calls = self.run_orchestrator({"FAKE_CANDIDATE_DEADLOCK_COUNT": "1"})
        self.assertEqual(result["baseline_checks_exit"], 0)
        self.assertEqual(result["candidate_workload_exit"], 0)
        self.assertEqual(result["candidate_checks_exit"], 1)
        self.assertEqual(result["candidate_exit"], 1)
        self.assertIn("verify-parity", calls)

    def test_parity_failure_and_semantic_capture_failure_are_retained_after_both_trials(self):
        result, calls = self.run_orchestrator({"FAKE_PARITY_EXIT": "1", "FAKE_BASELINE_SEMANTIC_EXIT": "1"})
        self.assertEqual(result["parity_exit"], 1)
        self.assertEqual(result["baseline_semantic_capture_exit"], 1)
        self.assertEqual(result["candidate_exit"], 0)
        self.assertIn("benchmark-candidate", calls)
        self.assertIn("verify-parity", calls)

    def test_shell_syntax_and_no_short_circuit_marker(self):
        script_path = self.scripts_dir / "compare-public-discovery.sh"
        for path in (script_path, self.scripts_dir / "run-controlled-discovery-benchmark.sh",
                     self.scripts_dir / "verify-discovery-backup-restore.sh"):
            syntax = subprocess.run(["bash", "-n", str(path)], capture_output=True, text=True, check=False)
            self.assertEqual(syntax.returncode, 0, syntax.stderr)
        script = script_path.read_text()
        self.assertNotIn("normalized_comparator_failed", script)
        self.assertNotIn("if [[ \"$baseline_status\" -ne 0 ]]; then", script)

    def test_controlled_runner_refuses_hosted_github_runner(self):
        with tempfile.TemporaryDirectory() as directory:
            base = pathlib.Path(directory)
            workspace = base / "workspace"
            workspace.mkdir()
            output = base / "runner-temp" / "discovery"
            output.mkdir(parents=True)
            (output / "fixture.json").write_text("{}")
            (output / "environment.json").write_text("{}")
            process = subprocess.run(
                ["bash", str(self.scripts_dir / "run-controlled-discovery-benchmark.sh")],
                env={
                    "PATH": os.environ["PATH"],
                    "GITHUB_ACTIONS": "true",
                    "APP_ENV": "testing",
                    "DB_DATABASE": "ilmu360_discovery_benchmark",
                    "GITHUB_WORKSPACE": str(workspace),
                    "RUNNER_TEMP": str(base / "runner-temp"),
                    "RUNNER_ENVIRONMENT": "github-hosted",
                    "DISCOVERY_REPETITIONS": "3",
                    "DISCOVERY_RUNNER_CLASS": "controlled_local",
                    "TIER": "baseline",
                    "BASELINE_REVISION": BASE_REV,
                },
                capture_output=True, text=True, check=False,
            )
            self.assertNotEqual(process.returncode, 0)
            self.assertIn("Hosted GitHub runners cannot emit controlled-hardware certification", process.stderr)


class RegistryPreflightTest(unittest.TestCase):
    repo_root = pathlib.Path(__file__).resolve().parents[1]
    script_path = repo_root / ".github" / "scripts" / "resolve-registry-images.sh"

    def run_resolver(self, scenario):
        with tempfile.TemporaryDirectory() as directory:
            base = pathlib.Path(directory)
            bin_dir = base / "bin"
            bin_dir.mkdir()
            stub = pathlib.Path(bin_dir / "docker")
            stub.write_text("""#!/usr/bin/env bash
echo "docker $*" >> "$FAKE_CALL_LOG"
scenario="${FAKE_REGISTRY_SCENARIO:-hub_ok}"
if [[ "$1" == "pull" ]]; then
    ref="$2"
    case "$scenario" in
        both_fail) echo "pull access denied" >&2; exit 1 ;;
        ecr_fallback) [[ "$ref" == docker.io/* ]] && { echo "dial tcp: i/o timeout" >&2; exit 1; } ;;
    esac
    exit 0
fi
if [[ "$1" == "image" && "$2" == "inspect" ]]; then
    arguments="$*"
    ref="${!#}"
    if [[ "$arguments" == *"RepoDigests"* ]]; then
        repo="${ref%:*}"
        name="${repo##*/}"
        if [[ "$scenario" == "malformed_digest" && "$ref" == docker.io/* ]]; then
            printf '%s@sha256:not-hex\n' "$repo"
            exit 0
        fi
        if [[ "$scenario" == "hub_ok" ]]; then
            printf 'docker.io/library/hello-world@sha256:%s\n' "$(printf 'c%.0s' {1..64})"
            printf '%s@sha256:%s\n' "$name" "$(printf 'b%.0s' {1..64})"
            exit 0
        fi
        printf '%s@sha256:%s\n' "$repo" "$(printf 'a%.0s' {1..64})"
        exit 0
    fi
    if [[ "$arguments" == *"{{.Os}}"* ]]; then echo linux; exit 0; fi
    if [[ "$arguments" == *"{{.Architecture}}"* ]]; then echo amd64; exit 0; fi
    exit 0
fi
if [[ "$1" == "run" ]]; then
    arguments="$*"
    if [[ "$arguments" == *"postgres --version"* ]]; then
        if [[ "$scenario" == "version_mismatch" ]]; then echo "postgres (PostgreSQL) 20.1"; else echo "postgres (PostgreSQL) 19.1"; fi
        exit 0
    fi
    if [[ "$arguments" == *"redis-server --version"* ]]; then echo "Redis server v=8.0.0"; exit 0; fi
    exit 0
fi
exit 0
""")
            stub.chmod(0o755)
            output = base / "github-output"
            output.write_text("")
            call_log = base / "calls.log"
            env = {
                "PATH": str(bin_dir) + os.pathsep + os.environ["PATH"],
                "FAKE_CALL_LOG": str(call_log),
                "FAKE_REGISTRY_SCENARIO": scenario,
                "GITHUB_OUTPUT": str(output),
                "REGISTRY_PULL_ATTEMPTS": "1",
                "REGISTRY_RETRY_DELAY_SECONDS": "0",
                "REGISTRY_PULL_TIMEOUT": "10",
                "REGISTRY_OP_TIMEOUT": "10",
            }
            process = subprocess.run(
                ["bash", str(self.script_path)], env=env, capture_output=True, text=True, check=False,
            )
            return process, output.read_text(), call_log.read_text() if call_log.exists() else ""

    def test_hub_preferred_normalizes_familiar_name_and_skips_foreign_repodigests(self):
        process, output, calls = self.run_resolver("hub_ok")

        self.assertEqual(process.returncode, 0, process.stderr + process.stdout)
        self.assertIn(f"postgres_image=docker.io/library/postgres@sha256:{'b' * 64}", output)
        self.assertIn(f"redis_image=docker.io/library/redis@sha256:{'b' * 64}", output)
        self.assertIn("docker.io/library/postgres:19", calls)
        self.assertNotIn("public.ecr.aws", calls)
        self.assertIn("--pull=never", calls)

    def test_ecr_fallback_when_hub_unavailable(self):
        process, output, calls = self.run_resolver("ecr_fallback")

        self.assertEqual(process.returncode, 0, process.stderr + process.stdout)
        self.assertIn(f"postgres_image=public.ecr.aws/docker/library/postgres@sha256:{'a' * 64}", output)
        self.assertIn(f"redis_image=public.ecr.aws/docker/library/redis@sha256:{'a' * 64}", output)
        self.assertIn("docker.io/library/postgres:19", calls)
        self.assertIn("public.ecr.aws/docker/library/postgres:19", calls)

    def test_malformed_hub_digest_falls_back_to_ecr(self):
        process, output, _calls = self.run_resolver("malformed_digest")

        self.assertEqual(process.returncode, 0, process.stderr + process.stdout)
        self.assertIn(f"postgres_image=public.ecr.aws/docker/library/postgres@sha256:{'a' * 64}", output)

    def test_version_mismatch_fails_closed_without_outputs(self):
        process, output, _calls = self.run_resolver("version_mismatch")

        self.assertNotEqual(process.returncode, 0)
        self.assertNotIn("postgres_image=", output)

    def test_both_registries_failing_fails_closed_without_outputs(self):
        process, output, _calls = self.run_resolver("both_fail")

        self.assertNotEqual(process.returncode, 0)
        self.assertNotIn("postgres_image=", output)
        self.assertIn("failed to resolve an official postgres:19", process.stderr)

    def test_workflows_gate_services_on_preflight_immutable_refs(self):
        quality = (self.repo_root / ".github/workflows/quality.yml").read_text()
        discovery = (self.repo_root / ".github/workflows/discovery-benchmarks.yml").read_text()
        preflight = (self.repo_root / ".github/workflows/registry-preflight.yml").read_text()

        for text in (quality, discovery):
            self.assertNotIn("image: postgres:19", text)
            self.assertNotIn("image: redis:8", text)
            self.assertIn("needs.preflight.outputs.postgres_image", text)
            self.assertIn("needs.preflight.outputs.redis_image", text)
        self.assertIn("uses: ./.github/workflows/registry-preflight.yml", quality)
        self.assertIn("uses: ./.github/workflows/registry-preflight.yml", discovery)
        self.assertGreaterEqual(quality.count("needs.preflight.result == 'success'"), 5)
        self.assertIn("postgres_image: ${{ needs.preflight.outputs.postgres_image }}", quality)
        self.assertIn("inputs.postgres_image", discovery)
        self.assertIn("inputs.redis_image", discovery)
        self.assertIn("contents: read", preflight)
        self.assertNotIn("services:", preflight)


class WriterInventoryTest(unittest.TestCase):
    def test_platform_observers_shared_writers_and_cross_feature_calls_are_inventory_candidates(self):
        files = {
            "app/Features/Events/feature.json": json.dumps({
                "schema": 1, "owns": ["table:events"], "exports": ["Actions/SaveEventAction.php"],
            }),
            "app/Features/Events/Actions/SaveEventAction.php": "<?php\n$model->save();",
            "app/Platform/Addressing/Observers/AddressableObserver.php": "<?php\n$effects->apply();",
            "app/Platform/Directory/EntityRelationSync.php": "<?php\napp(SavePrimaryAddressAction::class)->save();",
            "app/Features/Unrelated/Jobs/Dispatch.php": "<?php\napp(SaveEventAction::class)->handle();",
            "database/seeders/FixtureSeeder.php": "<?php\n$model->create([]);",
            "resources/views/⚡entry.blade.php": "<?php app(SavePrimaryAddressAction::class)->clear();",
            "tests/Feature/Test.php": "<?php app(SaveEventAction::class)->handle();",
        }
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            for path, content in files.items():
                target = root / path
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text(content)
            with patch.object(writer_inventory, "git", side_effect=lambda root, *args:
                              "\0".join(files) + "\0" if args == ("ls-files", "-z") else "fixture"):
                report = writer_inventory.inventory(root, external_entrypoint_names=[
                    "SavePrimaryAddressAction",
                ])
        candidates = {row["source"] for row in report["additional_source_candidates"]}
        self.assertIn("app/Platform/Addressing/Observers/AddressableObserver.php", candidates)
        self.assertIn("app/Platform/Directory/EntityRelationSync.php", candidates)
        self.assertIn("database/seeders/FixtureSeeder.php", candidates)
        references = {row["source"]: row["references"] for row in report["export_reference_candidates"]}
        self.assertEqual(references["app/Features/Unrelated/Jobs/Dispatch.php"], [
            {"line": 2, "classes": ["SaveEventAction"]},
        ])
        self.assertEqual(references["resources/views/⚡entry.blade.php"], [
            {"line": 1, "classes": ["SavePrimaryAddressAction"]},
        ])
        self.assertNotIn("tests/Feature/Test.php", references)

    def test_inventory_scans_canonical_resource_claims_exports_and_quiet_table_writes(self):
        files = {
            "packages/events/src/Features/Catalog/feature.json": json.dumps({
                "schema": 1, "owns": ["table:events"], "exports": ["Actions/SaveEvent.php", "Extensions/Cascade.php"],
            }),
            "packages/events/src/Features/Catalog/Actions/SaveEvent.php": "<?php\n$model->save();",
            "packages/events/src/Features/Catalog/Extensions/Cascade.php": "<?php\n$model->delete();",
            "packages/other/src/Features/Media/feature.json": json.dumps({
                "schema": 1, "owns": ["table:media"], "exports": ["Actions/StoreMedia.php"],
            }),
            "packages/other/src/Features/Media/Actions/StoreMedia.php": "<?php\n$model->saveQuietly();",
            "packages/unrelated/src/Import.php": "<?php\nDB::table('events')->insertOrIgnore($rows);",
            "packages/unrelated/src/Caller.php": "<?php\napp(Cascade::class)->handle();",
            "packages/unrelated/src/Normal.php": "<?php\n$model->save();",
        }
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            for path, content in files.items():
                target = root / path
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text(content)
            with patch.object(writer_inventory, "git", side_effect=lambda root, *args:
                              "\0".join(files) + "\0" if args == ("ls-files", "-z") else "fixture"):
                report = writer_inventory.inventory(root, commerce=True)
        self.assertEqual(len(report["manifests"]), 2)
        self.assertEqual({row["resource"] for row in report["owned_resource_claims"]}, {"table:events", "table:media"})
        self.assertEqual({row["name"] for row in report["exported_entrypoints"]}, {"SaveEvent", "Cascade", "StoreMedia"})
        self.assertIn("references", report["core_packages_without_feature_manifests"])
        candidates = {row["source"]: row for row in report["additional_source_candidates"]}
        self.assertEqual(candidates["packages/other/src/Features/Media/Actions/StoreMedia.php"]["quiet_or_bulk_lines"], [2])
        self.assertEqual(candidates["packages/unrelated/src/Import.php"]["quiet_or_bulk_lines"], [2])
        self.assertEqual(candidates["packages/unrelated/src/Import.php"]["resource_literal_mentions"], [{"line": 2, "resources": ["table:events"]}])
        self.assertNotIn("packages/unrelated/src/Normal.php", candidates)
        self.assertIn("packages/unrelated/src/Caller.php", {row["source"] for row in report["export_reference_candidates"]})

    def test_rejects_obsolete_manifest_ownership_map(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            path = "app/Features/Events/feature.json"
            target = root / path
            target.parent.mkdir(parents=True)
            target.write_text(json.dumps({"schema": 1, "owns": {"table:events": []}, "exports": []}))
            with patch.object(writer_inventory, "git", return_value=path + "\0"):
                with self.assertRaisesRegex(ValueError, "Invalid canonical resource ownership"):
                    writer_inventory.inventory(root)


class TelemetryTest(unittest.TestCase):
    def rows(self):
        yield {"message": "Discovery schedule performance", "context": {"surface": "majlis", "engine": "postgresql", "selection_ms": 1.0, "hydration_ms": 2.0, "selected_count": 0, "hydrated_count": 0, "zero_results": True}}
        for surface in telemetry.DIRECTORIES:
            yield {"message": "Discovery directory result", "context": {"surface": surface, "result_ms": 3.0, "total": 0, "card_count": 0, "zero_results": True}}
        yield {"message": "Discovery cache outcome", "context": {"outcome": "hit"}}

    def test_requires_all_five_surfaces_and_cache_and_ignores_unrelated_lines(self):
        rows = list(self.rows())
        report = telemetry.verify(["worker status=200", "invalid json"] + [json.dumps(row) for row in rows])
        self.assertTrue(report["accepted"])
        self.assertFalse(telemetry.verify(json.dumps(row) for row in rows[:-1])["accepted"])
        self.assertFalse(telemetry.verify(json.dumps(row) for row in rows[1:])["accepted"])

    def test_rejects_extra_fields_and_invalid_values_without_exporting_them(self):
        rows = list(self.rows())
        rows[1]["context"]["query"] = "private query"
        rows[2]["context"]["result_ms"] = -1
        rows[3]["context"]["zero_results"] = False
        report = telemetry.verify(json.dumps(row) for row in rows)
        self.assertFalse(report["accepted"])
        self.assertEqual(report["invalid_payload_counts"], {"Discovery directory result": 3})
        self.assertNotIn("private query", json.dumps(report))


if __name__ == "__main__":
    unittest.main()
