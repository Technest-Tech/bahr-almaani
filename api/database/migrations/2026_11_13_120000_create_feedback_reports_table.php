<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the team runs into while using the system — a bug, a missing feature, an
 * improvement, a question — sent from the floating button on every staff page.
 *
 * A row is meant to be enough to fix the thing without going back to the person
 * who reported it: their own words, the screenshots, and the technical context the
 * browser captured on its own (page, browser, recent errors, failed requests).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);       // bug | feature | improvement | question
            $table->string('priority', 20);   // low | normal | high | critical
            $table->string('status', 20)->default('open'); // open | in_progress | resolved | dismissed
            $table->string('title', 200);
            $table->text('description');
            $table->text('steps')->nullable();     // bugs: what was done, in order
            $table->text('expected')->nullable();  // bugs: what should have happened
            $table->string('page_url', 2048)->nullable();
            // Browser-captured: viewport, user agent, recent console errors, failed
            // API calls, the last pages visited. Shape documented on the model.
            $table->jsonb('context')->nullable();
            // [{path, name, mime, size}] on the local disk under feedback/{id}/.
            $table->jsonb('attachments')->nullable();
            $table->text('admin_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback_reports');
    }
};
