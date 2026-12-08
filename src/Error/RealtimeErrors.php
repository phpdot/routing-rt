<?php

declare(strict_types=1);

/**
 * The errors the socket router itself answers a message with.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Error;

use PHPdot\Error\ErrorCodeInterface;
use PHPdot\Error\ErrorCodeTrait;
use PHPdot\Error\ErrorType;
use PHPdot\Error\HttpStatus;

enum RealtimeErrors: string implements ErrorCodeInterface
{
    use ErrorCodeTrait;

    case EVENT_UNKNOWN = 'S0001001';
    case FAILED = 'S0001002';

    public function getDetails(): array
    {
        return match ($this) {
            self::EVENT_UNKNOWN => [
                'message' => 'Nothing answers that event.',
                'description' => 'realtime.errors.event_unknown',
                'type' => ErrorType::NOT_FOUND,
                'httpStatus' => HttpStatus::NOT_FOUND->value,
            ],
            self::FAILED => [
                'message' => 'The request could not be completed.',
                'description' => 'realtime.errors.failed',
                'type' => ErrorType::SERVER,
                'httpStatus' => HttpStatus::INTERNAL_SERVER_ERROR->value,
            ],
        };
    }
}
