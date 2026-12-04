<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance\Contracts;

use Digitalku\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What an app tells the attendance module about one kind of subject
 * (a class meeting, a lesson, an event...). Registered under a key:
 *
 *   app(AttendanceRegistry::class)->source('siakad.pertemuan', PertemuanSource::class);
 *
 * Subject IDs are passed as strings (int or ULID keys both fit).
 */
interface AttendanceSource
{
    /** May this user open / extend / close check-in for the subject (e.g. the lecturer of the class)? */
    public function canHost(Authenticatable $user, string $subjectId): bool;

    /** Human label shown to host and participants, e.g. "IF101 A · Pertemuan 3". */
    public function label(string $subjectId): string;

    /**
     * May this user check in (e.g. enrolled in the class)?
     * true = yes; false = no (generic message); string = no, with this reason shown to the user.
     */
    public function canCheckIn(Authenticatable $user, string $subjectId): bool|string;

    /**
     * Write the app's own attendance record (e.g. status "hadir"). Runs inside a DB transaction,
     * at most once per user and session; must still be idempotent (safe to run again).
     */
    public function checkIn(Authenticatable $user, string $subjectId, AttendanceSession $session): void;

    /** Number of participants expected (for "12 / 30"), or null when unknown. */
    public function expectedCount(string $subjectId): ?int;
}
