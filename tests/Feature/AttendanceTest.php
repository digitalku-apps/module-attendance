<?php

use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Core\Menu\MenuRegistry;
use Digitalku\Modules\Attendance\Attendance;
use Digitalku\Modules\Attendance\AttendanceRegistry;
use Digitalku\Modules\Attendance\CheckInException;
use Digitalku\Modules\Attendance\Livewire\HostPanel;
use Digitalku\Modules\Attendance\Models\AttendanceCheckin;
use Digitalku\Modules\Attendance\Models\AttendanceSession;
use Digitalku\Modules\Attendance\QrCode;
use Digitalku\Modules\Attendance\Tests\Fixtures\FakeSource;
use Digitalku\Modules\Attendance\Tests\Fixtures\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    FakeSource::reset();
    Attendance::generateCodesUsing(null);
    app(AttendanceRegistry::class)->source('fake.meeting', FakeSource::class);
});

afterEach(fn () => Attendance::generateCodesUsing(null));

function attendanceHost(): User
{
    $host = attendanceUser('host');
    FakeSource::$hosts[] = $host->id;

    return $host;
}

/** @param  array<string, mixed>  $options */
function openSession(User $host, string $subject = '3', array $options = []): AttendanceSession
{
    return app(Attendance::class)->open($host, 'fake.meeting', $subject, $options);
}

function participant(true|string $eligible = true): User
{
    $user = attendanceUser('participant');
    FakeSource::$participants[$user->id] = $eligible;

    return $user;
}

it('lets a host open a session from the embedded panel, and nobody else', function () {
    $host = attendanceHost();

    Livewire::actingAs($host)->test(HostPanel::class, ['source' => 'fake.meeting', 'subject' => 3])
        ->assertSee('IF101 A · Pertemuan 3')
        ->set('minutes', 20)
        ->call('open')
        ->assertSee(AttendanceSession::query()->value('code'));

    $session = AttendanceSession::query()->sole();
    expect($session->user_id)->toBe($host->id)->and($session->subject_id)->toBe('3')
        ->and((int) $session->opens_at->diffInMinutes($session->closes_at))->toBe(20)
        ->and($session->code)->toMatch('/^['.Attendance::ALPHABET.']{6}$/');

    // Opening again returns the same open session.
    expect(openSession($host)->id)->toBe($session->id);

    // Permission but not this subject's host: the panel stays empty and actions are refused.
    $other = attendanceUser('host');
    Livewire::actingAs($other)->test(HostPanel::class, ['source' => 'fake.meeting', 'subject' => 3])
        ->assertDontSee('IF101 A')->call('open')->assertForbidden();
    expect(fn () => openSession($other, '4'))->toThrow(AuthorizationException::class);

    // Host of the subject but without attendance.sessions.host.
    $student = participant();
    FakeSource::$hosts[] = $student->id;
    expect(fn () => openSession($student, '5'))->toThrow(AuthorizationException::class);
});

it('keeps fixed codes unique among open sessions and reuses them once closed', function () {
    $host = attendanceHost();
    $codes = ['AAAAAA', 'AAAAAA', 'BBBBBB', 'AAAAAA'];
    Attendance::generateCodesUsing(function () use (&$codes) {
        return array_shift($codes);
    });

    $first = openSession($host, '1');
    $second = openSession($host, '2');
    expect($first->code)->toBe('AAAAAA')->and($second->code)->toBe('BBBBBB');

    app(Attendance::class)->close($first);
    expect(openSession($host, '3')->code)->toBe('AAAAAA');

    // Random codes only use the unambiguous alphabet.
    Attendance::generateCodesUsing(null);
    foreach (range(10, 30) as $s) {
        expect(openSession($host, (string) $s)->code)->not->toMatch('/[01OIL]/');
    }
});

it('checks a participant in once through the source, idempotently', function () {
    $session = openSession(attendanceHost());
    $student = participant();

    $this->actingAs($student)->withHeader('User-Agent', 'PhoneBrowser/1.0')
        ->post(route('dk.attendance.admin.store'), ['code' => strtolower($session->code)])
        ->assertRedirect(route('dk.attendance.admin.index'))
        ->assertSessionHas('dk-attendance.result', fn ($r) => $r['already'] === false && $r['label'] === 'IF101 A · Pertemuan 3');

    $this->actingAs($student)->post(route('dk.attendance.admin.store'), ['code' => $session->code])
        ->assertSessionHas('dk-attendance.result', fn ($r) => $r['already'] === true);

    expect(FakeSource::$writes)->toBe([['user' => $student->id, 'subject' => '3']]);
    $checkin = AttendanceCheckin::query()->sole();
    expect($checkin->user_id)->toBe($student->id)->and($checkin->ip)->toBe('127.0.0.1')
        ->and($checkin->user_agent_hash)->toBe(hash('sha256', 'PhoneBrowser/1.0'));

    $this->actingAs($student)->get(route('dk.attendance.admin.index'))->assertOk()->assertSee(__('attendance::attendance.already_title'));
});

