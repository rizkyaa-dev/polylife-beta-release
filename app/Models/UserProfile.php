<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use UnexpectedValueException;

class UserProfile extends Model
{
    protected $fillable = [
        'user_id',
        'display_name',
        'avatar_path',
        'bio',
        'phone',
        'date_of_birth',
        'gender',
        'location',
        'theme_preference',
        'timezone',
        'locale',
        'preferences',
    ];

    protected $hidden = [
        'phone',
        'date_of_birth',
        'phone_encrypted',
        'birth_month_day_encrypted',
        'birth_year',
    ];

    protected $casts = [
        'phone_encrypted' => 'encrypted',
        'birth_month_day_encrypted' => 'encrypted',
        'birth_year' => 'integer',
        'preferences' => 'array',
    ];

    public function getPhoneAttribute(?string $legacy): ?string
    {
        return $this->phone_encrypted ?? $legacy;
    }

    public function setPhoneAttribute(?string $value): void
    {
        $this->phone_encrypted = $value;
        $this->attributes['phone'] = null;
    }

    public function getDateOfBirthAttribute(?string $legacy): ?Carbon
    {
        $monthDay = $this->birth_month_day_encrypted;
        if ($monthDay === null && $this->birth_year === null) {
            return $legacy === null ? null : $this->asDate($legacy);
        }

        if (! preg_match('/^(\d{2})-(\d{2})$/D', (string) $monthDay, $parts)
            || ! checkdate((int) $parts[1], (int) $parts[2], (int) $this->birth_year)) {
            throw new UnexpectedValueException('Invalid stored birth date.');
        }

        return $this->asDate(sprintf('%04d-%s', $this->birth_year, $monthDay));
    }

    public function setDateOfBirthAttribute(mixed $value): void
    {
        $date = $value === null || $value === '' ? null : $this->asDate($value);
        $this->birth_year = $date?->year;
        $this->birth_month_day_encrypted = $date?->format('m-d');
        $this->attributes['date_of_birth'] = null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function avatar(): HasOne
    {
        return $this->hasOne(UserProfileAvatar::class, 'user_id', 'user_id');
    }

    public function getAvatarUrlAttribute(): ?string
    {
        $avatarUpdatedAt = $this->relationLoaded('avatar')
            ? $this->avatar?->updated_at
            : $this->avatar()->value('updated_at');

        if ($avatarUpdatedAt) {
            return route('profile.avatar.show', [
                'user' => $this->user_id,
                'v' => strtotime((string) $avatarUpdatedAt) ?: null,
            ], false);
        }

        if (! $this->avatar_path) {
            return null;
        }

        return Storage::disk('public')->url($this->avatar_path);
    }
}
