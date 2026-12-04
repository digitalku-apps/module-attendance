<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance;

use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Core\Menu\MenuRegistry;
use Digitalku\Core\Modules\ModuleServiceProvider;
use Digitalku\Core\Settings\Card;
use Digitalku\Core\Settings\SettingsRegistry;
use Digitalku\Modules\Attendance\Livewire\HostPanel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * Self check-in attendance: a host opens a session for a subject of an app-registered
 * source (AttendanceRegistry), participants check in with the code or QR.
 */
class AttendanceServiceProvider extends ModuleServiceProvider
{
    public function name(): string
    {
        return 'attendance';
    }

    public function register(): void
    {
        parent::register();
        $this->app->singleton(AttendanceRegistry::class);
        $this->app->singleton(Attendance::class);
    }

    public function boot(): void
    {
        parent::boot();
        Livewire::component('dk-attendance-host', HostPanel::class);

        // 10 check-in attempts per minute per user and IP.
        RateLimiter::for('dk-attendance-checkin', fn (Request $request) => Limit::perMinute(10)
            ->by('dk-attendance|'.($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip()));
    }

    public function permissions(PermissionRegistry $permissions): void
    {
        $permissions->group('attendance', 'attendance::attendance.permissions.group')
            ->resource('sessions', ['checkin', 'host', 'settings'], 'attendance::attendance.permissions.sessions');
        $permissions->grant(PermissionRegistry::ADMIN, 'attendance.*');
    }

    public function menus(MenuRegistry $menu): void
    {
        $menu->item('attendance')->label('attendance::attendance.menu')->route('dk.attendance.admin.index')
            ->icon('scan-qr-code')->can(Attendance::PERMISSION_CHECKIN)->group('main')->order(50);

        // Apps place or hide the item through AttendanceRegistry::menu(), applied once every provider booted.
        $this->app->booted(function () use ($menu) {
            $options = $this->app->make(AttendanceRegistry::class)->menuOptions();
            if (! $options['visible']) {
                $menu->remove('attendance');

                return;
            }
            $item = $menu->item('attendance');
            if ($options['group'] !== null) {
                $item->group($options['group']);
            }
            if ($options['order'] !== null) {
                $item->order($options['order']);
            }
            if ($options['when'] !== null) {
                $item->when($options['when']);
            }
        });
    }

    public function settings(SettingsRegistry $settings): void
    {
        $l = fn (string $key) => "attendance::attendance.settings.{$key}";

        $settings->category('attendance', $l('label'))->icon('scan-qr-code')->order(65)->permission(Attendance::PERMISSION_SETTINGS)
            ->card('defaults', $l('defaults.label'), function (Card $c) use ($l) {
                $c->description($l('defaults.description'));
                $c->number('duration')->label($l('defaults.duration'))->help($l('defaults.duration_help'))->default(15)->rules('required|integer|min:1|max:600');
                $c->number('rotate_seconds')->label($l('defaults.rotate_seconds'))->help($l('defaults.rotate_seconds_help'))->default(0)
                    ->rules(['required', 'integer', 'min:0', 'max:3600', 'regex:/^(0|[1-9][0-9]+)$/']); // 0 = off, else at least 10
                $c->toggle('geofence')->label($l('defaults.geofence'))->help($l('defaults.geofence_help'))->default(false);
                $c->number('radius')->label($l('defaults.radius'))->default(100)->rules('required|integer|min:10|max:5000');
                $c->keywords(['presensi', 'absensi', 'attendance', 'qr', 'kode', 'check-in']);
            });
    }
}
