<?php

namespace App\Jobs;

use App\Models\DocumentFont;
use App\Support\FontProbe;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Offers an uploaded font only once the converter is seen drawing with it.
 *
 * LibreOffice reads its fonts when it starts, and Gotenberg restarts it after every ten
 * conversions (`--libreoffice-restart-after`). So this converts a one-word page in the
 * new font until it comes out in that font: the same conversions that prove it are what
 * bring the restart on, and no container has to be touched.
 */
class ActivateDocumentFontsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    /** Two restarts' worth, in case other conversions are running alongside. */
    private const ROUNDS = 24;

    public function handle(FontProbe $probe): void
    {
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $pending = DocumentFont::query()->where('status', DocumentFont::STATUS_PENDING)->get();

            if ($pending->isEmpty()) {
                return;
            }

            foreach ($pending as $font) {
                if ($this->draws($probe, $font)) {
                    $font->update(['status' => DocumentFont::STATUS_READY]);
                }
            }

            Sleep::for(300)->milliseconds();
        }

        $this->giveUp();
    }

    public function failed(): void
    {
        $this->giveUp();
    }

    /** A conversion lost to the restart itself is just one round that proved nothing. */
    private function draws(FontProbe $probe, DocumentFont $font): bool
    {
        try {
            return $probe->draws($font);
        } catch (Throwable $e) {
            Log::info('Font probe did not convert', ['font' => $font->postscript_name, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function giveUp(): void
    {
        DocumentFont::query()
            ->where('status', DocumentFont::STATUS_PENDING)
            ->get()
            ->each(function (DocumentFont $font): void {
                Log::warning('The converter never used an uploaded font', ['font' => $font->postscript_name]);
                $font->update(['status' => DocumentFont::STATUS_FAILED]);
            });
    }
}
