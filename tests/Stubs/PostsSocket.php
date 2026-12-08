<?php

declare(strict_types=1);

/**
 * Handlers of a socket route, recording what they were given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Error\ErrorBag;
use PHPdot\Routing\RouterRT\Channel\SocketClosed;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Error\RealtimeErrors;
use RuntimeException;

final class PostsSocket
{
    /**
     * @var list<SocketMessage>
     */
    public array $messages = [];

    /**
     * @var list<SocketClosed>
     */
    public array $closed = [];

    /**
     * @var list<string>
     */
    public array $order = [];

    public function read(SocketMessage $message): mixed
    {
        $this->messages[] = $message;
        $this->order[] = 'read';

        return ['id' => $message->data, 'title' => 'A post'];
    }

    public function typing(SocketMessage $message): null
    {
        $this->messages[] = $message;
        $this->order[] = 'typing';

        return null;
    }

    public function missing(SocketMessage $message): ErrorBag
    {
        return new ErrorBag()->add(RealtimeErrors::EVENT_UNKNOWN, 'post');
    }

    public function breaks(SocketMessage $message): never
    {
        throw new RuntimeException('the database is on fire');
    }

    public function unencodable(SocketMessage $message): string
    {
        return "\xB1\x31";
    }

    public function left(SocketClosed $closed): void
    {
        $this->closed[] = $closed;
        $this->order[] = 'left';
    }

    public function leftBadly(SocketClosed $closed): never
    {
        $this->order[] = 'leftBadly';

        throw new RuntimeException('could not tell the others');
    }
}
