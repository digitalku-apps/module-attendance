<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance;

use Closure;
use Digitalku\Modules\Attendance\Contracts\AttendanceSource;
use Digitalku\Modules\Attendance\Contracts\ClosesAttendance;
use Digitalku\Modules\Attendance\Models\AttendanceCheckin;
use Digitalku\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Opens, extends and closes sessions and records check-ins. All times are server times;
 * sessions past closes_at count as closed on read (no scheduler needed).
 */
class Attendance
{
    /** Code alphabet without look-alikes (no 0/O, 1/I/L). */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const CODE_LENGTH = 6;

    public const PERMISSION_HOST = 'attendance.sessions.host';

    public const PERMISSION_CHECKIN = 'attendance.sessions.checkin';

    public const PERMISSION_SETTINGS = 'attendance.sessions.settings';

    /** @var (Closure(): string)|null */
    private static ?Closure $codeGenerator = null;

    public function __construct(private readonly AttendanceRegistry $registry) {}

    /** Replace the random code generator (tests). */
    public static function generateCodesUsing(?Closure $generator): void
    {
        self::$codeGenerator = $generator;
    }

    public function canHost(?Authenticatable $user, string $source, string $subjectId): bool
    {
        return $user instanceof Authorizable && $user->can(self::PERMISSION_HOST)
            && $this->registry->has($source) && $this->registry->get($source)->canHost($user, $subjectId);
    }

    /** The open session of a subject, if any (closing expired ones on the way). */
    public function current(string $source, string $subjectId): ?AttendanceSession
    {
        $sessions = AttendanceSession::query()->where('source', $source)->where('subject_id', $subjectId)
            ->whereNull('closed_at')->orderByDesc('id')->get();
        $open = null;
        foreach ($sessions as $session) {
            if ($session->isOpen()) {
                $open ??= $session;
            } else {
                $this->closeExpired($session);
            }
        }

        return $open;
    }

    /** Most recent session of a subject, open or not. */
    public function latest(string $source, string $subjectId): ?AttendanceSession
    {
        return AttendanceSession::query()->where('source', $source)->where('subject_id', $subjectId)->orderByDesc('id')->first();
    }

    /**
     * Open check-in for a subject; returns the already open session if there is one.
     *
     * @param  array{minutes?: int, rotate_seconds?: int, latitude?: float|null, longitude?: float|null, radius_m?: int|null}  $options
     *
     * @throws AuthorizationException
     */
    public function open(Authenticatable $host, string $source, string $subjectId, array $options = []): AttendanceSession
    {
        if (! $this->canHost($host, $source, $subjectId)) {
            throw new AuthorizationException;
        }
        if (($existing = $this->current($source, $subjectId)) !== null) {
            return $existing;
        }

        $minutes = max(1, min(600, (int) ($options['minutes'] ?? setting('attendance.defaults.duration', 15))));
        $rotate = (int) ($options['rotate_seconds'] ?? setting('attendance.defaults.rotate_seconds', 0));
        $rotate = $rotate > 0 ? max(10, min(3600, $rotate)) : 0;
        $lat = $options['latitude'] ?? null;
        $lng = $options['longitude'] ?? null;
        $radius = $options['radius_m'] ?? null;
        $geofence = $lat !== null && $lng !== null && $radius !== null && $radius > 0;

        return DB::transaction(function () use ($host, $source, $subjectId, $minutes, $rotate, $geofence, $lat, $lng, $radius) {
            $now = now();

            return AttendanceSession::query()->create([
                'source' => $source,
                'subject_id' => $subjectId,
                'user_id' => $host->getAuthIdentifier(),
                'code' => $rotate > 0 ? null : $this->uniqueCode(),
                'secret' => Str::random(40),
                'rotate_seconds' => $rotate,
                'opens_at' => $now,
                'closes_at' => $now->copy()->addMinutes($minutes),
                'latitude' => $geofence ? round((float) $lat, 7) : null,
                'longitude' => $geofence ? round((float) $lng, 7) : null,
                'radius_m' => $geofence ? max(10, (int) $radius) : null,
            ]);
        });
    }

    /** Push closes_at further (from now if it already passed while still not closed). */
    public function extend(AttendanceSession $session, int $minutes): AttendanceSession
    {
        if ($session->closed_at !== null) {
            return $session;
        }
        $base = $session->closes_at->greaterThan(now()) ? $session->closes_at : now();
        $session->update(['closes_at' => $base->copy()->addMinutes(max(1, min(600, $minutes)))]);

        return $session;
    }

