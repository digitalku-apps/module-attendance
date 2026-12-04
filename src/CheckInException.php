<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance;

use RuntimeException;

/** A check-in that was refused; $reason is a stable key (see the REASONS constant). */
class CheckInException extends RuntimeException
{
    public const REASONS = ['invalid', 'closed', 'forbidden', 'not_eligible', 'location_required', 'outside'];

    public function __construct(public readonly string $reason, ?string $message = null)
    {
        parent::__construct($message ?? __('attendance::attendance.err.'.$reason));
    }
}
