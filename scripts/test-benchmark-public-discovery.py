import http.client
import importlib.util
import json
import pathlib
import shlex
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


class BenchmarkTest(unittest.TestCase):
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
        with patch.object(benchmark.urllib.request, "urlopen", return_value=response):
            result = benchmark.request("http://127.0.0.1", {"id": "test", "path": "/", "query": {}}, 1)
        self.assertEqual(result["status"], 0)
        self.assertEqual(benchmark.summarize([result])["test"]["errors"], 1)

    def run_trial(self, expired=False, response_status=200, mixed=False, write_success=True, fail_concurrent=False, diagnose=False):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            fixture = root / "fixture.json"
            fixture.write_text(json.dumps({"counts": benchmark.TIERS["baseline"], "environment": {"test": True}}))
            output = root / "report.json"
            arguments = ["benchmark", "--base-url", "http://127.0.0.1", "--tier", "baseline",
                         "--fixture-report", str(fixture), "--revision", "test", "--output", str(output),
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

    def test_failed_comparator_short_circuits_candidate_and_records_failure(self):
        script_path = pathlib.Path(__file__).with_name("compare-public-discovery.sh")
        syntax = subprocess.run(["bash", "-n", str(script_path)], capture_output=True, text=True, check=False)
        self.assertEqual(syntax.returncode, 0, syntax.stderr)
        script = script_path.read_text()
        marker = "\nbaseline_status=0\n"
        self.assertIn(marker, script)

        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            prefix = f"""set -euo pipefail
output={shlex.quote(str(root))}
root="$output/candidate"
baseline="$output/baseline"
run_revision() {{
    if [[ "$1" == baseline ]]; then return 7; fi
    touch "$output/candidate-called"
}}
cleanup() {{ :; }}
"""
            trial = subprocess.run(["bash", "-c", prefix + marker[1:] + script.split(marker, 1)[1]],
                                   capture_output=True, text=True, check=False)
            self.assertEqual(trial.returncode, 1, trial.stderr)
            self.assertFalse((root / "candidate-called").exists())
            evidence = json.loads((root / "result.json").read_text())
            self.assertEqual(evidence, {
                "baseline_exit": 7,
                "candidate_exit": None,
                "parity_exit": None,
                "failure": "normalized_comparator_failed",
            })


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
        self.assertEqual(report["expected_concurrent_requests"], 3 * len(benchmark.discovery_cases()))
        self.assertEqual(report["mixed_workload"]["committed_writes_in_successful_batches"], 2)
        status, report = self.run_trial(mixed=True, write_success=False)
        self.assertEqual(status, 1)
        self.assertEqual(report["mixed_workload"]["successful_write_batches"], 0)


class ComparisonTest(unittest.TestCase):
    def evidence(self):
        content = {"accepted": True, "expected": 4 * summary.POLICY["SCHEDULE_CASE_COUNT"], "observed": 4 * summary.POLICY["SCHEDULE_CASE_COUNT"], "invalid": 0, "empty_or_incomplete": 0}
        return dict(content), dict(content)

    def report(self, latency):
        case = {"requests": 3, "errors": 0, "status_counts": {"200": 3},
                "p95_ms": latency, "ttfb_p95_ms": latency}
        return {
            "revision": str(latency), "tier": "baseline",
            "fixture_report": {"counts": benchmark.TIERS["baseline"], "environment": {"test": True}, "reference_clock": "2026-12-08T00:00:00+00:00"},
            "workers": 4, "requests_per_case": 3, "complete": True,
            "client_platform": "test", "duration_limit_seconds": 1500, "request_timeout_seconds": 30,
            "expected_concurrent_requests": 3 * len(summary.EXPECTED_SCENARIOS), "completed_concurrent_requests": 3 * len(summary.EXPECTED_SCENARIOS), "missing_concurrent_requests": 0,
            "mixed_workload": {"expected_write_batches": 1, "completed_write_batches": 1,
                               "successful_write_batches": 1, "committed_writes_in_successful_batches": 2,
                               "batches": [{"success": True, "committed_writes": 2}]},
            "concurrent": {name: dict(case) for name in summary.EXPECTED_SCENARIOS},
            "first_pass": {name: dict(case, requests=1, status_counts={"200": 1}) for name in summary.EXPECTED_SCENARIOS},
        }

    def test_summary_retains_structured_rejection_for_malformed_diagnostics(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            for label, latency in (("baseline", 100), ("candidate", 90)):
                report = self.report(latency)
                for row in report["concurrent"].values():
                    row.update(p50_ms=latency, p99_ms=latency)
                (root / f"{label}-http.json").write_text(json.dumps(report))
                (root / f"{label}-schedule-content.json").write_text(json.dumps(self.evidence()[0]))
            plans = root / "candidate-plans"
            plans.mkdir()
            (plans / "majlis-browse.json").write_text("null")
            with patch.object(sys, "argv", ["summary", str(root)]), patch("builtins.print"):
                self.assertEqual(summary.main(), 0)
            evidence = json.loads((root / "latency-comparison.json").read_text())
            self.assertFalse(evidence["accepted"])
            self.assertTrue(evidence["diagnostic_errors"])
            self.assertTrue(evidence["candidate_evidence_valid"])

    def test_malformed_nested_evidence_is_structurally_rejected(self):
        for field, value in (("mixed_workload", None), ("first_pass", []), ("concurrent", None), ("concurrent", {"majlis-browse": 1})):
            with self.subTest(field=field, value=value):
                baseline, candidate = self.report(100), self.report(90)
                candidate[field] = value
                evidence = summary.compare_reports(baseline, candidate, *self.evidence())
                self.assertFalse(evidence["accepted"])
                self.assertFalse(evidence["candidate_evidence_valid"])
                self.assertTrue(evidence["errors"])

    def test_small_regression_is_not_a_release_blocker_but_material_regression_is(self):
        baseline, candidate = self.report(100), self.report(90)
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertTrue(result["accepted"])
        candidate["concurrent"]["rujukan-search"]["p95_ms"] = 150
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertTrue(result["accepted"])
        self.assertFalse(result["scenarios"]["rujukan-search"]["faster"])
        candidate["concurrent"]["rujukan-search"]["p95_ms"] = 151
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertTrue(result["http_and_mixed_write_evidence_valid"])
        self.assertFalse(result["accepted"])
        self.assertEqual(result["material_regressions"], ["rujukan-search/p95_ms"])

    def test_absolute_budget_cannot_be_rescued_by_faster_baseline(self):
        baseline, candidate = self.report(1200), self.report(1100)
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertTrue(result["http_and_mixed_write_evidence_valid"])
        self.assertFalse(result["accepted"])
        self.assertEqual(len(result["absolute_budget_misses"]), 2 * len(summary.EXPECTED_SCENARIOS))
        self.assertEqual(result["material_regressions"], [])

    def test_relative_threshold_scales_and_applies_to_ttfb(self):
        baseline, candidate = self.report(500), self.report(500)
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = 600
        self.assertTrue(summary.compare_reports(baseline, candidate, *self.evidence())["accepted"])
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = 601
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertFalse(result["accepted"])
        self.assertIn("majlis-typo/ttfb_p95_ms", result["material_regressions"])
        self.assertIn("majlis-typo/ttfb_p95_ms", result["absolute_budget_misses"])

    def test_schedule_evidence_is_mandatory_for_comparison(self):
        baseline, candidate = self.report(100), self.report(90)
        self.assertFalse(summary.compare_reports(baseline, candidate)["accepted"])
        content, baseline_content = self.evidence()
        content["empty_or_incomplete"] = 1
        result = summary.compare_reports(baseline, candidate, content, baseline_content)
        self.assertFalse(result["schedule_evidence_valid"])
        self.assertFalse(result["accepted"])
        self.assertNotIn("faster", result["scenarios"]["majlis-browse"])

    def test_normalized_comparator_content_is_mandatory(self):
        baseline, candidate = self.report(100), self.report(90)
        content, baseline_content = self.evidence()
        for invalid in ({}, {**baseline_content, "observed": 23}, {**baseline_content, "empty_or_incomplete": 1}):
            result = summary.compare_reports(baseline, candidate, content, invalid)
            self.assertFalse(result["accepted"])
            self.assertFalse(result["baseline_content_valid"])
            self.assertIsNone(result["material_regressions"])

    def test_absolute_candidate_budgets_remain_visible_with_incomplete_comparator(self):
        candidate = self.report(90)
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = 601
        content, baseline_content = self.evidence()
        baseline = self.report(100)
        baseline["complete"] = False
        baseline["concurrent"].pop("majlis-typo")
        for comparator in (baseline, {}):
            result = summary.compare_reports(comparator, candidate, content, baseline_content)
            self.assertTrue(result["candidate_evidence_valid"])
            self.assertFalse(result["accepted"])
            self.assertIsNone(result["material_regressions"])
            self.assertEqual(result["absolute_budget_misses"], ["majlis-typo/ttfb_p95_ms"])

    def test_incomplete_candidate_cannot_claim_absolute_acceptance(self):
        baseline, candidate = self.report(100), self.report(90)
        candidate["concurrent"]["majlis-typo"]["ttfb_p95_ms"] = None
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertFalse(result["candidate_evidence_valid"])
        self.assertFalse(result["accepted"])
        self.assertIsNone(result["absolute_budget_misses"])

    def test_missing_errors_and_mismatched_fixture_fail(self):
        baseline, candidate = self.report(100), self.report(90)
        candidate["concurrent"].pop("majlis-jawi")
        candidate["mixed_workload"]["successful_write_batches"] = 0
        candidate["fixture_report"] = {}
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertFalse(result["http_and_mixed_write_evidence_valid"])
        self.assertFalse(result["accepted"])
        self.assertIn("Unmatched fixture_report", result["errors"])

    def test_identically_invalid_metadata_cannot_pass(self):
        for key, value in (("counts", {}), ("reference_clock", "2026-12-08T00:00:00"), ("environment", {})):
            with self.subTest(key=key):
                baseline, candidate = self.report(100), self.report(90)
                for report in (baseline, candidate):
                    report["fixture_report"][key] = value
                result = summary.compare_reports(baseline, candidate, *self.evidence())
                self.assertFalse(result["http_and_mixed_write_evidence_valid"])
                self.assertIsNone(result["material_regressions"])
                self.assertNotIn("faster", result["scenarios"]["majlis-browse"])

    def test_mismatched_deadlines_and_inconsistent_batch_evidence_fail(self):
        baseline, candidate = self.report(100), self.report(90)
        candidate["request_timeout_seconds"] = 60
        candidate["missing_concurrent_requests"] = 1
        candidate["mixed_workload"]["batches"][0]["success"] = False
        result = summary.compare_reports(baseline, candidate, *self.evidence())
        self.assertFalse(result["http_and_mixed_write_evidence_valid"])
        self.assertIn("Unmatched request_timeout_seconds", result["errors"])
        self.assertIn("candidate: incorrect total request count", result["errors"])
        self.assertIn("candidate: invalid individual write evidence", result["errors"])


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


schedule_spec = importlib.util.spec_from_file_location("schedule_evidence", pathlib.Path(__file__).with_name("verify-discovery-benchmark.py"))
schedule_evidence = importlib.util.module_from_spec(schedule_spec)
schedule_spec.loader.exec_module(schedule_evidence)


class DiscoveryBenchmarkEvidenceTest(unittest.TestCase):
    def test_profile_acceptance_includes_content_gate(self):
        content = {"accepted": True, "expected": 4 * summary.POLICY["SCHEDULE_CASE_COUNT"], "observed": 4 * summary.POLICY["SCHEDULE_CASE_COUNT"], "invalid": 0, "empty_or_incomplete": 0}
        report = {"accepted": True, "samples_per_scenario": 2, "errors": []}
        self.assertTrue(schedule_evidence.finalize_profile(dict(report, errors=[]), content)["accepted"])
        self.assertFalse(schedule_evidence.finalize_profile(dict(report, errors=[]), {})["accepted"])
        self.assertFalse(schedule_evidence.finalize_profile(dict(report, accepted=False, errors=[]), content)["accepted"])

    def test_semantic_parity_requires_exact_order_totals_and_complete_cases(self):
        import copy
        row = {"event_id": "event", "occurrence_id": "occurrence", "title": "Title",
               "starts_at": "2026-12-09T00:00:00Z", "ends_at": None, "session_ids": [],
               "effective_venue_id": "venue", "effective_distance_km": None}
        report = {"revision": "baseline", "reference_clock": "2026-12-08T00:00:00+00:00", "errors": {}, "nearby_native_distance_verified": True,
                  "cases": {name: {"page": 2 if name == "majlis-page-2" else 1, "per_page": 12,
                                   "total": 24, "rows": [{**row, "occurrence_id": str(i),
                                             "effective_distance_km": float(i) if name == "majlis-nearby" else None}
                                            for i in range(12)]}
                            for name in schedule_evidence.SCHEDULE_SCENARIOS}}
        candidate = copy.deepcopy(report)
        candidate["revision"] = "candidate"
        candidate["nearby_oracle"] = {"verified": True, "total": 24, "pages": 2, "verified_rows": 24,
                                      "ordered_occurrence_ids": [str(i) for i in range(24)]}
        candidate["international_nearby_oracle"] = {"verified": True, "country_code": "SG", "rollback_verified": True,
                                                    "moved_venue_addresses": 20, "cross_country_occurrences": 30,
                                                    "total": 24, "pages": 2, "verified_rows": 24, "first_page_ms": 20.0}
        compare = lambda: schedule_evidence.compare_semantics(report, candidate, "baseline", "candidate")
        self.assertTrue(compare()["accepted"])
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
        self.assertEqual(compare()["mismatches"], ["majlis-browse"])
        candidate["cases"]["majlis-browse"]["rows"].reverse()
        candidate["cases"]["majlis-browse"]["total"] = 25
        self.assertFalse(compare()["accepted"])
        candidate["cases"]["majlis-browse"]["total"] = 24
        candidate["cases"]["majlis-nearby"]["rows"][0]["effective_distance_km"] = 0.1
        self.assertEqual(compare()["mismatches"], ["majlis-nearby"])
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
                baseline = {"revision": "before", "reference_clock": "clock", "errors": {}, "cases": cases}
                candidate = {"revision": "after", "reference_clock": "clock", "errors": {}, "cases": cases}
                result = schedule_evidence.compare_semantics(baseline, candidate, "before", "after")
                self.assertFalse(result["accepted"])
                self.assertEqual(result["compared_cases"], [])
                self.assertTrue(result["errors"])

    def test_rendered_schedule_evidence_is_shared_and_rejects_empty_or_duplicate_cards(self):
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
