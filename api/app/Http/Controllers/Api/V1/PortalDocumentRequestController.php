<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentRequestResource;
use App\Models\DocumentRequest;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use App\Notifications\DocumentRequestedNotification;
use App\Notifications\TranslatorRequestedDocumentNotification;
use App\Services\PortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/**
 * The translator asking for a document the file cannot be translated without.
 *
 * Asked for 2026-10-11: the translator is the one who finds the name they cannot
 * spell, so the ask starts in the portal and goes to whoever uploaded the file —
 * the client when they sent it from their own area, otherwise the member of staff
 * who did. Everything after that is the office's existing loop: the same row, the
 * same answer paths, and the answer lands in the translator's file list because
 * every current reference file on the project they hold already does.
 */
class PortalDocumentRequestController extends Controller
{
    public function __construct(
        private readonly PortalService $portal,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $translator = $request->user();
        $project = $this->heldProject($translator);

        $validated = $request->validate([
            'project_file_id' => [
                'nullable',
                Rule::exists('project_files', 'id')
                    ->where('project_id', $project->id)
                    ->where('category', ProjectFile::CATEGORY_SOURCE)
                    ->whereNull('superseded_at'),
            ],
            'kind' => ['required', Rule::in(DocumentRequest::KINDS)],
            // Required here, unlike the office's form: the person receiving it did
            // not open the file and cannot guess what is wrong with it.
            'note' => ['required', 'string', 'max:1000'],
        ]);

        // Project-wide, whoever asked: if the office already asked the client for
        // this ID, a second ask would only reach the same person twice.
        $existing = $project->documentRequests()
            ->pending()
            ->where('kind', $validated['kind'])
            ->where('project_file_id', $validated['project_file_id'] ?? null)
            ->exists();

        abort_if($existing, 422, __('projects.document_request_duplicate'));

        $file = isset($validated['project_file_id'])
            ? $project->files()->find($validated['project_file_id'])
            : null;

        $addressee = $this->addresseeFor($project, $file);

        $documentRequest = $project->documentRequests()->create([
            ...$validated,
            'requested_by' => $translator->id,
            'addressed_to_user_id' => $addressee?->id,
            'raised_by_translator' => true,
        ]);

        $documentRequest->load('file:id,original_name');

        if ($addressee === null) {
            // The client's upload box appears in their area from the row alone; the
            // mail is the nudge, skipped for a client with no address.
            if ($project->client?->email) {
                $project->client->notify(new DocumentRequestedNotification($project, $documentRequest));
            }
        }

        Notification::send(
            $this->officeRecipients($project, $addressee),
            new TranslatorRequestedDocumentNotification($project, $documentRequest, $translator),
        );

        return DocumentRequestResource::make($documentRequest->load('attachments'))
            ->response()
            ->setStatusCode(201);
    }

    /** Withdraw an ask — the translator found what they needed after all. */
    public function cancel(Request $request, DocumentRequest $documentRequest): JsonResponse
    {
        abort_unless(
            $documentRequest->raised_by_translator && $documentRequest->requested_by === $request->user()->id,
            404,
        );
        abort_unless($documentRequest->isPending(), 422, __('projects.document_request_closed'));

        $documentRequest->forceFill([
            'status' => DocumentRequest::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ])->save();

        return response()->json(['message' => __('projects.document_request_cancelled')]);
    }

    /** Only the project they are working on — not one they delivered and left. */
    private function heldProject(User $translator): Project
    {
        $assignment = $this->portal->currentAssignment($translator);

        abort_if($assignment === null, 404, __('portal.no_active_assignment'));

        return $assignment->project;
    }

    /**
     * Who uploaded the file — that is who is asked.
     *
     * A file the client sent is the client's to answer (null). A file staff
     * uploaded goes to that person, or to the PM who owns the project when they
     * have left; so does an ask about the job as a whole.
     */
    private function addresseeFor(Project $project, ?ProjectFile $file): ?User
    {
        if ($file?->isClientUpload()) {
            return null;
        }

        $candidates = array_filter([$file?->uploaded_by, $project->created_by]);

        foreach ($candidates as $id) {
            $user = User::query()->whereKey($id)->where('status', User::STATUS_ACTIVE)->first();

            if ($user !== null) {
                return $user;
            }
        }

        // Nobody in the office left to ask: the client is the one who has the papers.
        return null;
    }

    /**
     * Who in the office hears about it: the person asked, or — when the client is —
     * the PM who owns the project, so the office knows what its client was sent.
     *
     * @return Collection<int, User>
     */
    private function officeRecipients(Project $project, ?User $addressee): Collection
    {
        $ids = $addressee !== null ? [$addressee->id] : array_filter([$project->created_by]);

        return User::query()
            ->whereIn('id', $ids)
            ->where('status', User::STATUS_ACTIVE)
            ->with('notificationPreferences')
            ->get();
    }
}