it('rejects wrong, expired and closed codes', function () {
    $host = attendanceHost();
    $session = openSession($host, '3', ['minutes' => 10]);
    $student = participant();

    $this->actingAs($student)->post(route('dk.attendance.admin.store'), ['code' => 'ZZZZZZ'])
        ->assertSessionHasErrors(['code' => __('attendance::attendance.err.invalid')]);
    $this->actingAs($student)->post(route('dk.attendance.admin.store'), ['code' => 'not a code!'])
        ->assertSessionHasErrors(['code' => __('attendance::attendance.err.invalid')]);

    $this->travel(11)->minutes();
    $this->actingAs($student)->post(route('dk.attendance.admin.store'), ['code' => $session->code])
        ->assertSessionHasErrors(['code' => __('attendance::attendance.err.closed')]);
    expect($session->refresh()->closed_at)->not->toBeNull()
        ->and(FakeSource::$closed)->toBe([$session->ulid]); // onClose fired once on read

    $this->travelBack();
    $again = openSession($host, '4');
    app(Attendance::class)->close($again);
    app(Attendance::class)->close($again);
    expect(FakeSource::$closed)->toHaveCount(2);
    $this->actingAs($student)->post(route('dk.attendance.admin.store'), ['code' => $again->code])
        ->assertSessionHasErrors(['code' => __('attendance::attendance.err.closed')]);

    expect(FakeSource::$writes)->toBe([])->and(AttendanceCheckin::query()->count())->toBe(0);
});

it('refuses participants the source does not accept, or without the permission', function () {
    $session = openSession(attendanceHost());

    $this->actingAs(participant(false))->post(route('dk.attendance.admin.store'), ['code' => $session->code])
        ->assertSessionHasErrors(['code' => __('attendance::attendance.err.not_eligible')]);
    $this->actingAs(participant('Status Anda cuti.'))->post(route('dk.attendance.admin.store'), ['code' => $session->code])
        ->assertSessionHasErrors(['code' => 'Status Anda cuti.']);

    $outsider = attendanceUser('none');
    $this->actingAs($outsider)->post(route('dk.attendance.admin.store'), ['code' => $session->code])->assertForbidden();
    $this->actingAs($outsider)->get(route('dk.attendance.admin.index'))->assertForbidden();
    auth()->logout();
    $this->get(route('dk.attendance.admin.code', ['code' => $session->code]))->assertRedirect();

    expect(FakeSource::$writes)->toBe([]);
});

it('rate limits check-in attempts per user and IP', function () {
    RateLimiter::clear('dk-attendance');
    $student = participant();
    foreach (range(1, 10) as $i) {
        $this->actingAs($student)->post(route('dk.attendance.admin.store'), ['code' => 'ZZZZZZ'])->assertRedirect();
    }
    $this->actingAs($student)->post(route('dk.attendance.admin.store'), ['code' => 'ZZZZZZ'])->assertStatus(429);

    // Another user on another IP is not affected.
    $this->actingAs(participant())->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
        ->post(route('dk.attendance.admin.store'), ['code' => 'ZZZZZZ'])->assertRedirect();
});

it('rotates the code and accepts the current or previous window only', function () {
    $session = openSession(attendanceHost(), '3', ['rotate_seconds' => 30]);
    $attendance = app(Attendance::class);
    expect($session->code)->toBeNull();

    $first = $attendance->codeFor($session);
    $this->travel(35)->seconds();
    $second = $attendance->codeFor($session);
    expect($second)->not->toBe($first)->and($attendance->match($first)->id)->toBe($session->id); // previous window still ok

    $this->travel(30)->seconds();
    expect(fn () => $attendance->match($first))->toThrow(CheckInException::class)
        ->and($attendance->match($second)->id)->toBe($session->id);

    $student = participant();
    expect($attendance->checkIn($student, $attendance->codeFor($session))->already)->toBeFalse();
});

