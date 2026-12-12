<?php

namespace App\Http\Resources;

use App\Models\ProjectNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProjectNote */
class ProjectNoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'body' => $this->body,
            'author_name' => $this->whenLoaded('author', fn () => $this->author?->name),
            // Who it went to — the office's view; a translator only ever sees their own.
            'translator_name' => $this->whenLoaded('assignment', fn () => $this->assignment?->translator?->name),
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
