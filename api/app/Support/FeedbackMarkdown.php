<?php

namespace App\Support;

use App\Models\FeedbackReport;
use Illuminate\Support\Collection;

/**
 * A report written out as Markdown — what gets pasted into a ticket, or read by
 * whoever fixes it (`php artisan feedback:export`, the "copy" button on the page).
 *
 * Kept in English headings with the reporter's own words untouched: the reader is
 * the developer, the content is the team's.
 */
final class FeedbackMarkdown
{
    /**
     * `$attachmentPath` says how to point at an attachment (a copied file, a URL);
     * left null, it is the path inside the api container.
     *
     * @param  iterable<FeedbackReport>  $reports
     * @param  callable(FeedbackReport, array, int): string|null  $attachmentPath
     */
    public static function many(iterable $reports, ?callable $attachmentPath = null): string
    {
        return Collection::make($reports)
            ->map(fn (FeedbackReport $report) => self::one($report, $attachmentPath))
            ->implode("\n\n---\n\n");
    }

    /** @param  callable(FeedbackReport, array, int): string|null  $attachmentPath */
    public static function one(FeedbackReport $report, ?callable $attachmentPath = null): string
    {
        $report->loadMissing(['reporter.roles', 'resolver']);
        $zone = Timezone::display();
        $context = $report->context ?? [];

        $lines = [];
        $lines[] = "## #{$report->id} — {$report->title}";
        $lines[] = '';
        $lines[] = "- **Type:** {$report->type} · **Priority:** {$report->priority} · **Status:** {$report->status}";

        $reporter = $report->reporter;
        $roles = $reporter?->roles->pluck('name')->implode(', ');
        $lines[] = '- **Reported by:** '.($reporter ? "{$reporter->name}".($roles ? " ({$roles})" : '') : 'deleted user')
            .' on '.$report->created_at?->setTimezone($zone)->format('Y-m-d H:i')." ({$zone})";

        if ($report->page_url) {
            $lines[] = "- **Page:** {$report->page_url}".(isset($context['page_title']) ? " — “{$context['page_title']}”" : '');
        }

        if (in_array($report->status, FeedbackReport::CLOSED, true) && $report->resolved_at) {
            $lines[] = "- **Closed:** {$report->resolved_at->setTimezone($zone)->format('Y-m-d H:i')}"
                .($report->resolver ? " by {$report->resolver->name}" : '');
        }

        $lines[] = '';
        $lines[] = '### Description';
        $lines[] = trim($report->description);

        if (filled($report->steps)) {
            $lines[] = '';
            $lines[] = '### Steps to reproduce';
            $lines[] = trim($report->steps);
        }

        if (filled($report->expected)) {
            $lines[] = '';
            $lines[] = '### Expected';
            $lines[] = trim($report->expected);
        }

        $attachments = $report->attachments ?? [];
        if ($attachments !== []) {
            $lines[] = '';
            $lines[] = '### Attachments';
            foreach ($attachments as $index => $file) {
                $where = $attachmentPath
                    ? $attachmentPath($report, $file, $index)
                    : 'storage/app/private/'.$file['path'];
                $lines[] = "- `{$where}` — {$file['name']} ({$file['mime']}, ".self::bytes((int) $file['size']).')';
            }
        }

        if (filled($report->admin_note)) {
            $lines[] = '';
            $lines[] = '### Admin note';
            $lines[] = trim($report->admin_note);
        }

        $environment = array_filter([
            'Browser' => $context['user_agent'] ?? null,
            'Platform' => $context['platform'] ?? null,
            'Language' => $context['language'] ?? null,
            'Timezone' => $context['timezone'] ?? null,
            'Viewport' => isset($context['viewport']['width'])
                ? "{$context['viewport']['width']}×{$context['viewport']['height']}" : null,
            'Screen' => isset($context['screen']['width'])
                ? "{$context['screen']['width']}×{$context['screen']['height']} @{$context['screen']['dpr']}x" : null,
            'Online' => isset($context['online']) ? ($context['online'] ? 'yes' : 'no') : null,
            'Connection' => $context['connection'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        if ($environment !== []) {
            $lines[] = '';
            $lines[] = '### Environment';
            foreach ($environment as $label => $value) {
                $lines[] = "- **{$label}:** ".self::inline((string) $value);
            }
        }

        $errors = self::rows($context['errors'] ?? null);
        if ($errors !== []) {
            $lines[] = '';
            $lines[] = '### Recent console errors';
            $lines[] = '```';
            foreach ($errors as $error) {
                $lines[] = '['.($error['at'] ?? '?').'] '.trim((string) ($error['message'] ?? ''))
                    .(isset($error['source']) ? "  ({$error['source']})" : '');
            }
            $lines[] = '```';
        }

        $requests = self::rows($context['requests'] ?? null);
        if ($requests !== []) {
            $lines[] = '';
            $lines[] = '### Failed API requests';
            $lines[] = '```';
            foreach ($requests as $request) {
                $lines[] = '['.($request['at'] ?? '?').'] '
                    .($request['method'] ?? 'GET').' '.($request['path'] ?? '?')
                    .' → '.($request['status'] ?? '?')
                    .(isset($request['message']) ? ' — '.$request['message'] : '');
            }
            $lines[] = '```';
        }

        $trail = self::rows($context['trail'] ?? null);
        if ($trail !== []) {
            $lines[] = '';
            $lines[] = '### Pages visited before reporting';
            foreach ($trail as $step) {
                $lines[] = '- '.($step['at'] ?? '?').' `'.($step['path'] ?? '?').'`';
            }
        }

        return implode("\n", $lines);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function inline(string $value): string
    {
        return str_replace(["\r", "\n"], ' ', $value);
    }

    private static function bytes(int $bytes): string
    {
        return $bytes >= 1048576
            ? round($bytes / 1048576, 1).' MB'
            : max(1, (int) round($bytes / 1024)).' KB';
    }
}
