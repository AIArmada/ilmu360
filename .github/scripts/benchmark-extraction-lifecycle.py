#!/usr/bin/env python3
"""Measure identical lifecycle operations on the audited pair and candidate pair."""
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET
from pathlib import Path

BASELINE = "939d96323254c72961541c637a7983127ede2dd2"
BASELINE_COMMERCE = "afe61b18600e9ed6e350a25a1e6aedc46a7c6b53"
EXPECTED = {
    "preferences_cold", "preferences_warm", "preferences_one_missing",
    "preferences_partial_save", "preferences_full_save", "inbox_205", "inbox_605",
    "membership_20", "membership_101", "membership_replay_101",
    "event_spaces_2", "event_spaces_8", "person_titles_8", "person_names_2",
    "person_names_8", "person_affiliations_8",
}


def command(args, root, **kwargs):
    return subprocess.run(args, cwd=root, check=True, **kwargs)


def revision(root):
    return subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=root, text=True).strip()


def measure(root, commerce, fixture, output, database, container):
    if (root / ".github/commerce-revision").read_text().strip() != revision(commerce):
        raise RuntimeError("Benchmark Commerce pin mismatch")
    target = root / "tests/Feature/ExtractionLifecycleBenchmarkTest.php"
    config = root / ".phpunit-extraction-benchmark.xml"
    if target.exists() or config.exists():
        raise RuntimeError("Refusing to overwrite existing test files")
    xml = ET.parse(root / "phpunit.xml")
    php = xml.getroot().find("php")
    if php is None:
        raise RuntimeError("Missing PHPUnit settings")
    token = database.rsplit("_", 1)[-1]
    settings = {
        "DB_DATABASE": database,
        "TEST_TOKEN": token,
        "ILMU360_CI_WORKER_DATABASE": database,
        "CLOCKWORK_ENABLE": "false",
        "APP_CONFIG_CACHE": f"bootstrap/cache/config.extraction_{token}.php",
        "APP_EVENTS_CACHE": f"bootstrap/cache/events.extraction_{token}.php",
        "APP_ROUTES_CACHE": f"bootstrap/cache/routes.extraction_{token}.php",
        "VIEW_COMPILED_PATH": f"storage/framework/views/extraction_{token}",
    }
    for tag in ("server", "env"):
        for name, value in settings.items():
            entries = [e for e in php.findall(tag) if e.get("name") == name]
            if len(entries) > 1:
                raise RuntimeError(f"Duplicate setting {tag}:{name}")
            entry = entries[0] if entries else ET.SubElement(php, tag, {"name": name})
            entry.set("value", value)
            if tag == "env":
                entry.set("force", "true")
    command(["docker", "exec", container, "createdb", "-U", "postgres", database], root)
    try:
        shutil.copyfile(fixture, target)
        xml.write(config, encoding="utf-8", xml_declaration=True)
        env = {**os.environ, **settings, "ILMU360_TEST_REDIS": "0"}
        log = output / "pest.log"
        with log.open("w", encoding="utf-8") as stream:
            process = subprocess.Popen(
                ["vendor/bin/pest", "--no-tia", "--compact", "--fail-on-skipped",
                 "--configuration", str(config), "--log-junit", str(output / "junit.xml"), str(target)],
                cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
            )
            assert process.stdout is not None
            for line in process.stdout:
                stream.write(line)
                print(line, end="", flush=True)
            status = process.wait()
        if status:
            raise subprocess.CalledProcessError(status, process.args)
        metrics = {}
        for line in log.read_text(encoding="utf-8").splitlines():
            match = re.search(r"EXTRACTION_BENCHMARK (\{.*\})", line)
            if match:
                row = json.loads(match.group(1))
                operation = row.pop("operation")
                if operation in metrics:
                    raise RuntimeError(f"Duplicate benchmark: {operation}")
                metrics[operation] = row
        if set(metrics) != EXPECTED:
            raise RuntimeError(f"Incomplete benchmark: {EXPECTED - set(metrics)}")
        evidence = {"ilmu360": revision(root), "commerce": revision(commerce), "metrics": metrics}
        (output / "metrics.json").write_text(json.dumps(evidence, indent=2) + "\n", encoding="utf-8")
        return evidence
    finally:
        target.unlink(missing_ok=True)
        config.unlink(missing_ok=True)
        command(["docker", "exec", container, "dropdb", "-U", "postgres", "--force", database], root)


def main():
    root = Path.cwd().resolve()
    commerce = root.parent / "commerce"
    output = Path(sys.argv[1]).resolve()
    container = os.environ["POSTGRES_CONTAINER"]
    if os.environ.get("DB_DATABASE") != "ilmu360_test" or not os.environ.get("GITHUB_ACTIONS"):
        raise RuntimeError("This benchmark is restricted to the disposable CI PostgreSQL service")
    if revision(root) != os.environ["CANDIDATE_REVISION"]:
        raise RuntimeError("Candidate checkout is not the exact PR head")
    fixture = root / "tests/Support/Performance/ExtractionLifecycleBenchmark.php"
    for label in ("baseline", "candidate"):
        (output / label).mkdir(parents=True, exist_ok=False)
    with tempfile.TemporaryDirectory(prefix="extraction-benchmark-", dir=os.environ["RUNNER_TEMP"]) as workspace:
        baseline = Path(workspace) / "ilmu360"
        baseline_commerce = Path(workspace) / "commerce"
        command(["git", "fetch", "--depth", "1", "origin", BASELINE], root)
        command(["git", "fetch", "--depth", "1", "origin", BASELINE_COMMERCE], commerce)
        command(["git", "worktree", "add", "--detach", str(baseline), BASELINE], root)
        try:
            command(["git", "worktree", "add", "--detach", str(baseline_commerce), BASELINE_COMMERCE], commerce)
            try:
                if revision(baseline) != BASELINE or revision(baseline_commerce) != BASELINE_COMMERCE:
                    raise RuntimeError("Historical pair checkout mismatch")
                command(["composer", "install", "--no-interaction", "--no-progress", "--prefer-dist"], baseline)
                before = measure(baseline, baseline_commerce, fixture, output / "baseline", "ilmu360_test_test_9011", container)
                after = measure(root, commerce, fixture, output / "candidate", "ilmu360_test_test_9012", container)
                comparison = {
                    operation: {
                        key: {"before": before["metrics"][operation][key], "after": value,
                              "delta": value - before["metrics"][operation][key]}
                        for key, value in after["metrics"][operation].items()
                    }
                    for operation in sorted(EXPECTED)
                }
                (output / "comparison.json").write_text(json.dumps(comparison, indent=2) + "\n", encoding="utf-8")
                print(json.dumps(comparison, indent=2))
            finally:
                command(["git", "worktree", "remove", "--force", str(baseline_commerce)], commerce)
        finally:
            command(["git", "worktree", "remove", "--force", str(baseline)], root)


if __name__ == "__main__":
    main()
