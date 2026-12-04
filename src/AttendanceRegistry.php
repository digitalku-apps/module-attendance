<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance;

use Closure;
use Digitalku\Modules\Attendance\Contracts\AttendanceSource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use InvalidArgumentException;

/**
 * Attendance sources the app registers, plus how the "Self check-in" menu item appears.
 *
 *   $registry = app(AttendanceRegistry::class);
 *   $registry->source('siakad.pertemuan', PertemuanSource::class);
 *   $registry->menu(group: 'siakad-saya', order: 25, when: fn ($user) => $user->isStudent());
 */
class AttendanceRegistry
{
    /** @var array<string, class-string<AttendanceSource>|AttendanceSource> */
    private array $sources = [];

    /** @var array<string, AttendanceSource> */
    private array $resolved = [];

    /** @var array{visible: bool, group: string|null, order: int|null, when: (Closure(Authorizable): bool)|null} */
    private array $menu = ['visible' => true, 'group' => null, 'order' => null, 'when' => null];

    /** @param class-string<AttendanceSource>|AttendanceSource $source */
    public function source(string $key, string|AttendanceSource $source): self
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,59}$/', $key) !== 1) {
            throw new InvalidArgumentException("Invalid attendance source key [{$key}].");
        }
        $this->sources[$key] = $source;
        unset($this->resolved[$key]);

        return $this;
    }

    public function has(string $key): bool
    {
        return isset($this->sources[$key]);
    }

    public function get(string $key): AttendanceSource
    {
        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }
        $source = $this->sources[$key] ?? throw new InvalidArgumentException("Unknown attendance source [{$key}].");
        $source = is_string($source) ? app($source) : $source;
        if (! $source instanceof AttendanceSource) {
            throw new InvalidArgumentException("Attendance source [{$key}] must implement ".AttendanceSource::class.'.');
        }

        return $this->resolved[$key] = $source;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->sources);
    }

    /**
     * Place or hide the participant menu item ("Self check-in", needs attendance.sessions.checkin).
     *
     * @param  (Closure(Authorizable): bool)|null  $when  extra visibility rule (also applies to the Super Admin)
     */
    public function menu(?string $group = null, ?int $order = null, ?Closure $when = null, bool $visible = true): self
    {
        $this->menu = ['visible' => $visible, 'group' => $group, 'order' => $order, 'when' => $when];

        return $this;
    }

    /** @return array{visible: bool, group: string|null, order: int|null, when: (Closure(Authorizable): bool)|null} */
    public function menuOptions(): array
    {
        return $this->menu;
    }
}
