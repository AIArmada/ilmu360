#!/usr/bin/env python3
"""Run the same opt-in diagnostic against either checkout without permanent test mutations."""
import argparse
import json
import os
import re
import subprocess
import xml.etree.ElementTree as ET
from pathlib import Path

FILES = [
    "tests/Feature/MediaChangeListenerTest.php",
    "tests/Feature/EventCardFactsTest.php",
    "tests/Feature/PersonSlugGenerationTest.php",
]


def run(root, output, database, probe):
    root = Path(root).resolve()
    output = Path(output).resolve()
    output.mkdir(parents=True, exist_ok=True)
    probe = Path(probe).resolve()
    if not probe.is_file() or not re.fullmatch(r"ilmu360_test_test_[1-9][0-9]*", database):
        raise ValueError("Expected a profiling probe and disposable worker database")
    container = os.environ["POSTGRES_CONTAINER"]
    if os.environ.get("DB_DATABASE") != "ilmu360_test":
        raise ValueError("Profiling requires the disposable CI PostgreSQL service")
    test_case = root / "tests/TestCase.php"
    subprocess.run(["git", "-C", str(root), "diff", "--exit-code", "--", "tests/TestCase.php"], check=True)
    original = test_case.read_text(encoding="utf-8")
    start = "    protected function setUpTraits(): array\n    {\n"
    end = "        return parent::setUpTraits();"
    if original.count(start) != 1 or original.count(end) != 1:
        raise ValueError("Unexpected test harness shape; refusing to patch")
    profile_start = (
        "        require_once getenv('ILMU360_TEST_PROFILE_PROBE');\n"
        "        $profile = new \\Tests\\Support\\Performance\\TestProfile;\n"
        "        $this->beforeApplicationDestroyed(fn () => $profile->record($this->nameWithDataSet()));\n\n"
    )
    profile_end = (
        "        $traits = parent::setUpTraits();\n"
        "        $profile->resetFinished();\n\n"
        "        return $traits;"
    )
    patched = original.replace(start, start + profile_start).replace(end, profile_end)
    config = root / ".phpunit-profile.xml"
    raw = output / "test-profile.jsonl"
    junit = output / "profile-junit.xml"
    rss = output / "profile-rss.txt"
    if any(path.exists() for path in (config, raw, junit, rss)):
        raise ValueError("Refusing to overwrite profiling files")
    xml = ET.parse(root / "phpunit.xml")
    php = xml.getroot().find("php")
    if php is None:
        raise ValueError("Missing PHPUnit PHP settings")
    token = database.rsplit("_", 1)[-1]
    values = {
        "DB_DATABASE": database,
        "ILMU360_CI_WORKER_DATABASE": database,
        "TEST_TOKEN": token,
        "APP_CONFIG_CACHE": f"bootstrap/cache/config.testing_{token}.php",
        "APP_EVENTS_CACHE": f"bootstrap/cache/events.testing_{token}.php",
        "APP_ROUTES_CACHE": f"bootstrap/cache/routes.testing_{token}.php",
        "VIEW_COMPILED_PATH": f"storage/framework/views/testing_{token}",
    }
    for tag in ("server", "env"):
        for name, value in values.items():
            matches = [element for element in php.findall(tag) if element.get("name") == name]
            if len(matches) > 1:
                raise ValueError(f"Duplicate {tag} setting: {name}")
            entry = matches[0] if matches else ET.SubElement(php, tag, {"name": name})
            entry.set("value", value)
            if tag == "env":
                entry.set("force", "true")
    xml.getroot().set("recordTestRunHistory", "false")
    xml.getroot().attrib.pop("cacheResult", None)
    xml.getroot().set("cacheDirectory", f".phpunit.cache/profile_{token}")
    env = {
        **os.environ, **values,
        "ILMU360_TEST_REDIS": "0",
        "ILMU360_TEST_PROFILE_PROBE": str(probe),
        "ILMU360_TEST_PROFILE_OUTPUT": str(raw),
    }
    subprocess.run(["docker", "exec", container, "createdb", "-U", "postgres", database], check=True)
    try:
        xml.write(config, encoding="utf-8", xml_declaration=True)
        test_case.write_text(patched, encoding="utf-8")
        subprocess.run(
            ["/usr/bin/time", "-f", "%M", "-o", str(rss), "vendor/bin/pest", "--no-tia", "--compact",
             "--configuration", str(config), "--log-junit", str(junit), *FILES],
            cwd=root, env=env, check=True,
        )
        cases = list(ET.parse(junit).getroot().iter("testcase"))
        rows = [json.loads(line) for line in raw.read_text(encoding="utf-8").splitlines()]
        if len(rows) != len(cases):
            raise ValueError(f"Expected {len(cases)} profiles, received {len(rows)}")
        summary = {
            "commit": subprocess.check_output(["git", "-C", str(root), "rev-parse", "HEAD"], text=True).strip(),
            "files": FILES,
            "cases": len(rows),
            "peak_rss_kib": int(rss.read_text(encoding="utf-8").splitlines()[-1]),
            "totals": {key: sum(row[key] for row in rows) for key in rows[0] if key != "test"},
            "testcases": rows,
        }
        (output / "summary.json").write_text(json.dumps(summary, indent=2) + "\n", encoding="utf-8")
        print(json.dumps({key: value for key, value in summary.items() if key != "testcases"}, indent=2))
    finally:
        test_case.write_text(original, encoding="utf-8")
        config.unlink(missing_ok=True)
        subprocess.run(["docker", "exec", container, "dropdb", "-U", "postgres", "--force", database], check=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("checkout")
    parser.add_argument("output")
    parser.add_argument("database")
    parser.add_argument("probe")
    args = parser.parse_args()
    run(args.checkout, args.output, args.database, args.probe)
