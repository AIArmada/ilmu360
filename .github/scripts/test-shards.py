#!/usr/bin/env python3
import json
import math
import os
import re
import statistics
import subprocess
import sys
import time
import xml.etree.ElementTree as ET
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from tempfile import TemporaryDirectory

SHARDS = 10
REAL_DRIVER_SHARDS = 2


RENDERER_PATTERN = re.compile(r"pango|share[._ -]?cards?|renderShareCard|cardUrl\s*\(", re.IGNORECASE)

REAL_DRIVER_PATTERN = re.compile(
    r"\b(?:RealDriverFixture|RewardFinanceWorkerDb|ILMU360_PG19_BIN_DIR"
    r"|ShareMetricRaceHarness|Wp1RealDriverHarness|Wp2RealDriverHarness"
    r"|Wp3RealDriverHarness|CommittedShareLateArrivalWorker)\b"
)

COMMITTED_DATABASE_TESTS = frozenset({
    "tests/Feature/AiBudgetPolicyTest.php",
    "tests/Feature/EventMediaExtractionServiceTest.php",
    "tests/Feature/SubmitEventAiExtractionTest.php",
    "tests/Feature/TestBaselineTruncationTest.php",
})

GUARD_COMMANDS = (
    (
        "baseline-default",
        ["--order-by=default",
         "tests/Feature/TestBaselineTransactionTest.php",
         "tests/Feature/TestBaselineTruncationTest.php"],
    ),
    (
        "baseline-reverse",
        ["--order-by=reverse",
         "tests/Feature/TestBaselineTransactionTest.php",
         "tests/Feature/TestBaselineTruncationTest.php"],
    ),
    (
        "db-free-random-360",
        ["--order-by=random", "--random-order-seed=360",
         "tests/Feature/CommercePackageConfigurationTest.php",
         "tests/Feature/FilamentScriptVersionTest.php",
         "tests/Feature/OctaneCompatibilityTest.php",
         "tests/Feature/RouteCachingGuardTest.php",
         "tests/Feature/SocialIconTest.php",
         "tests/Unit/GeneratedImageFixtureTest.php",
         "tests/Feature/SubmitterContactRulesTest.php"],
    ),
    (
        "mixed-tier-random-361",
        ["--order-by=random", "--random-order-seed=361",
         "tests/Feature/TestBaselineTransactionTest.php",
         "tests/Feature/TestBaselineTruncationTest.php",
         "tests/Feature/SubmitEventSubmitterContactTest.php",
         "tests/Feature/SubmitterContactRulesTest.php",
         "tests/Feature/PersonSlugGenerationTest.php",
         "tests/Feature/MediaChangeListenerTest.php",
         "tests/Feature/EventCardFactsTest.php",
         "tests/Feature/DonationBankCatalogTest.php",
         "tests/Feature/SignalsIntegrationTest.php"],
    ),
)


def discover_all():
    return sorted(str(path) for root in ("tests/Feature", "tests/Unit")
                  for path in Path(root).rglob("*Test.php") if path.is_file())


def requires_renderer(path):
    return bool(RENDERER_PATTERN.search(path) or RENDERER_PATTERN.search(Path(path).read_text(encoding="utf-8")))


def requires_real_driver(path):
    return bool(REAL_DRIVER_PATTERN.search(path) or REAL_DRIVER_PATTERN.search(Path(path).read_text(encoding="utf-8")))


def partition():
    files = discover_all()
    renderer = [path for path in files if requires_renderer(path)]
    real_driver = [path for path in files if path not in renderer and requires_real_driver(path)]
    ordinary = sorted(set(files) - set(renderer) - set(real_driver))
    if "tests/Feature/ShareCards/Wp3ShareCardTest.php" not in renderer:
        raise ValueError("Missing required real Share Cards renderer test")
    if "tests/Feature/ShareTracking/Wp2RealDriverOutcomeTest.php" not in real_driver:
        raise ValueError("Missing required real-driver outcome test")
    if sorted(ordinary + renderer + real_driver) != files:
        raise ValueError("Test partitions omitted or duplicated tests")
    return ordinary, renderer, real_driver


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


def seed_timings():
    raw = read_timings("tests/.pest/shards.json").get("timings", {})
    return {name.casefold(): value for name, value in raw.items()} if isinstance(raw, dict) else {}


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


