#!/usr/bin/env python3
import json
import pathlib
import sys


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
            print(f"{label} plan {plan['scenario']}: status={plan['http_status']} "
                  f"elapsed_ms={plan['elapsed_ms']:.3f} query_ms={plan['query_time_ms']:.3f} "
                  f"queries={plan['query_count']} peak_php_bytes={plan['peak_php_bytes']} "
                  f"plan_errors={sum('error' in entry for entry in plan['plans'])}", flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
