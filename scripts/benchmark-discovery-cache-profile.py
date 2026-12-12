#!/usr/bin/env python3
import argparse
import importlib.util
import json
import os
from pathlib import Path
import random
import subprocess
import time

spec = importlib.util.spec_from_file_location("benchmark", Path(__file__).with_name("benchmark-public-discovery.py"))
benchmark = importlib.util.module_from_spec(spec)
spec.loader.exec_module(benchmark)

policy_spec = importlib.util.spec_from_file_location("discovery_policy", Path(__file__).with_name("discovery-benchmark-policy.py"))
policy = importlib.util.module_from_spec(policy_spec)
policy_spec.loader.exec_module(policy)
SAMPLES = 20


def compare_profiles(samples, scenarios, count):
    result = {}
    errors = []
    for mode in ("cold", "warm"):
        report = benchmark.summarize(samples[mode])
        result[mode] = report
        if set(report) - set(scenarios):
            errors.append(f"{mode}: unexpected scenario coverage")
        for name in scenarios:
            row = report.get(name, {})
            latency = row.get("ttfb_p95_ms")
            budgets = policy.budgets_for(name, mode)
            if row.get("requests") != count or row.get("errors") != 0 or row.get("status_counts") != {"200": count}:
                errors.append(f"{mode}/{name}: incomplete or unsuccessful HTTP evidence")
            elif not policy.valid_latency(latency):
                errors.append(f"{mode}/{name}: invalid TTFB")
            else:
                row["budgets_ms"] = budgets
                row["target_level"] = next((level for level in ("stretch", "excellent", "acceptable")
                                             if latency <= budgets[level]), "miss")
                if row["target_level"] == "miss":
                    errors.append(f"{mode}/{name}: {latency}ms exceeds {budgets['acceptable']}ms")
    return {"accepted": not errors, "errors": errors, "scenarios": result}


def run_profiles(cases, reset_cache, request, deadline, checkpoint, count=SAMPLES):
    samples = {"cold": [], "warm": []}
    rng = random.Random(360)
    for _ in range(count):
        ordered = list(cases)
        rng.shuffle(ordered)
        for case in ordered:
            if time.monotonic() >= deadline:
                return samples
            reset_cache()
            samples["cold"].append(request(case))
            checkpoint(samples)
            if time.monotonic() >= deadline:
                return samples
            samples["warm"].append(request(case))
            checkpoint(samples)
    return samples


def main():
    parser = argparse.ArgumentParser(description="Measure isolated application-cache-cold and immediately repeated origin TTFB on the disposable candidate fixture.")
    parser.add_argument("--checkout", required=True)
    parser.add_argument("--redis-container", required=True)
    parser.add_argument("--tier", choices=benchmark.TIERS, required=True)
    parser.add_argument("--fixture-report", required=True)
    parser.add_argument("--revision", required=True)
    parser.add_argument("--output", required=True)
    parser.add_argument("--confirm-disposable-environment", required=True, action="store_true")
    args = parser.parse_args()
    if any(os.environ.get(key) != value for key, value in {
        "GITHUB_ACTIONS": "true", "APP_ENV": "testing", "DB_DATABASE": "ilmu360_discovery_benchmark",
        "DB_HOST": "127.0.0.1", "APP_URL": "http://127.0.0.1:8099",
    }.items()):
        parser.error("dedicated loopback CI fixture required")
    fixture = json.loads(Path(args.fixture_report).read_text())
    if fixture.get("counts") != benchmark.TIERS[args.tier] or not fixture.get("environment"):
        parser.error("actual fixture counts and environment metadata required")
    cases = benchmark.discovery_cases()
    scenarios = [case["id"] for case in cases]
    output = Path(args.output)

    def reset_cache():
        subprocess.run(["docker", "exec", args.redis_container, "redis-cli", "-n", "1", "FLUSHDB"],
                       check=True, capture_output=True, timeout=30)
        subprocess.run(["php", "artisan", "cache:clear", "database", "--no-interaction"],
                       cwd=args.checkout, check=True, capture_output=True, timeout=30)

    def checkpoint(samples, failure=None):
        report = compare_profiles(samples, scenarios, SAMPLES)
        report.update({
            "revision": args.revision, "tier": args.tier, "fixture_report": fixture,
            "samples_per_scenario": SAMPLES, "policy_version": policy.POLICY_VERSION,
            "release_tier": args.tier in policy.RELEASE_TIERS,
            "budgets_ms": {mode: {name: policy.budgets_for(name, mode) for name in scenarios} for mode in ("cold", "warm")},
            "method": "Cold: clear disposable Redis cache database 1 and database cache before every request; warm: immediately repeat the identical request without concurrent writes. Reset overhead excluded.",
            "limitations": [
                "Application-cache cold, not cold PostgreSQL buffers, operating-system pages or worker startup.",
                "Warm means immediately repeated and primed, not proof of a particular application cache hit.",
                "Sequential origin measurements supplement, never replace, the mixed read/write workload.",
                "No SQL selection or browser completion acceptance is implied.",
            ],
        })
        if failure is not None:
            report["accepted"] = False
            report["errors"].append(failure)
        temporary = output.with_suffix(output.suffix + ".tmp")
        temporary.write_text(json.dumps(report, indent=2) + "\n")
        temporary.replace(output)
        return report

    retained = {"cold": [], "warm": []}
    checkpoint(retained)

    def record(samples):
        nonlocal retained
        retained = samples
        checkpoint(samples)

    try:
        retained = run_profiles(cases, reset_cache,
                                lambda case: benchmark.request(os.environ["APP_URL"], case, 30),
                                time.monotonic() + 1500, record)
    except (OSError, subprocess.SubprocessError) as error:
        return int(not checkpoint(retained, type(error).__name__)["accepted"])
    return int(not checkpoint(retained)["accepted"])


if __name__ == "__main__":
    raise SystemExit(main())
