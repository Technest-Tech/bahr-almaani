<?php

namespace App\Notifications;

use App\Models\Project;
use App\Models\ProjectNote;
use App\Notifications\Concerns\RespectsMailPreference;
use App\Support\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** The PM added a note to the file the translator is working on. */
class ProjectNoteNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsMailPreference;

    public function __construct(
        public Project $project,
        public ProjectNote $note,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationPreferences::PROJECT_NOTE);
    }

    public function broadcastType(): string
    {
        return 'project_note';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("ملاحظة جديدة من مدير المشروع — {$this->project->code}")
            ->greeting("مرحباً {$notifiable->name}،")
            ->line("أضاف مدير المشروع ملاحظة على «{$this->project->title}»:")
            ->line($this->note->body)
            ->action('فتح البورتال', config('app.frontend_url').'/portal');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'project_note',
            'project_id' => $this->project->id,
            'code' => $this->project->code,
            'message' => "ملاحظة جديدة على «{$this->project->title}»: ".Str::limit($this->note->body, 140),
        ];
    }
}
