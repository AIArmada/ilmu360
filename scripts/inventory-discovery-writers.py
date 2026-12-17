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
TRANSACTION = re.compile(r"(?:transaction|lockForUpdate|beginTransaction|commit|rollBack|afterCommit)\s*\(")


def git(root, *arguments):
    return subprocess.check_output(["git", "-C", str(root), *arguments], text=True)


def inventory(root, commerce=False, external_entrypoint_names=()):
    files = set(filter(None, git(root, "ls-files", "-z").split("\0")))
    if commerce:
        manifests = sorted(path for path in files if re.fullmatch(r"packages/([^/]+)/src/Features/[^/]+/feature.json", path))
    else:
        manifests = sorted(path for path in files if re.fullmatch(r"app/Features/[^/]+/feature.json", path))
    claims = []
    entrypoints = []
    relevant_features = set()

    for path in manifests:
        manifest = json.loads((root / path).read_text())
        resources = manifest.get("owns", [])
        exports = manifest.get("exports", [])
        if manifest.get("schema") != 1 or not isinstance(resources, list) or not all(isinstance(resource, str) for resource in resources):
            raise ValueError(f"Invalid canonical resource ownership in {path}")
        if not isinstance(exports, list) or not all(isinstance(export, str) for export in exports):
            raise ValueError(f"Invalid canonical exports in {path}")
        relevant = sorted(resource for resource in resources if RESOURCES.search(resource))
        if not relevant:
            continue
        feature = path.rsplit("/", 1)[0]
        relevant_features.add(feature)
        claims.extend({"manifest": path, "resource": resource} for resource in relevant)
        for export in sorted(exports):
            source = feature + "/" + export
            if source.endswith(".php") and source in files:
                entrypoints.append({"manifest": path, "source": source, "name": Path(source).stem})
    candidate_paths = sorted(path for path in files if path.endswith(".php") and (
        (commerce and re.match(r"packages/[^/]+/(?:src|database/seeders)/", path))
        or (not commerce and re.match(r"(?:app|database/seeders|routes|resources/views)/", path))
    ))
    relevant_packages = set(PACKAGES) | {feature.split("/")[1] for feature in relevant_features} if commerce else set()
    entrypoint_names = sorted(set(external_entrypoint_names) | {entry["name"] for entry in entrypoints})
    reference_pattern = re.compile(r"\b(?:" + "|".join(re.escape(name) for name in entrypoint_names) + r")\b") if entrypoint_names else None
    candidates = []
    references = []
    for path in candidate_paths:
        lines = (root / path).read_text().splitlines()
        if reference_pattern:
            matches = [{"line": number, "classes": sorted(set(reference_pattern.findall(line)))}
                       for number, line in enumerate(lines, 1) if reference_pattern.search(line)]
            if matches:
                references.append({"source": path, "references": matches})
        resource_mentions = [{"line": number, "resources": sorted({"table:" + name for name in TABLE_LITERAL.findall(line) if RESOURCES.search("table:" + name)})}
                             for number, line in enumerate(lines, 1)]
        resource_mentions = [entry for entry in resource_mentions if entry["resources"]]
        relevant = bool(resource_mentions) or any(path.startswith(feature + "/") for feature in relevant_features) or (path.split("/")[1] in relevant_packages if commerce else bool(re.match(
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
            "owned_resource_claims": claims, "exported_entrypoints": entrypoints,
            "additional_source_candidates": candidates, "export_reference_candidates": references}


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
    application = inventory(args.application, external_entrypoint_names=[entry["name"] for entry in commerce["exported_entrypoints"]])
    report = {"application": application, "commerce": commerce,
              "limitations": ["Ownership declarations identify resource owners; exports are public surfaces, not necessarily writers.",
                              "Lexical mutation and exported class-name references are review leads, not a PHP call graph or semantic proof; declarations/imports and same-named classes can also match.",
                              "Quiet/bulk operation and quoted table-name matches are lexical leads, not proof of a lifecycle bypass. Manifestless packages require source inspection.",
                              "Inspect transaction scopes, callbacks, imports, old/new dependency invalidation and untracked external writers separately."]}
    args.output.write_text(json.dumps(report, indent=2) + "\n")
    for name, entry in (("application", application), ("commerce", commerce)):
        print(f"{name}: {len(entry['manifests'])} manifests; {len(entry['owned_resource_claims'])} resource ownership claims; {len(entry['exported_entrypoints'])} exported entrypoints; {len(entry['additional_source_candidates'])} mutation candidate files; {len(entry['export_reference_candidates'])} export reference files")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
