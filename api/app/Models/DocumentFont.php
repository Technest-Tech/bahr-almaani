<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One font file the office uploaded — see App\Http\Controllers\Api\V1\DocumentFontController. */
class DocumentFont extends Model
{
    /** Uploaded, not yet seen on a converted page. */
    public const STATUS_PENDING = 'pending';

    /** A conversion came out drawn with this file. */
    public const STATUS_READY = 'ready';

    /** The converter never picked it up. */
    public const STATUS_FAILED = 'failed';

    /** The disk the converter mounts (config/filesystems.php, docker-compose.prod.yml). */
    public const DISK = 'fonts';

    protected $fillable = [
        'family', 'postscript_name', 'bold', 'italic', 'has_arabic',
        'disk_path', 'original_name', 'size_bytes', 'status', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return ['bold' => 'boolean', 'italic' => 'boolean', 'has_arabic' => 'boolean'];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
