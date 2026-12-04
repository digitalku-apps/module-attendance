<?php

use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Modules\Attendance\Attendance;
use Digitalku\Modules\Attendance\Tests\Fixtures\User;
use Digitalku\Modules\Attendance\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/** A user whose role holds the given permissions (roles "host" / "participant" are created on demand). */
function attendanceUser(string $role = 'participant'): User
{
    static $n = 0;
    $n++;
    $registry = app(PermissionRegistry::class);
    $registry->sync();
    $permissions = match ($role) {
        'host' => [Attendance::PERMISSION_HOST],
        'participant' => [Attendance::PERMISSION_CHECKIN],
        default => [],
    };
    $model = Role::findOrCreate($role, 'web');
    $model->syncPermissions($permissions);

    $user = User::create(['name' => 'User '.$n, 'username' => 'att'.$n, 'email' => "att{$n}@x.test", 'password' => 'Secret123']);
    $user->assignRole($role);

    return $user;
}
