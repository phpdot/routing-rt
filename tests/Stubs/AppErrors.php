<?php

declare(strict_types=1);

/**
 * The error codes of a test application: a package defines none of its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Error\ErrorCodeInterface;
use PHPdot\Error\ErrorCodeTrait;
use PHPdot\Error\ErrorType;
use PHPdot\Error\HttpStatus;

enum AppErrors: string implements ErrorCodeInterface
{
    use ErrorCodeTrait;

    case EVENT_UNKNOWN = 'S0000001';
    case FAILED = 'S0000002';

    public function getDetails(): array
    {
        return match ($this) {
            self::EVENT_UNKNOWN => [
                'message' => 'Nothing answers that event.',
                'description' => 'errors.event_unknown',
                'type' => ErrorType::NOT_FOUND,
                'httpStatus' => HttpStatus::NOT_FOUND->value,
            ],
            self::FAILED => [
                'message' => 'The request could not be completed.',
                'description' => 'errors.failed',
                'type' => ErrorType::SERVER,
                'httpStatus' => HttpStatus::INTERNAL_SERVER_ERROR->value,
            ],
        };
    }
}