def order_worker_files(files):
    """Run seeded RefreshDatabase Feature files first on the pre-migrated template,
    Unit files second, and DatabaseTruncation files last to avoid redundant resets."""
    def priority(path):
        if path in COMMITTED_DATABASE_TESTS:
            return (2, path)
        if path.startswith("tests/Unit/"):
            return (1, path)
        return (0, path)

    return sorted(files, key=priority)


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
        path = value.replace("\\", "/").split("::", 1)[0]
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


def collect_reports(directory, files, count=SHARDS + REAL_DRIVER_SHARDS):
    files = set(files)
    classes = {class_name(path): path for path in files}
    reports = sorted(Path(directory).rglob("pest-results.xml"))
    if len(reports) != count:
        raise ValueError(f"Expected {count} reports, received {len(reports)}")
    timings = {}
    observed = set()

    def walk(element, report_files, inherited=None):
        path = identify(element, files, classes) or inherited
        if element.tag == "testcase":
            if path is None:
                raise ValueError(f"Unmapped testcase: {element.attrib}")
            report_files.add(path)
            seconds = positive(element.get("time"))
            if seconds is not None:
                timings[path] = timings.get(path, 0.0) + seconds
        else:
            for child in element:
                walk(child, report_files, path)

    for report in reports:
        report_files = set()
        walk(ET.parse(report).getroot(), report_files)
        if repeated := observed & report_files:
            raise ValueError(f"Files executed in multiple shards: {sorted(repeated)}")
        observed.update(report_files)
    if missing := files - observed:
        raise ValueError(f"Missing test files in JUnit reports: {sorted(missing)}")
    return {path: round(seconds, 6) for path, seconds in sorted(timings.items())}


def worker_configuration(source, destination, token, database, premigrated_seeded=False):
    ET.register_namespace("xsi", "http://www.w3.org/2001/XMLSchema-instance")
    tree = ET.parse(source)
    root = tree.getroot()
    root.set("recordTestRunHistory", "false")
    root.set("cacheDirectory", f".phpunit.cache/worker_{token}")
    settings = root.find("php")
    if settings is None:
        raise ValueError("Missing PHPUnit environment configuration")
    ini_matches = [entry for entry in settings.findall("ini") if entry.get("name") == "memory_limit"]
    ini_entry = ini_matches[0] if ini_matches else ET.SubElement(settings, "ini", {"name": "memory_limit"})
    ini_entry.set("value", "1G")
    values = {
        "DB_DATABASE": database,
        "ILMU360_CI_WORKER_DATABASE": database,
        "ILMU360_CI_PREMIGRATED_SEEDED": "1" if premigrated_seeded else "0",
        "TEST_TOKEN": str(token),
        "APP_CONFIG_CACHE": f"bootstrap/cache/config.testing_{token}.php",
        "APP_EVENTS_CACHE": f"bootstrap/cache/events.testing_{token}.php",
        "APP_ROUTES_CACHE": f"bootstrap/cache/routes.testing_{token}.php",
        "VIEW_COMPILED_PATH": f"storage/framework/views/testing_{token}",
    }
    for tag in ("server", "env"):
        for name, value in values.items():
            matches = [entry for entry in settings.findall(tag) if entry.get("name") == name]
            if len(matches) > 1:
                raise ValueError(f"Duplicate PHPUnit {tag} setting: {name}")
            entry = matches[0] if matches else ET.SubElement(settings, tag, {"name": name})
            entry.set("value", value)
            if tag == "env":
                entry.set("force", "true")
    tree.write(destination, encoding="utf-8", xml_declaration=True)


def combine_reports(reports, destination):
    combined = ET.Element("testsuites")
    for report in reports:
        root = ET.parse(report).getroot()
        if root.tag == "testsuite":
            combined.append(root)
        elif root.tag == "testsuites":
            combined.extend(root.findall("testsuite"))
        else:
            raise ValueError(f"Invalid JUnit report: {report}")
    if not len(combined):
        raise ValueError("No JUnit test suites found")
    for attribute in ("tests", "assertions", "failures", "errors", "skipped"):
        combined.set(attribute, str(sum(int(suite.get(attribute, "0")) for suite in combined)))
    combined.set("time", str(sum(float(suite.get("time", "0")) for suite in combined)))
    ET.ElementTree(combined).write(destination, encoding="utf-8", xml_declaration=True)


def available_cpus():
    if hasattr(os, "sched_getaffinity"):
        return len(os.sched_getaffinity(0))
    return os.cpu_count() or 1


