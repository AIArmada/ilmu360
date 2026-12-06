<?php

declare(strict_types=1);

namespace App\Features\Registration\EntryPoints\Http;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use App\Features\Events\Api\RegistrationExportAccess;
use App\Features\Registration\Actions\RecordRegistrationExportAuditAction;
use App\Features\Registration\Api\RegistrationExportRecord;
use App\Features\Registration\Support\ParticipantIdentity;
use App\Platform\Models\MorphModelResolver;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Group('RegistrationExport', 'Authenticated CSV export endpoints for institution event registrations.')]
class RegistrationExportController
{
    public function __construct(private readonly RegistrationExportAccess $registrationExportAccess) {}

    /**
     * Export registrations for an event as CSV.
     * Per documentation B9d: exports require institution owner/admin role and are audit logged.
     */
    #[Endpoint(
        title: 'Export registrations as CSV',
        description: 'Streams a CSV export of event registrations when the current authenticated user is authorized to export them.',
    )]
    public function export(Request $request, Model $event): StreamedResponse|JsonResponse
    {
        $eventContext = $this->registrationExportAccess->resolve((string) $event->getKey());

        if (! $eventContext instanceof \App\Features\Events\Api\RegistrationExportContext) {
            abort(404);
        }

        if (! $eventContext->canExport) {
            return response()->json([
                'error' => [
                    'code' => 'forbidden',
                    'message' => 'You are not authorized to export registrations for this event.',
                ],
            ], 403);
        }

        /** @var class-string<Model&RegistrationExportRecord> $registrationClass */
        $registrationClass = MorphModelResolver::resolve('registration');

        $registrationsQuery = $registrationClass::query()
            ->where('event_id', $eventContext->eventId)
            ->where('status', '!=', 'cancelled')
            ->with([
                'registrant',
                'participants.contactMethods',
            ])
            ->orderBy('created_at')
            ->orderBy('id');
        $this->applyFilters($registrationsQuery, $request);

        $actor = $request->user();

        if (! $actor instanceof Model || ! $actor instanceof Authenticatable) {
            abort(401);
        }

        RecordRegistrationExportAuditAction::run(
            eventClass: $eventContext->eventClass,
            eventId: $eventContext->eventId,
            actorType: $actor::class,
            actorId: (string) $actor->getAttribute('id'),
            count: (clone $registrationsQuery)->count(),
            url: $request->url(),
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        $filename = "registrations-{$eventContext->slug}-".now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($registrationsQuery) {
            OwnerContext::withOwner(null, function () use ($registrationsQuery): void {
                $handle = fopen('php://output', 'w');

                if ($handle === false) {
                    throw new \RuntimeException('Unable to open registration export stream.');
                }

                fputcsv($handle, [
                    'Registration ID',
                    'Name',
                    'Email',
                    'Phone',
                    'Status',
                    'Registered At',
                ],
                    escape: '\\');

                foreach ($this->exportRows($registrationsQuery) as $registration) {
                    if (! $registration instanceof Model || ! $registration instanceof RegistrationExportRecord) {
                        continue;
                    }

                    fputcsv($handle, [
                        $this->safeCsvCell($registration->exportId()),
                        $this->safeCsvCell($registration->resolvedName() ?? $registration->fallbackRegistrantName()),
                        $this->safeCsvCell($registration->resolvedEmail() ?? $registration->fallbackRegistrantEmail()),
                        $this->safeCsvCell($registration->resolvedPhone()),
                        $this->safeCsvCell($registration->statusValue()),
                        $this->safeCsvCell($registration->exportRegisteredAt()?->format(DATE_ATOM)
                            ?? $registration->exportCreatedAt()?->format(DATE_ATOM)
                            ?? ''),
                    ],
                        escape: '\\');
                }

                fclose($handle);
            });
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * @param  Builder<Model&RegistrationExportRecord>  $query
     * @return \Generator<int, Model&RegistrationExportRecord>
     */
    private function exportRows(Builder $query): \Generator
    {
        $batchSize = 200;
        $lastCreatedAt = null;
        $lastId = null;

        do {
            $batch = (clone $query)
                ->whereNotNull('created_at')
                ->when($lastCreatedAt !== null, function (Builder $builder) use ($lastCreatedAt, $lastId): void {
                    $builder->where(function (Builder $boundary) use ($lastCreatedAt, $lastId): void {
                        $boundary->where('created_at', '>', $lastCreatedAt)
                            ->orWhere(fn (Builder $tie): Builder => $tie->where('created_at', $lastCreatedAt)->where('id', '>', $lastId));
                    });
                })
                ->limit($batchSize)
                ->get();

            foreach ($batch as $registration) {
                yield $registration;

                $lastCreatedAt = $registration->getRawOriginal('created_at');
                $lastId = $registration->getKey();
            }
        } while ($batch->count() === $batchSize);

        yield from (clone $query)
            ->whereNull('created_at')
            ->reorder()
            ->lazyById($batchSize);
    }

    private function safeCsvCell(?string $value): string
    {
        $value ??= '';

        return preg_match('/^\s*[=+\-@]/', $value) === 1
            ? "'{$value}"
            : $value;
    }

    /**
     * @param  Builder<Model&RegistrationExportRecord>  $query
     */
    private function applyFilters(Builder $query, Request $request): void
    {
        $request->validate(['q' => ['nullable', 'string', 'max:255']]);
        $term = trim((string) $request->input('q', ''));

        if ($term !== '') {
            $normalizedIdentity = ParticipantIdentity::normalize($term);
            $identityHash = $normalizedIdentity === '' ? null : ParticipantIdentity::lookupHash($normalizedIdentity);

            $query->where(function (Builder $searchQuery) use ($identityHash, $term): void {
                $this->whereEscapedLike($searchQuery, 'registration_no', $term);
                $this->whereEscapedLike($searchQuery, 'external_order_id', $term, 'or');
                $searchQuery->orWhereHas('participants', function (Builder $participantQuery) use ($identityHash, $term): void {
                    $this->whereEscapedLike($participantQuery, 'name', $term);
                    if ($identityHash !== null) {
                        $participantQuery->orWhere('metadata->event_checkout->identity_document->lookup_hash', $identityHash);
                    }

                    $participantQuery->orWhereHas('contactMethods', function (Builder $contactQuery) use ($term): Builder {
                        $this->whereEscapedLike($contactQuery, 'value', $term);
                        $this->whereEscapedLike($contactQuery, 'normalized_value', $term, 'or');

                        return $contactQuery;
                    });
                });
            });
        }

        $statuses = $this->inputValues($request->input('status'));
        $allowedStatuses = [
            'pending', 'confirmed', 'checked_in', 'no_show', 'completed',
            'cancelled', 'rejected', 'waitlisted', 'refund_pending', 'refunded', 'expired',
        ];
        $statuses = array_values(array_intersect($statuses, $allowedStatuses));

        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        $paymentStatuses = array_values(array_intersect(
            $this->inputValues($request->input('payment')),
            ['pending', 'paid', 'complimentary', 'refunded'],
        ));

        if ($paymentStatuses !== []) {
            $query->whereIn('payment_status', $paymentStatuses);
        }

        $occurrenceId = $this->uuidInputValue($request, 'occurrence');
        if ($occurrenceId !== null) {
            $query->where('event_occurrence_id', $occurrenceId);
        }

        $sessionId = $this->uuidInputValue($request, 'session');
        if ($sessionId !== null) {
            $query->where('event_session_id', $sessionId);
        }

        $ticketTypeId = $this->uuidInputValue($request, 'ticket');
        if ($ticketTypeId !== null) {
            $query->whereHas('items', fn (Builder $itemQuery): Builder => $itemQuery->where('ticket_type_id', $ticketTypeId));
        }

        $attendance = $this->singleInputValue($request->input('attendance'));

        if ($attendance === 'attended') {
            $query->where(function (Builder $attendanceQuery): void {
                $attendanceQuery
                    ->whereHas('attendances', fn (Builder $query): Builder => $this->attendedAttendanceQuery($query))
                    ->orWhereHas('participants', fn (Builder $participantQuery): Builder => $participantQuery
                        ->whereHas('attendances', fn (Builder $query): Builder => $this->attendedAttendanceQuery($query)));
            });
        } elseif ($attendance === 'did_not_attend') {
            $query->where(function (Builder $attendanceQuery): void {
                $attendanceQuery
                    ->whereHas('attendances', fn (Builder $query): Builder => $this->didNotAttendQuery($query))
                    ->orWhereHas('participants', fn (Builder $participantQuery): Builder => $participantQuery
                        ->whereHas('attendances', fn (Builder $query): Builder => $this->didNotAttendQuery($query)));
            });
        } elseif ($attendance === 'not_recorded') {
            $query
                ->whereDoesntHave('attendances', fn (Builder $query): Builder => $this->activeAttendanceQuery($query))
                ->whereDoesntHave('participants', fn (Builder $participantQuery): Builder => $participantQuery
                    ->whereHas('attendances', fn (Builder $query): Builder => $this->activeAttendanceQuery($query)));
        }

        $agreement = $this->singleInputValue($request->input('agreement'));

        if ($agreement === 'accepted') {
            $query->whereHas('participants', fn (Builder $participantQuery): Builder => $participantQuery
                ->whereNotNull('metadata->event_checkout->agreement->accepted_at')
                ->where('metadata->event_checkout->agreement->accepted_at', '!=', ''));
        } elseif ($agreement === 'missing') {
            $query->whereDoesntHave('participants', fn (Builder $participantQuery): Builder => $participantQuery
                ->whereNotNull('metadata->event_checkout->agreement->accepted_at')
                ->where('metadata->event_checkout->agreement->accepted_at', '!=', ''));
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function activeAttendanceQuery(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function attendedAttendanceQuery(Builder $query): Builder
    {
        return $this->activeAttendanceQuery($query)->where(function (Builder $statusQuery): void {
            $statusQuery
                ->where('attendance_type', ParticipantAttendanceStatus::Attended->value)
                ->orWhere(function (Builder $checkInQuery): void {
                    $checkInQuery
                        ->whereNotNull('checked_in_at')
                        ->where(function (Builder $typeQuery): void {
                            $typeQuery
                                ->whereNull('attendance_type')
                                ->orWhere('attendance_type', '!=', ParticipantAttendanceStatus::DidNotAttend->value);
                        });
                });
        });
    }

    /**
     * Search a user-provided term literally while retaining a contains match.
     * `%` and `_` are data here, not operators for the export filter.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function whereEscapedLike(Builder $query, string $column, string $term, string $boolean = 'and'): Builder
    {
        $escapedTerm = str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            $term,
        );
        $wrappedColumn = match ($column) {
            'registration_no' => '"registration_no"',
            'external_order_id' => '"external_order_id"',
            'name' => '"name"',
            'value' => '"value"',
            'normalized_value' => '"normalized_value"',
            default => throw new \InvalidArgumentException('Unsupported registration export search column.'),
        };

        return $query->whereRaw(
            "CAST({$wrappedColumn} AS TEXT) LIKE ? ESCAPE ?",
            ['%'.$escapedTerm.'%', '\\'],
            $boolean,
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function didNotAttendQuery(Builder $query): Builder
    {
        return $this->activeAttendanceQuery($query)->where('attendance_type', 'did_not_attend');
    }

    /** @return list<string> */
    private function inputValues(mixed $value): array
    {
        $values = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(
            static fn (mixed $item): ?string => is_scalar($item) && trim((string) $item) !== '' ? trim((string) $item) : null,
            $values,
        )));
    }

    private function uuidInputValue(Request $request, string $field): ?string
    {
        $value = $request->input($field);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || ! Str::isUuid($value)) {
            throw ValidationException::withMessages([$field => ['The filter must be a valid UUID.']]);
        }

        return $value;
    }

    private function singleInputValue(mixed $value): ?string
    {
        $values = $this->inputValues($value);

        return $values[0] ?? null;
    }
}
