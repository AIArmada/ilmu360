#!/usr/bin/env python3
import json
import math
import os
import re
import statistics
import sys
import xml.etree.ElementTree as ET
from pathlib import Path
from tempfile import TemporaryDirectory

SHARDS = 18


RENDERER_PATTERN = re.compile(r"pango|share[._ -]?cards?|renderShareCard|cardUrl\s*\(", re.IGNORECASE)


def discover_all():
    return sorted(str(path) for root in ("tests/Feature", "tests/Unit")
                  for path in Path(root).rglob("*Test.php") if path.is_file())


def requires_renderer(path):
    return bool(RENDERER_PATTERN.search(path) or RENDERER_PATTERN.search(Path(path).read_text(encoding="utf-8")))


def partition():
    files = discover_all()
    renderer = [path for path in files if requires_renderer(path)]
    ordinary = sorted(set(files) - set(renderer))
    if "tests/Feature/ShareCards/Wp3ShareCardTest.php" not in renderer:
        raise ValueError("Missing required real Share Cards renderer test")
    if sorted(ordinary + renderer) != files:
        raise ValueError("Renderer partition omitted or duplicated tests")
    return ordinary, renderer


def class_name(path):
    return path[:-4].replace("/", "\\").casefold()


def positive(value):
    try:
        number = float(value)
        return number if math.isfinite(number) and number > 0 else None
    except (TypeError, ValueError):
        return None


def read_timings(path):
    try:
        data = json.loads(Path(path).read_text())
        if not isinstance(data, dict):
            return {}
        return data
    except (OSError, ValueError):
        return {}


def estimates(files, seed, measured):
    known = {}
    for path in files:
        old = positive(seed.get(class_name(path)))
        recent = positive(measured.get(path))
        if recent is not None or old is not None:
            known[path] = recent if recent is not None else old
    defaults = {}
    for kind in ("Feature", "Unit"):
        samples = [value for path, value in known.items()
                   if path.startswith(f"tests/{kind}/")]
        defaults[kind] = statistics.median(samples) if samples else 5.0
    return {path: known.get(path, defaults[path.split("/")[1]]) for path in files}


def balance(files, weights, count=SHARDS):
    if count < 1 or len(files) < count or len(set(files)) != len(files):
        raise ValueError("Cannot assign unique nonempty test shards")
    bins = [[] for _ in range(count)]
    totals = [0.0] * count
    for path in sorted(files, key=lambda path: (-weights[path], path)):
        index = min(range(count), key=lambda i: (totals[i], i))
        bins[index].append(path)
        totals[index] += weights[path]
    order = sorted(range(count), key=lambda i: (-totals[i], i))
    result = [sorted(bins[i]) for i in order]
    validate(result, files, count)
    return result


def validate(plan, files, count=SHARDS):
    if not isinstance(plan, list) or len(plan) != count:
        raise ValueError("Unexpected shard count")
    if any(not isinstance(shard, list) or not shard for shard in plan):
        raise ValueError("Empty or invalid shard")
    assigned = [path for shard in plan for path in shard]
    if sorted(assigned) != sorted(files):
        raise ValueError("Shard plan omitted, duplicated or added test files")


def identify(element, files, classes):
    for key in ("file", "name", "class", "classname"):
        value = element.get(key, "")
        path = value.replace("\\", "/")
        if path in files:
            return path
        # PHPUnit often emits absolute paths; only accept an exact known suffix.
        for prefix in ("tests/Feature/", "tests/Unit/"):
            index = path.find(prefix)
            if index >= 0 and path[index:] in files:
                return path[index:]
        name = value.replace("/", "\\").casefold()
        if name.startswith("p\\"):
            name = name[2:]
        if name in classes:
            return classes[name]
    return None


def collect_reports(directory, files):
    files = set(files)
    classes = {class_name(path): path for path in files}
    reports = sorted(Path(directory).rglob("pest-results.xml"))
    if len(reports) != SHARDS:
        raise ValueError(f"Expected {SHARDS} reports, received {len(reports)}")
    timings = {}

    def walk(element, inherited=None):
        path = identify(element, files, classes) or inherited
        if element.tag == "testcase":
            seconds = positive(element.get("time"))
            if path and seconds is not None:
                timings[path] = timings.get(path, 0.0) + seconds
        else:
            for child in element:
                walk(child, path)

    for report in reports:
        walk(ET.parse(report).getroot())
    if len(timings) < len(files) * 0.5:
        raise ValueError(f"Only {len(timings)}/{len(files)} test files mapped to timings")
    return {path: round(seconds, 6) for path, seconds in sorted(timings.items())}


