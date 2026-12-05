#!/usr/bin/env bash
set -euo pipefail

root="$(git rev-parse --show-toplevel)"
commerce="$(realpath "$1")"
output="$(mkdir -p "$2" && realpath "$2")"
workspace="$(mktemp -d)"
trap 'rm -rf "$workspace"' EXIT

symbols='AcceptInvitationAction|InviteMemberAction|ApplyForMembershipAction|AddMemberAction|ChangeMemberRoleAction|ApproveMembershipApplicationAction|MembershipInvitationSent|TransferOwnershipAction|MembershipApplicationNotifier|InvitationActorData|InvitationDeliveryData|ReferenceStatus|TransitionReferenceStatus|SyncVenueFacilitiesAction|SyncEventLanguagesAction|TouchAffiliateAttribution|SaveRecipientPreference|RecipientPreferenceData|UpdateRecipientLocale|PushDestinationData|SyncSystemEmailDestination|CreateLandingAttribution|CreateOutboundAttribution|RecordAffiliateTouchpoint|DetachAffiliateLinkTarget|ReverseAffiliateConversion|SyncEventInvolvementsAction|SyncEventLocationsAction|GuardVenueSpaceDeletionAction|RecordEventEscalationAction|CreateEventUpdateAction|ManageSeatMapAttachment|SeatMapReservationGuard|SaveSeatMap|DeleteSeatMap|ConfigureEventAdmissionAction|OfflineAdmissionService|OfflineAdmissionParticipantInput|OfflineAdmissionPaymentState|OfflineAdmissionRecorder|DeleteRegistrationDependents|DeleteRegistrationsScopeDependents|MergeEventRegistrationMetadataAction|UpdateParticipantAttendanceAction|SyncPersonTitleAssignmentsAction|SyncPersonNamesAction|SyncPersonAffiliationsAction|GuardContributorDeletionAction|DeleteSubjectEngagementAction|ManageInteractionsAction|ResolveReferralInviteLandingAction|AcceptReferralInvite|VerifiedReferralContactReader|SavePrimaryAddress|UpdateAddressAttachmentAction|SaveAddressAction|unfollow|removeBookmark|cancelResponse'
retired='SeatReservationCleaner|deleteForSeat|deleteForSection|AcceptSubjectMemberInvitation|InviteSubjectMember|TransferPersonOwnershipAction|DetachSubjectMembersAction|ChangeReferenceStatusAction|RecordFreeCheckoutMetadataAction|DeleteEventRegistrationsAction|SyncNotificationPreferenceAction|SyncPushDestinationDetailsAction|GuardEventOccurrenceDeletionAction|ScopedEventDeletionScope|GuardSpaceDeletionAction|App\\Features\\Events\\Api\\EventDeletionScope|App\\Features\\Registration\\Api\\Enums\\OfflineAdmissionPaymentMethod|App\\Features\\Registration\\Api\\EventRegistrationDeletion|App\\Features\\Registration\\Support\\ParticipantAttendancePass'
scope=('*.php' '*.json' '*.yml' '*.yaml' '*.xml' ':(exclude)docs/**' ':(exclude)audits/**' ':(exclude)vendor/**' ':(exclude)node_modules/**' ':(exclude).agents/**' ':(exclude).github/skills/**' ':(exclude).ai/**' ':(exclude).claude/**' ':(exclude).codex/**' ':(exclude).gemini/**' ':(exclude).opencode/**' ':(exclude).workbuddy-ai/**')

printf 'repository\tcommit\ttracked_files\tmatching_lines\tretired_symbol_lines\n' > "$output/revisions.tsv"

scan() {
    local name="$1" directory="$2" revision="$3" actual status
    actual="$(git -C "$directory" rev-parse "$revision^{commit}")"
    test "$actual" = "$revision"
    git -C "$directory" grep -I -n -E -e "(^|[^[:alnum:]_])($symbols)($|[^[:alnum:]_])" "$revision" -- "${scope[@]}" > "$output/$name-callers.txt" || {
        status=$?
        test "$status" -eq 1
    }
    git -C "$directory" grep -I -n -E -e "(^|[^[:alnum:]_])($retired)($|[^[:alnum:]_])" "$revision" -- "${scope[@]}" > "$output/$name-retired.txt" || {
        status=$?
        test "$status" -eq 1
    }
    git -C "$directory" show "$revision:composer.lock" | jq -r '(.packages + .["packages-dev"])[] | select(.name | startswith("aiarmada/")) | [.name, .version, (.source.reference // .dist.reference // "")] | @tsv' > "$output/$name-dependencies.tsv"
    printf '%s\t%s\t%s\t%s\t%s\n' "$name" "$actual" \
        "$(git -C "$directory" ls-tree -r --name-only "$revision" | wc -l)" \
        "$(wc -l < "$output/$name-callers.txt")" \
        "$(wc -l < "$output/$name-retired.txt")" >> "$output/revisions.tsv"
}

scan commerce "$commerce" "$(tr -d '\r\n' < "$root/.github/commerce-revision")"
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
