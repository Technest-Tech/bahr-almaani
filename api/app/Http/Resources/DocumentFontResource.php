<?php

namespace App\Http\Resources;

use App\Support\DocxTypography;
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
            // Updates a font the list already had, so no new name will appear in it.
            'replaces_installed' => in_array($this->family, DocxTypography::FONTS, true),
            'uploaded_by' => $this->uploader?->name,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
