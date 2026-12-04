<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance;

use Digitalku\Modules\Attendance\Models\AttendanceCheckin;
use Digitalku\Modules\Attendance\Models\AttendanceSession;

/** Outcome of a successful check-in; $already = the user had checked in before (nothing written again). */
final readonly class CheckInResult
{
    public function __construct(
        public AttendanceSession $session,
        public AttendanceCheckin $checkin,
        public string $label,
        public bool $already,
    ) {}
}
