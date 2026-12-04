<?php

namespace Digitalku\Modules\Attendance\Tests\Fixtures;

use Digitalku\Modules\Attendance\Contracts\AttendanceSource;
use Digitalku\Modules\Attendance\Contracts\ClosesAttendance;
use Digitalku\Modules\Attendance\Contracts\DescribesParticipants;
use Digitalku\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Contracts\Auth\Authenticatable;

/** A "meeting" source kept in memory: hosts and participants by user id. */
class FakeSource implements AttendanceSource, ClosesAttendance, DescribesParticipants
{
    /** @var list<int> */
    public static array $hosts = [];

    /** @var array<int, true|string> user id => true or refusal reason */
    public static array $participants = [];

    /** @var list<array{user: int, subject: string}> */
    public static array $writes = [];

    /** @var list<string> */
    public static array $closed = [];

    public static function reset(): void
    {
        self::$hosts = self::$participants = self::$writes = self::$closed = [];
    }

    public function canHost(Authenticatable $user, string $subjectId): bool
    {
        return in_array($user->getAuthIdentifier(), self::$hosts, true);
    }

    public function label(string $subjectId): string
    {
        return 'IF101 A · Pertemuan '.$subjectId;
    }

    public function canCheckIn(Authenticatable $user, string $subjectId): bool|string
    {
        return self::$participants[$user->getAuthIdentifier()] ?? false;
    }

    public function checkIn(Authenticatable $user, string $subjectId, AttendanceSession $session): void
    {
        self::$writes[] = ['user' => (int) $user->getAuthIdentifier(), 'subject' => $subjectId];
    }

    public function expectedCount(string $subjectId): ?int
    {
        return count(self::$participants);
    }

    public function onClose(AttendanceSession $session): void
    {
        self::$closed[] = $session->ulid;
    }

    public function participantLabel(Authenticatable $user, string $subjectId): string
    {
        return 'NIM-'.$user->getAuthIdentifier().' · '.$user->getAttribute('name');
    }
}
