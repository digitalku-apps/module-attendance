<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optional: implement on a source to show participants in the host's live list
 * differently from the user's name (e.g. "2301001 · Ani Lestari").
 */
interface DescribesParticipants
{
    public function participantLabel(Authenticatable $user, string $subjectId): string;
}
