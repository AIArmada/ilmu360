#!/usr/bin/env python3
import argparse
import json
import re
import subprocess
from pathlib import Path

PACKAGES = ("addressing", "commerce-support", "engagement", "events", "persons", "references")
RESOURCES = re.compile(r"^table:(?:events$|event_|institutions$|institution_|persons$|person_|title_|titles$|affiliations$|affiliation_|references$|reference_|venues$|venue_|addresses$|address_|addressables$|countries$|states$|cities$|localities$|languages$|follows$|bookmarks$|responses$|engagement_|media$|media_links$|slug_redirects$)|^store:.*(?:discovery|event|person|institution|reference|venue|search|homepage|catalog)")
MUTATION = re.compile(r"(?:->|::)(?:save|saveOrFail|saveQuietly|delete|deleteOrFail|deleteQuietly|create|createQuietly|forceCreate|forceCreateQuietly|update|updateQuietly|forceFill|insert|insertOrIgnore|insertUsing|upsert|attach|detach|sync|syncWithoutDetaching|syncWithPivotValues|updateExistingPivot|increment|decrement|updateOrCreate|updateOrInsert|firstOrCreate|forceDelete|forceDeleteQuietly|destroy|truncate|statement|unprepared)\s*\(")
QUIET_OR_BULK = re.compile(r"(?:->|::)(?:saveQuietly|deleteQuietly|createQuietly|forceCreateQuietly|updateQuietly|forceDeleteQuietly|withoutEvents|insert|insertOrIgnore|insertUsing|upsert|updateOrInsert|truncate|statement|unprepared)\s*\(")
TABLE_LITERAL = re.compile(r"""['"]([a-z][a-z0-9_]+)['"]""")
EXTENSION_SLOT = re.compile(r"^(?:events?|persons?|references?|addressing|engagement|discovery|institutions?|venues?|places|media)(?:[._-]|$)")
TRANSACTION = re.compile(r"(?:transaction|lockForUpdate|beginTransaction|commit|rollBack|afterCommit)\s*\(")


def git(root, *arguments):
    return subprocess.check_output(["git", "-C", str(root), *arguments], text=True)


def source_lines(root, path, pattern):
    return [number for number, line in enumerate((root / path).read_text().splitlines(), 1) if pattern.search(line)]


