#!/usr/bin/env python3
import json
import runpy
import sys
from pathlib import Path

SCHEDULE_CASE_COUNT = runpy.run_path(str(Path(__file__).with_name("discovery-benchmark-policy.py")))["SCHEDULE_CASE_COUNT"]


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


def load_evidence(path):
    try:
        data = json.loads(Path(path).read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def valid_schedule_content(content, expected):
    return (content.get("accepted") is True
            and type(expected) is int and expected > 0
            and all(type(content.get(key)) is int and content[key] == value
                    for key, value in (("expected", expected), ("observed", expected),
                                       ("invalid", 0), ("empty_or_incomplete", 0))))


def finalize_profile(report, content):
    samples = report.get("samples_per_scenario")
    expected = samples * 2 * SCHEDULE_CASE_COUNT if type(samples) is int else 0
    valid = valid_schedule_content(content, expected)
    report["schedule_evidence_valid"] = valid
    report["accepted"] = report.get("accepted") is True and valid
    if not valid:
        report.setdefault("errors", []).append("Missing or invalid populated schedule content evidence")
    return report


def main():
    mode, source, output, *extra = sys.argv[1:]
    if mode == "http":
        with Path(source).open(encoding="utf-8", errors="replace") as lines:
            report = verify_http(lines, int(extra[0]))
    elif mode == "finalize-profile":
        report = finalize_profile(load_evidence(source), load_evidence(extra[0]))
    else:
        raise ValueError("Unknown evidence mode")
    Path(output).write_text(json.dumps(report, indent=2) + "\n")
    print(json.dumps(report, indent=2))
    return int(not report["accepted"])

if __name__ == "__main__":
    raise SystemExit(main())
