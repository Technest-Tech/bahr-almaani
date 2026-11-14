<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bug, feature request, improvement or question sent from the floating button.
 *
 * `context` is what the browser captured without asking the reporter:
 *   url, path, page_title, user_agent, platform, language, timezone,
 *   viewport {width, height}, screen {width, height, dpr}, online, connection,
 *   trail       [{path, at}]                         — last pages visited
 *   errors      [{message, source?, at}]             — console errors, uncaught
 *   requests    [{method, path, status, message, at}] — failed API calls
 * Every key is optional; the reporter's browser decides what it can tell.
 *
 * @property array<string, mixed>|null $context
 * @property list<array{path: string, name: string, mime: string, size: int}>|null $attachments
 */
class FeedbackReport extends Model
{
    public const TYPE_BUG = 'bug';

    public const TYPE_FEATURE = 'feature';

    public const TYPE_IMPROVEMENT = 'improvement';

    public const TYPE_QUESTION = 'question';

    public const TYPES = [self::TYPE_BUG, self::TYPE_FEATURE, self::TYPE_IMPROVEMENT, self::TYPE_QUESTION];

    public const PRIORITIES = ['low', 'normal', 'high', 'critical'];

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_IN_PROGRESS, self::STATUS_RESOLVED, self::STATUS_DISMISSED];

    /** Statuses that close a report — they stamp who closed it and when. */
    public const CLOSED = [self::STATUS_RESOLVED, self::STATUS_DISMISSED];

    protected $attributes = [
        'status' => self::STATUS_OPEN,
        'priority' => 'normal',
    ];

    protected $fillable = [
        'user_id',
        'type',
        'priority',
        'status',
        'title',
        'description',
        'steps',
        'expected',
        'page_url',
        'context',
        'attachments',
        'admin_note',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'attachments' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** Where this report's files live on the local disk. */
    public function directory(): string
    {
        return "feedback/{$this->id}";
    }
}
