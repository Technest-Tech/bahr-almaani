<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One "we need a document from you" ask.
 *
 * The same shape is served to the office and to the client area. Nothing here is
 * internal: the client is the intended reader of every field, and `requested_by`
 * is deliberately absent for that reason — the office speaks with one voice to a
 * client, exactly as PortalProjectResource hides staff identity from translators.
 *
 * Who asked and who was asked are added for staff only: the office needs to tell a
 * translator's ask from its own, the translator needs to know whether the client or
 * the office has it — and names reach only the office.
 */
class DocumentRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_file_id' => $this->project_file_id,
            // Which document it is about, named the way the client named it.
            'file_name' => $this->whenLoaded('file', fn () => $this->file?->original_name),
            'kind' => $this->kind,
            'kind_label' => __("projects.document_kind.{$this->kind}"),
            'status' => $this->status,
            'note' => $this->note,
            'created_at' => $this->created_at?->toIso8601String(),
            'fulfilled_at' => $this->fulfilled_at?->toIso8601String(),
            'attachments' => ProjectFileResource::collection($this->whenLoaded('attachments')),
            $this->mergeWhen($request->user() instanceof User, fn (): array => [
                'raised_by_translator' => $this->raised_by_translator,
                'addressed_to' => $this->isForClient() ? 'client' : 'office',
                'mine' => $this->requested_by === $request->user()->id,
            ]),
            $this->mergeWhen(
                $request->user() instanceof User && $request->user()->can('projects.view'),
                fn (): array => [
                    'requester_name' => $this->whenLoaded('requester', fn () => $this->requester?->name),
                    'addressee_name' => $this->whenLoaded('addressee', fn () => $this->addressee?->name),
                ],
            ),
        ];
    }
}
