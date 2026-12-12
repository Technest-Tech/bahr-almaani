<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectNoteResource;
use App\Models\Assignment;
use App\Models\Project;
use App\Models\ProjectNote;
use App\Notifications\ProjectNoteNotification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Notes from the PM to the translator holding the project (asked 2026-11-25).
 *
 * The instructions are written before anyone claims the job; this is what the office
 * adds once someone is working on it — «لو حابب يبعت ملحوظة جديدة للمترجم بعد استلام
 * الملف». The note reaches the translator's bell and stays on their file card; the PM
 * sees when it was read.
 */
class ProjectNoteController extends Controller
{
    public function index(Project $project): AnonymousResourceCollection
    {
        return ProjectNoteResource::collection(
            $project->notes()->with(['author:id,name', 'assignment.translator:id,name'])->latest()->get(),
        );
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:'.ProjectNote::MAX_LENGTH],
        ], [], ['body' => __('projects.note')]);

        $assignment = $this->holder($project);

        abort_if($assignment === null, 422, __('projects.note_no_translator'));

        $note = $project->notes()->create([
            'assignment_id' => $assignment->id,
            'author_id' => $request->user()->id,
            'body' => trim($validated['body']),
        ]);

        $translator = $assignment->translator;

        if ($translator?->status === User::STATUS_ACTIVE) {
            $translator->notify(new ProjectNoteNotification($project, $note));
        }

        return ProjectNoteResource::make($note->load(['author:id,name', 'assignment.translator:id,name']))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * The translator working on the file now: claimed, or sent back for a revision.
     * A delivered file is the PM's to review — what they think of it is a revision
     * request, which already carries its own note.
     */
    private function holder(Project $project): ?Assignment
    {
        if (! in_array($project->status, [Project::STATUS_CLAIMED, Project::STATUS_REVISION_REQUESTED], true)) {
            return null;
        }

        return $project->assignments()
            ->whereIn('status', [Assignment::STATUS_ACTIVE, Assignment::STATUS_DELIVERED])
            ->with('translator')
            ->latest('claimed_at')
            ->first();
    }
}
