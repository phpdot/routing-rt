<?php

declare(strict_types=1);

/**
 * What an application's door throws when nobody is signed in: it answers 401, as an HTTP error would.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use RuntimeException;

final class NobodySignedIn extends RuntimeException
{
    public function getStatusCode(): int
    {
        return 401;
    }
}
