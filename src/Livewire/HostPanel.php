<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance\Livewire;

use Digitalku\Modules\Attendance\Attendance;
use Digitalku\Modules\Attendance\AttendanceRegistry;
use Digitalku\Modules\Attendance\Models\AttendanceSession;
use Digitalku\Modules\Attendance\QrCode;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Host panel an app embeds on its meeting page:
 *   <livewire:dk-attendance-host source="siakad.pertemuan" :subject="$pertemuan->id" />
 * Renders nothing for users who may not host this subject.
 */
class HostPanel extends Component
{
    #[Locked]
    public string $source = '';

    #[Locked]
    public string $subject = '';

    public int $minutes = 15;

    public bool $rotate = false;

    public bool $geofence = false;

    public ?float $latitude = null;

    public ?float $longitude = null;

    public int $radius = 100;

    public int $extendMinutes = 5;

    public function mount(string $source, string|int $subject): void
    {
        $this->source = $source;
        $this->subject = (string) $subject;
        $this->minutes = (int) setting('attendance.defaults.duration', 15);
        $this->rotate = (int) setting('attendance.defaults.rotate_seconds', 0) > 0;
        $this->geofence = (bool) setting('attendance.defaults.geofence', false);
        $this->radius = (int) setting('attendance.defaults.radius', 100);
    }

    public function open(): void
    {
        $this->authorizeHost();
        $this->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'radius' => ['required', 'integer', 'min:10', 'max:5000'],
            'latitude' => [$this->geofence ? 'required' : 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => [$this->geofence ? 'required' : 'nullable', 'numeric', 'between:-180,180'],
        ], ['latitude.required' => __('attendance::attendance.host.location_needed'), 'longitude.required' => __('attendance::attendance.host.location_needed')]);

        $rotate = (int) setting('attendance.defaults.rotate_seconds', 0);
        app(Attendance::class)->open(auth()->user(), $this->source, $this->subject, [
            'minutes' => $this->minutes,
            'rotate_seconds' => $this->rotate ? ($rotate > 0 ? $rotate : 30) : 0,
            'latitude' => $this->geofence ? $this->latitude : null,
            'longitude' => $this->geofence ? $this->longitude : null,
            'radius_m' => $this->geofence ? $this->radius : null,
        ]);
    }

    public function extend(): void
    {
        $this->authorizeHost();
        if (($session = $this->session()) !== null) {
            app(Attendance::class)->extend($session, max(1, min(120, $this->extendMinutes)));
        }
    }

    public function close(): void
    {
        $this->authorizeHost();
        if (($session = $this->session()) !== null) {
            app(Attendance::class)->close($session);
            $this->dispatch('dk-attendance-closed', session: $session->ulid);
        }
    }

    public function render(): View
    {
        $attendance = app(Attendance::class);
        if (! $attendance->canHost(auth()->user(), $this->source, $this->subject)) {
            return view('attendance::livewire.host', ['allowed' => false]);
        }

        $source = app(AttendanceRegistry::class)->get($this->source);
        $session = $this->session();
        $last = $session ?? $attendance->latest($this->source, $this->subject);
        $code = $session !== null ? $attendance->codeFor($session) : null;
        $url = $code !== null ? route('dk.attendance.admin.code', ['code' => $code]) : null;

        return view('attendance::livewire.host', [
            'allowed' => true,
            'label' => $source->label($this->subject),
            'session' => $session,
            'last' => $last,
            'code' => $code,
            'url' => $url,
            'qr' => $url !== null ? QrCode::svg($url, 280) : null,
            'secondsLeft' => $session?->secondsLeft() ?? 0,
            'rotateIn' => $session !== null ? $attendance->secondsToRotation($session) : 0,
            'count' => $last !== null ? $attendance->count($last) : 0,
            'expected' => $source->expectedCount($this->subject),
            'participants' => $last !== null ? $attendance->participants($last) : [],
        ]);
    }

    private function session(): ?AttendanceSession
    {
        return app(Attendance::class)->current($this->source, $this->subject);
    }

    private function authorizeHost(): void
    {
        abort_unless(app(Attendance::class)->canHost(auth()->user(), $this->source, $this->subject), 403);
    }
}
