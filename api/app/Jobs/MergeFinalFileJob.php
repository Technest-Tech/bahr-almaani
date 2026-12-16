<?php

namespace App\Jobs;

use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use App\Notifications\MergeFailedNotification;
use App\Notifications\ProjectCompletedNotification;
use App\Services\DocumentCounter;
use App\Services\DocumentMergeService;
use App\Services\ProjectTransitionService;
use App\Support\FileCertification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * approved → completed (system transition), via the M9b letterhead + seals merge.
 *
 * The PM's letterhead and seals are already on the record (ReviewController::approve),
 * so this job only has to render. Since 2026-11-14 they are chosen per file — a source
 * carries the seal alone, its target the letterhead too — and a file without its own
 * choice takes the project's (see FileCertification). On failure the project STAYS `approved` with the reason
 * recorded — docs/02 edge case 3 — and the PM retries from the project page.
 */
class MergeFinalFileJob implements ShouldQueue
{
    use Queueable;

    /** One attempt: a retry is an explicit human decision, not an automatic replay. */
    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public Project $project) {}

    public function handle(ProjectTransitionService $transitions, DocumentMergeService $merger, DocumentCounter $counter): void
    {
        $project = $this->project->fresh();

        if (! $project || $project->status !== Project::STATUS_APPROVED) {
            return;
        }

        $project->load(['letterhead', 'stamps', 'creator']);

        // Every file of the newest delivery round, not just one. A translator may
        // hand back a passport, a licence and a contract for the same visa
        // application; each is a separate certified document and gets its own
        // letterheaded PDF. Taking only the first would silently drop the rest.
        $deliverables = $this->latestRound($project);

        abort_if($deliverables->isEmpty(), 404);

        $project->forceFill([
            'merge_attempted_at' => now(),
            'merge_attempts' => $project->merge_attempts + 1,
        ])->saveQuietly();

        try {
            // Merge everything before writing anything: if the third document fails,
            // the project must stay `approved` with no half-finished set of finals
            // sitting where the client can download them.
            $merged = $deliverables->map(function (ProjectFile $deliverable) use ($merger, $project): array {
                $certification = FileCertification::resolve($deliverable, $project);

                return [
                    'deliverable' => $deliverable,
                    'pdf' => $merger->mergeStoredFile(
                        $deliverable->disk_path,
                        $deliverable->original_name,
                        $certification['letterhead'],
                        $certification['stamps'],
                        null,
                        // Where the translator put each seal on THIS document, and on
                        // which pages, as the PM confirmed at approval. Per file, because
                        // one delivery round can be three separately certified documents
                        // with their blank space in three different places. A seal with
                        // no entry keeps its template's position.
                        $deliverable->stamp_placements ?? [],
                        $certification['letterhead_pages'],
                        $certification['typography'],
                    ),
                ];
            });

            // Re-merging after a retry must not accumulate final files.
            $this->discardPreviousFinals($project);

            foreach ($merged as $index => $entry) {
                /** @var ProjectFile $deliverable */
                $deliverable = $entry['deliverable'];
                $pdf = $entry['pdf'];

                // The path stays code-based: it is a filesystem location, and a
                // client-supplied name has no business in one. The suffix only
                // appears from the second file, so single-document projects keep
                // the exact path they had before.
                $suffix = $index === 0 ? '' : '-'.($index + 1);
                $finalPath = "projects/{$project->id}/final/{$project->code}-final{$suffix}.pdf";
                Storage::disk('local')->put($finalPath, $pdf);

                $project->files()->create([
                    'category' => ProjectFile::CATEGORY_FINAL,
                    'uploaded_by' => $deliverable->uploaded_by,
                    'original_name' => $this->deliveredName($project, $deliverable, $merged->count()),
                    'disk_path' => $finalPath,
                    'mime_type' => 'application/pdf',
                    'size_bytes' => strlen($pdf),
                    // Words are never counted on a final (letterheaded, often raster).
                    // Its pages are recorded for the file row only: the project's
                    // delivered page count is the translator's delivery, not this PDF —
                    // the letterhead band repaginates, and the office reads the
                    // translator's figure (2026-10-01).
                    'page_count' => $counter->pdfPageCount($pdf),
                    'count_status' => ProjectFile::COUNT_NOT_APPLICABLE,
                ]);
            }

            $project->forceFill(['merge_error' => null])->saveQuietly();
            $project->refreshTotals();

            $transitions->transition($project, Project::STATUS_COMPLETED, null);

            Notification::send(
                $this->watchers($project),
                new ProjectCompletedNotification($project->fresh()),
            );
        } catch (Throwable $e) {
            // Deliberately not rethrown: a merge failure is a business outcome the
            // state machine models (project stays `approved`, watchers notified,
            // retry button appears), not a job that needs replaying. Rethrowing
            // would also 500 the PM's approve request on a sync queue.
            $this->recordFailure($project, $e);
        }
    }

    /** Queue-level failure (timeout, worker kill) still has to notify and leave a reason. */
    public function failed(Throwable $e): void
    {
        $project = $this->project->fresh();

        if ($project && $project->status === Project::STATUS_APPROVED && blank($project->merge_error)) {
            $this->recordFailure($project, $e);
        }
    }

    private function recordFailure(Project $project, Throwable $e): void
    {
        Log::error('Letterhead merge failed', [
            'project' => $project->code,
            'letterhead_id' => $project->letterhead_id,
            'stamp_ids' => $project->stamps()->pluck('letterhead_templates.id')->all(),
            'error' => $e->getMessage(),
            // Full trace here is the only record — the job does not fail the queue.
            'exception' => $e,
        ]);

        $project->forceFill(['merge_error' => Str::limit($e->getMessage(), 1000)])->saveQuietly();

        Notification::send(
            $this->watchers($project),
            new MergeFailedNotification($project, $e->getMessage()),
        );
    }

    /** The project's PM plus every admin — docs/02 notification matrix. */
    private function watchers(Project $project): Collection
    {
        return User::role('admin')
            ->where('status', User::STATUS_ACTIVE)
            ->with('notificationPreferences')
            ->get()
            ->concat(array_filter([$project->creator]))
            ->unique('id')
            ->values();
    }

    /**
     * The files of the newest delivery round, in the order the translator sent them.
     *
     * One round shares a version number, so "latest" is the highest version and not
     * merely the newest row — a re-delivery after a revision must not be mixed with
     * the round it replaces.
     *
     * @return Collection<int, ProjectFile>
     */
    private function latestRound(Project $project): Collection
    {
        $version = $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)
            ->max('version');

        if ($version === null) {
            return collect();
        }

        return $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)
            ->where('version', $version)
            ->orderBy('id')
            ->get();
    }

    /**
     * The client gets back the name they sent in.
     *
     * They identify a job by the filename they emailed over, so `BM-2026-00004-final.pdf`
     * forces them to cross-reference a code they never use. The extension is always .pdf
     * because the merge rasterises everything through Gotenberg — a .docx cannot come
     * back as a .docx with a letterhead burned into it.
     *
     * With a single document the name comes from the source file, which is what the
     * client actually sent and recognises. With several there is no reliable pairing
     * between sources and deliverables — the translator may combine three scans into
     * one document or split one into two — so each final is named after the file the
     * translator produced, which they have already named per document.
     *
     * Only ever used as a Content-Disposition name, never as a path — see $finalPath.
     */
    private function deliveredName(Project $project, ProjectFile $deliverable, int $roundSize): string
    {
        $name = $roundSize > 1
            ? $deliverable->original_name
            : $project->files()
                ->where('category', ProjectFile::CATEGORY_SOURCE)
                ->orderBy('id')
                ->value('original_name');

        $base = trim(pathinfo((string) $name, PATHINFO_FILENAME));

        return $base === '' ? "{$project->code}-final.pdf" : "{$base}.pdf";
    }

    private function discardPreviousFinals(Project $project): void
    {
        $previous = $project->files()->where('category', ProjectFile::CATEGORY_FINAL)->get();

        foreach ($previous as $file) {
            Storage::disk('local')->delete($file->disk_path);
            $file->delete();
        }
    }
}
