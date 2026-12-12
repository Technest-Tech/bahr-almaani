<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A note from the PM to the translator working on the file (asked 2026-11-25).
 *
 * «لو حابب يبعت ملحوظة جديدة للمترجم بعد استلام الملف»: the instructions are written
 * before anyone claims the job, and once a translator holds it the office had no way
 * to add anything — a call, a WhatsApp, and nothing on the record. Each note is kept,
 * against the assignment it was sent to, with the moment the translator first saw it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assignment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_notes');
    }
};