def worker_count(shard, cpus):
    if not shard or cpus < 1:
        raise ValueError("Cannot determine workers for an empty shard or invalid CPU count")
    return min(len(shard), cpus)


def require_postgres_service():
    container = os.environ.get("POSTGRES_CONTAINER")
    if not container or os.environ.get("DB_DATABASE") != "ilmu360_test":
        raise ValueError("Parallel CI workers require the disposable PostgreSQL service")
    return container


def validate_worker_database(database):
    if not re.fullmatch(r"ilmu360_test_test_[1-9][0-9]*", database):
        raise ValueError(f"Invalid worker database name: {database}")


def psql_admin(container, sql):
    subprocess.run(
        ["docker", "exec", container, "psql", "-v", "ON_ERROR_STOP=1",
         "-U", "postgres", "-d", "postgres", "-c", sql],
        check=True,
    )


def prepare_template_database():
    container = require_postgres_service()
    start = time.perf_counter()
    env = {
        **os.environ,
        "APP_ENV": "testing",
        "DB_CONNECTION": "pgsql",
        "DB_DATABASE": "ilmu360_test",
        "CACHE_STORE": "array",
        "SESSION_DRIVER": "array",
        "QUEUE_CONNECTION": "sync",
        "BCRYPT_ROUNDS": "4",
    }
    subprocess.run(
        ["php", "artisan", "migrate:fresh",
         "--seed", "--seeder=Tests\\Support\\Database\\TestBaselineSeeder",
         "--force", "--no-interaction"],
        env=env,
        check=True,
    )
    psql_admin(
        container,
        "SELECT pg_terminate_backend(pid) FROM pg_stat_activity "
        "WHERE datname = 'ilmu360_test' AND pid <> pg_backend_pid()",
    )
    elapsed = time.perf_counter() - start
    print(f"Prepared pre-migrated PostgreSQL 19 template database ilmu360_test in {elapsed:.2f}s", flush=True)
    return elapsed


def create_worker_database(database, template=None):
    container = require_postgres_service()
    validate_worker_database(database)
    if template is not None and template != "ilmu360_test":
        raise ValueError(f"Unsupported template database: {template}")
    psql_admin(container, f'DROP DATABASE IF EXISTS "{database}" WITH (FORCE)')
    if template is not None:
        psql_admin(container, f'CREATE DATABASE "{database}" TEMPLATE "{template}" STRATEGY = FILE_COPY')
    else:
        psql_admin(container, f'CREATE DATABASE "{database}"')


def drop_worker_database(database):
    container = require_postgres_service()
    validate_worker_database(database)
    psql_admin(container, f'DROP DATABASE IF EXISTS "{database}" WITH (FORCE)')


def fixture_inventory(paths):
    patterns = {
        "rbac": re.compile(r"\b(?:RoleSeeder|PermissionSeeder|EventRoleSeeder|ScopedMemberRolesSeeder)\b"),
        "media": re.compile(r"\bfakeGeneratedImageUpload\s*\(|::fake\s*\(\s*\)\s*->\s*image\s*\(|->\s*(?:addMedia\w*|toMediaCollection|clearMediaCollection)\s*\(|\bPerformConversionsJob\b"),
        "batch_boundaries": re.compile(r"\b(?:501|1_001|1001)\b"),
        "mutable_baseline": re.compile(r"\b(?:TrackedProperty|DonationBank|DonationBankCatalogSeeder|seedDonationBankCatalogForTests)\b"),
    }
    inventory = {category: [] for category in patterns}
    for path in sorted(paths):
        for number, line in enumerate(Path(path).read_text(encoding="utf-8").splitlines(), 1):
            for category, pattern in patterns.items():
                if pattern.search(line):
                    inventory[category].append({"file": str(path), "line": number, "source": line.strip()})
    return inventory


def write_fixture_inventory(destination):
    tracked = subprocess.check_output(["git", "ls-files", "-z", "--", "tests"], text=True)
    paths = [path for path in tracked.split("\0") if path.endswith(".php")]
    inventory = fixture_inventory(paths)
    output = {
        "commit": subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip(),
        "php_files_scanned": len(paths),
        "categories": {
            category: {"files": len({match["file"] for match in matches}), "matches": matches}
            for category, matches in inventory.items()
        },
    }
    Path(destination).write_text(json.dumps(output, indent=2) + "\n", encoding="utf-8")