    /** Close now (host). Fires the source's onClose once. */
    public function close(AttendanceSession $session): AttendanceSession
    {
        $this->markClosed($session, now()->lessThan($session->closes_at) ? now() : $session->closes_at);

        return $session;
    }

    /** Record an expired session as closed at its closes_at; true when this call closed it. */
    public function closeExpired(AttendanceSession $session): bool
    {
        if ($session->closed_at !== null || now()->lessThan($session->closes_at)) {
            return false;
        }

        return $this->markClosed($session, $session->closes_at);
    }

    /** The code participants type now (fixed, or the current rotating window). */
    public function codeFor(AttendanceSession $session, ?Carbon $at = null): string
    {
        if (! $session->rotates()) {
            return (string) $session->code;
        }

        return $this->rotatingCode($session, $this->window($session, $at ?? now()));
    }

    /** Seconds until the shown rotating code changes (0 for fixed codes). */
    public function secondsToRotation(AttendanceSession $session): int
    {
        if (! $session->rotates()) {
            return 0;
        }
        $elapsed = max(0, (int) $session->opens_at->diffInSeconds(now(), true));

        return $session->rotate_seconds - ($elapsed % $session->rotate_seconds);
    }

    /** Uppercase, drop spaces and dashes. */
    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', $code));
    }

    /**
     * Find the open session a code belongs to.
     *
     * @throws CheckInException invalid | closed
     */
    public function match(string $code): AttendanceSession
    {
        $code = self::normalize($code);
        if (preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/', $code) !== 1) {
            throw new CheckInException('invalid');
        }

        $closed = false;
        // Fixed codes: unique among open sessions.
        foreach (AttendanceSession::query()->where('code', $code)->where('rotate_seconds', 0)->whereNull('closed_at')->orderByDesc('id')->get() as $session) {
            if (! hash_equals((string) $session->code, $code)) {
                continue;
            }
            if ($session->isOpen()) {
                return $session;
            }
            $this->closeExpired($session);
            $closed = true;
        }

        // Rotating codes: the current or previous window of any open rotating session.
        foreach (AttendanceSession::query()->open()->where('rotate_seconds', '>', 0)->orderByDesc('id')->get() as $session) {
            $window = $this->window($session, now());
            // Both windows are always compared (no early exit) to keep timing uniform.
            $current = hash_equals($this->rotatingCode($session, $window), $code);
            $previous = $window > 0 && hash_equals($this->rotatingCode($session, $window - 1), $code);
            if ($current || $previous) {
                return $session;
            }
        }

        if ($closed || AttendanceSession::query()->where('code', $code)->whereNotNull('closed_at')->where('closed_at', '>', now()->subDay())->exists()) {
            throw new CheckInException('closed');
        }

        throw new CheckInException('invalid');
    }

    /**
     * Check a user in with a code. Idempotent: a second check-in returns $already = true and writes nothing.
     *
     * @throws CheckInException
     */
    public function checkIn(Authenticatable $user, string $code, ?float $latitude = null, ?float $longitude = null, ?string $ip = null, ?string $userAgent = null): CheckInResult
    {
        if (! $user instanceof Authorizable || ! $user->can(self::PERMISSION_CHECKIN)) {
            throw new CheckInException('forbidden');
        }
        $session = $this->match($code);
        if (! $this->registry->has($session->source)) {
            throw new CheckInException('invalid');
        }
        $source = $this->registry->get($session->source);
        $label = $source->label($session->subject_id);

        if (($existing = $this->existing($session, $user)) !== null) {
            return new CheckInResult($session, $existing, $label, true);
        }

        $eligible = $source->canCheckIn($user, $session->subject_id);
        if ($eligible !== true) {
            throw new CheckInException('not_eligible', is_string($eligible) && $eligible !== '' ? $eligible : null);
        }

        $distance = null;
        if ($session->requiresLocation()) {
            if ($latitude === null || $longitude === null || abs($latitude) > 90 || abs($longitude) > 180) {
                throw new CheckInException('location_required');
            }
            $distance = self::distance((float) $session->latitude, (float) $session->longitude, $latitude, $longitude);
            if ($distance > (int) $session->radius_m) {
                throw new CheckInException('outside', __('attendance::attendance.err.outside', ['distance' => (int) round($distance), 'radius' => $session->radius_m]));
            }
        }

        try {
            $checkin = DB::transaction(function () use ($session, $user, $source, $ip, $userAgent, $latitude, $longitude, $distance) {
                $checkin = AttendanceCheckin::query()->create([
                    'session_id' => $session->id,
                    'user_id' => $user->getAuthIdentifier(),
                    'checked_in_at' => now(),
                    'ip' => $ip,
                    'user_agent_hash' => $userAgent !== null && $userAgent !== '' ? hash('sha256', $userAgent) : null,
                    'latitude' => $session->requiresLocation() ? $latitude : null,
                    'longitude' => $session->requiresLocation() ? $longitude : null,
                    'distance_m' => $distance !== null ? (int) round($distance) : null,
                ]);
                $source->checkIn($user, $session->subject_id, $session);

                return $checkin;
            });
        } catch (UniqueConstraintViolationException) {
            // Same user, two requests at once: the other one won.
            $existing = $this->existing($session, $user) ?? throw new RuntimeException('Check-in race could not be resolved.');

            return new CheckInResult($session, $existing, $label, true);
        }

        return new CheckInResult($session, $checkin, $label, false);
    }

    /**
     * Participants checked in to a session, newest first.
     *
     * @return list<array{user_id: int, name: string, at: Carbon}>
     */
    public function participants(AttendanceSession $session): array
    {
        $checkins = AttendanceCheckin::query()->where('session_id', $session->id)->orderByDesc('checked_in_at')->orderByDesc('id')->get();
        $model = config('auth.providers.users.model');
        $users = is_string($model) && class_exists($model)
            ? $model::query()->whereKey($checkins->pluck('user_id')->all())->get()->keyBy(fn ($u) => $u->getKey())
            : collect();
        $source = $this->registry->has($session->source) ? $this->registry->get($session->source) : null;

        return $checkins->map(function (AttendanceCheckin $c) use ($users, $source, $session) {
            $user = $users->get($c->user_id);
            $name = match (true) {
                $user === null => '#'.$c->user_id,
                $source instanceof Contracts\DescribesParticipants => $source->participantLabel($user, $session->subject_id),
                default => (string) ($user->getAttribute('name') ?? '#'.$c->user_id),
            };

            return ['user_id' => $c->user_id, 'name' => $name, 'at' => $c->checked_in_at];
        })->values()->all();
    }

    public function count(AttendanceSession $session): int
    {
        return AttendanceCheckin::query()->where('session_id', $session->id)->count();
    }

    public function source(AttendanceSession $session): ?AttendanceSource
    {
        return $this->registry->has($session->source) ? $this->registry->get($session->source) : null;
    }

    /** Great-circle distance in meters (haversine). */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    private function existing(AttendanceSession $session, Authenticatable $user): ?AttendanceCheckin
    {
        return AttendanceCheckin::query()->where('session_id', $session->id)->where('user_id', $user->getAuthIdentifier())->first();
    }

    private function markClosed(AttendanceSession $session, Carbon $at): bool
    {
        $closed = DB::transaction(function () use ($session, $at) {
            $fresh = AttendanceSession::query()->whereKey($session->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->closed_at !== null) {
                return false; // someone else closed it
            }
            $fresh->update(['closed_at' => $at]); // audited

            return true;
        });
        $session->refresh();
        if (! $closed) {
            return false;
        }

        $source = $this->source($session);
        if ($source instanceof ClosesAttendance) {
            $source->onClose($session);
        }

        return true;
    }

    private function window(AttendanceSession $session, Carbon $at): int
    {
        return intdiv(max(0, (int) $session->opens_at->diffInSeconds($at, true)), max(1, $session->rotate_seconds));
    }

    private function rotatingCode(AttendanceSession $session, int $window): string
    {
        $bytes = hash_hmac('sha256', $session->ulid.'|'.$window, $session->secret.'|'.config('app.key'), true);
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[ord($bytes[$i]) % strlen(self::ALPHABET)];
        }

        return $code;
    }

    private function uniqueCode(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = self::$codeGenerator !== null ? (string) (self::$codeGenerator)() : $this->randomCode();
            $taken = AttendanceSession::query()->where('code', $code)->whereNull('closed_at')->get()->contains(fn (AttendanceSession $s) => $s->isOpen());
            if (! $taken) {
                return $code;
            }
        }

        throw new RuntimeException('Could not generate a unique attendance code.');
    }

    private function randomCode(): string
    {
        $code = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }
}
