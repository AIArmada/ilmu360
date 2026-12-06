<?php

namespace App\Features\Reports\Notifications;

use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Models\Report;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReportResolvedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private readonly string $reportId;

    private readonly string $entityType;

    private readonly string $entityId;

    private readonly string $status;

    private readonly string $category;

    private readonly ?string $resolutionNote;

    public function __construct(Report $report)
    {
        $this->reportId = (string) $report->getKey();
        $this->entityType = (string) $report->reportable_type;
        $this->entityId = (string) $report->reportable_id;
        $this->status = $report->status->value;
        $this->report_type = (string) $report->report_type;
        $this->resolutionNote = $report->resolution;
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @return array<string, string>
     */
    public function viaQueues(): array
    {
        return [
            'mail' => 'notifications-mail',
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $status = $this->status === 'resolved' ? 'resolved' : 'dismissed';
        $message = (new MailMessage)
            ->subject(__('notifications.reports.resolved.subject_'.$status))
            ->greeting($this->greeting($notifiable))
            ->line(__('notifications.reports.resolved.intro', [
                'entity' => strtolower($this->entityLabel()),
            ]))
            ->line(__('notifications.reports.resolved.status', [
                'status' => __('notifications.reports.resolved.statuses.'.$status),
            ]));

        if (is_string($this->resolutionNote) && trim($this->resolutionNote) !== '') {
            $message->line(__('notifications.reports.resolved.note', [
                'note' => $this->resolutionNote,
            ]));
        }

        $actionUrl = $this->actionUrl();

        if ($actionUrl !== null) {
            $message->action(__('notifications.reports.resolved.action'), $actionUrl);
        }

        return $message->line(__('notifications.reports.resolved.footer', [
            'app' => config('app.name'),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'report_id' => $this->reportId,
            'entity_type' => $this->entityType,
            'entity_id' => $this->entityId,
            'status' => $this->status,
            'category' => $this->report_type,
            'action_url' => $this->actionUrl(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->toArray($notifiable);
    }

    public function databaseType(object $notifiable): string
    {
        return 'report_resolved';
    }

    protected function greeting(object $notifiable): string
    {
        $name = isset($notifiable->name) && is_string($notifiable->name) && $notifiable->name !== ''
            ? $notifiable->name
            : __('notifications.mail.generic_recipient');

        return __('notifications.mail.greeting', ['name' => $name]);
    }

    protected function entityLabel(): string
    {
        return match ($this->entityType) {
            'event' => __('Event'),
            'institution' => __('Institution'),
            'person' => __('Speaker'),
            'reference' => __('Reference'),
            default => __('Item'),
        };
    }

    protected function actionUrl(): ?string
    {
        return app(ReportSubjectResolver::class)->find(
            $this->entityType,
            $this->entityId,
        )?->publicUrl;
    }
}
