# Module Attendance (self check-in)

Self check-in with a **code or QR** opened by the instructor (host). It is generic: the module does not know what a
"meeting", "class" or "student" is — the application registers an **attendance source** (`AttendanceSource`)
that answers who may open a session, who may check in, and writes its own attendance record.
Used by app-siakad-kampus (lecture meetings) and later app-siakad-sekolah.

## Features

- **Host** (a Livewire component the application embeds in its meeting page): open a session (length in minutes),
  a large 6-character code + a **QR** (containing a check-in link with the code), a countdown, a live count of those present
  `12 / 30` (polling), a list of names, extend, close, and full screen for a projector.
- **A rotating code** (optional): the code & QR change every N seconds so a photo of the QR cannot be shared;
  the previous period's code is still accepted (network/poll tolerance).
- **A location limit** (optional): the host browser's location when opening the session + a radius; participants outside the radius
  are rejected (haversine). A participant's location is only requested when the session needs it.
- **Participants**: the **Self check-in** page (enter the code) and the QR link `…/c/{code}` (after signing in it shows
  the target session straight away, one tap "I am present"). Phone-friendly, correct RTL.
- A session closes automatically once `closes_at` has passed (checked when read, no scheduler needed). The host can
  close it earlier. An optional `onClose` is called once (e.g. mark those who have not checked in as absent).
- Security: time always comes from the server; only those who pass `canHost` can host; only signed-in users with
  the permission can check in; a limit of 10 attempts/minute per user+IP; code comparison with `hash_equals`; one check-in per
  user per session (a unique index, safe against races); open/extend/close are recorded in the audit log.

## Registering a source (in the application)

```php
use Digitalku\Modules\Attendance\AttendanceRegistry;

public function boot(): void
{
    app(AttendanceRegistry::class)
        ->source('siakad.pertemuan', PertemuanSource::class)
        // optional: where the "Self check-in" menu goes, or hide it (visible: false)
        ->menu(group: 'siakad-saya', order: 25, when: fn ($user) => $user->mahasiswa()->exists());
}
```

An example source for a "pertemuan" (meeting) model:

```php
use Digitalku\Modules\Attendance\Contracts\AttendanceSource;
use Digitalku\Modules\Attendance\Contracts\ClosesAttendance;      // optional
use Digitalku\Modules\Attendance\Contracts\DescribesParticipants; // optional
use Digitalku\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Contracts\Auth\Authenticatable;

class PertemuanSource implements AttendanceSource, ClosesAttendance, DescribesParticipants
{
    public function canHost(Authenticatable $user, string $subjectId): bool
    {
        $p = Pertemuan::find($subjectId);

        return $p !== null && app(Akses::class)->canEdit($user, $p->kelas);
    }

    public function label(string $subjectId): string
    {
        $p = Pertemuan::with('kelas')->findOrFail($subjectId);

        return "{$p->kelas->label()} · Meeting {$p->ke}";
    }

    public function canCheckIn(Authenticatable $user, string $subjectId): bool|string
    {
        $mhs = Mahasiswa::where('user_id', $user->getAuthIdentifier())->first();
        if ($mhs === null || ! Kehadiran::peserta(Pertemuan::findOrFail($subjectId)->kelas)->contains($mhs)) {
            return false;                       // the default "not registered" message
        }

        return $mhs->status === 'aktif' ?: 'Your status is not active.'; // a string = the reason shown to the user
    }

    public function checkIn(Authenticatable $user, string $subjectId, AttendanceSession $session): void
    {
        $mhs = Mahasiswa::where('user_id', $user->getAuthIdentifier())->firstOrFail();
        Presensi::updateOrCreate(                // idempotent
            ['pertemuan_id' => (int) $subjectId, 'mahasiswa_id' => $mhs->id],
            ['status' => 'hadir', 'keterangan' => 'Self check-in'],
        );
    }

    public function expectedCount(string $subjectId): ?int
    {
        return Kehadiran::peserta(Pertemuan::findOrFail($subjectId)->kelas)->count();
    }

    public function onClose(AttendanceSession $session): void
    {
        // E.g. leave it, or mark those who have not checked in as absent.
    }

    public function participantLabel(Authenticatable $user, string $subjectId): string
    {
        $mhs = Mahasiswa::where('user_id', $user->getAuthIdentifier())->first();

        return $mhs ? "{$mhs->nim} · {$mhs->nama}" : (string) $user->name;
    }
}
```

Embed the host panel in the meeting page (shown only to those who pass `canHost` + the host permission):

```blade
<livewire:dk-attendance-host source="siakad.pertemuan" :subject="$pertemuan->id" />
```

Give permissions to the application's roles (the Super Admin automatically gets `attendance.*`):

```php
$permissions->grant('dosen', ['attendance.sessions.host'])
    ->grant('mahasiswa', ['attendance.sessions.checkin'])
    ->grant('baak', ['attendance.sessions.settings']);
```

## API

| | |
|---|---|
| Contracts | `Contracts\AttendanceSource` (required), `Contracts\ClosesAttendance`, `Contracts\DescribesParticipants` (optional) |
| Registry | `AttendanceRegistry::source(string $key, class-string\|AttendanceSource)`, `menu(?group, ?order, ?when, visible)` |
| Service | `Attendance`: `open()`, `extend()`, `close()`, `current()`, `codeFor()`, `match()`, `checkIn()`, `participants()`, `count()` |
| Livewire | `dk-attendance-host` — props `source` (string), `subject` (string\|int) |
| Routes | `dk.attendance.admin.index` (GET `/admin/attendance`), `dk.attendance.admin.code` (GET `/admin/attendance/c/{code}`), `dk.attendance.admin.store` (POST, throttle `dk-attendance-checkin`) |
| Permissions | `attendance.sessions.checkin`, `attendance.sessions.host`, `attendance.sessions.settings` |
| Settings | `attendance.defaults.duration` (15), `.rotate_seconds` (0 = off, min 10), `.geofence` (false), `.radius` (100) |
| Tables | `dk_attendance_sessions`, `dk_attendance_checkins` |

## Design notes

- The participant routes are in `routes/admin.php` (the `/admin` panel, core's admin layout), because students/pupils in
  Digitalku apps use the same panel (the "Me" menu); they automatically get `auth`, locale and the 2FA gate.
  From a QR without being signed in → the login page → back to the QR link.
- Permissions use core's `{group}.{resource}.{action}` format, hence `attendance.sessions.*` (not `attendance.checkin`).
- A session uses a bigint `id` + a public `ulid` column: core's audit log uses a bigint morph.
- A fixed code: unique among sessions that are still open (it may be reused after closing). A rotating code:
  HMAC(session secret + APP_KEY, period) → not stored, the `code` column is null.
- The module records its own check-in log (`dk_attendance_checkins`: time, IP, a user-agent hash, location &
  distance when geofenced) for the host's count; the official attendance record is still written by the application through `checkIn()`.

## Development

```bash
composer install
vendor/bin/pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
```
