#!/usr/bin/env python3
import argparse
import concurrent.futures
import gzip
import http.client
import json
import math
import os
import platform
import random
import re
import runpy
import uuid
import subprocess
import sys
from pathlib import Path
import time
import urllib.error
import urllib.parse
import urllib.request
import zlib

TIERS = {
    "baseline": {"events": 10000, "occurrences": 50000, "institutions": 10000, "persons": 5000},
    "growth": {"events": 50000, "occurrences": 250000, "institutions": 25000, "persons": 25000},
    "scale": {"events": 200000, "occurrences": 1000000, "institutions": 50000, "persons": 100000},
    "stress": {"events": 1000000, "occurrences": 5000000, "institutions": 100000, "persons": 250000},
}
SURFACES = ("/majlis", "/institusi", "/penceramah", "/rujukan", "/tempat")


def percentile(values, quantile):
    return round(sorted(values)[max(0, math.ceil(len(values) * quantile) - 1)], 3) if values else None


def case_path(case):
    return case["path"] + ("?" + urllib.parse.urlencode(case["query"], doseq=True) if case["query"] else "")


def schedule_content(body, encoding):
    if encoding == "gzip":
        try:
            body = gzip.decompress(body)
        except (OSError, EOFError, zlib.error):
            return "invalid"
    elif encoding not in ("", "identity"):
        return "invalid"
    cards = re.findall(rb'<article\s+wire:key="schedule-occurrence-([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})"', body)
    if not cards:
        return "empty"
    if len(cards) != 12 or len({card.lower() for card in cards}) != len(cards):
        return "invalid"
    return "valid"


