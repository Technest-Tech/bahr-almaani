<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note the PM sent to the translator holding the project — see the 2026-12-12
 * migration. `read_at` is when the translator first had it on screen.
 */
class ProjectNote extends Model
{
    public const MAX_LENGTH = 2000;

    protected $fillable = ['project_id', 'assignment_id', 'author_id', 'body'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
