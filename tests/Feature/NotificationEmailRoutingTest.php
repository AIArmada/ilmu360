<?php

use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\AccountNotificationPreferences;
use App\Features\Events\Models\Event;
use App\Features\Events\Notifications\EventEscalationNotification;
use App\Features\Events\Notifications\EventSubmittedNotification;
use App\Features\Feedback\Models\AppFeedback;
use App\Features\Feedback\Models\AppFeedbackMessage;
use App\Features\Feedback\Notifications\AppFeedbackRepliedNotification;
use App\Features\Identity\Notifications\ResetPasswordNotification;
use App\Features\Identity\Notifications\VerifyEmailNotification;
use App\Features\Identity\Notifications\WelcomeNotification;
use App\Features\Membership\Notifications\MemberInvitationNotification;
use App\Features\Reports\Models\Report;
use App\Features\Reports\Notifications\ReportResolvedNotification;
use App\Models\User;

it('routes mail notifications through the user email address and tracks destination verification', function () {
    $user = User::factory()->create([
        'email' => 'routing@example.test',
        'email_verified_at' => null,
    ]);

    app(AccountNotificationPreferences::class)->syncSystemEmailDestination((string) $user->getKey());

    expect($user->routeNotificationForMail(new WelcomeNotification))->toBe('routing@example.test')
        ->and(CommunicationDestination::query()
            ->where('recipient_type', $user->getMorphClass())
            ->where('recipient_id', $user->getKey())
            ->where('channel', 'email')
            ->value('status'))->toBe('inactive');

    $user->forceFill(['email_verified_at' => now()])->save();
    app(AccountNotificationPreferences::class)->syncSystemEmailDestination((string) ($user->fresh() ?? $user)->getKey());

    expect(($user->fresh() ?? $user)->routeNotificationForMail(new WelcomeNotification))->toBe('routing@example.test')
        ->and(CommunicationDestination::query()
            ->where('recipient_type', ($user->fresh() ?? $user)->getMorphClass())
            ->where('recipient_id', ($user->fresh() ?? $user)->getKey())
            ->where('channel', 'email')
            ->value('status'))->toBe('active');
});

it('keeps the mail-capable notifications on the notifications-mail queue', function () {
    $event = Event::factory()->create();
    $report = Report::factory()->create([
        'reportable_type' => 'event',
        'reportable_id' => $event->id,
        'status' => 'resolved',
    ]);

    $feedback = AppFeedback::factory()->create();
    $message = AppFeedbackMessage::factory()->create([
        'feedback_id' => $feedback->getKey(),
        'author_role' => 'maintainer',
        'visibility' => 'reporter',
    ]);

    expect((new WelcomeNotification)->viaQueues()['mail'])->toBe('notifications-mail')
        ->and((new VerifyEmailNotification)->viaQueues()['mail'])->toBe('notifications-mail')
        ->and(new ResetPasswordNotification('token')->viaQueues()['mail'])->toBe('notifications-mail')
        ->and(new MemberInvitationNotification('Aisyah', 'Institution', 'Masjid Al-Falah', 'Admin', 'invitee@example.test', 'https://example.test/invite')->viaQueues()['mail'])->toBe('notifications-mail')
        ->and(new EventSubmittedNotification($event)->viaQueues()['mail'])->toBe('notifications-mail')
        ->and(new EventEscalationNotification($event, 'priority')->viaQueues()['mail'])->toBe('notifications-mail')
        ->and(new ReportResolvedNotification($report)->viaQueues()['mail'])->toBe('notifications-mail')
        ->and(new AppFeedbackRepliedNotification($feedback, $message)->viaQueues()['mail'])->toBe('notifications-mail');
});

it('renders report resolved emails with localized copy and an action url', function () {
    $user = User::factory()->create([
        'name' => 'Nadia',
    ]);
    $event = Event::factory()->create([
        'title' => 'Majlis Tafsir Perdana',
        'status' => 'approved',
    ]);
    $report = Report::factory()->create([
        'reporter_id' => $user->id,
        'reportable_type' => 'event',
        'reportable_id' => $event->id,
        'status' => 'resolved',
        'resolution' => 'The event listing has been corrected.',
    ])->fresh('reportable');

    $mail = new ReportResolvedNotification($report)->toMail($user);

    expect($mail->subject)->toBe(__('notifications.reports.resolved.subject_resolved'))
        ->and($mail->actionText)->toBe(__('notifications.reports.resolved.action'))
        ->and($mail->actionUrl)->toBe(route('events.show', $event));
});

it('preserves the original report resolution when a queued notification is restored after reopening', function (): void {
    $user = User::factory()->create();
    $report = Report::factory()->create([
        'reporter_id' => $user->getKey(),
        'status' => ReportStatus::Resolved,
        'resolution' => 'Original resolution.',
    ]);

    $payload = serialize(new ReportResolvedNotification($report));
    $report->forceFill([
        'status' => ReportStatus::Open,
        'resolution' => null,
    ])->saveQuietly();

    $notification = unserialize($payload);

    expect($notification)->toBeInstanceOf(ReportResolvedNotification::class)
        ->and($notification->toArray($user)['status'])->toBe(ReportStatus::Resolved->value)
        ->and($notification->toMail($user)->subject)->toBe(__('notifications.reports.resolved.subject_resolved'))
        ->and(implode("\n", $notification->toMail($user)->introLines))->toContain('Original resolution.');
});
