<?php

declare(strict_types=1);

/**
 * The as-of methods of two collections, recording what each was asked.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Error\ErrorBag;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;

final class RecordsAsOf
{
    /**
     * @var list<SocketMessage>
     */
    public array $asked = [];

    /**
     * @return list<array{id: string, title: string}>
     */
    public function posts(SocketMessage $message): array
    {
        $this->asked[] = $message;

        return [['id' => 'p1', 'title' => 'Changed since']];
    }

    /**
     * @return list<array{id: string}>
     */
    public function comments(SocketMessage $message): array
    {
        $this->asked[] = $message;

        return [];
    }

    public function refused(SocketMessage $message): ErrorBag
    {
        $this->asked[] = $message;

        return new ErrorBag()->add(AppErrors::EVENT_UNKNOWN, 'notes');
    }
}
