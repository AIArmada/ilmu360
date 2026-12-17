#!/usr/bin/env python3
import argparse
import datetime
import json
import os
from pathlib import Path
import platform
import subprocess

TIERS = {
    "baseline": (10000, 10000, 5000),
    "growth": (50000, 25000, 25000),
    "scale": (200000, 50000, 100000),
    "stress": (1000000, 100000, 250000),
}
DATABASE = "ilmu360_discovery_benchmark"


def psql(arguments, *, capture=False):
    host = os.environ.get("PGHOST", "127.0.0.1")
    if host not in ("localhost", "127.0.0.1", "::1"):
        raise SystemExit("Only a loopback disposable PostgreSQL connection is permitted")
    env = os.environ.copy()
    for key in ("PGSERVICE", "PGSERVICEFILE", "PGHOSTADDR", "PGOPTIONS"):
        env.pop(key, None)
    return subprocess.run(
        ["psql", "-X", "--no-password", "--host", host, "--dbname", DATABASE, "--set", "ON_ERROR_STOP=1", *arguments],
        env=env, check=True, text=True, capture_output=capture,
    ).stdout


def main():
    parser = argparse.ArgumentParser(description="Load synthetic discovery fixtures into an empty, isolated local database")
    parser.add_argument("--tier", required=True, choices=TIERS)
    parser.add_argument("--clock", required=True, help="Offset-aware ISO reference time shared by baseline and candidate")
    parser.add_argument("--environment", required=True, type=Path, help="JSON with actual server, Octane, cache and workload configuration")
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--confirm-disposable-environment", required=True, action="store_true")
    args = parser.parse_args()
    clock = datetime.datetime.fromisoformat(args.clock)
    if clock.utcoffset() is None:
        parser.error("clock must include a UTC offset")
    environment = json.loads(args.environment.read_text(encoding="utf-8"))
    if not isinstance(environment, dict) or not environment:
        parser.error("environment metadata must be a nonempty object")
    event_count, institution_count, person_count = TIERS[args.tier]
    sql = Path(__file__).with_name("seed-public-discovery.sql")
    psql([
        "--set", f"clock={clock.isoformat()}",
        "--set", f"event_count={event_count}",
        "--set", f"institution_count={institution_count}",
        "--set", f"person_count={person_count}",
        "--file", str(sql),
    ])
    report_sql = """select json_build_object(
        'counts', json_build_object('events', (select count(*) from events),
            'occurrences', (select count(*) from event_occurrences),
            'institutions', (select count(*) from institutions),
            'persons', (select count(*) from persons)),
        'additional_counts', json_build_object('references', (select count(*) from "references"),
            'venues', (select count(*) from venues), 'addresses', (select count(*) from addresses),
            'event_involvements', (select count(*) from event_involvements),
            'event_references', (select count(*) from event_references),
            'event_sessions', (select count(*) from event_sessions),
            'public_sessions', (select count(*) from event_sessions where visibility = 'public'),
            'private_sessions', (select count(*) from event_sessions where visibility = 'private'),
            'occurrence_locations', (select count(*) from event_locations where event_occurrence_id is not null and event_session_id is null),
            'session_locations', (select count(*) from event_locations where event_session_id is not null),
            'private_occurrence_locations', (select count(*) from event_locations where event_occurrence_id is not null and event_session_id is null and visibility = 'private')),
        'postgres', json_build_object('version', current_setting('server_version'),
            'postgis', postgis_lib_version(), 'shared_buffers', current_setting('shared_buffers'),
            'work_mem', current_setting('work_mem'), 'max_connections', current_setting('max_connections'),
            'effective_cache_size', current_setting('effective_cache_size')))"""
    report = json.loads(psql(["--tuples-only", "--no-align", "--command", report_sql], capture=True))
    expected = {"events": event_count, "occurrences": event_count * 5, "institutions": institution_count, "persons": person_count}
    if report["counts"] != expected:
        raise SystemExit(f"Actual counts do not match the tier: {report['counts']}")
    additional = report["additional_counts"]
    if any(type(additional.get(key)) is not int or additional[key] <= 0 for key in (
        "event_sessions", "public_sessions", "private_sessions", "occurrence_locations",
        "session_locations", "private_occurrence_locations",
    )):
        raise SystemExit(f"Representative occurrence/session location fixture missing: {additional}")
    report["environment"] = {**environment, "postgres": report.pop("postgres"), "fixture_client_platform": platform.platform()}
    report["tier"] = args.tier
    report["reference_clock"] = clock.isoformat()
    args.output.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")


if __name__ == "__main__":
    main()
