#!/usr/bin/env python3
"""Validate completed controlled repetitions and write hash-bound certification evidence.

Controlled certification is only emitted after every repetition independently
satisfies the complete matched comparator, existing performance objectives,
material-regression rule, semantic parity, and dependency provenance. Hosted
GitHub runners are explicitly refused; they remain unverified by design.
"""
import argparse
import hashlib
import json
import os
import pathlib
import runpy
import re
import sys

POLICY = runpy.run_path(str(pathlib.Path(__file__).with_name("discovery-benchmark-policy.py")))
HEX_40 = re.compile(r"^[0-9a-f]{40}$")
HEX_64 = re.compile(r"^[0-9a-f]{64}$")


def load_json(path):
    try:
        data = json.loads(pathlib.Path(path).read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else None
    except (OSError, ValueError):
        return None


def main():
    parser = argparse.ArgumentParser(description="Validate controlled discovery benchmark repetitions and emit certification evidence.")
    parser.add_argument("--output-dir", required=True, type=pathlib.Path)
    parser.add_argument("--repetitions", required=True, type=int)
    parser.add_argument("--runner-class", required=True)
    parser.add_argument("--environment", required=True, type=pathlib.Path)
    parser.add_argument("--baseline-revision", required=True)
    parser.add_argument("--candidate-revision", required=True)
    parser.add_argument("--tier", required=True)
    args = parser.parse_args()
    if os.environ.get("RUNNER_ENVIRONMENT") == "github-hosted":
        parser.error("hosted runners cannot emit controlled-hardware certification; retain unverified status")
    if args.runner_class not in POLICY["CONTROLLED_RUNNER_CLASSES"]:
        parser.error("runner class must be explicitly controlled_local or controlled_self_hosted")
    if args.repetitions < POLICY["CONTROLLED_MIN_REPETITIONS"]:
        parser.error(f"controlled certification requires at least {POLICY['CONTROLLED_MIN_REPETITIONS']} repetitions")
    if args.tier not in POLICY["RELEASE_TIERS"]:
        parser.error("controlled certification requires a release tier")
    if HEX_40.match(args.baseline_revision) is None or HEX_40.match(args.candidate_revision) is None:
        parser.error("exact 40-hex baseline and candidate revisions are required")
    if args.baseline_revision == args.candidate_revision:
        parser.error("baseline and candidate revisions must differ")
    environment = load_json(args.environment)
    if not environment:
        parser.error("recorded environment metadata is required")
    hardware_keys = ("cpu_count", "cpu", "memory", "disk", "platform")
    runtime_keys = ("php", "frankenphp", "frankenphp_sha256", "app_server", "cache")
    hardware = {key: environment.get(key) for key in hardware_keys if environment.get(key) not in (None, "")}
    runtime = {key: environment.get(key) for key in runtime_keys if environment.get(key) not in (None, "")}
    if not hardware or not runtime:
        parser.error("recorded hardware and runtime metadata must be non-empty")

    summaries = []
    errors = []
    for index in range(1, args.repetitions + 1):
        path = args.output_dir / "repetitions" / str(index) / "latency-comparison.json"
        data = path.read_bytes() if path.is_file() else None
        if data is None:
            errors.append(f"repetition {index}: missing latency-comparison.json")
            continue
        result = load_json(path)
        if not result:
            errors.append(f"repetition {index}: malformed latency-comparison.json")
            continue
        strict = (
            result.get("release_evidence_valid") is True
            and result.get("candidate_evidence_valid") is True
            and result.get("dependency_provenance_valid") is True
            and result.get("semantic_parity_valid") is True
            and result.get("semantic_parity_scope") == "complete"
            and result.get("comparator_status") == "complete"
            and result.get("comparison_scope") == "complete"
            and result.get("full_parity") is True
            and result.get("objectives_status") == "within_target"
            and result.get("objective_misses") == []
            and result.get("material_regressions") == []
            and result.get("baseline_revision") == args.baseline_revision
            and result.get("candidate_revision") == args.candidate_revision
            and result.get("tier") == args.tier
            and result.get("policy_version") == POLICY["POLICY_VERSION"]
        )
        if not strict:
            errors.append(f"repetition {index}: strict matched objective/regression/parity acceptance failed")
            continue
        summaries.append({
            "index": index,
            "latency_comparison_sha256": hashlib.sha256(data).hexdigest(),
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
        })
    if errors:
        for error in errors:
            print(error, file=sys.stderr)
        return 1

    evidence = {
        "policy_version": POLICY["POLICY_VERSION"],
        "runner_class": args.runner_class,
        "hosted_runner": False,
        "hardware": hardware,
        "runtime": runtime,
        "repetitions": args.repetitions,
        "repetitions_completed": len(summaries),
        "baseline_revision": args.baseline_revision,
        "candidate_revision": args.candidate_revision,
        "tier": args.tier,
        "repetition_summaries": summaries,
    }
    destination = args.output_dir / "controlled-evidence.json"
    temporary = destination.with_suffix(".json.tmp")
    temporary.write_text(json.dumps(evidence, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    temporary.replace(destination)
    print(json.dumps({
        "controlled_evidence": str(destination),
        "runner_class": evidence["runner_class"],
        "tier": evidence["tier"],
        "repetitions_completed": evidence["repetitions_completed"],
        "hardware_keys": sorted(evidence["hardware"]),
        "runtime_keys": sorted(evidence["runtime"]),
    }, sort_keys=True))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