class DirectResponseHandler(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


DIRECT_HTTP = urllib.request.build_opener(DirectResponseHandler())


def successful_response(sample):
    elapsed = sample.get("elapsed_ms")
    ttfb = sample.get("ttfb_ms")
    size = sample.get("wire_body_bytes")
    return (
        type(sample.get("status")) is int and sample["status"] == 200
        and sample.get("error") is None
        and type(elapsed) in (int, float) and math.isfinite(elapsed) and elapsed >= 0
        and type(ttfb) in (int, float) and math.isfinite(ttfb) and 0 <= ttfb <= elapsed
        and type(size) is int and size > 0
    )


def request(base_url, case, timeout):
    url = base_url + case_path(case)
    started = time.perf_counter()
    status = 0
    size = 0
    ttfb = None
    failure = None
    body = b""
    encoding = ""
    try:
        headers = {"Accept-Encoding": "gzip", "User-Agent": "Ilmu360DiscoveryBenchmark/1"}
        if case.get("request_id"):
            headers["X-Discovery-Request-Id"] = case["request_id"]
        req = urllib.request.Request(url, headers=headers)
        with DIRECT_HTTP.open(req, timeout=timeout) as response:
            ttfb = (time.perf_counter() - started) * 1000
            body = response.read()
            size = len(body)
            status = response.status
            encoding = response.headers.get("Content-Encoding", "")
            if status == 200 and not body:
                failure = "EmptyResponse"
    except urllib.error.HTTPError as error:
        status = error.code
        error.close()
    except (OSError, http.client.HTTPException) as error:
        failure = type(error).__name__
    elapsed = (time.perf_counter() - started) * 1000
    content = None
    if case["id"].startswith("majlis-"):
        try:
            content = schedule_content(body, encoding) if status == 200 else "invalid"
        except (OSError, EOFError):
            content = "invalid"
    return {"case": case["id"], "status": status, "elapsed_ms": elapsed, "ttfb_ms": ttfb,
            "wire_body_bytes": size, "error": failure, "schedule_content": content}


def write_pair(checkout):
    started = time.perf_counter()
    try:
        process = subprocess.run(
            ["php", str(Path(__file__).with_name("benchmark-discovery-write.php")), checkout],
            capture_output=True, text=True, timeout=60, check=False,
        )
        if process.returncode != 0:
            print(process.stderr[-4000:], file=sys.stderr)
            raise ValueError("canonical write subprocess failed")
        result = json.loads(process.stdout)
        if result.get("committed_writes") != 2:
            raise ValueError("missing committed transitions")
        return {"committed_writes": 2, "elapsed_ms": (time.perf_counter() - started) * 1000,
                "action_ms": result["action_ms"], "success": True}
    except (OSError, subprocess.TimeoutExpired, ValueError, KeyError) as error:
        return {"committed_writes": 0, "elapsed_ms": (time.perf_counter() - started) * 1000,
                "error": str(error), "success": False}


def summarize(samples):
    grouped = {}
    for sample in samples:
        grouped.setdefault(sample["case"], []).append(sample)
    result = {}
    for case, rows in grouped.items():
        successful = [r for r in rows if successful_response(r)]
        latencies = [r["elapsed_ms"] for r in successful]
        result[case] = {
            "requests": len(rows),
            "errors": len(rows) - len(successful),
            "status_counts": {str(s): sum(r["status"] == s for r in rows) for s in sorted({r["status"] for r in rows})},
            "p50_ms": percentile(latencies, .50),
            "p95_ms": percentile(latencies, .95),
            "p99_ms": percentile(latencies, .99),
            "ttfb_p95_ms": percentile([r["ttfb_ms"] for r in successful if r["ttfb_ms"] is not None], .95),
            "wire_body_bytes_min": min((r["wire_body_bytes"] for r in successful), default=None),
            "wire_body_bytes_p95": percentile([r["wire_body_bytes"] for r in successful], .95),
            "schedule_content": {value: sum(r.get("schedule_content") == value for r in rows)
                                 for value in ("valid", "invalid", "empty")} if case.startswith("majlis-") else None,
        }
    return result


def discovery_cases():
    cases = [{"id": surface[1:] + "-browse", "path": surface, "query": {}} for surface in SURFACES]
    for surface, term in zip(SURFACES, ("kuliah maghrib", "masjid seksyen 7", "ust azhar", "Riyadhus Salihin", "masjid")):
        cases.append({"id": surface[1:] + "-search", "path": surface, "query": {"search": term}})
    for surface, term in zip(SURFACES[1:], ("masjd", "azharr", "salihn", "masjd")):
        cases.append({"id": surface[1:] + "-typo", "path": surface, "query": {"search": term}})
    for label, term in (("typo", "magrib"), ("arabic", "تفسير"), ("jawi", "مجليس علمو")):
        cases.append({"id": "majlis-" + label, "path": "/majlis", "query": {"search": term}})
    cases.extend([
        {"id": "majlis-page-2", "path": "/majlis", "query": {"page": 2}},
        {"id": "homepage", "path": "/", "query": {}},
        {"id": "majlis-structured", "path": "/majlis", "query": {"event_format": "in_person", "filters_panel": "closed"}},
        {"id": "majlis-nearby", "path": "/majlis", "query": {"lat": "3.15", "lng": "101.55", "radius_km": 25, "sort": "distance", "filters_panel": "closed"}},
    ])
    return cases


def main():
    parser = argparse.ArgumentParser(description="Read-only public discovery HTTP benchmark; use only a disposable test environment.")
    parser.add_argument("--base-url", required=True)
    parser.add_argument("--tier", choices=TIERS, required=True)
    parser.add_argument("--fixture-report", required=True, help="JSON with observed dataset counts and server environment metadata")
    parser.add_argument("--revision", required=True)
    parser.add_argument("--writer-checkout", help="Disposable checkout for concurrent canonical person-status transitions")
    parser.add_argument("--output", required=True)
    parser.add_argument("--confirm-disposable-environment", action="store_true", required=True)
    parser.add_argument("--diagnose-first-pass-errors", action="store_true", help="Finish the single diagnostic first pass after an HTTP failure; never begin concurrent work on a failed first pass.")
    parser.add_argument("--comparator-server-log", type=Path, help="Continue the pinned comparator after only a proven, request-scoped execution timeout.")
    parser.add_argument("--requests-per-case", type=int, default=100)
    parser.add_argument("--workers", type=int, default=4)
    parser.add_argument("--timeout", type=float, default=15)
    parser.add_argument("--duration-limit", type=float, default=1500, help="Maximum scheduling duration in seconds, including the first pass; incomplete trials fail")
    args = parser.parse_args()
    base_url = args.base_url.rstrip("/")
    parsed = urllib.parse.urlsplit(base_url)
    if parsed.scheme not in ("http", "https") or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment or parsed.path:
        parser.error("base URL must be an HTTP(S) origin without credentials, path, query or fragment")
    if not 1 <= args.workers <= 64 or not 1 <= args.requests_per_case <= 10000 or not 0 < args.timeout <= 120 or not math.isfinite(args.duration_limit) or not 0 < args.duration_limit <= 86400:
        parser.error("invalid benchmark bounds")
    with open(args.fixture_report, encoding="utf-8") as source:
        fixture = json.load(source)
    if fixture.get("counts") != TIERS[args.tier]:
        parser.error("fixture report must match the selected tier's actual row counts")
    if not isinstance(fixture.get("environment"), dict) or not fixture["environment"]:
        parser.error("fixture report requires environment metadata")
    cases = discovery_cases()
    if args.writer_checkout and (parsed.hostname != "127.0.0.1" or os.environ.get("GITHUB_ACTIONS") != "true" or os.environ.get("DB_DATABASE") != "ilmu360_discovery_benchmark"):
        parser.error("mixed writes require the dedicated loopback CI fixture")
    if args.diagnose_first_pass_errors and (parsed.hostname != "127.0.0.1" or os.environ.get("GITHUB_ACTIONS") != "true" or os.environ.get("DB_DATABASE") != "ilmu360_discovery_benchmark"):
        parser.error("first-pass failure diagnostics require the dedicated loopback CI fixture")
    if args.comparator_server_log is not None and (
        args.diagnose_first_pass_errors or not args.writer_checkout or parsed.hostname != "127.0.0.1"
        or os.environ.get("GITHUB_ACTIONS") != "true" or os.environ.get("DB_DATABASE") != "ilmu360_discovery_benchmark"
    ):
        parser.error("comparator exceptions require the dedicated mixed-workload loopback CI fixture")
    verifier = runpy.run_path(str(Path(__file__).with_name("verify-discovery-benchmark.py"))) if args.comparator_server_log else None
    comparator_timeouts = []
    concurrent_timeouts = []
    excluded = set()
    first_pass = []
    first_pass_failures = []
    samples = []
    write_samples = []
    expected_write_batches = args.requests_per_case // 3 if args.writer_checkout else 0
    deadline = time.monotonic() + args.duration_limit
    expected = len(cases) * args.requests_per_case
    failure = None

    def announce(phase, sample=None):
        detail = "" if sample is None else f" case={sample['case']} status={sample['status']} elapsed_ms={sample['elapsed_ms']:.1f} error={sample.get('error')}"
        print(f"{args.tier} {args.revision[:12]} {phase} first_pass={len(first_pass)}/{len(cases)} concurrent={len(samples)}/{expected} writes={len(write_samples)}/{expected_write_batches}{detail}", flush=True)

    def checkpoint():
        report = {
            "revision": args.revision,
            "tier": args.tier,
            "fixture_report": fixture,
            "client_platform": platform.platform(),
            "workers": args.workers,
            "requests_per_case": args.requests_per_case,
            "duration_limit_seconds": args.duration_limit,
            "request_timeout_seconds": args.timeout,
            "complete": failure is None and len(first_pass) == len(cases) and len(samples) == expected and len(write_samples) == expected_write_batches and all(row["success"] for row in write_samples),
            "mixed_workload": {"expected_write_batches": expected_write_batches, "completed_write_batches": len(write_samples),
                "successful_write_batches": sum(row["success"] for row in write_samples),
                "committed_writes_in_successful_batches": sum(row["committed_writes"] for row in write_samples), "batches": write_samples},
            "failure": failure,
            "first_pass_failures": first_pass_failures,
            "comparator_timeouts": comparator_timeouts,
            "comparator_concurrent_timeouts": concurrent_timeouts,
            "expected_concurrent_requests": expected,
            "completed_concurrent_requests": len(samples),
            "missing_concurrent_requests": expected - len(samples),
            "first_pass": summarize(first_pass),
            "concurrent": summarize(samples),
            "limitations": ["HTTP GET latency, not query or hydration timing", "First pass is not guaranteed cold", "Mixed writes cover one canonical status writer, not all domain write patterns" if args.writer_checkout else "No write workload", "Fixture counts supplied by benchmark operator"],
        }
        temporary = args.output + ".tmp"
        with open(temporary, "w", encoding="utf-8") as target:
            json.dump(report, target, ensure_ascii=False, indent=2)
            target.write("\n")
        os.replace(temporary, args.output)
        return report

    checkpoint()
    announce("start")
    for case in cases:
        if time.monotonic() >= deadline:
            failure = failure or {"phase": "first_pass", "reason": "deadline"}
            break
        start = None
        request_id = None
        if verifier is not None:
            request_id = uuid.uuid4().hex
            start = len(args.comparator_server_log.read_text(encoding="utf-8", errors="replace").splitlines())
        response_timeout = verifier["comparator_response_timeout"](case["id"], args.tier, args.timeout) if verifier is not None else args.timeout
        sample = request(base_url, dict(case, request_id=request_id) if request_id else case, response_timeout)
        late_success = response_timeout > args.timeout and successful_response(sample) and sample["elapsed_ms"] > args.timeout * 1000
        first_pass.append(sample)
        announce("first_pass", sample)
        if not successful_response(sample) or late_success:
            first_pass_failures.append(sample)
            record = None
            if verifier is not None and verifier["eligible_timeout_sample"](sample, args.tier, args.timeout):
                for _ in range(41):
                    lines = args.comparator_server_log.read_text(encoding="utf-8", errors="replace").splitlines()
                    candidate_record = {"sample": sample, "request_id": request_id, "log_start": start, "log_end": len(lines)}
                    if verifier["scoped_timeout_evidence"](candidate_record, args.tier, args.timeout, lines):
                        record = candidate_record
                        break
                    time.sleep(.05)
            if record is not None:
                comparator_timeouts.append(record)
                excluded.add(case["id"])
            else:
                failure = failure or {"phase": "first_pass", "reason": "response_deadline_exceeded" if late_success else "http_error", "sample": sample}
        checkpoint()
        if failure and not args.diagnose_first_pass_errors:
            break

    rng = random.Random(360)
    with concurrent.futures.ThreadPoolExecutor(max_workers=args.workers) as executor, concurrent.futures.ThreadPoolExecutor(max_workers=1) as writer:
        for round_index in range(args.requests_per_case):
            if failure or len(first_pass) != len(cases):
                break
            if time.monotonic() >= deadline:
                failure = {"phase": "concurrent", "reason": "deadline"}
                break
            workload = [case for case in cases if case["id"] not in excluded]
            rng.shuffle(workload)
            write = writer.submit(write_pair, args.writer_checkout) if args.writer_checkout and (round_index + 1) % 3 == 0 else None
            for offset in range(0, len(workload), args.workers):
                if time.monotonic() >= deadline:
                    failure = {"phase": "concurrent", "reason": "deadline"}
                    break
                batch = workload[offset:offset + args.workers]
                start = None
                if verifier is not None:
                    start = len(args.comparator_server_log.read_text(encoding="utf-8", errors="replace").splitlines())
                    batch = [dict(case, request_id=uuid.uuid4().hex, benchmark_phase="concurrent") for case in batch]
                results = list(executor.map(lambda case: request(base_url, case, args.timeout), batch))
                samples.extend(results)
                failed = [sample for sample in results if not successful_response(sample)]
                if failed:
                    record = None
                    if verifier is not None and len(failed) == 1 and verifier["eligible_timeout_sample"](failed[0], args.tier, args.timeout):
                        batch_evidence = [{"request_id": case["request_id"], "sample": sample} for case, sample in zip(batch, results, strict=True)]
                        request_id = next(row["request_id"] for row in batch_evidence if row["sample"] is failed[0])
                        for _ in range(41):
                            lines = args.comparator_server_log.read_text(encoding="utf-8", errors="replace").splitlines()
                            candidate_record = {"sample": failed[0], "request_id": request_id, "log_start": start,
                                                "log_end": len(lines), "round": round_index + 1, "batch": batch_evidence}
                            if verifier["scoped_concurrent_timeout"](candidate_record, args.tier, args.timeout, lines):
                                record = candidate_record
                                break
                            time.sleep(.05)
                    if record is not None:
                        concurrent_timeouts.append(record)
                        excluded.add(failed[0]["case"])
                        announce("isolated_comparator_timeout", failed[0])
                    else:
                        failure = {"phase": "concurrent", "reason": "http_error", "sample": failed[0]}
                        announce("failed", failed[0])
                checkpoint()
                if failure:
                    break
            if write is not None:
                write_samples.append(write.result())
                if not write_samples[-1]["success"] and failure is None:
                    failure = {"phase": "concurrent", "reason": "write_error", "batch": write_samples[-1]}
                checkpoint()
            announce(f"round {round_index + 1}/{args.requests_per_case}")
            if failure:
                break
    if failure is None and (comparator_timeouts or concurrent_timeouts):
        phase = "first_pass" if comparator_timeouts else "concurrent"
        record = (comparator_timeouts or concurrent_timeouts)[0]
        failure = {"phase": phase, "reason": "http_error", "sample": record["sample"]}
    report = checkpoint()
    announce("complete" if report["complete"] and not failure else f"stopped: {failure}")
    return int(bool(failure) or not report["complete"] or any(not row["success"] for row in write_samples) or any(row["errors"] for group in (report["first_pass"], report["concurrent"]) for row in group.values()))


if __name__ == "__main__":
    if sys.argv[1:] == ["--list-cases"]:
        for case in discovery_cases():
            print(case["id"] + "\t" + case_path(case))
    else:
        raise SystemExit(main())
