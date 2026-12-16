<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fonts the office uploads for its own documents (asked 2026-12-16).
 *
 * One row per file: a family is up to four of them (regular, bold, italic, bold
 * italic). The converter reads the files themselves from the `fonts` disk; this table
 * is what the office sees and what the preview offers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_fonts', function (Blueprint $table): void {
            $table->id();
            $table->string('family', 100);
            $table->string('postscript_name', 100);
            $table->boolean('bold')->default(false);
            $table->boolean('italic')->default(false);
            $table->boolean('has_arabic')->default(false);
            $table->string('disk_path');
            $table->string('original_name');
            $table->unsignedInteger('size_bytes');
            // pending until a conversion proves the converter draws with it.
            $table->string('status', 20)->default('pending');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['family', 'bold', 'italic']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_fonts');
    }
};
