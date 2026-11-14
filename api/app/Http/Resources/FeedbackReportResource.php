<?php

namespace App\Http\Resources;

use App\Models\FeedbackReport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin FeedbackReport */
class FeedbackReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'priority' => $this->priority,
            'status' => $this->status,
            'title' => $this->title,
            'description' => $this->description,
            'steps' => $this->steps,
            'expected' => $this->expected,
            'page_url' => $this->page_url,
            'context' => $this->context ?? (object) [],
            // Indexed, not by path: the disk layout is the server's business.
            'attachments' => array_map(fn (array $file, int $index) => [
                'index' => $index,
                'name' => $file['name'],
                'mime' => $file['mime'],
                'size' => $file['size'],
                'is_image' => str_starts_with($file['mime'], 'image/'),
            ], $this->attachments ?? [], array_keys($this->attachments ?? [])),
            'admin_note' => $this->admin_note,
            'reporter' => $this->whenLoaded('reporter', fn () => $this->reporter
                ? ['id' => $this->reporter->id, 'name' => $this->reporter->name]
                : null),
            'resolver' => $this->whenLoaded('resolver', fn () => $this->resolver
                ? ['id' => $this->resolver->id, 'name' => $this->resolver->name]
                : null),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
