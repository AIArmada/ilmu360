import json
import math
import os
from pathlib import Path
import subprocess
import sys
import time

root, output, worker = map(Path, sys.argv[1:])
if os.environ.get("GITHUB_ACTIONS") != "true" or os.environ.get("DB_DATABASE") != "ilmu360_discovery_benchmark" or os.environ.get("PGHOST") != "127.0.0.1":
    raise SystemExit("Disposable database required")

def deadlocks():
    return int(subprocess.check_output(["psql", "-X", "-At", "-v", "ON_ERROR_STOP=1", "-d", "ilmu360_discovery_benchmark", "-c", "select deadlocks from pg_stat_database where datname = current_database()"], text=True))

def p95(values):
    return round(sorted(values)[math.ceil(len(values) * .95) - 1], 3)

report = {"candidate": subprocess.check_output(["git", "-C", str(root), "rev-parse", "HEAD"], text=True).strip(), "rounds_per_worker": 5, "runs": [], "complete": False, "limitation": "Lock query duration includes execution and network overhead; write-only synthetic workload, not a production capacity claim."}
destination = output / "contention.json"
def save():
    destination.write_text(json.dumps(report, indent=2) + "\n")

save()
for count in (1, 4, 8):
    barrier = output / f"start-{count}"
    procs = []
    handles = []
    before = deadlocks()
    record = {"workers": count, "workers_evidence": [], "errors": []}
    report["runs"].append(record)
    try:
        for idx in range(1, count + 1):
            stdout = (output / f"workers-{count}-{idx}.json").open("w")
            stderr = (output / f"workers-{count}-{idx}.log").open("w")
            handles.extend([stdout, stderr])
            procs.append(subprocess.Popen(["php", str(worker), str(root), str(idx), "5", str(barrier)], stdout=stdout, stderr=stderr, cwd=root))
        ready_deadline = time.monotonic() + 60
        while not all(Path(f"{barrier}.ready.{idx}").is_file() for idx in range(1, count + 1)):
            if any(proc.poll() is not None for proc in procs) or time.monotonic() > ready_deadline:
                raise RuntimeError("worker readiness failed")
            time.sleep(.02)
        start = time.monotonic()
        barrier.touch()
        deadline = start + 180
        for idx, proc in enumerate(procs, 1):
            status = proc.wait(timeout=max(1, deadline - time.monotonic()))
            if status:
                record["errors"].append(f"worker {idx}: exit {status}")
                continue
            data = json.loads((output / f"workers-{count}-{idx}.json").read_text())
            if data["worker"] != idx or data["committed_writes"] != 20 or len(data["samples"]) != 10:
                raise RuntimeError("incomplete writer evidence")
            record["workers_evidence"].append(data)
        record["elapsed_seconds"] = time.monotonic() - start
        # Closing independent sessions flushes their PostgreSQL statistics.
        time.sleep(1)
        record["deadlocks_delta"] = deadlocks() - before
        if record["deadlocks_delta"] != 0 or record["errors"] or len(record["workers_evidence"]) != count:
            raise RuntimeError("failed writer or deadlock evidence")
        record["committed_writes"] = 20 * count
        record["writes_per_second"] = round(record["committed_writes"] / record["elapsed_seconds"], 3)
        for kind in ("person", "institution"):
            rows = [sample for data in record["workers_evidence"] for sample in data["samples"] if sample["kind"] == kind]
            locks = [ms for row in rows for ms in row["lock_query_ms"]]
            if len(rows) != count * 5 or not locks:
                raise RuntimeError("missing generation contention evidence")
            record[kind] = {"pairs": len(rows), "pair_p95_ms": p95([row["ms"] for row in rows]), "lock_queries": len(locks), "lock_query_p95_ms": p95(locks), "lock_query_max_ms": round(max(locks), 3)}
        print(json.dumps({k: v for k, v in record.items() if k != "workers_evidence"}), flush=True)
    except Exception as exc:
        record["errors"].append(str(exc))
        raise
    finally:
        for proc in procs:
            if proc.poll() is None:
                proc.kill()
            proc.wait()
        for handle in handles:
            handle.close()
        save()
report["complete"] = True
save()
