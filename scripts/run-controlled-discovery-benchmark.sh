#!/usr/bin/env bash
# Repeatable controlled-runner comparison: same fixture, pinned comparator,
# strict existing budgets, explicit recorded hardware/runtime, >=3 complete
# repetitions. Hosted GitHub runners must remain unverified and are rejected.
set -euo pipefail

cd "${GITHUB_WORKSPACE:?GITHUB_WORKSPACE is required}"
root="$GITHUB_WORKSPACE"
output="$RUNNER_TEMP/discovery"
repetitions="${DISCOVERY_REPETITIONS:?DISCOVERY_REPETITIONS is required}"
runner_class="${DISCOVERY_RUNNER_CLASS:?DISCOVERY_RUNNER_CLASS is required}"
tier="${TIER:?TIER is required}"
test "$GITHUB_ACTIONS" = true
test "$APP_ENV" = testing
test "$DB_DATABASE" = ilmu360_discovery_benchmark
test -f "$output/fixture.json"
test -f "$output/environment.json"
if [[ "${RUNNER_ENVIRONMENT:-}" == github-hosted ]]; then
    printf 'Hosted GitHub runners cannot emit controlled-hardware certification.\n' >&2
    exit 1
fi
case "$runner_class" in
    controlled_local|controlled_self_hosted) ;;
    *) printf 'Unknown controlled runner class: %s\n' "$runner_class" >&2; exit 1 ;;
esac
if [[ "$runner_class" == controlled_self_hosted && "${RUNNER_ENVIRONMENT:-}" != self-hosted ]]; then
    printf 'controlled_self_hosted requires a self-hosted GitHub Actions runner.\n' >&2
    exit 1
fi
[[ "$repetitions" =~ ^[0-9]+$ ]] || { printf 'Repetitions must be an integer.\n' >&2; exit 1; }
(( repetitions >= 3 )) || { printf 'Controlled certification requires at least 3 repetitions.\n' >&2; exit 1; }
case "$tier" in
    baseline|growth) ;;
    *) printf 'Controlled certification requires baseline or growth tier.\n' >&2; exit 1 ;;
esac
baseline_revision="${BASELINE_REVISION:?BASELINE_REVISION is required}"
candidate_revision="$(git -C "$root" rev-parse HEAD)"
pinned_revision="$(cat "$root/.github/discovery-normalized-revision")"
[[ "$baseline_revision" == "$pinned_revision" ]] || { printf 'Controlled comparator must use the exact pinned normalized revision.\n' >&2; exit 1; }
[[ "$candidate_revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Invalid candidate revision.\n' >&2; exit 1; }

mkdir -p "$output/repetitions"
for i in $(seq 1 "$repetitions"); do
    repetition_temp="$RUNNER_TEMP/discovery-controlled-repetition-$i"
    rm -rf "$repetition_temp"
    mkdir -p "$repetition_temp/discovery"
    cp "$output/fixture.json" "$repetition_temp/discovery/fixture.json"
    cp "$output/dependency-provenance.json" "$repetition_temp/discovery/dependency-provenance.json"
    printf 'Controlled repetition %s/%s (%s)\n' "$i" "$repetitions" "$tier"
    if ! RUNNER_TEMP="$repetition_temp" DISCOVERY_PROFILE_ONLY=false DISCOVERY_DIAGNOSTICS=false DISCOVERY_CONTROLLED_CERTIFICATION=false \
        bash "$root/scripts/compare-public-discovery.sh"; then
        printf 'Controlled repetition %s collection failed.\n' "$i" >&2
        exit 1
    fi
    if ! BASELINE_REVISION="$baseline_revision" DISCOVERY_CANDIDATE_REVISION="$candidate_revision" \
        DISCOVERY_CONTROLLED_CERTIFICATION=false DISCOVERY_DIAGNOSTICS=false \
        python3 "$root/scripts/summarize-discovery-benchmark.py" "$repetition_temp/discovery" > "$repetition_temp/summarize.log" 2>&1; then
        printf 'Controlled repetition %s summary failed.\n' "$i" >&2
        tail -n 80 "$repetition_temp/summarize.log" >&2 || true
        exit 1
    fi
    mkdir -p "$output/repetitions/$i"
    cp -a "$repetition_temp/discovery/." "$output/repetitions/$i/"
    rm -rf "$repetition_temp"
done

cp -a "$output/repetitions/$repetitions/." "$output/"
python3 "$root/scripts/prepare-controlled-discovery-evidence.py" \
    --output-dir "$output" \
    --repetitions "$repetitions" \
    --runner-class "$runner_class" \
    --environment "$output/environment.json" \
    --baseline-revision "$baseline_revision" \
    --candidate-revision "$candidate_revision" \
    --tier "$tier"