def inventory(root, commerce=False, external_writer_classes=()):
    files = set(filter(None, git(root, "ls-files", "-z").split("\0")))
    if commerce:
        manifests = sorted(path for path in files if re.fullmatch(r"packages/([^/]+)/src/Features/[^/]+/feature.json", path))
    else:
        manifests = sorted(path for path in files if re.fullmatch(r"app/Features/[^/]+/feature.json", path))
    writers = []
    extensions = []
    package_claims = []

    def describe(path, name):
        source = (path.split("/src/")[0] + "/src/" + "/".join(name.split("\\")[2:]) + ".php"
                  if commerce else "app/" + "/".join(name.split("\\")[1:]) + ".php")
        exists = source in files
        return {"manifest": path, "class": name, "source": source, "source_exists": exists,
                "mutation_lines": source_lines(root, source, MUTATION) if exists else [],
                "quiet_or_bulk_lines": source_lines(root, source, QUIET_OR_BULK) if exists else [],
                "transaction_lines": source_lines(root, source, TRANSACTION) if exists else []}
    for path in manifests:
        manifest = json.loads((root / path).read_text())
        for resource, classes in sorted(manifest.get("owns", {}).items()):
            if not RESOURCES.search(resource):
                continue
            for name in sorted(classes):
                writers.append({"resource": resource, **describe(path, name)})
        for slot, classes in sorted(manifest.get("extensions", {}).items()):
            if EXTENSION_SLOT.search(slot):
                for name in sorted(classes):
                    extensions.append({"slot": slot, **describe(path, name)})
        for resource in sorted(manifest.get("package_owned", [])):
            if RESOURCES.search(resource):
                package_claims.append({"manifest": path, "resource": resource})
    candidate_paths = sorted(path for path in files if path.endswith(".php") and (
        (commerce and re.match(r"packages/[^/]+/(?:src|database/seeders)/", path))
        or (not commerce and re.match(r"(?:app|database/seeders|routes|resources/views)/", path))
    ))
    registered_entries = writers + extensions
    registered = {entry["source"] for entry in registered_entries}
    relevant_packages = set(PACKAGES) | {entry["manifest"].split("/")[1] for entry in registered_entries} if commerce else set()
    writer_names = sorted({name.rsplit("\\", 1)[-1] for name in external_writer_classes}
                          | {entry["class"].rsplit("\\", 1)[-1] for entry in registered_entries})
    reference_pattern = re.compile(r"\b(?:" + "|".join(re.escape(name) for name in writer_names) + r")\b") if writer_names else None
    candidates = []
    references = []
    for path in candidate_paths:
        lines = (root / path).read_text().splitlines()
        if reference_pattern:
            matches = [{"line": number, "classes": sorted(set(reference_pattern.findall(line)))}
                       for number, line in enumerate(lines, 1) if reference_pattern.search(line)]
            if matches:
                references.append({"source": path, "references": matches})
        if path in registered:
            continue
        resource_mentions = [{"line": number, "resources": sorted({"table:" + name for name in TABLE_LITERAL.findall(line) if RESOURCES.search("table:" + name)})}
                             for number, line in enumerate(lines, 1)]
        resource_mentions = [entry for entry in resource_mentions if entry["resources"]]
        relevant = bool(resource_mentions) or (path.split("/")[1] in relevant_packages if commerce else bool(re.match(
            r"app/(?:Platform|Shared|Models|Providers|Console)/|app/Features/(?:Discovery|Events|Institutions|Persons|Places|References|Engagement|Contributions|Moderation|Membership|Registration|SlugRedirects)/|database/seeders/",
            path,
        )))
        if not relevant:
            continue
        mutations = [number for number, line in enumerate(lines, 1) if MUTATION.search(line)]
        bypasses = [number for number, line in enumerate(lines, 1) if QUIET_OR_BULK.search(line)]
        if mutations or bypasses or "/Observers/" in path or "/Listeners/" in path:
            candidates.append({"source": path, "mutation_lines": mutations,
                               "quiet_or_bulk_lines": bypasses, "resource_literal_mentions": resource_mentions,
                               "transaction_lines": [number for number, line in enumerate(lines, 1) if TRANSACTION.search(line)]})
    manifest_packages = {path.split("/")[1] for path in manifests} if commerce else set()
    return {"revision": git(root, "rev-parse", "HEAD").strip(), "manifests": manifests,
            "core_packages_without_feature_manifests": sorted(set(PACKAGES) - manifest_packages) if commerce else [],
            "declared_writers": writers, "declared_extensions": extensions, "package_owned_claims": package_claims,
            "additional_source_candidates": candidates, "declared_writer_reference_candidates": references}


def main():
    parser = argparse.ArgumentParser(description="Enumerate declared discovery writers and lexical mutation candidates for review")
    parser.add_argument("--application", required=True, type=Path)
    parser.add_argument("--commerce", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    args = parser.parse_args()
    pinned = (args.application / ".github/commerce-revision").read_text().strip()
    commerce = inventory(args.commerce, commerce=True)
    if commerce["revision"] != pinned:
        parser.error("Commerce source does not match the application pin")
    application = inventory(args.application, external_writer_classes=[entry["class"] for entry in commerce["declared_writers"] + commerce["declared_extensions"]])
    report = {"application": application, "commerce": commerce,
              "limitations": ["Ownership declarations identify permitted writers, not actual reachable calls.",
                              "Lexical mutation and declared-writer class-name references are review leads, not a PHP call graph or semantic proof; declarations/imports and same-named classes can also match.",
                              "Quiet/bulk operation and quoted table-name matches are lexical leads, not proof of a lifecycle bypass. Manifestless packages require source inspection.",
                              "Inspect transaction scopes, callbacks, imports, old/new dependency invalidation and untracked external writers separately."]}
    args.output.write_text(json.dumps(report, indent=2) + "\n")
    missing = []
    for name, entry in (("application", application), ("commerce", commerce)):
        missing.extend(row["source"] for row in entry["declared_writers"] + entry["declared_extensions"] if not row["source_exists"])
        print(f"{name}: {len(entry['manifests'])} manifests; {len(entry['declared_writers'])} declared writer/resource pairs; {len(entry['declared_extensions'])} registered extension/slot pairs; {len(entry['additional_source_candidates'])} additional candidate files; {len(entry['declared_writer_reference_candidates'])} writer reference files")
    if missing:
        print("Missing registered writer/extension source paths: " + ", ".join(sorted(set(missing))))
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
