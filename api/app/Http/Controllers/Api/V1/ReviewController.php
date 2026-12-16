<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Jobs\MergeFinalFileJob;
use App\Models\Assignment;
use App\Models\LetterheadTemplate;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Notifications\RevisionRequestedNotification;
use App\Services\DocumentMergeService;
use App\Services\ProjectTransitionService;
use App\Support\DocxTypography;
use App\Support\FileCertification;
use App\Support\PlacementConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReviewController extends Controller
{
    /** Enough to show a page and a detail; more than that belongs in the note. */
    private const MAX_ATTACHMENTS = 5;

    private const MAX_ATTACHMENT_KB = 10240; // 10 MB each

    public function __construct(
        private readonly ProjectTransitionService $transitions,
    ) {}

    /** delivered → in_review */
    public function open(Request $request, Project $project): ProjectResource
    {
        $project = $this->transitions->transition($project, Project::STATUS_IN_REVIEW, $request->user());

        return $this->fresh($project);
    }

    /**
     * in_review → revision_requested (note mandatory; translator re-locked + notified).
     *
     * The note may carry attachments — a marked-up screenshot says more about a
     * mis-set seal or a wrong line than a paragraph describing it. They are stored as
     * ordinary project files under the `revision` category and bound to the transition
     * this call creates, so a translator on round three sees round three's images and
     * not round one's.
     *
     * Multipart, therefore: the request arrives as form-data when files are attached.
     */
    public function requestRevision(Request $request, Project $project): ProjectResource
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            'attachments' => ['nullable', 'array', 'max:'.self::MAX_ATTACHMENTS],
            'attachments.*' => [
                'file',
                'mimes:png,jpg,jpeg,webp,pdf',
                'max:'.self::MAX_ATTACHMENT_KB,
            ],
        ], [], ['attachments.*' => __('projects.revision_attachment')]);

        $project = DB::transaction(function () use ($request, $project, $validated): Project {
            $project = $this->transitions->transition(
                $project,
                Project::STATUS_REVISION_REQUESTED,
                $request->user(),
                $validated['note'],
            );

            $transition = $project->transitionsTo(Project::STATUS_REVISION_REQUESTED)->first();

            foreach ($request->file('attachments') ?? [] as $upload) {
                $project->files()->create([
                    'transition_id' => $transition?->id,
                    'category' => ProjectFile::CATEGORY_REVISION,
                    'uploaded_by' => $request->user()->id,
                    'original_name' => $upload->getClientOriginalName(),
                    'disk_path' => $upload->store("projects/{$project->id}/revision", 'local'),
                    'mime_type' => $upload->getClientMimeType(),
                    'size_bytes' => $upload->getSize(),
                    // Feedback images are not part of the job's volume — counting them
                    // would inflate the project's totals and the translator's payslip.
                    'count_status' => ProjectFile::COUNT_NOT_APPLICABLE,
                ]);
            }

            return $project;
        });

        $project->assignments()
            ->where('status', Assignment::STATUS_DELIVERED)
            ->latest('claimed_at')
            ->first()
            ?->translator
            ->notify(new RevisionRequestedNotification($project, $validated['note']));

        return $this->fresh($project);
    }

    /**
     * in_review → approved, then the finalize job completes it.
     *
     * The letterhead and the seals are both chosen here and persisted on the
     * project, so the merge job (M9b) reads its overlay configuration straight off
     * the record. The seal became optional on the office's request (2026-09-05):
     * "عايز أعمل إنهاء وعندي القدرة أختم أو لا" — not every finished document
     * carries one. And since 2026-09-19 there can be several: some documents need
     * the office's seal and the sworn translator's, or a small seal on every page
     * and the full one on the last. `stamp_ids` is drawn in the order given.
     *
     * The letterhead followed on 2026-09-07, for the same reason: some work is
     * delivered on the client's own paper, or as a plain translation that was never
     * meant to be certified. DocumentMergeService already took a nullable
     * letterhead throughout, so only this validation stood in the way — with both
     * omitted the merge still runs and still normalises the deliverable to PDF,
     * which is what makes the delivered page count trustworthy.
     *
     * Nothing here defaults the choice: the UI makes the PM click «بدون ترويسة»
     * deliberately, so an uncertified final can never be produced by a stray click
     * on a dialog whose selection was simply left empty.
     *
     * Since 2026-11-14 the choice is made **per file**: `certification` maps each
     * deliverable of the round to its own letterhead, letterhead pages and seals —
     * the source with the seal alone, the target with the letterhead too. When it is
     * sent it must cover every file of the round, and the project-level letterhead
     * and seals are derived from it (they are what the project page shows, and what
     * keeps a template in use from being deleted). Without it — a dialog loaded before
     * the change — the old project-wide choice applies to every file, and any choice
     * the translator stored on a file is cleared, because approval has the last word.
     */
    public function approve(Request $request, Project $project): ProjectResource
    {
        $activeStamp = Rule::exists('letterhead_templates', 'id')
            ->where('kind', LetterheadTemplate::KIND_STAMP)
            ->where('is_active', true);
        $activeLetterhead = Rule::exists('letterhead_templates', 'id')
            ->where('kind', LetterheadTemplate::KIND_LETTERHEAD)
            ->where('is_active', true);

        $validated = $request->validate([
            'letterhead_id' => ['nullable', 'integer', $activeLetterhead],
            // Per file: deliverable id → {letterhead_id, letterhead_pages, stamp_ids}.
            // No `distinct` on the seals: Laravel would compare them across files, and
            // the same seal on the source and the target is the normal case. Duplicates
            // within one file are folded by FileCertification::sanitize().
            'certification' => ['sometimes', 'array'],
            'certification.*' => ['array'],
            'certification.*.letterhead_id' => ['nullable', 'integer', $activeLetterhead],
            'certification.*.letterhead_pages' => ['sometimes', 'nullable', PlacementConfig::pagesRule()],
            'certification.*.stamp_ids' => ['sometimes', 'array', 'max:'.Project::MAX_STAMPS],
            'certification.*.stamp_ids.*' => ['integer', $activeStamp],
            // The look chosen in the preview; absent = the document's own.
            'certification.*.font' => ['sometimes', 'nullable', Rule::in(DocxTypography::fonts())],
            'certification.*.font_size_delta' => ['sometimes', 'integer', 'between:'.DocxTypography::MIN_DELTA.','.DocxTypography::MAX_DELTA],
            'stamp_ids' => ['sometimes', 'nullable', 'array', 'max:'.Project::MAX_STAMPS],
            'stamp_ids.*' => ['integer', 'distinct', $activeStamp],
            // One seal, as an approval dialog loaded before several were possible
            // still sends it. Ignored when `stamp_ids` is present.
            'stamp_id' => ['nullable', 'integer', $activeStamp],
            // The PM's last word on where each seal sits: deliverable file id → stamp
            // id → position. The translator's own positions are already on the row;
            // anything sent here replaces them, and anything omitted is left exactly
            // as delivered.
            'stamp_placements' => ['sometimes', 'array'],
            'stamp_placements.*' => ['nullable', 'array'],
        ]);

        // Omitted means unsealed, explicitly: approval decides the whole certification
        // package, so a seal preset earlier on the record must not sneak into a final
        // the PM chose to leave unstamped.
        $stampIds = array_map(
            'intval',
            array_values($validated['stamp_ids'] ?? array_filter([$validated['stamp_id'] ?? null])),
        );

        $placements = $this->stampPlacements($project, $validated['stamp_placements'] ?? [], $stampIds[0] ?? null);

        $round = $this->roundFileIds($project);
        $certifications = array_key_exists('certification', $validated)
            ? $this->certifications($round, $validated['certification'] ?? [])
            : null;
        $letterheadId = $validated['letterhead_id'] ?? null;

        if ($certifications !== null) {
            // The project carries what its files carry: the first letterhead any of them
            // uses, and every seal in the order first used.
            $letterheadId = collect($certifications)->pluck('letterhead_id')->filter()->first();
            $stampIds = collect($certifications)->pluck('stamp_ids')->flatten()->unique()->values()->all();
        }

        // One transaction: an invalid transition must not leave a selection behind
        // on a project that was never approved.
        $project = DB::transaction(function () use ($project, $request, $letterheadId, $stampIds, $placements, $round, $certifications): Project {
            $project->fill([
                // Same rule as the seals: omitted means "without", not "keep whatever
                // was on the record".
                'letterhead_id' => $letterheadId,
            ])->save();

            $project->syncStamps($stampIds);

            // Every file of the round gets this approval's choice, or none — never a
            // translator's proposal left standing behind an older dialog's approval.
            $project->files()->whereKey($round)->get()
                ->each(fn (ProjectFile $file) => $file
                    ->forceFill(['certification' => $certifications[$file->id] ?? null])
                    ->save());

            // Loaded and saved rather than mass-updated: a query-builder update
            // skips the model's array cast and would hand the driver a PHP array.
            $project->files()->whereKey(array_keys($placements))->get()
                ->each(fn (ProjectFile $file) => $file
                    ->forceFill(['stamp_placements' => $this->applyPlacements(
                        $file->stamp_placements ?? [],
                        $placements[$file->id],
                    )])
                    ->save());

            return $this->transitions->transition($project, Project::STATUS_APPROVED, $request->user());
        });

        MergeFinalFileJob::dispatch($project);

        return $this->fresh($project);
    }

    /**
     * Re-run the merge after a failure (docs/02 edge case 3 — never silently completes).
     *
     * Only meaningful while the project is still `approved`: a completed project already
     * has its final file, and anything earlier has no approved deliverable to merge.
     */
    public function retryMerge(Request $request, Project $project): ProjectResource
    {
        abort_unless(
            $project->status === Project::STATUS_APPROVED,
            422,
            __('projects.merge_retry_not_applicable'),
        );

        $project->forceFill(['merge_error' => null])->saveQuietly();

        MergeFinalFileJob::dispatch($project);

        return $this->fresh($project->fresh());
    }

    /**
     * The page image the PM drags the seal on, for a deliverable already in storage.
     *
     * The portal's equivalent (PortalController::stampSurface) renders an upload the
     * translator has not delivered yet; this one renders a stored file, so the PM can
     * check and correct the position during review rather than discovering it on the
     * certified PDF. Same geometry either way — the converted, letterheaded page.
     *
     * The letterhead defaults to the project's current selection so the surface matches
     * what approval is about to produce; `letterhead_id` overrides it while the PM is
     * still trying templates in the dialog. `without_letterhead` asks for the bare page —
     * a file certified with the seal alone, like a source — and `letterhead_pages` for
     * the pages this file's letterhead is on, since both change the page's geometry.
     */
    public function stampSurface(Request $request, Project $project, ProjectFile $file, DocumentMergeService $merger): JsonResponse
    {
        abort_unless($file->project_id === $project->id, 404);
        abort_unless($file->category === ProjectFile::CATEGORY_DELIVERABLE, 404);

        $validated = $request->validate([
            'letterhead_id' => ['nullable', 'integer', 'exists:letterhead_templates,id'],
            'without_letterhead' => ['sometimes', 'boolean'],
            'letterhead_pages' => ['sometimes', 'nullable', PlacementConfig::pagesRule()],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.PlacementConfig::MAX_PAGE],
            'font' => ['sometimes', 'nullable', Rule::in(DocxTypography::fonts())],
            'font_size_delta' => ['sometimes', 'integer', 'between:'.DocxTypography::MIN_DELTA.','.DocxTypography::MAX_DELTA],
        ]);

        $letterhead = match (true) {
            (bool) ($validated['without_letterhead'] ?? false) => null,
            isset($validated['letterhead_id']) => LetterheadTemplate::query()
                ->active()
                ->where('kind', LetterheadTemplate::KIND_LETTERHEAD)
                ->find($validated['letterhead_id']),
            default => $project->letterhead,
        };

        $surface = $merger->stampSurface(
            $file->disk_path,
            $file->original_name,
            $letterhead,
            $validated['page'] ?? null,
            $validated['letterhead_pages'] ?? null,
            DocxTypography::sanitize($validated['font'] ?? null, $validated['font_size_delta'] ?? null),
        );

        return response()->json([
            'data' => [
                'image' => 'data:image/jpeg;base64,'.base64_encode($surface['image']),
                'width_mm' => $surface['width_mm'],
                'height_mm' => $surface['height_mm'],
                'page' => $surface['page'],
                'pages' => $surface['pages'],
            ],
        ]);
    }

    /**
     * One delivered file rendered as approval would certify it — before approving.
     *
     * Asked for 2026-11-14 («يشوف شكله»): the window where each file's letterhead,
     * seals and pages are chosen now shows the result, so nobody approves a seal they
     * have only imagined. Takes the dialog's current choice for this file — the same
     * `certification` and `stamp_placements` shapes approval takes — and writes
     * nothing: no project_files row, no change to the project.
     *
     * Multipart like the translator's preview, so each value arrives JSON-encoded.
     */
    public function preview(Request $request, Project $project, ProjectFile $file, DocumentMergeService $merger): Response
    {
        abort_unless($file->project_id === $project->id, 404);
        abort_unless($file->category === ProjectFile::CATEGORY_DELIVERABLE, 404);

        $certification = FileCertification::sanitize($request->input('certification'));

        abort_if($certification === null, 422, __('projects.certification_incomplete'));

        $certification = FileCertification::onlyActive($certification);

        $raw = $request->input('stamp_placements');
        $placements = PlacementConfig::sanitizeStampMap(is_string($raw) ? json_decode($raw, true) : $raw);

        $letterhead = $certification['letterhead_id'] !== null
            ? LetterheadTemplate::find($certification['letterhead_id'])
            : null;
        $stamps = LetterheadTemplate::query()->whereIn('id', $certification['stamp_ids'])->get()->keyBy('id');

        $pdf = $merger->mergeStoredFile(
            $file->disk_path,
            $file->original_name,
            $letterhead,
            array_values(array_filter(array_map(fn (int $id) => $stamps[$id] ?? null, $certification['stamp_ids']))),
            null,
            $placements,
            $letterhead ? $certification['letterhead_pages'] : null,
            FileCertification::typography($certification),
        );

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="preview-'.$project->code.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The PM's seal positions, filtered to files they are actually allowed to move.
     *
     * Only deliverables of this project's newest round qualify — those are the files the
     * merge will letterhead. An id belonging to another project, to a source file, or to
     * a superseded round is dropped rather than rejected: approval is the last step of a
     * long review and must not 422 because a stale id rode along in the payload.
     *
     * Each file carries its positions keyed by stamp id. An explicit null clears one —
     * how the PM says "put this seal back where its template wants it" — and a null for
     * the whole file clears them all. A flat position is what a dialog loaded before
     * several seals were possible sends, and it belongs to the one seal that dialog had.
     *
     * @param  array<int|string, array|null>  $input
     * @return array<int, array<int, array|null>|null>  null = clear every position
     */
    private function stampPlacements(Project $project, array $input, ?int $legacyStampId): array
    {
        if ($input === []) {
            return [];
        }

        $version = $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)
            ->max('version');

        $eligible = $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)
            ->where('version', $version)
            ->pluck('id')
            ->all();

        $placements = [];

        foreach ($input as $fileId => $placement) {
            if (! is_numeric($fileId) || ! in_array((int) $fileId, $eligible, true)) {
                continue;
            }

            if ($placement === null) {
                $placements[(int) $fileId] = null;

                continue;
            }

            // Sanitized, not normalized: what is stored stays partial so the merge
            // layers it over the seal's own template placement.
            $clean = PlacementConfig::sanitizeStampMap($placement, $legacyStampId, keepNulls: true);

            if ($clean !== []) {
                $placements[(int) $fileId] = $clean;
            }
        }

        return $placements;
    }

    /**
     * The deliverables of the newest round — the files approval certifies.
     *
     * @return list<int>
     */
    private function roundFileIds(Project $project): array
    {
        $version = $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)
            ->max('version');

        return $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)
            ->where('version', $version)
            ->pluck('id')
            ->all();
    }

    /**
     * The PM's per-file choice, for the files of this round.
     *
     * An id outside the round is dropped, like a stale seal position. A file of the
     * round with no entry is refused: a certified document must never fall back to
     * some other file's letterhead because the dialog left it out.
     *
     * @param  list<int>  $round
     * @param  array<int|string, array>  $input
     * @return array<int, array{letterhead_id: int|null, letterhead_pages: string, stamp_ids: list<int>, font?: string|null, font_size_delta?: int}>
     */
    private function certifications(array $round, array $input): array
    {
        $certifications = [];

        foreach ($input as $fileId => $entry) {
            if (is_numeric($fileId) && in_array((int) $fileId, $round, true)) {
                $certifications[(int) $fileId] = FileCertification::sanitize($entry);
            }
        }

        $missing = array_diff($round, array_keys(array_filter($certifications)));

        abort_if($missing !== [], 422, __('projects.certification_incomplete'));

        return $certifications;
    }

    /**
     * Lay the PM's changes over what the file already carries, seal by seal.
     *
     * @param  array<int, array>  $current
     * @param  array<int, array|null>|null  $changes  null clears every position
     * @return array<int, array>|null  null when no seal has a position of its own
     */
    private function applyPlacements(array $current, ?array $changes): ?array
    {
        if ($changes === null) {
            return null;
        }

        foreach ($changes as $stampId => $position) {
            if ($position === null) {
                unset($current[$stampId]);
            } else {
                $current[$stampId] = $position;
            }
        }

        return $current === [] ? null : $current;
    }

    private function fresh(Project $project): ProjectResource
    {
        return ProjectResource::make(
            $project->load(['client', 'sourceLanguage', 'targetLanguage', 'files.uploader:id,name', 'letterhead', 'stamps']),
        );
    }
}
