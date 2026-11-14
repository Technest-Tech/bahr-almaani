<?php

namespace App\Notifications;

use App\Models\DocumentRequest;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Concerns\RespectsMailPreference;
use App\Support\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "The translator needs the holder's ID for this file."
 *
 * To the member of staff who uploaded the file — they are the one who knows where
 * it came from. Also to the PM who owns the project when the ask went to the client
 * instead, so the office is never the last to know what its client was asked for.
 * The translator's note is the message; it is what they wrote it for.
 */
class TranslatorRequestedDocumentNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsMailPreference;

    public function __construct(
        public Project $project,
        public DocumentRequest $documentRequest,
        public User $translator,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationPreferences::DOCUMENT_REQUESTED);
    }

    public function broadcastType(): string
    {
        return 'document_requested_by_translator';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("المترجم يطلب مستنداً — {$this->project->code}")
            ->greeting("مرحباً {$notifiable->name}،")
            ->line($this->message());

        if ($this->documentRequest->note) {
            $mail->line("ملاحظة المترجم: {$this->documentRequest->note}");
        }

        return $mail->action('فتح المشروع', config('app.frontend_url')."/projects/{$this->project->id}");
    }

    public function toArray(object $notifiable): array
    {
        $message = $this->message();

        if ($this->documentRequest->note) {
            $message .= " — {$this->documentRequest->note}";
        }

        return [
            'type' => 'document_requested_by_translator',
            'project_id' => $this->project->id,
            'code' => $this->project->code,
            'message' => $message,
        ];
    }

    private function message(): string
    {
        $kind = __("projects.document_kind.{$this->documentRequest->kind}");
        $file = $this->documentRequest->file?->original_name;
        $about = $file ? " لملف «{$file}»" : '';

        if ($this->documentRequest->isForClient()) {
            return "طلب المترجم «{$this->translator->name}» من العميل {$kind}{$about} في مشروع «{$this->project->title}».";
        }

        return "يطلب المترجم «{$this->translator->name}» {$kind}{$about} في مشروع «{$this->project->title}».";
    }
}