def run_measured_worker(worker):
    args, env, report, metadata = worker
    start = time.perf_counter()
    status = subprocess.run(["/usr/bin/time", "-f", "%M", "-o", str(report), *args],
                            env=env, check=False).returncode
    elapsed = time.perf_counter() - start
    rss = int(report.read_text(encoding="utf-8").splitlines()[-1])
    return {**metadata, "elapsed_seconds": round(elapsed, 6), "peak_rss_kib": rss, "exit_code": status}


def write_worker_metrics(destination, metrics):
    Path(destination).with_name("pest-worker-metrics.json").write_text(
        json.dumps(metrics, indent=2) + "\n", encoding="utf-8")


def run_workers(shard, weights, workers, destination=None, use_template=True, write_metrics=True):
    assignments = [order_worker_files(group) for group in balance(shard, weights, workers)]
    configs = []
    databases = []
    template_prep_seconds = prepare_template_database() if use_template else None
    template_name = "ilmu360_test" if use_template else None
    with TemporaryDirectory(prefix="ilmu360-pest-") as directory:
        reports = []
        commands = []
        try:
            for token, files in enumerate(assignments, 1):
                database = f"ilmu360_test_test_{token}"
                start = time.perf_counter()
                create_worker_database(database, template=template_name)
                databases.append(database)
                database_creation = time.perf_counter() - start
                config = Path(f".phpunit-shard-worker-{token}.xml")
                if config.exists():
                    raise ValueError(f"Refusing to overwrite {config}")
                configs.append(config)
                worker_configuration("phpunit.xml", config, token, database, premigrated_seeded=use_template)
                cmd = ["vendor/bin/pest", "--no-tia", "--colors=always", "--compact",
                       "--configuration", str(config)]
                if destination is not None:
                    report = Path(directory) / f"worker-{token}.xml"
                    reports.append(report)
                    cmd.extend(["--log-junit", str(report)])
                cmd.extend(files)
                env = {
                    **os.environ,
                    "DB_DATABASE": database,
                    "ILMU360_CI_WORKER_DATABASE": database,
                    "ILMU360_CI_PREMIGRATED_SEEDED": "1" if use_template else "0",
                }
                commands.append((cmd, env, Path(directory) / f"worker-{token}.rss",
                                 {"worker": token, "database": database, "files": files,
                                  "estimated_seconds": round(sum(weights[path] for path in files), 6),
                                  "template_preparation_seconds": round(template_prep_seconds, 6) if template_prep_seconds is not None else None,
                                  "database_creation_seconds": round(database_creation, 6)}))
                print(f"Worker {token}: {len(files)} files, database {database} "
                      f"({'template' if use_template else 'empty'} in {database_creation:.2f}s), "
                      f"estimated {sum(weights[path] for path in files):.1f}s", flush=True)
            with ThreadPoolExecutor(max_workers=len(commands)) as pool:
                metrics = list(pool.map(run_measured_worker, commands))
            if destination is not None and write_metrics:
                write_worker_metrics(destination, metrics)
            if destination is not None:
                if all(report.is_file() for report in reports):
                    combine_reports(reports, destination)
                else:
                    print("A worker did not produce JUnit output", file=sys.stderr)
                    return 1
            return 1 if any(worker["exit_code"] != 0 for worker in metrics) else 0
        finally:
            for config in configs:
                config.unlink(missing_ok=True)
            for database in databases:
                try:
                    drop_worker_database(database)
                except Exception as error:
                    print(f"Warning: failed to drop worker database {database}: {error}", file=sys.stderr)


def run_guards():
    configs = []
    databases = []
    with TemporaryDirectory(prefix="ilmu360-guard-") as directory:
        commands = []
        try:
            for token, (label, args) in enumerate(GUARD_COMMANDS, 1):
                database = f"ilmu360_test_test_{token}"
                create_worker_database(database, template=None)
                databases.append(database)
                config = Path(f".phpunit-guard-{token}.xml")
                if config.exists():
                    raise ValueError(f"Refusing to overwrite {config}")
                configs.append(config)
                worker_configuration("phpunit.xml", config, token, database, premigrated_seeded=False)
                cmd = ["vendor/bin/pest", "--no-tia", "--colors=always", "--compact",
                       "--configuration", str(config), *args]
                env = {
                    **os.environ,
                    "DB_DATABASE": database,
                    "ILMU360_CI_WORKER_DATABASE": database,
                    "ILMU360_CI_PREMIGRATED_SEEDED": "0",
                    "REDIS_DB": str(token * 2),
                    "REDIS_CACHE_DB": str(token * 2 + 1),
                }
                commands.append((cmd, env, Path(directory) / f"guard-{token}.rss",
                                 {"guard": label, "token": token, "database": database}))
            with ThreadPoolExecutor(max_workers=len(commands)) as pool:
                metrics = list(pool.map(run_measured_worker, commands))
            for item in metrics:
                print(f"Guard {item['guard']} ({item['database']}): "
                      f"exit={item['exit_code']} elapsed={item['elapsed_seconds']:.2f}s", flush=True)
            return 1 if any(item["exit_code"] != 0 for item in metrics) else 0
        finally:
            for config in configs:
                config.unlink(missing_ok=True)
            for database in databases:
                drop_worker_database(database)


