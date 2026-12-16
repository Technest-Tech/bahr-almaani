<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ProjectClaimed;
use App\Events\ProjectDelivered;
use App\Http\Controllers\Controller;
use App\Http\Resources\AssignmentResource;
use App\Http\Resources\DocumentRequestResource;
use App\Http\Resources\PortalProjectResource;
use App\Http\Resources\PortalTemplateResource;
use App\Http\Resources\ProjectFileResource;
use App\Models\Assignment;
use App\Models\DocumentRequest;
use App\Models\LetterheadTemplate;
use App\Support\Uploads;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectNote;
use App\Notifications\ProjectDeliveredNotification;
use App\Services\DocumentMergeService;
use App\Services\PortalService;
use App\Support\DocxTypography;
use App\Support\FileCertification;
use App\Support\PlacementConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalController extends Controller
{
    /** A visa application's worth of documents, with room to spare. */
    private const MAX_DELIVERY_FILES = 20;

    public function __construct(
        private readonly PortalService $portal,
    ) {}

    public function queue(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'priority' => ['nullable', 'in:normal,urgent,critical'],
            'service_type' => ['nullable', 'string', 'max:60'],
            'source_language_id' => ['nullable', 'integer', 'exists:languages,id'],
            'target_language_id' => ['nullable', 'integer', 'exists:languages,id'],
            'my_pairs' => ['nullable', 'boolean'],
        ]);

        return PortalProjectResource::collection(
            $this->portal->queueFor($request->user(), $filters)
                ->paginate(min($request->integer('per_page', 20), 50)),
        );
    }

    public function claim(Request $request, Project $project): AssignmentResource
    {
        $assignment = $this->portal->claim($project, $request->user());

        // Post-commit: yank the card off every other matching translator's screen.
        $this->broadcastLive(new ProjectClaimed($project->refresh()));

        return AssignmentResource::make(
            $assignment->load([
                'project.sourceLanguage',
                'project.targetLanguage',
                'project.files' => fn ($query) => $query->current(),
            ]),
        );
    }

    public function current(Request $request): JsonResponse
    {
        $assignment = $this->portal->currentAssignment($request->user());

        if ($assignment === null) {
            return response()->json(['data' => null]);
        }

        $revision = $this->portal->revisionNote($assignment->project);

        // The PM's notes on this file, newest first. Each is "new" until the first time
        // the translator has it on screen — which is now, so it is marked read here and
        // the PM's view shows that it arrived.
        $notes = $assignment->project->notes()->with('author:id,name')->latest()->get();
        $unread = $notes->whereNull('read_at')->pluck('id');

        if ($unread->isNotEmpty()) {
            ProjectNote::query()->whereKey($unread)->update(['read_at' => now()]);
        }

        return response()->json([
            'data' => AssignmentResource::make($assignment)->resolve($request),
            'revision_note' => $revision ? [
                'note' => $revision->note,
                'by' => $revision->actor?->name,
                'at' => $revision->created_at->toIso8601String(),
                // Only this round's attachments — the loop can run several times and
                // last round's screenshots would be actively misleading here.
                'attachments' => ProjectFileResource::collection($revision->attachments)->resolve($request),
            ] : null,
            // What has been asked for on this project — by the office or by the
            // translator — so a second ask for the same ID is not the first they
            // hear of the first. Only what still answers: a rejected scan never
            // reaches the translator.
            'notes' => $notes->map(fn (ProjectNote $note): array => [
                'id' => $note->id,
                'body' => $note->body,
                'author_name' => $note->author?->name,
                'created_at' => $note->created_at?->toIso8601String(),
                'is_new' => $unread->contains($note->id),
            ])->values(),
            'document_requests' => DocumentRequestResource::collection(
                $assignment->project->documentRequests()
                    ->where('status', '!=', DocumentRequest::STATUS_CANCELLED)
                    ->with([
                        'file:id,original_name',
                        'attachments' => fn ($query) => $query->current(),
                    ])
                    ->get(),
            )->resolve($request),
        ]);
    }

    /**
     * Deliver one or more files as a single round.
     *
     * `files[]` is the shape; a lone `file` still works so nothing posting the old
     * way breaks. Every file of the round is letterheaded into its own final —
     * see MergeFinalFileJob.
     */
    public function deliver(Request $request): AssignmentResource
    {
        // Not mutated into the request: Request::allFiles() memoises on its first
        // read, so a later write to the file bag is silently ignored and the upload
        // validates but arrives as null.
        $uploads = $request->hasFile('files')
            ? Arr::wrap($request->file('files'))
            : Arr::wrap($request->file('file'));

        $validated = Validator::make(['files' => array_values(array_filter($uploads))], [
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_DELIVERY_FILES],
            'files.*' => Uploads::rules(),
        ])->validate();

        $placements = $this->stampPlacements($request, count($validated['files']), LetterheadTemplate::defaultStampId());
        $certifications = $this->certifications($request, count($validated['files']));
        $assignment = $this->portal->deliver($request->user(), $validated['files'], $placements, $certifications);

        $sealed = $placements !== []
            || collect($certifications)->contains(fn (array $c): bool => $c['stamp_ids'] !== []);

        $assignment->project->creator->notify(
            new ProjectDeliveredNotification($assignment->project, $request->user(), sealed: $sealed),
        );
        $this->broadcastLive(new ProjectDelivered($assignment->project, $request->user()));

        return AssignmentResource::make($assignment->load('project'));
    }

    /** Deliveries the PM has not opened yet, which the translator can still correct. */
    public function awaitingReview(Request $request): AnonymousResourceCollection
    {
        return AssignmentResource::collection($this->portal->awaitingReview($request->user()));
    }

    /**
     * Add files to a delivery awaiting review, or swap one for the right file.
     *
     * `replaces` names the file being swapped; without it the uploads are added —
     * the document the translator forgot. Same upload rules as deliver(), seal
     * positions included, because these files are letterheaded like the rest.
     */
    public function amendDelivery(Request $request, Project $project): AssignmentResource
    {
        $uploads = $request->hasFile('files')
            ? Arr::wrap($request->file('files'))
            : Arr::wrap($request->file('file'));

        $validated = Validator::make([
            'files' => array_values(array_filter($uploads)),
            'replaces' => $request->input('replaces'),
        ], [
            // A swap is one file for one file. Several files replacing one is a removal
            // plus an addition, and the portal offers those as what they are.
            'files' => ['required', 'array', 'min:1', 'max:'.($request->filled('replaces') ? 1 : self::MAX_DELIVERY_FILES)],
            'files.*' => Uploads::rules(),
            'replaces' => ['nullable', 'integer'],
        ])->validate();

        $assignment = $this->portal->amendDelivery(
            $request->user(),
            $project,
            $validated['files'],
            $this->stampPlacements($request, count($validated['files']), LetterheadTemplate::defaultStampId()),
            isset($validated['replaces']) ? (int) $validated['replaces'] : null,
            $this->certifications($request, count($validated['files'])),
        );

        $this->announceAmendment($assignment, $request);

        return AssignmentResource::make($assignment);
    }

    /** Take a file out of a delivery awaiting review. Refused for the last one. */
    public function removeDeliveredFile(Request $request, Project $project, ProjectFile $file): AssignmentResource
    {
        abort_unless($file->project_id === $project->id, 404);

        $assignment = $this->portal->removeDeliveredFile($request->user(), $project, $file->id);

        $this->announceAmendment($assignment, $request);

        return AssignmentResource::make($assignment);
    }

    public function history(Request $request): AnonymousResourceCollection
    {
        $assignments = Assignment::query()
            ->where('translator_id', $request->user()->id)
            ->whereIn('status', [Assignment::STATUS_DELIVERED, Assignment::STATUS_WITHDRAWN])
            ->with(['project.sourceLanguage', 'project.targetLanguage'])
            ->latest('claimed_at')
            ->paginate(min($request->integer('per_page', 15), 100));

        return AssignmentResource::collection($assignments);
    }

    /** Translators may download files ONLY for the project they currently hold. */
    public function downloadFile(Request $request, int $fileId): StreamedResponse
    {
        $assignment = $this->portal->currentAssignment($request->user());
        abort_if($assignment === null, 404);

        // `current()` here too: a stale tab still holds the id of a file the office
        // has since superseded, and handing it over would defeat the point.
        $file = $assignment->project->files()->current()->whereKey($fileId)->firstOrFail();

        return Storage::disk('local')->download($file->disk_path, $file->original_name);
    }

    /** Active templates only — the picker for the translator's draft preview. */
    public function templates(): AnonymousResourceCollection
    {
        return PortalTemplateResource::collection(
            LetterheadTemplate::query()->active()->orderBy('kind')->orderBy('name')->get(),
        );
    }

    /**
     * The template's own image, for the picker thumbnail.
     *
     * Gated on is_active as well as existence: a retired stamp should not be
     * readable through the portal just because its id is still guessable.
     */
    public function templateAsset(LetterheadTemplate $letterhead): StreamedResponse
    {
        abort_unless($letterhead->is_active, 404);
        abort_unless(Storage::disk('local')->exists($letterhead->disk_path), 404);

        return Storage::disk('local')->response(
            $letterhead->disk_path,
            basename($letterhead->disk_path),
            ['Cache-Control' => 'private, max-age=300'],
        );
    }

    /**
     * Draft preview: the translator's own file, merged with a letterhead and seals
     * so they can see the text clears the header and the seals miss the last lines.
     *
     * This is NOT a certified document and must never become one:
     *   - every page carries a diagonal "مسودة — غير معتمدة" watermark,
     *   - nothing is written to project_files, so it cannot be mistaken for a
     *     delivery or picked up by the merge job,
     *   - the project's own letterhead and seals are untouched; approval still
     *     decides what the real final file carries.
     *
     * Requires holding the project, so it costs a Gotenberg conversion only for
     * someone actually working on a file.
     */
    public function previewMerge(Request $request, DocumentMergeService $merger): Response
    {
        $assignment = $this->portal->currentAssignment($request->user());
        abort_if($assignment === null, 404, __('portal.no_active_assignment'));

        $validated = $request->validate([
            'file' => ['required', ...Uploads::rules()],
            'letterhead_id' => ['nullable', 'integer', 'exists:letterhead_templates,id'],
            // The seals, in the order they are drawn.
            'stamp_ids' => ['sometimes', 'array', 'max:'.Project::MAX_STAMPS],
            'stamp_ids.*' => ['integer', 'distinct', 'exists:letterhead_templates,id'],
            // One seal, as a preview screen loaded before several were possible sends it.
            'stamp_id' => ['nullable', 'integer', 'exists:letterhead_templates,id'],
            'letterhead_pages' => ['sometimes', 'nullable', PlacementConfig::pagesRule()],
            'font' => ['sometimes', 'nullable', Rule::in(DocxTypography::fonts())],
            'font_size_delta' => ['sometimes', 'integer', 'between:'.DocxTypography::MIN_DELTA.','.DocxTypography::MAX_DELTA],
        ]);

        $stamps = collect($validated['stamp_ids'] ?? array_filter([$validated['stamp_id'] ?? null]))
            ->map(fn ($id) => $this->activeTemplate((int) $id, LetterheadTemplate::KIND_STAMP))
            ->filter()
            ->values()
            ->all();

        // So the draft shows each seal where the translator just dragged it, not where
        // its template would have put it. Index 0: the preview takes one file.
        $placements = $this->stampPlacements($request, 1, $stamps[0]->id ?? null)[0] ?? [];

        $letterhead = $this->activeTemplate($validated['letterhead_id'] ?? null, LetterheadTemplate::KIND_LETTERHEAD);

        abort_if(
            $letterhead === null && $stamps === [],
            422,
            __('portal.preview_requires_template'),
        );

        // Stored under the holder's own id, not the project's, so a preview can
        // never be confused with the project's real files.
        $path = $request->file('file')->store("previews/{$request->user()->id}", 'local');

        try {
            $pdf = $merger->mergeStoredFile(
                $path,
                $request->file('file')->getClientOriginalName(),
                $letterhead,
                $stamps,
                __('portal.draft_watermark'),
                $placements,
                $validated['letterhead_pages'] ?? null,
                DocxTypography::sanitize($validated['font'] ?? null, $validated['font_size_delta'] ?? null),
            );
        } finally {
            Storage::disk('local')->delete($path);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="draft-'.$assignment->project->code.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The page the stamp will be dragged onto, as an image, plus its real size in mm.
     *
     * The translator uploads the file they are about to deliver, and gets back the page
     * the merge would actually produce — converted, letterheaded, repaginated — with no
     * stamp on it. The browser overlays the seal as a draggable element and hands the
     * resulting millimetre position back with the delivery.
     *
     * It has to be this page and not the uploaded Word file: LibreOffice repaginates,
     * and the content band widens the margins first, so a position measured against the
     * .docx would be a position on a page that never exists.
     *
     * Costs a Gotenberg conversion and a ghostscript render, so it sits behind the same
     * throttle as the draft preview and requires holding the project.
     */
    public function stampSurface(Request $request, DocumentMergeService $merger): JsonResponse
    {
        $assignment = $this->portal->currentAssignment($request->user());
        abort_if($assignment === null, 404, __('portal.no_active_assignment'));

        $validated = $request->validate([
            'file' => ['required', ...Uploads::rules()],
            'letterhead_id' => ['nullable', 'integer', 'exists:letterhead_templates,id'],
            // The pages this file's letterhead is on — they change the page's geometry.
            'letterhead_pages' => ['sometimes', 'nullable', PlacementConfig::pagesRule()],
            'font' => ['sometimes', 'nullable', Rule::in(DocxTypography::fonts())],
            'font_size_delta' => ['sometimes', 'integer', 'between:'.DocxTypography::MIN_DELTA.','.DocxTypography::MAX_DELTA],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.PlacementConfig::MAX_PAGE],
        ]);

        $letterhead = $this->activeTemplate($validated['letterhead_id'] ?? null, LetterheadTemplate::KIND_LETTERHEAD);

        // Under the holder's own id, never the project's — a surface render is not a
        // delivery and must not be mistaken for one.
        $path = $request->file('file')->store("previews/{$request->user()->id}", 'local');

        try {
            $surface = $merger->stampSurface(
                $path,
                $request->file('file')->getClientOriginalName(),
                $letterhead,
                $validated['page'] ?? null,
                $validated['letterhead_pages'] ?? null,
                DocxTypography::sanitize($validated['font'] ?? null, $validated['font_size_delta'] ?? null),
            );
        } finally {
            Storage::disk('local')->delete($path);
        }

        return response()->json([
            'data' => [
                // Inlined rather than served from a URL: the surface belongs to one
                // drag on one unsaved upload, so there is nothing to cache and nothing
                // that should outlive the request.
                'image' => 'data:image/jpeg;base64,'.base64_encode($surface['image']),
                'width_mm' => $surface['width_mm'],
                'height_mm' => $surface['height_mm'],
                'page' => $surface['page'],
                'pages' => $surface['pages'],
            ],
        ]);
    }

    /**
     * Seal positions from a multipart delivery: file index → stamp id → position.
     *
     * Multipart can only carry strings, so each file's entry arrives JSON-encoded — the
     * same accommodation StoreLetterheadTemplateRequest makes. Anything unparseable is
     * dropped rather than rejected: a delivery must never fail because the optional
     * positions that ride along with it were malformed.
     *
     * @param  int|null  $legacyStampId  the seal a flat, single-seal position belongs to
     *                                   — see PlacementConfig::sanitizeStampMap()
     * @return array<int, array<int, array>>
     */
    private function stampPlacements(Request $request, int $fileCount, ?int $legacyStampId): array
    {
        $raw = $request->input('stamp_placements');

        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw)) {
            return [];
        }

        $placements = [];

        foreach ($raw as $index => $placement) {
            if (is_string($placement)) {
                $placement = json_decode($placement, true);
            }

            if (! is_array($placement) || ! is_numeric($index) || $index < 0 || $index >= $fileCount) {
                continue;
            }

            // Sanitized, not normalized: the gaps must stay gaps for the merge to fill
            // from each seal's own template. See PlacementConfig::sanitize().
            $clean = PlacementConfig::sanitizeStampMap($placement, $legacyStampId);

            if ($clean !== []) {
                $placements[(int) $index] = $clean;
            }
        }

        return $placements;
    }

    /**
     * What each upload carries — letterhead, its pages, seals: file index →
     * App\Support\FileCertification, JSON-encoded per file like the positions.
     *
     * Dropped rather than rejected when malformed, and any template that is not active
     * is left out: it is the translator's proposal, and the PM confirms or changes it
     * at approval. A delivery must never fail over it.
     *
     * @return array<int, array{letterhead_id: int|null, letterhead_pages: string, stamp_ids: list<int>, font?: string|null, font_size_delta?: int}>
     */
    private function certifications(Request $request, int $fileCount): array
    {
        $raw = $request->input('certification');

        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw)) {
            return [];
        }

        $certifications = [];

        foreach ($raw as $index => $entry) {
            if (! is_numeric($index) || $index < 0 || $index >= $fileCount) {
                continue;
            }

            $clean = FileCertification::sanitize($entry);

            if ($clean !== null) {
                $certifications[(int) $index] = FileCertification::onlyActive($clean);
            }
        }

        return $certifications;
    }

    /**
     * Tell the PM the delivery they were notified about has changed. They may already
     * have downloaded the first version, and nothing on the project page alone would
     * say it is no longer the one waiting for them.
     */
    private function announceAmendment(Assignment $assignment, Request $request): void
    {
        $assignment->project->creator->notify(
            new ProjectDeliveredNotification($assignment->project, $request->user(), amended: true),
        );
        $this->broadcastLive(new ProjectDelivered($assignment->project, $request->user()));
    }

    /** An active template of the expected kind, or null. */
    private function activeTemplate(?int $id, string $kind): ?LetterheadTemplate
    {
        if ($id === null) {
            return null;
        }

        return LetterheadTemplate::query()
            ->active()
            ->where('kind', $kind)
            ->whereKey($id)
            ->first();
    }
}
