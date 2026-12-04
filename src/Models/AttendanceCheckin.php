<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One participant's check-in to a session (log kept by the module; the app writes its own record too).
 *
 * @property int $id
 * @property int $session_id
 * @property int $user_id
 * @property Carbon $checked_in_at
 * @property string|null $ip
 * @property string|null $user_agent_hash
 * @property float|null $latitude
 * @property float|null $longitude
 * @property int|null $distance_m
 * @property-read AttendanceSession|null $session
 */
class AttendanceCheckin extends Model
{
    public $timestamps = false;

    protected $table = 'dk_attendance_checkins';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime', 'latitude' => 'float', 'longitude' => 'float', 'distance_m' => 'integer'];
    }

    /** @return BelongsTo<AttendanceSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class, 'session_id');
    }
}
