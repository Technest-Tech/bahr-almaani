<?php

namespace App\Notifications;

use App\Models\DocumentRequest;
use App\Models\Project;
use App\Notifications\Concerns\RespectsMailPreference;
use App\Support\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "The ID you asked for is on your file now."
 *
 * To the translator who asked. Names neither the client nor who in the office
 * answered — the portal shows translators the work, never the people behind it
 * (PortalProjectResource).
 */
class RequestedDocumentArrivedNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsMailPreference;

    public function __construct(
        public Project $project,
        public DocumentRequest $documentRequest,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationPreferences::DOCUMENT_REQUESTED);
    }

    public function broadcastType(): string
    {
        return 'requested_document_arrived';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("وصل المستند المطلوب — {$this->project->code}")
            ->greeting("مرحباً {$notifiable->name}،")
            ->line($this->message())
            ->action('فتح البورتال', config('app.frontend_url').'/portal');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'requested_document_arrived',
            'project_id' => $this->project->id,
            'code' => $this->project->code,
            'message' => $this->message(),
        ];
    }

    private function message(): string
    {
        $kind = __("projects.document_kind.{$this->documentRequest->kind}");

        return "وصل المستند الذي طلبته ({$kind}) لمشروع «{$this->project->title}» — تجده في ملفات المشروع.";
    }
}