def self_test():
    files = [f"tests/Feature/{i:02d}Test.php" for i in range(36)]
    weights = {path: float(i + 1) for i, path in enumerate(files)}
    plan = balance(files, weights)
    assert len(plan) == SHARDS and plan == balance(files, weights)
    totals = [sum(weights[path] for path in shard) for shard in plan]
    assert max(totals) - min(totals) <= max(weights.values())
    assert estimates(files, {}, {})[files[0]] == 5
    assert estimates(files, {class_name(files[0]): 2}, {files[0]: 7})[files[0]] == 7
    assert positive(float("nan")) is None and positive(-1) is None
    assert RENDERER_PATTERN.search("route('share.card')")
    assert RENDERER_PATTERN.search("share_card_url")
    assert RENDERER_PATTERN.search("PangoShareCardRenderer")
    assert not RENDERER_PATTERN.search("ShareTracking")
    try:
        validate([plan[0]] * SHARDS, files)
    except ValueError:
        pass
    else:
        raise AssertionError("Duplicate shard accepted")
    with TemporaryDirectory() as directory:
        for i, shard in enumerate(plan):
            folder = Path(directory) / str(i)
            folder.mkdir()
            root = ET.Element("testsuites")
            for j, path in enumerate(shard):
                suite = ET.SubElement(root, "testsuite", {
                    "name": "P\\" + path[:-4].replace("/", "\\")})
                if j == 0:
                    ET.SubElement(suite, "testcase", {"time": "1.5"})
                else:
                    ET.SubElement(suite, "testcase", {
                        "file": "/runner/work/" + path, "time": "2"})
            ET.ElementTree(root).write(folder / "pest-results.xml")
        collected = collect_reports(directory, files)
        assert set(collected) == set(files)
        assert sum(collected.values()) == 63
    print("Shard planner self-tests passed", file=sys.stderr)


def main():
    command = sys.argv[1]
    if command == "self-test":
        self_test()
        return
    files, renderer = partition()
    if command == "renderer":
        print(f"Running {len(renderer)} renderer-related files: {renderer}", flush=True)
        args = ["vendor/bin/pest", "--no-tia", "--compact"]
        os.execv(args[0], args + renderer)
    elif command == "focused":
        selected = [path for path in sys.argv[2:] if path not in renderer]
        if selected:
            args = ["vendor/bin/pest", "--no-tia", "--compact"]
            os.execv(args[0], args + selected)
    elif command == "plan":
        print(f"Renderer contract files ({len(renderer)}): {renderer}", file=sys.stderr)
        raw = read_timings("tests/.pest/shards.json").get("timings", {})
        seed = {name.casefold(): value for name, value in raw.items()} if isinstance(raw, dict) else {}
        weights = estimates(files, seed, read_timings(sys.argv[2]))
        plan = balance(files, weights)
        for i, shard in enumerate(plan, 1):
            print(f"Shard {i}: {len(shard)} files, estimated {sum(weights[p] for p in shard):.1f}s", file=sys.stderr)
        print("plan=" + json.dumps(plan, separators=(",", ":")))
    elif command == "run":
        plan = json.loads(os.environ["SHARD_PLAN"])
        validate(plan, files)
        index, workers = map(int, sys.argv[2:4])
        if not 1 <= index <= SHARDS or workers not in (1, 2, 4):
            raise ValueError("Invalid shard or worker count")
        shard = plan[index - 1]
        args = ["vendor/bin/pest", "--no-tia", "--colors=always", "--compact",
                "--log-junit", sys.argv[4]]
        if workers > 1:
            args += ["--parallel", f"--processes={workers}"]
        print(f"Running {len(shard)} files in shard {index}/{SHARDS} with {workers} worker(s)", flush=True)
        os.execv(args[0], args + shard)
    elif command == "collect":
        timings = collect_reports(sys.argv[2], files)
        Path(sys.argv[3]).write_text(json.dumps(timings, indent=2) + "\n")
        print(f"Collected measured durations for {len(timings)}/{len(files)} files")
    else:
        raise ValueError(f"Unknown command: {command}")


if __name__ == "__main__":
    main()
