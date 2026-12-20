#!/usr/bin/env bash
set -euo pipefail

root="$(git rev-parse --show-toplevel)"
commerce="$(realpath "$1")"
output="$(mkdir -p "$2" && realpath "$2")"
workspace="$(mktemp -d)"
trap 'rm -rf "$workspace"' EXIT

commerce_base="${3:?Pass the exact Commerce baseline revision}"
commerce_revision="${4:-$(git -C "$commerce" rev-parse HEAD)}"
[[ "$commerce_base" =~ ^[0-9a-f]{40}$ ]]
[[ "$commerce_revision" =~ ^[0-9a-f]{40}$ ]]
git -C "$commerce" fetch --quiet --depth 1 --no-tags origin "$commerce_base"
git -C "$commerce" diff --name-only "$commerce_base" "$commerce_revision" -- packages \
    | awk -F/ '/\/src\/.*\.php$/ { sub(/\.php$/, "", $NF); if ($NF ~ /^[A-Za-z_][A-Za-z0-9_]*$/) print $NF }' \
    | sort -u > "$output/changed-commerce-symbols.txt"
printf '%s\t%s\n' "$commerce_base" "$commerce_revision" > "$output/commerce-diff.tsv"
symbols="$(paste -sd'|' "$output/changed-commerce-symbols.txt")|ChangeMemberRoleAction|MembershipInvitationSent|ReferenceStatus|InvitationActorData|InvitationDeliveryData|unfollow|removeBookmark|cancelResponse"
retired='SeatReservationCleaner|deleteForSeat|deleteForSection'
retired_app='DeleteSeriesAction|AcceptSubjectMemberInvitation|InviteSubjectMember|TransferPersonOwnershipAction|DetachSubjectMembersAction|ChangeReferenceStatusAction|RecordFreeCheckoutMetadataAction|DeleteEventRegistrationsAction|SyncNotificationPreferenceAction|SyncPushDestinationDetailsAction|ScopedEventDeletionScope|GuardSpaceDeletionAction|App\\Features\\Events\\Actions\\Delete\\GuardEventOccurrenceDeletionAction|App\\Features\\Events\\Api\\EventDeletionScope|App\\Features\\Registration\\Api\\Enums\\OfflineAdmissionPaymentMethod|App\\Features\\Registration\\Api\\EventRegistrationDeletion|App\\Features\\Registration\\Support\\ParticipantAttendancePass'
scope=('*.php' '*.json' '*.yml' '*.yaml' '*.xml' ':(exclude)docs/**' ':(exclude)audits/**' ':(exclude)vendor/**' ':(exclude)node_modules/**' ':(exclude).agents/**' ':(exclude).github/skills/**' ':(exclude).ai/**' ':(exclude).claude/**' ':(exclude).codex/**' ':(exclude).gemini/**' ':(exclude).opencode/**' ':(exclude).workbuddy-ai/**')

printf 'repository\tcommit\ttracked_files\tmatching_lines\tretired_symbol_lines\n' > "$output/revisions.tsv"

scan() {
    local name="$1" directory="$2" revision="$3" actual status removed="$retired"
    if [[ "$name" == ilmu360 ]]; then
        removed="$removed|$retired_app"
    fi
    actual="$(git -C "$directory" rev-parse "$revision^{commit}")"
    test "$actual" = "$revision"
    git -C "$directory" grep -I -n -E -e "(^|[^[:alnum:]_])($symbols)($|[^[:alnum:]_])" "$revision" -- "${scope[@]}" > "$output/$name-callers.txt" || {
        status=$?
        test "$status" -eq 1
    }
    git -C "$directory" grep -I -n -E -e "(^|[^[:alnum:]_])($removed)($|[^[:alnum:]_])" "$revision" -- "${scope[@]}" > "$output/$name-retired.txt" || {
        status=$?
        test "$status" -eq 1
    }
    git -C "$directory" show "$revision:composer.lock" | jq -r '(.packages + .["packages-dev"])[] | select(.name | startswith("aiarmada/")) | [.name, .version, (.source.reference // .dist.reference // "")] | @tsv' > "$output/$name-dependencies.tsv"
    printf '%s\t%s\t%s\t%s\t%s\n' "$name" "$actual" \
        "$(git -C "$directory" ls-tree -r --name-only "$revision" | wc -l)" \
        "$(wc -l < "$output/$name-callers.txt")" \
        "$(wc -l < "$output/$name-retired.txt")" >> "$output/revisions.tsv"
}

scan commerce "$commerce" "$commerce_revision"
scan ilmu360 "$root" "$(git -C "$root" rev-parse HEAD)"

for name in asah duniamedia rizq promise; do
    directory="$workspace/$name"
    git init -q "$directory"
    git -C "$directory" fetch --quiet --depth 1 --no-tags "https://github.com/AIArmada/$name.git" refs/heads/main
    revision="$(git -C "$directory" rev-parse FETCH_HEAD)"
    scan "$name" "$directory" "$revision"
done

cat "$output/revisions.tsv"
failed=0
for file in "$output/"*-retired.txt; do
    if [[ -s "$file" ]]; then
        printf '\nRetired contract references: %s\n' "$(basename "$file")"
        cat "$file"
        failed=1
    fi
done
exit "$failed"
