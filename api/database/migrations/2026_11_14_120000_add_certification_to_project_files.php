<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each delivered document carries, decided per document (2026-11-14).
 *
 * Until now the letterhead and the seals were chosen once for the whole project, so
 * every file of a round came out the same. The office's documents are not the same:
 * a round is a source and a target, and «السورس بيتختم بس بالختم بدون ليترهيد» while
 * the target takes the letterhead and the seal, or the letterhead alone. Each file
 * also has its own pages — the seal on all of them, or only some.
 *
 * Shape (see App\Support\FileCertification):
 *   {"letterhead_id": 3|null, "letterhead_pages": "all"|"first"|"last"|"1-3,5",
 *    "stamp_ids": [15, 16]}
 *
 * Null keeps the old behaviour — the project's letterhead and seals — so every file
 * delivered before this column existed merges exactly as it did. Each seal's pages
 * ride in `stamp_placements`, beside its position, as they already did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_files', function (Blueprint $table): void {
            $table->json('certification')->nullable()->after('stamp_placements');
        });
    }

    public function down(): void
    {
        Schema::table('project_files', function (Blueprint $table): void {
            $table->dropColumn('certification');
        });
    }
};
