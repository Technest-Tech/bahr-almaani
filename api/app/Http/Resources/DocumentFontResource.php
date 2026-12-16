<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentFontResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'family' => $this->family,
            'bold' => $this->bold,
            'italic' => $this->italic,
            'has_arabic' => $this->has_arabic,
            'original_name' => $this->original_name,
            'status' => $this->status,
            'uploaded_by' => $this->uploader?->name,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
