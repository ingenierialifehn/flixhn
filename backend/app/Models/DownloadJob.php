<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DownloadJob extends Model
{
    use HasFactory;

    public const STATUS_QUEUED = 'QUEUED';
    public const STATUS_DOWNLOADING = 'DOWNLOADING';
    public const STATUS_PROCESSING = 'PROCESSING';
    public const STATUS_READY = 'READY';
    public const STATUS_ERROR = 'ERROR';
    public const STATUS_CANCELLED = 'CANCELLED';

    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_DOWNLOADING,
        self::STATUS_PROCESSING,
        self::STATUS_READY,
        self::STATUS_ERROR,
    ];

    protected $table = 'download_jobs';

    protected $attributes = [
        'status' => self::STATUS_QUEUED,
        'progress' => 0.0,
        'bytes_downloaded' => 0,
    ];

    protected $fillable = [
        'job_id',
        'content_id',
        'media_item_id',
        'title_id',
        'media_source_id',
        'user_id',
        'title',
        'provider',
        'source_url',
        'download_url',
        'storage_path',
        'local_path',
        'hls_path',
        'hls_playlist_url',
        'total_bytes',
        'downloaded_bytes',
        'bytes_downloaded',
        'progress',
        'download_speed',
        'eta',
        'status',
        'priority',
        'retry_count',
        'max_retries',
        'error_message',
        'segments_ready',
        'can_play_progressive',
        'duration_seconds',
        'quality',
        'started_at',
        'completed_at',
        'metadata',
    ];

    protected $appends = [
        'formatted_total_bytes',
        'formatted_downloaded_bytes',
        'is_playable',
    ];

    protected function casts(): array
    {
        return [
            'title_id' => 'integer',
            'progress' => 'float',
            'bytes_downloaded' => 'integer',
            'total_bytes' => 'integer',
            'downloaded_bytes' => 'integer',
            'priority' => 'integer',
            'retry_count' => 'integer',
            'max_retries' => 'integer',
            'segments_ready' => 'integer',
            'can_play_progressive' => 'boolean',
            'duration_seconds' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function mediaSource(): BelongsTo
    {
        return $this->belongsTo(MediaSource::class, 'media_source_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function titleModel(): BelongsTo
    {
        return $this->belongsTo(Title::class, 'title_id');
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(MediaItem::class, 'media_item_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [
            self::STATUS_QUEUED,
            self::STATUS_DOWNLOADING,
            self::STATUS_PROCESSING,
        ], true);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_ERROR;
    }

    public function getIsPlayableAttribute(): bool
    {
        return $this->status === self::STATUS_READY || ($this->can_play_progressive && $this->segments_ready >= 2);
    }

    public function getFormattedTotalBytesAttribute(): string
    {
        return $this->formatBytes($this->total_bytes);
    }

    public function getFormattedDownloadedBytesAttribute(): string
    {
        $bytes = $this->bytes_downloaded ?: $this->downloaded_bytes;

        return $this->formatBytes($bytes);
    }

    protected function formatBytes(?int $bytes): string
    {
        if ($bytes === null || $bytes <= 0) {
            return '0.0 MB';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = (int) floor(log($bytes, 1024));
        $power = min($power, count($units) - 1);

        return round($bytes / (1024 ** $power), 2) . ' ' . $units[$power];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_QUEUED,
            self::STATUS_DOWNLOADING,
            self::STATUS_PROCESSING,
        ]);
    }

    public function scopeByContent(Builder $query, string $contentId): Builder
    {
        return $query->where('content_id', $contentId);
    }

    public function scopeByStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function scopeForTitle(Builder $query, int $titleId): Builder
    {
        return $query->where('title_id', $titleId);
    }
}
