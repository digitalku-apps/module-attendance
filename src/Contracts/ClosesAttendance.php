<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance\Contracts;

use Digitalku\Modules\Attendance\Models\AttendanceSession;

/**
 * Optional: implement on a source to react once when a session closes
 * (closed by the host or expired), e.g. mark everyone not checked in as absent.
 */
interface ClosesAttendance
{
    public function onClose(AttendanceSession $session): void;
}
