<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance\Models;

use Digitalku\Core\Audit\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A check-in window opened by a host for one subject of a source.
 *
 * @property int $id
 * @property string $ulid
 * @property string $source
 * @property string $subject_id
 * @property int|null $user_id
 * @property string|null $code
 * @property string $secret
 * @property int $rotate_seconds
 * @property Carbon $opens_at
 * @property Carbon $closes_at
 * @property Carbon|null $closed_at
 * @property float|null $latitude
 * @property float|null $longitude
 * @property int|null $radius_m
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AttendanceSession extends Model
{
    use Auditable, HasUlids;

    protected $table = 'dk_attendance_sessions';

    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected function casts(): array
    {
        return [
            'opens_at' => 'datetime', 'closes_at' => 'datetime', 'closed_at' => 'datetime',
            'rotate_seconds' => 'integer', 'radius_m' => 'integer', 'latitude' => 'float', 'longitude' => 'float',
        ];
    }

    protected function auditOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['source', 'subject_id', 'user_id', 'rotate_seconds', 'closes_at', 'closed_at', 'radius_m'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /** @return HasMany<AttendanceCheckin, $this> */
    public function checkins(): HasMany
    {
        return $this->hasMany(AttendanceCheckin::class, 'session_id');
    }

    /** Open by server time: not closed by the host and not past closes_at. */
    public function isOpen(): bool
    {
        return $this->closed_at === null && now()->lessThan($this->closes_at);
    }

    public function rotates(): bool
    {
        return $this->rotate_seconds > 0;
    }

    public function requiresLocation(): bool
    {
        return $this->radius_m !== null && $this->latitude !== null && $this->longitude !== null;
    }

    public function secondsLeft(): int
    {
        return $this->isOpen() ? max(0, (int) now()->diffInSeconds($this->closes_at, true)) : 0;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at')->where('closes_at', '>', now());
    }
}
