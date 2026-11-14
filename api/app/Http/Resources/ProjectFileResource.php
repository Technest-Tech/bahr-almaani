<?php

namespace App\Http\Resources;

use App\Models\ProjectFile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProjectFile */
class ProjectFileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            // Set on supporting documents that belong to one file rather than to
            // the project — the ID card attached to a particular certificate.
            'parent_file_id' => $this->parent_file_id,
            'document_request_id' => $this->document_request_id,
            // Set on a supporting document the office rejected: still on the record,
            // no longer the answer, and never shown to the translator.
            'superseded_at' => $this->superseded_at?->toIso8601String(),
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'word_count' => $this->word_count,
            'page_count' => $this->page_count,
            'char_count' => $this->char_count,
            'count_status' => $this->count_status,
            'count_source' => $this->count_source,
            'version' => $this->version,
            // Deliverables only: where each seal goes on this document, keyed by stamp
            // id. A seal with no entry sits at its template's own position, and the
            // approval dialog shows that rather than an empty box.
            //
            // Cast to an object, or the keys are lost: JsonResource re-indexes any
            // nested array whose keys are all numeric (removeMissingValues), so
            // {"15": …} went out as [ … ] and the PM's dialog looked up seal 15 in a
            // one-item list. Every translator's position was invisible to the PM from
            // the multi-seal change (2026-09-19) until 2026-10-29.
            'stamp_placements' => $this->stamp_placements ? (object) $this->stamp_placements : null,
            // Deliverables only: what THIS document carries — {letterhead_id,
            // letterhead_pages, stamp_ids} (App\Support\FileCertification). Null means
            // the project's letterhead and seals. String keys and a list inside, so it
            // survives JsonResource's re-indexing untouched.
            'certification' => $this->certification,
            'uploaded_by' => $this->whenLoaded('uploader', fn () => $this->uploader ? [
                'id' => $this->uploader->id,
                'name' => $this->uploader->name,
            ] : null),
            // Exactly one of the two is ever set; a file with this one filled came
            // from the client's own area, not from a member of staff.
            'uploaded_by_client' => $this->whenLoaded('clientUploader', fn () => $this->clientUploader ? [
                'id' => $this->clientUploader->id,
                'name' => $this->clientUploader->name,
            ] : null),
            'attachments' => ProjectFileResource::collection($this->whenLoaded('attachments')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
