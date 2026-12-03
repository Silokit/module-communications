<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Contracts\Module\Extension;

/**
 * Registry entry for the communications module: `$kit->extension('communications')`.
 * Skeleton only. Its capabilities come after its contracts are drafted in Silokit/contracts.
 */
final class CommunicationsExtension implements Extension
{
    public static function name(): string
    {
        return 'communications';
    }
}
