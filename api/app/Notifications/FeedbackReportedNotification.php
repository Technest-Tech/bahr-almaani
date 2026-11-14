<?php

namespace App\Notifications;

use App\Models\FeedbackReport;
use App\Models\User;
use App\Notifications\Concerns\RespectsMailPreference;
use App\Support\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to whoever triages feedback when a member of the team reports something. */
class FeedbackReportedNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsMailPreference;

    private const TYPE_LABELS = [
        FeedbackReport::TYPE_BUG => 'مشكلة',
        FeedbackReport::TYPE_FEATURE => 'ميزة مقترحة',
        FeedbackReport::TYPE_IMPROVEMENT => 'تحسين',
        FeedbackReport::TYPE_QUESTION => 'استفسار',
    ];

    public function __construct(public FeedbackReport $report, public User $reporter) {}

    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationPreferences::FEEDBACK);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->label()} جديد — #{$this->report->id}")
            ->greeting("مرحباً {$notifiable->name}،")
            ->line($this->message())
            ->action('فتح البلاغ', config('app.frontend_url')."/feedback?open={$this->report->id}");
    }

    public function broadcastType(): string
    {
        return 'feedback_reported';
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'feedback_reported',
            'feedback_report_id' => $this->report->id,
            'message' => $this->message(),
        ];
    }

    private function label(): string
    {
        return self::TYPE_LABELS[$this->report->type] ?? 'بلاغ';
    }

    private function message(): string
    {
        return "{$this->label()} من {$this->reporter->name}: {$this->report->title}";
    }
}
