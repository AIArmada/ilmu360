<?php

declare(strict_types=1);

namespace App\Features\Registration\EntryPoints\Livewire\Pages\Dashboard\Events;

use AIArmada\Events\Contracts\EventRefundEligibility;
use AIArmada\Orders\Enums\PaymentStatus as OrderPaymentStatus;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use App\Features\Events\Models\Event;
use App\Features\Registration\Api\AdmissionRefunds;
use App\Features\Registration\Models\Registration;
use App\Features\Registration\Queries\RefundExternalOrderId;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app')]
#[Title('Event refunds')]
final class Refunds extends Component
{
    #[Locked]
    public Event $event;

    #[Locked]
    public string $eventId = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public string $selectedRegistrationId = '';

    public string $reason = '';

    public bool $processing = false;

    public ?string $successMessage = null;

    public function mount(Event $event): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);
        abort_unless($user->can('manageAdmissions', $event), 403);
        abort_unless(app(EventRefundEligibility::class)->refundsEnabled((string) $event->getKey()), 404);

        $this->event = $event;
        $this->eventId = (string) $event->getKey();
    }

    public function updatedSearch(): void
    {
        $this->successMessage = null;
    }

    public function selectRegistration(string $registrationId): void
    {
        $this->authorizeRefundAccess();

        if (! Str::isUuid($registrationId)) {
            $this->addError('registration', __('This admission is no longer available for refund.'));

            return;
        }

        $registration = $this->registrationQuery()
            ->whereKey($registrationId)
            ->first();

        if (! $registration instanceof Registration) {
            $this->addError('registration', __('This admission is no longer available for refund.'));

            return;
        }

        $this->selectedRegistrationId = (string) $registration->getKey();
        $this->reason = '';
        $this->successMessage = null;
        $this->resetErrorBag();
    }

    public function clearSelection(): void
    {
        $this->selectedRegistrationId = '';
        $this->reason = '';
        $this->successMessage = null;
        $this->resetErrorBag();
    }

    public function submit(AdmissionRefunds $refunds): void
    {
        if ($this->processing) {
            return;
        }

        $actor = $this->currentUserOrAbort();
        $event = $this->selectedEvent()->fresh();
        abort_unless($event instanceof Event, 404);
        abort_unless($actor->can('manageAdmissions', $event), 403);
        abort_unless(app(EventRefundEligibility::class)->refundsEnabled((string) $event->getKey()), 404);

        $this->validate([
            'selectedRegistrationId' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'selectedRegistrationId.required' => __('Select an admission first.'),
            'reason.required' => __('An organizer refund requires a reason.'),
        ]);

        $registration = $this->registrationQuery()->whereKey($this->selectedRegistrationId)->firstOrFail();
        $this->processing = true;

        try {
            $result = $refunds->process(
                eventId: (string) $event->getKey(),
                registrationId: (string) $registration->getKey(),
                actorId: (string) $actor->getKey(),
                organizerOverride: true,
                reason: $this->reason,
            );

            $message = $result['is_pending']
                ? __('Refund started and is waiting for provider confirmation.')
                : __('Refund completed and the admission is no longer valid.');
            $this->clearSelection();
            $this->successMessage = $message;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (InvalidArgumentException $exception) {
            $message = match ($exception->getMessage()) {
                'Invalid refund actor identifier.', 'Invalid admission refund identifier.' => __('This admission is no longer available for refund.'),
                'The selected registration does not belong to the selected event.' => __('The selected registration does not belong to the selected event.'),
                'This admission is not eligible for an organizer refund.' => __('This admission is not eligible for an organizer refund.'),
                'This order has no completed payment to refund.' => __('This order has no completed payment to refund.'),
                'An organizer refund requires a reason.' => __('An organizer refund requires a reason.'),
                default => null,
            };

            if ($message === null) {
                report($exception);
            }

            $this->addError('refund', $message ?? __('We could not process this refund. Please try again.'));
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('refund', __('We could not process this refund. Please try again.'));
        } finally {
            $this->processing = false;
        }
    }

    /** @return Collection<int, Registration> */
    #[Computed]
    public function registrationRows(): Collection
    {
        return $this->registrationQuery()
            ->with(['participants.contactMethods', 'occurrence', 'session'])
            ->orderByDesc('registered_at')
            ->limit(100)
            ->get();
    }

    public function selectedRegistration(): ?Registration
    {
        if (! Str::isUuid($this->selectedRegistrationId)) {
            return null;
        }

        $registration = $this->registrationQuery()
            ->with(['participants.contactMethods', 'occurrence', 'session'])
            ->whereKey($this->selectedRegistrationId)
            ->first();

        return $registration instanceof Registration ? $registration : null;
    }

    public function formatMoney(Registration $registration): string
    {
        return number_format(((int) ($registration->total_amount ?? 0)) / 100, 2)
            .' '.mb_strtoupper((string) ($registration->currency ?: config('events.defaults.currency', 'MYR')));
    }

    public function render(): View
    {
        $this->authorizeRefundAccess();

        return view('livewire.pages.dashboard.events.refunds', [
            'event' => $this->selectedEvent(),
            'registrations' => $this->registrationRows(),
            'selectedRegistration' => $this->selectedRegistration(),
        ]);
    }

    /** @return Builder<Registration> */
    private function registrationQuery(): Builder
    {
        $this->authorizeRefundAccess();

        $query = Registration::query()
            ->where('event_id', $this->eventId)
            ->where('external_order_type', Order::class)
            ->whereIn('status', ['confirmed', 'completed', 'checked_in', 'no_show'])
            ->where('total_amount', '>', 0);

        // Offline admissions are reconciled outside the online payment
        // provider flow. Do not present them as refundable here: creating an
        // online refund record for cash or bank-transfer money would claim a
        // provider-side refund that never happened.
        $paymentTable = (new OrderPayment)->getTable();
        $externalOrderId = new RefundExternalOrderId($query->getModel()->getTable());

        $query->whereExists(function (QueryBuilder $paymentQuery) use ($paymentTable, $externalOrderId): void {
            $paymentQuery
                ->selectRaw('1')
                ->from($paymentTable, 'refund_payments')
                ->where('refund_payments.order_id', '=', $externalOrderId)
                ->where('refund_payments.status', OrderPaymentStatus::Completed->value)
                ->whereNotLike('refund_payments.gateway', 'offline\\_%');
        });

        $term = trim($this->search);

        if ($term === '') {
            return $query;
        }

        $like = '%'.addcslashes($term, '\\%_').'%';

        return $query->where(function (Builder $searchQuery) use ($like): void {
            $searchQuery
                ->whereLike('registration_no', $like)
                ->orWhereHas('participants', function (Builder $participantQuery) use ($like): void {
                    $participantQuery
                        ->whereLike('name', $like)
                        ->orWhereHas('contactMethods', fn (Builder $contactQuery): Builder => $contactQuery
                            ->whereLike('value', $like)
                            ->orWhereLike('normalized_value', $like));
                });
        });
    }

    private function authorizeRefundAccess(): void
    {
        $event = $this->selectedEvent()->fresh();
        abort_unless($event instanceof Event, 404);
        abort_unless($this->currentUserOrAbort()->can('manageAdmissions', $event), 403);
        abort_unless(app(EventRefundEligibility::class)->refundsEnabled((string) $event->getKey()), 404);
    }

    private function selectedEvent(): Event
    {
        abort_unless((string) $this->event->getKey() === $this->eventId, 404);

        return $this->event;
    }

    private function currentUserOrAbort(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
