<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\EvidenceProvenance;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use Database\Factories\AttachmentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $created_at
 * @property Carbon|null $deleted_at
 * @property AttachmentCategory $category
 * @property EvidenceProvenance $provenance
 * @property bool $is_shared
 * @property QuarantineStatus $quarantine_status
 * @property string|null $content_hash
 * @property int|null $size_bytes
 * @property-read FinancialProfile $profile
 */
final class Attachment extends Model
{
    #[\Override]
    protected $table = 'attachments';

    /** @use HasFactory<AttachmentFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $fillable = [
        'profile_id', 'attachable_type', 'attachable_id', 'disk_path', 'link_url',
        'original_name', 'mime', 'size_bytes', 'category', 'content_hash', 'provenance', 'is_shared', 'quarantine_status', 'recorded_by', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'category' => AttachmentCategory::class,
            'provenance' => EvidenceProvenance::class,
            'is_shared' => 'boolean',
            'quarantine_status' => QuarantineStatus::class,
            'size_bytes' => 'integer',
            'created_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }

    /** @return MorphTo<Model, $this> */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
