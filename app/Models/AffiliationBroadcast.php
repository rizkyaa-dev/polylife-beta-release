<?php

namespace App\Models;

use App\Support\Security\BroadcastMediaPath;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class AffiliationBroadcast extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const TARGET_MODE_AFFILIATION = 'affiliation';
    public const TARGET_MODE_GLOBAL = 'global';

    protected $fillable = [
        'created_by',
        'title',
        'body',
        'image_path',
        'target_mode',
        'send_push',
        'status',
        'published_at',
        'push_started_at',
        'push_completed_at',
        'push_success_count',
        'push_failed_count',
    ];

    protected $casts = [
        'send_push' => 'boolean',
        'published_at' => 'datetime',
        'push_started_at' => 'datetime',
        'push_completed_at' => 'datetime',
    ];

    public function creatorName(): string
    {
        $displayName = trim((string) $this->creator?->profile?->display_name);

        return $displayName !== '' ? $displayName : ($this->creator?->name ?? 'Admin');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(AffiliationBroadcastTarget::class, 'broadcast_id');
    }

    public function pushLogs(): HasMany
    {
        return $this->hasMany(AffiliationBroadcastPushLog::class, 'broadcast_id');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(AffiliationBroadcastRead::class, 'broadcast_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    public function scopeVisibleToUser(Builder $query, User $user): Builder
    {
        if (! $user->isActiveAccount()) {
            return $query->whereRaw('1 = 0');
        }

        $query->published();

        if (! $user->hasVerifiedAffiliation()) {
            return $query->where('target_mode', self::TARGET_MODE_GLOBAL);
        }

        $templateId = $user->affiliation_template_id ? (int) $user->affiliation_template_id : null;
        $affiliationName = trim((string) ($user->affiliation_name ?? ''));

        return $query->where(function (Builder $visibilityQuery) use ($user, $templateId, $affiliationName) {
            $visibilityQuery->where('target_mode', self::TARGET_MODE_GLOBAL)
                ->orWhere(function (Builder $affiliationQuery) use ($user, $templateId, $affiliationName) {
                    $affiliationQuery->where('target_mode', self::TARGET_MODE_AFFILIATION)
                        ->whereHas('targets', function (Builder $targetQuery) use ($user, $templateId, $affiliationName) {
                            $targetQuery->where(function (Builder $matchQuery) use ($user, $templateId, $affiliationName) {
                                if ($templateId !== null) {
                                    $matchQuery->where('affiliation_template_id', $templateId);
                                }

                                if ($affiliationName !== '') {
                                    $legacyClosure = function (Builder $legacyQuery) use ($user, $templateId, $affiliationName): void {
                                        if ($templateId !== null) {
                                            $legacyQuery->whereNull('affiliation_template_id');
                                        }

                                        $legacyQuery->where('affiliation_name', $affiliationName)
                                            ->when(
                                                filled($user->affiliation_type),
                                                fn (Builder $typeQuery) => $typeQuery->where(function (Builder $matchTypeQuery) use ($user) {
                                                    $matchTypeQuery->whereNull('affiliation_type')
                                                        ->orWhere('affiliation_type', (string) $user->affiliation_type);
                                                }),
                                                fn (Builder $typeQuery) => $typeQuery->whereNull('affiliation_type')
                                            );
                                    };

                                    if ($templateId !== null) {
                                        $matchQuery->orWhere($legacyClosure);
                                    } else {
                                        $matchQuery->where($legacyClosure);
                                    }
                                }
                            });
                        });
                });
        });
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isArchived(): bool
    {
        return $this->status === self::STATUS_ARCHIVED;
    }

    public function getImageUrlAttribute(): ?string
    {
        $path = $this->normalizedImageStoragePath();
        if ($path === null) {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://', '/media/'])) {
            return $path;
        }

        return route('broadcast-images.show', ['path' => $path], false);
    }

    private function normalizedImageStoragePath(): ?string
    {
        $path = trim((string) ($this->image_path ?? ''));
        if ($path === '') {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://', '/media/'])) {
            return $path;
        }

        return BroadcastMediaPath::canonicalizeStoredPath($path);
    }
}
