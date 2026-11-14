<?php

namespace App\Console\Commands;

use App\Models\FeedbackReport;
use App\Support\FeedbackMarkdown;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * The team's reports as Markdown, for whoever fixes them.
 *
 *   php artisan feedback:export                         # open + in progress, to stdout
 *   php artisan feedback:export --status=all
 *   php artisan feedback:export --id=12 --id=15
 *   php artisan feedback:export --dir=/tmp/feedback     # report.md + every attachment copied beside it
 *
 * With --dir the Markdown points at the copied files, so the folder can be pulled
 * off the server (`docker cp`, scp) and read as-is.
 */
class FeedbackExportCommand extends Command
{
    protected $signature = 'feedback:export
                            {--status=open,in_progress : Comma-separated statuses, or "all"}
                            {--id=* : Only these report ids (ignores --status)}
                            {--dir= : Write report.md and copy attachments into this directory}';

    protected $description = 'Print the team\'s bug reports and suggestions as Markdown';

    public function handle(): int
    {
        $ids = array_map('intval', (array) $this->option('id'));
        $status = (string) $this->option('status');

        $reports = FeedbackReport::query()
            ->with(['reporter.roles', 'resolver'])
            ->when($ids !== [], fn ($query) => $query->whereIn('id', $ids))
            ->when($ids === [] && $status !== 'all', fn ($query) => $query->whereIn('status', explode(',', $status)))
            ->orderBy('created_at')
            ->get();

        if ($reports->isEmpty()) {
            $this->info('No reports match.');

            return self::SUCCESS;
        }

        $dir = $this->option('dir');

        if (! $dir) {
            $this->line(FeedbackMarkdown::many($reports));

            return self::SUCCESS;
        }

        File::ensureDirectoryExists($dir);
        $disk = Storage::disk('local');

        $markdown = FeedbackMarkdown::many($reports, function (FeedbackReport $report, array $file, int $index) use ($dir, $disk): string {
            $relative = "{$report->id}/{$index}-".preg_replace('/[^\w.\-]+/u', '_', $file['name']);

            if ($disk->exists($file['path'])) {
                File::ensureDirectoryExists("{$dir}/{$report->id}");
                File::copy($disk->path($file['path']), "{$dir}/{$relative}");
            }

            return $relative;
        });

        File::put("{$dir}/report.md", "# Team feedback — {$reports->count()} report(s)\n\n{$markdown}\n");
        $this->info("Wrote {$reports->count()} report(s) to {$dir}/report.md");

        return self::SUCCESS;
    }
}