def self_test():
    files = [f"tests/Feature/{i:02d}Test.php" for i in range(72)]
    weights = {path: float(i + 1) for i, path in enumerate(files)}
    plan = balance(files, weights)
    assert len(plan) == SHARDS and plan == balance(files, weights)
    for shard in plan:
        for cpus in (1, 2, 4, 8, 16):
            count = worker_count(shard, cpus)
            workers = balance(shard, weights, count)
            validate(workers, shard, count)
    assert worker_count(files, 16) == 16
    assert worker_count(files[:3], 16) == 3
    assert available_cpus() >= 1
    totals = [sum(weights[path] for path in shard) for shard in plan]
    assert max(totals) - min(totals) <= max(weights.values())
    assert estimates(files, {}, {})[files[0]] == 5
    assert estimates(files, {class_name(files[0]): 2}, {files[0]: 7})[files[0]] == 7
    assert positive(float("nan")) is None and positive(-1) is None
    assert RENDERER_PATTERN.search("route('share.card')")
    assert RENDERER_PATTERN.search("share_card_url")
    assert RENDERER_PATTERN.search("PangoShareCardRenderer")
    assert not RENDERER_PATTERN.search("ShareTracking")
    assert SHARDS == 10 and REAL_DRIVER_SHARDS == 2
    for marker in ("RealDriverFixture", "RewardFinanceWorkerDb", "ILMU360_PG19_BIN_DIR",
                   "ShareMetricRaceHarness", "Wp1RealDriverHarness", "Wp2RealDriverHarness",
                   "Wp3RealDriverHarness", "CommittedShareLateArrivalWorker"):
        assert REAL_DRIVER_PATTERN.search(marker)
        assert not REAL_DRIVER_PATTERN.search(marker + "Extra")
    assert not REAL_DRIVER_PATTERN.search("ShareTracking")
    ordered = order_worker_files([
        "tests/Feature/TestBaselineTruncationTest.php",
        "tests/Unit/AlphaTest.php",
        "tests/Feature/BetaTest.php",
    ])
    assert ordered == [
        "tests/Feature/BetaTest.php",
        "tests/Unit/AlphaTest.php",
        "tests/Feature/TestBaselineTruncationTest.php",
    ]
    for _label, guard_args in GUARD_COMMANDS:
        for arg in guard_args:
            if arg.startswith("tests/"):
                assert Path(arg).is_file(), f"Missing guard test file: {arg}"
    real_files = [f"tests/Feature/Real{i}Test.php" for i in range(4)]
    real_plan = balance(real_files, dict.fromkeys(real_files, 1.0), REAL_DRIVER_SHARDS)
    validate(real_plan, real_files, REAL_DRIVER_SHARDS)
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
        collected = collect_reports(directory, files, SHARDS)
        assert set(collected) == set(files)
        assert sum(collected.values()) == 2 * len(files) - 0.5 * SHARDS
        assert identify(ET.Element("testcase", {"file": files[0] + "::it works"}),
                        set(files), {}) == files[0]
        first_report = Path(directory) / "0" / "pest-results.xml"
        original_report = first_report.read_bytes()
        first_report.write_text("<testsuites/>")
        try:
            collect_reports(directory, files, SHARDS)
        except ValueError as error:
            assert "Missing test files" in str(error)
        else:
            raise AssertionError("Missing test files accepted")
        first_report.write_bytes(original_report)
        second_report = Path(directory) / "1" / "pest-results.xml"
        original_second_report = second_report.read_bytes()
        second_report.write_bytes(original_report)
        try:
            collect_reports(directory, files, SHARDS)
        except ValueError as error:
            assert "multiple shards" in str(error)
        else:
            raise AssertionError("Duplicate shard test files accepted")
        second_report.write_bytes(original_second_report)
        for i, shard in enumerate(real_plan, SHARDS):
            folder = Path(directory) / str(i)
            folder.mkdir()
            root = ET.Element("testsuites")
            for path in shard:
                ET.SubElement(root, "testcase", {"file": path, "time": "1"})
            ET.ElementTree(root).write(folder / "pest-results.xml")
        assert set(collect_reports(directory, files + real_files)) == set(files + real_files)
        source = Path(directory) / "phpunit.xml"
        source.write_text('<phpunit><php><env name="DB_DATABASE" value="ilmu360_test" force="true"/>'
                          '<server name="DB_DATABASE" value="ilmu360_test"/></php></phpunit>')
        config = Path(directory) / "worker.xml"
        worker_configuration(source, config, 12, "ilmu360_test_test_12", premigrated_seeded=True)
        parsed = ET.parse(config).getroot()
        assert parsed.get("recordTestRunHistory") == "false"
        assert "cacheResult" not in parsed.attrib
        assert parsed.find("./php/ini[@name='memory_limit']").get("value") == "1G"
        assert parsed.find("./php/env[@name='DB_DATABASE']").get("value") == "ilmu360_test_test_12"
        assert parsed.find("./php/server[@name='TEST_TOKEN']").get("value") == "12"
        assert parsed.find("./php/server[@name='ILMU360_CI_WORKER_DATABASE']").get("value") == "ilmu360_test_test_12"
        assert parsed.find("./php/env[@name='ILMU360_CI_WORKER_DATABASE']").get("force") == "true"
        assert parsed.find("./php/server[@name='ILMU360_CI_PREMIGRATED_SEEDED']").get("value") == "1"
        assert parsed.find("./php/env[@name='ILMU360_CI_PREMIGRATED_SEEDED']").get("value") == "1"
        guard_config = Path(directory) / "guard.xml"
        worker_configuration(source, guard_config, 2, "ilmu360_test_test_2", premigrated_seeded=False)
        parsed_guard = ET.parse(guard_config).getroot()
        assert parsed_guard.find("./php/server[@name='ILMU360_CI_PREMIGRATED_SEEDED']").get("value") == "0"
        merged = Path(directory) / "merged.xml"
        combine_reports([Path(directory) / str(i) / "pest-results.xml" for i in range(SHARDS)], merged)
        assert len(ET.parse(merged).getroot().findall(".//testcase")) == len(files)
        fixture = Path(directory) / "FixtureTest.php"
        fixture.write_text("RoleSeeder::class\nfakeGeneratedImageUpload('test.png');\n"
                           "range(1, 1_001);\nTrackedProperty::query();\n", encoding="utf-8")
        inventory = fixture_inventory([fixture])
        assert {category: len(matches) for category, matches in inventory.items()} == {
            "rbac": 1, "media": 1, "batch_boundaries": 1, "mutable_baseline": 1,
        }
        assert inventory["batch_boundaries"][0]["line"] == 3
        report = Path(directory) / "worker.rss"
        measured = run_measured_worker(([sys.executable, "-c", "pass"], os.environ, report, {"worker": 1}))
        assert measured["exit_code"] == 0 and measured["peak_rss_kib"] > 0
        assert measured["elapsed_seconds"] > 0
        write_worker_metrics(merged, [measured])
        assert json.loads(merged.with_name("pest-worker-metrics.json").read_text()) == [measured]
    print("Shard planner self-tests passed", file=sys.stderr)


