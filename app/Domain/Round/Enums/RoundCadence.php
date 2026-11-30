<?php

declare(strict_types=1);

namespace App\Domain\Round\Enums;

use App\Support\Enums\HasLabel;

/**
 * Which eDQA exercise a round belongs to (D-102). Monthly and quarterly eDQA are run by different
 * people and do not depend on each other: a visit binds only to a round of its own cadence, and
 * their figures are never combined.
 */
enum RoundCadence: string
{
    use HasLabel;

    case Quarterly = 'quarterly';
    case Monthly = 'monthly';

    protected static function labelGroup(): string
    {
        return 'round_cadence';
    }
}