it('enforces the geofence when the session has one', function () {
    // Host at the campus; ~55 m and ~1.1 km away.
    $session = openSession(attendanceHost(), '3', ['latitude' => -6.890000, 'longitude' => 107.610000, 'radius_m' => 100]);
    expect($session->requiresLocation())->toBeTrue();
    $near = participant();
    $far = participant();

    $this->actingAs($far)->post(route('dk.attendance.admin.store'), ['code' => $session->code])
        ->assertSessionHasErrors(['code' => __('attendance::attendance.err.location_required')])
        ->assertSessionHas('dk-attendance.needs_location', true);

    $this->actingAs($far)->post(route('dk.attendance.admin.store'), ['code' => $session->code, 'latitude' => -6.900000, 'longitude' => 107.610000])
        ->assertSessionHasErrors('code');
    expect(session('errors')->first('code'))->toContain('100');

    $this->actingAs($near)->post(route('dk.attendance.admin.store'), ['code' => $session->code, 'latitude' => -6.890500, 'longitude' => 107.610000])
        ->assertSessionHas('dk-attendance.result');
    $checkin = AttendanceCheckin::query()->sole();
    expect($checkin->user_id)->toBe($near->id)->and($checkin->distance_m)->toBeBetween(50, 60);

    expect(Attendance::distance(0, 0, 0, 1))->toBeGreaterThan(111000)->toBeLessThan(111400);
});

it('shows the host a live count, the participants and a QR of the check-in link', function () {
    $host = attendanceHost();
    $session = openSession($host);
    $a = participant();
    participant(); // expected but not checked in
    app(Attendance::class)->checkIn($a, $session->code);

    $url = route('dk.attendance.admin.code', ['code' => $session->code]);
    Livewire::actingAs($host)->test(HostPanel::class, ['source' => 'fake.meeting', 'subject' => '3'])
        ->assertSee($session->code)
        ->assertSee(__('attendance::attendance.host.count_of', ['n' => 1, 'total' => 2]))
        ->assertSee('NIM-'.$a->id.' · '.$a->name)
        ->assertSeeHtml('<svg')
        ->assertSee($url)
        ->call('extend')
        ->call('close');

    $session->refresh();
    expect($session->closed_at)->not->toBeNull()->and(FakeSource::$closed)->toBe([$session->ulid]);
    expect(QrCode::svg($url))->toStartWith('<svg')->not->toContain('<?xml');
});

it('extends an open session from the current end time', function () {
    $session = openSession(attendanceHost(), '3', ['minutes' => 10]);
    $end = $session->closes_at->copy();
    app(Attendance::class)->extend($session, 5);
    expect($session->refresh()->closes_at->equalTo($end->addMinutes(5)))->toBeTrue();
});

it('opens the QR link pre-filled with the session label', function () {
    $session = openSession(attendanceHost());
    $student = participant();

    $this->actingAs($student)->get(route('dk.attendance.admin.code', ['code' => strtolower($session->code)]))
        ->assertOk()->assertSee('IF101 A · Pertemuan 3')->assertSee('value="'.$session->code.'"', false);
    $this->actingAs($student)->get(route('dk.attendance.admin.code', ['code' => 'ZZZZZZ']))
        ->assertOk()->assertSee(__('attendance::attendance.err.invalid'));
});

it('registers permissions, settings defaults and the participant menu item', function () {
    expect(app(PermissionRegistry::class)->names())
        ->toContain('attendance.sessions.checkin', 'attendance.sessions.host', 'attendance.sessions.settings');
    expect(setting('attendance.defaults.duration'))->toBe(15)
        ->and(setting('attendance.defaults.rotate_seconds'))->toBe(0)
        ->and(setting('attendance.defaults.geofence'))->toBeFalse()
        ->and(setting('attendance.defaults.radius'))->toBe(100);

    $menu = app(MenuRegistry::class);
    expect($menu->has('attendance'))->toBeTrue()
        ->and($menu->item('attendance')->isVisibleTo(participant()))->toBeTrue()
        ->and($menu->item('attendance')->isVisibleTo(attendanceUser('none')))->toBeFalse();
});

it('audits opening and closing, and needs the host location for a geofenced session', function () {
    $host = attendanceHost();
    $this->actingAs($host);

    Livewire::test(HostPanel::class, ['source' => 'fake.meeting', 'subject' => '7'])
        ->set('geofence', true)->call('open')->assertHasErrors('latitude')
        ->set('latitude', -6.89)->set('longitude', 107.61)->set('radius', 150)->call('open')->assertHasNoErrors();
    $session = AttendanceSession::query()->sole();
    expect($session->radius_m)->toBe(150)->and($session->latitude)->toBe(-6.89);

    app(Attendance::class)->close($session);
    expect(DB::table('dk_audit_log')->where('log_name', 'attendance')->where('subject_type', $session->getMorphClass())->where('subject_id', $session->id)->pluck('event')->all())
        ->toBe(['created', 'updated']);
});