def main():
    command = sys.argv[1]
    if command == "self-test":
        self_test()
        return
    if command == "inventory":
        write_fixture_inventory(sys.argv[2])
        return
    if command == "guard":
        sys.exit(run_guards())
    files, renderer, real_driver = partition()
    if command == "renderer":
        destination = None
        if len(sys.argv) == 3:
            destination = sys.argv[2]
        elif len(sys.argv) != 2:
            raise ValueError("Expected optional renderer JUnit destination")
        cpus = available_cpus()
        workers = worker_count(renderer, cpus)
        print(f"Running {len(renderer)} renderer-related files with {workers} worker(s): {renderer}", flush=True)
        if workers > 1 and os.environ.get("POSTGRES_CONTAINER"):
            measured = read_timings(os.environ.get("SHARD_TIMINGS_FILE", ""))
            weights = estimates(renderer, seed_timings(), measured)
            sys.exit(run_workers(renderer, weights, workers, destination=destination, use_template=True, write_metrics=False))
        args = ["vendor/bin/pest", "--no-tia", "--compact"]
        if destination is not None:
            args.extend(["--log-junit", destination])
        os.execv(args[0], args + renderer)
    elif command == "focused":
        selected = [path for path in sys.argv[2:] if path not in renderer]
        if selected:
            cpus = available_cpus()
            workers = worker_count(selected, cpus)
            print(f"Running {len(selected)} focused integration files with {workers} worker(s) on {cpus} CPUs", flush=True)
            if workers > 1 and os.environ.get("POSTGRES_CONTAINER"):
                measured = read_timings(os.environ.get("SHARD_TIMINGS_FILE", ""))
                weights = estimates(selected, seed_timings(), measured)
                sys.exit(run_workers(selected, weights, workers, destination=None, use_template=True, write_metrics=False))
            args = ["vendor/bin/pest", "--no-tia", "--compact"]
            os.execv(args[0], args + selected)
    elif command == "plan":
        print(f"Renderer contract files ({len(renderer)}): {renderer}", file=sys.stderr)
        seed = seed_timings()
        measured = read_timings(sys.argv[2])
        for output, partition_files, count in (("plan", files, SHARDS), ("real-driver-plan", real_driver, REAL_DRIVER_SHARDS)):
            weights = estimates(partition_files, seed, measured)
            plan = balance(partition_files, weights, count)
            for i, shard in enumerate(plan, 1):
                print(f"{output} shard {i}: {len(shard)} files, estimated {sum(weights[p] for p in shard):.1f}s", file=sys.stderr)
            print(output + "=" + json.dumps({"shards": plan, "weights": weights}, separators=(",", ":")))
        print(f"Partition totals: {len(files)} ordinary, {len(renderer)} renderer, {len(real_driver)} real-driver", file=sys.stderr)
    elif command in ("run", "run-real-driver"):
        count = SHARDS if command == "run" else REAL_DRIVER_SHARDS
        if command == "run-real-driver":
            files = real_driver
        payload = json.loads(os.environ["SHARD_PLAN" if command == "run" else "REAL_DRIVER_SHARD_PLAN"])
        plan, weights = payload["shards"], payload["weights"]
        validate(plan, files, count)
        if set(weights) != set(files) or any(positive(value) is None for value in weights.values()):
            raise ValueError("Invalid shard timing weights")
        index = int(sys.argv[2])
        if len(sys.argv) != 4 or not 1 <= index <= count:
            raise ValueError("Expected a shard index and JUnit destination")
        shard = plan[index - 1]
        cpus = available_cpus()
        workers = worker_count(shard, cpus)
        destination = sys.argv[3]
        print(f"Running {len(shard)} files in shard {index}/{count} with {workers} worker(s) on {cpus} available CPUs", flush=True)
        if summary := os.environ.get("GITHUB_STEP_SUMMARY"):
            with open(summary, "a", encoding="utf-8") as output:
                print(f"### Pest shard {index}/{count}\n\n- Workers: {workers} (auto-detected from {cpus} available CPUs)", file=output)
        if workers > 1:
            sys.exit(run_workers(shard, weights, workers, destination=destination, use_template=True, write_metrics=True))
        args = ["vendor/bin/pest", "--no-tia", "--colors=always", "--compact",
                "--log-junit", destination]
        with TemporaryDirectory(prefix="ilmu360-pest-") as directory:
            measured = run_measured_worker((args + order_worker_files(shard), os.environ, Path(directory) / "worker.rss",
                                            {"worker": 1, "database": os.environ.get("DB_DATABASE"),
                                             "files": shard,
                                             "estimated_seconds": round(sum(weights[path] for path in shard), 6),
                                             "template_preparation_seconds": None,
                                             "database_creation_seconds": None}))
            write_worker_metrics(destination, [measured])
            sys.exit(measured["exit_code"])
    elif command == "collect":
        files = sorted(files + real_driver)
        timings = collect_reports(sys.argv[2], files)
        Path(sys.argv[3]).write_text(json.dumps(timings, indent=2) + "\n")
        print(f"Collected measured durations for {len(timings)}/{len(files)} files")
    else:
        raise ValueError(f"Unknown command: {command}")


if __name__ == "__main__":
    main()
