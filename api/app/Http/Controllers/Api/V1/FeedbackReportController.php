<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\FeedbackReportResource;
use App\Models\FeedbackReport;
use App\Models\User;
use App\Notifications\FeedbackReportedNotification;
use App\Support\FeedbackMarkdown;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The team's bug reports and suggestions, sent from the floating button.
 *
 * Anyone signed in sends one and follows their own; `feedback.manage` sees
 * everyone's, sets status, leaves a note, and exports them as Markdown for
 * whoever fixes them.
 */
class FeedbackReportController extends Controller
{
    /** What a report may carry: screenshots first, plus the file that misbehaved. */
    public const ATTACHMENT_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt'];

    public const MAX_ATTACHMENTS = 6;

    /** Per file, in KB. */
    public const MAX_ATTACHMENT_KB = 20480;

    public function index(Request $request): AnonymousResourceCollection
    {
        $manager = $this->manages($request->user());

        $base = FeedbackReport::query()
            ->unless($manager, fn ($query) => $query->where('user_id', $request->user()->id))
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')->toString()))
            ->when($request->filled('q'), function ($query) use ($request): void {
                $needle = '%'.mb_strtolower($request->string('q')->toString()).'%';
                $query->where(fn ($query) => $query
                    ->whereRaw('LOWER(title) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$needle]));
            });

        // Counts per status for the tabs, before the status filter narrows the list.
        $counts = (clone $base)
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);

        $reports = $base
            ->with(['reporter:id,name', 'resolver:id,name'])
            ->when($request->filled('status'), fn ($query) => $query->whereIn('status', explode(',', $request->string('status')->toString())))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min($request->integer('per_page', 25), 100));

        return FeedbackReportResource::collection($reports)->additional([
            'counts' => (object) $counts->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(FeedbackReport::TYPES)],
            'priority' => ['nullable', Rule::in(FeedbackReport::PRIORITIES)],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:10000'],
            'steps' => ['nullable', 'string', 'max:10000'],
            'expected' => ['nullable', 'string', 'max:5000'],
            'page_url' => ['nullable', 'string', 'max:2048'],
            // Multipart, so the browser's context arrives as one JSON string.
            'context' => ['nullable', 'string', 'max:200000'],
            'attachments' => ['nullable', 'array', 'max:'.self::MAX_ATTACHMENTS],
            'attachments.*' => ['file', 'extensions:'.implode(',', self::ATTACHMENT_EXTENSIONS), 'max:'.self::MAX_ATTACHMENT_KB],
        ]);

        $context = $this->context($validated['context'] ?? null);
        // What the server knows better than the page does.
        $context['user_agent'] ??= Str::limit((string) $request->userAgent(), 500, '');

        $report = DB::transaction(function () use ($request, $validated, $context): FeedbackReport {
            $report = FeedbackReport::create([
                'user_id' => $request->user()->id,
                'type' => $validated['type'],
                'priority' => $validated['priority'] ?? 'normal',
                'title' => trim($validated['title']),
                'description' => trim($validated['description']),
                'steps' => filled($validated['steps'] ?? null) ? trim($validated['steps']) : null,
                'expected' => filled($validated['expected'] ?? null) ? trim($validated['expected']) : null,
                'page_url' => $validated['page_url'] ?? null,
                'context' => $context,
            ]);

            $attachments = [];
            foreach ($request->file('attachments', []) as $upload) {
                $attachments[] = [
                    'path' => $upload->store($report->directory(), 'local'),
                    'name' => Str::limit($upload->getClientOriginalName() ?: 'file', 200, ''),
                    'mime' => $upload->getMimeType() ?: 'application/octet-stream',
                    'size' => $upload->getSize(),
                ];
            }

            if ($attachments !== []) {
                $report->attachments = $attachments;
                $report->save();
            }

            return $report;
        });

        $this->notifyManagers($report, $request->user());

        return FeedbackReportResource::make($report->load(['reporter:id,name', 'resolver:id,name']))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, FeedbackReport $report): FeedbackReportResource
    {
        $this->authorizeView($request, $report);

        return FeedbackReportResource::make($report->load(['reporter:id,name', 'resolver:id,name']));
    }

    /** Triage: status, priority, a note back to the reporter. */
    public function update(Request $request, FeedbackReport $report): FeedbackReportResource
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(FeedbackReport::STATUSES)],
            'priority' => ['sometimes', Rule::in(FeedbackReport::PRIORITIES)],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        $report->fill($validated);

        if ($report->isDirty('status')) {
            $closed = in_array($report->status, FeedbackReport::CLOSED, true);
            $report->resolved_at = $closed ? now() : null;
            $report->resolved_by = $closed ? $request->user()->id : null;
        }

        $report->save();

        return FeedbackReportResource::make($report->load(['reporter:id,name', 'resolver:id,name']));
    }

    public function destroy(FeedbackReport $report): Response
    {
        Storage::disk('local')->deleteDirectory($report->directory());
        $report->delete();

        return response()->noContent();
    }

    public function attachment(Request $request, FeedbackReport $report, int $index): StreamedResponse
    {
        $this->authorizeView($request, $report);

        $file = ($report->attachments ?? [])[$index] ?? null;
        abort_if($file === null || ! Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->response($file['path'], $file['name'], [
            'Content-Type' => $file['mime'],
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }

    /**
     * Reports as Markdown — one (`ids=12`), several (`ids=12,15`) or every one in a
     * status (`status=open,in_progress`). Plain text, ready to paste.
     */
    public function export(Request $request): Response
    {
        $reports = FeedbackReport::query()
            ->with(['reporter.roles', 'resolver'])
            ->when($request->filled('ids'), fn ($query) => $query->whereIn('id', array_map('intval', explode(',', $request->string('ids')->toString()))))
            ->when($request->filled('status'), fn ($query) => $query->whereIn('status', explode(',', $request->string('status')->toString())))
            ->orderBy('created_at')
            ->limit(200)
            ->get();

        $base = rtrim((string) config('app.url'), '/').'/api/v1/feedback';

        $markdown = FeedbackMarkdown::many(
            $reports,
            fn (FeedbackReport $report, array $file, int $index) => "{$base}/{$report->id}/attachments/{$index}",
        );

        return response($markdown, 200, ['Content-Type' => 'text/markdown; charset=UTF-8']);
    }

    private function manages(User $user): bool
    {
        return $user->can('feedback.manage');
    }

    private function authorizeView(Request $request, FeedbackReport $report): void
    {
        abort_unless(
            $report->user_id === $request->user()->id || $this->manages($request->user()),
            403,
        );
    }

    /**
     * The browser's context, kept to a sane size: the page decides what it sends,
     * so nothing here trusts it to be small or flat.
     *
     * @return array<string, mixed>
     */
    private function context(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $this->trim($decoded, 0) : [];
    }

    private function trim(array $value, int $depth): array
    {
        $out = [];
        foreach (array_slice($value, 0, 50, true) as $key => $item) {
            if (is_array($item)) {
                if ($depth < 3) {
                    $out[$key] = $this->trim($item, $depth + 1);
                }
            } elseif (is_string($item)) {
                $out[$key] = Str::limit($item, 2000);
            } elseif (is_scalar($item) || $item === null) {
                $out[$key] = $item;
            }
        }

        return $out;
    }

    private function notifyManagers(FeedbackReport $report, User $reporter): void
    {
        $recipients = User::permission('feedback.manage')
            ->where('status', User::STATUS_ACTIVE)
            ->whereKeyNot($reporter->id)
            ->with('notificationPreferences')
            ->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new FeedbackReportedNotification($report, $reporter));
        }
    }
}
