<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The translator asks for the document, not only the office.
 *
 * Asked for 2026-10-11. The translator is the one who opens the certificate and
 * finds the name they cannot spell without the holder's ID — until now they had to
 * message the PM, who then opened the request on their behalf. They now ask from
 * the portal, and the ask goes to whoever uploaded the file it is about: the client
 * when the client sent it from their area, otherwise the member of staff who did.
 *
 * `addressed_to_user_id` null means the client, which is what every existing row
 * already is. `raised_by_translator` is what tells the answer to come back to the
 * translator's bell rather than the PM's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_requests', function (Blueprint $table): void {
            $table->foreignId('addressed_to_user_id')
                ->nullable()
                ->after('requested_by')
                ->constrained('users')
                ->nullOnDelete();
            $table->boolean('raised_by_translator')->default(false)->after('addressed_to_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('document_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('addressed_to_user_id');
            $table->dropColumn('raised_by_translator');
        });
    }
};
