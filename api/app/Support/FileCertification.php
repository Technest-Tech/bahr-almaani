<?php

namespace App\Support;

use App\Models\LetterheadTemplate;
use App\Models\Project;
use App\Models\ProjectFile;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * What ONE delivered document carries: a letterhead (on which pages) and its seals.
 *
 * Asked for 2026-11-14. A delivery round is a source and a target, and the office
 * certifies them differently: «السورس بيتختم بس بالختم بدون ليترهيد», while the target
 * takes the letterhead and the seal, or the letterhead alone. The source and the target
 * may also carry different seals (each owner has a source seal and a target seal), and
 * each file has its own pages. So the choice is made per file — by the translator at
 * delivery, then confirmed or changed by the PM at approval — and stored on the file:
 *
 *   letterhead_id     the letterhead template, or null for none
 *   letterhead_pages  "all" | "first" | "last" | a page list like "1-3,5"
 *   stamp_ids         the seals, in the order they are drawn; [] for none
 *   font              one font for the whole document (2026-12-16, App\Support\DocxTypography)
 *   font_size_delta   points added to every size in it
 *
 * The last two are present only when the document's own look was changed.
 *
 * Each seal's pages and position stay in `stamp_placements`, keyed by seal, as before.
 * A file without a certification (everything delivered before 2026-11-14, or approved
 * from a dialog loaded before it) takes the project's letterhead and seals.
 */
final class FileCertification
{
    /**
     * Keep only what this shape knows, coerced — or null if `$input` is not one.
     *
     * Ids are NOT checked against the templates here; the caller does that, because
     * the PM's approval rejects a bad id while a translator's delivery drops it.
     *
     * @return array{letterhead_id: int|null, letterhead_pages: string, stamp_ids: list<int>, font?: string|null, font_size_delta?: int}|null
     */
    public static function sanitize(mixed $input): ?array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }

        if (! is_array($input)) {
            return null;
        }

        $letterheadId = $input['letterhead_id'] ?? null;
        $stampIds = is_array($input['stamp_ids'] ?? null) ? $input['stamp_ids'] : [];

        return [
            'letterhead_id' => is_numeric($letterheadId) && (int) $letterheadId > 0 ? (int) $letterheadId : null,
            'letterhead_pages' => PlacementConfig::pages($input['letterhead_pages'] ?? null) ?? 'all',
            'stamp_ids' => array_slice(
                array_values(array_unique(array_map(
                    'intval',
                    array_filter($stampIds, fn ($id): bool => is_numeric($id) && (int) $id > 0),
                ))),
                0,
                Project::MAX_STAMPS,
            ),
            ...DocxTypography::sanitize($input['font'] ?? null, $input['font_size_delta'] ?? null) ?? [],
        ];
    }

    /**
     * Drop any template that is not active and of the right kind.
     *
     * For the translator's delivery: a stale tab may still offer a seal the office has
     * since retired, and a delivery must never fail over the optional choices riding
     * along with it. The PM sees what survived, and decides.
     *
     * @param  array{letterhead_id: int|null, letterhead_pages: string, stamp_ids: list<int>, font?: string|null, font_size_delta?: int}  $certification
     * @return array{letterhead_id: int|null, letterhead_pages: string, stamp_ids: list<int>, font?: string|null, font_size_delta?: int}
     */
    public static function onlyActive(array $certification): array
    {
        $ids = array_filter([$certification['letterhead_id'], ...$certification['stamp_ids']]);
        $active = LetterheadTemplate::query()->active()->whereIn('id', $ids)->pluck('kind', 'id');

        $letterheadId = $certification['letterhead_id'];

        return [
            ...$certification,
            'letterhead_id' => $letterheadId !== null && ($active[$letterheadId] ?? null) === LetterheadTemplate::KIND_LETTERHEAD
                ? $letterheadId
                : null,
            'stamp_ids' => array_values(array_filter(
                $certification['stamp_ids'],
                fn (int $id): bool => ($active[$id] ?? null) === LetterheadTemplate::KIND_STAMP,
            )),
        ];
    }

    /**
     * The letterhead, its pages and the seals the merge draws on this document.
     *
     * Templates are read whether or not they are still active: the choice was checked
     * when it was made, and retiring a seal afterwards must not silently strip it from
     * a document already approved with it. One that no longer EXISTS fails the merge
     * loudly instead — the project stays approved with the reason on the record, and
     * the PM re-approves with a template that does.
     *
     * @return array{letterhead: LetterheadTemplate|null, letterhead_pages: string|null, stamps: list<LetterheadTemplate>, typography: array{font: string|null, font_size_delta: int}|null}
     */
    public static function resolve(ProjectFile $file, Project $project): array
    {
        $certification = is_array($file->certification) ? self::sanitize($file->certification) : null;

        if ($certification === null) {
            return [
                'letterhead' => $project->letterhead,
                'letterhead_pages' => null,
                'stamps' => $project->stamps->all(),
                'typography' => null,
            ];
        }

        $letterhead = null;

        if ($certification['letterhead_id'] !== null) {
            $letterhead = LetterheadTemplate::query()
                ->where('kind', LetterheadTemplate::KIND_LETTERHEAD)
                ->find($certification['letterhead_id'])
                ?? throw new RuntimeException("The letterhead chosen for {$file->original_name} no longer exists.");
        }

        /** @var Collection<int, LetterheadTemplate> $stamps */
        $stamps = LetterheadTemplate::query()
            ->where('kind', LetterheadTemplate::KIND_STAMP)
            ->whereIn('id', $certification['stamp_ids'])
            ->get()
            ->keyBy('id');

        return [
            'letterhead' => $letterhead,
            'letterhead_pages' => $letterhead ? $certification['letterhead_pages'] : null,
            'stamps' => array_map(
                fn (int $id): LetterheadTemplate => $stamps[$id]
                    ?? throw new RuntimeException("A seal chosen for {$file->original_name} no longer exists."),
                $certification['stamp_ids'],
            ),
            // From the stored row: sanitize() drops a font that has since been removed.
            'typography' => self::typography($file->certification),
        ];
    }

    /**
     * The font and size step of a stored or sanitized certification; null = the document's own.
     *
     * @return array{font: string|null, font_size_delta: int}|null
     */
    public static function typography(array $certification): ?array
    {
        return DocxTypography::shape($certification['font'] ?? null, $certification['font_size_delta'] ?? null);
    }
}
