<?php

declare(strict_types=1);

/**
 * The limits one socket is held to inside its worker.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Unit;

use Closure;
use Nyholm\Psr7\ServerRequest;
use PHPdot\Contracts\Realtime\SocketIdentity;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Message\Throttle;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ThrottleTest extends TestCase
{
    private FakeSender $sender;

    private Hub $hub;

    /**
     * @var list<string>
     */
    private array $handled = [];

    protected function setUp(): void
    {
        $this->sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($this->sender, 64, 64, maxDepartures: 64), $this->sender);
    }

    #[Test]
    public function aSocketWithTenFramesUnansweredIsClosedByTheEleventh(): void
    {
        $throttle = new Throttle();
        $socket = $this->socket(1);

        $result = $this->nested($throttle, $socket, 11);

        self::assertNull($result);
        self::assertCount(10, $this->handled, 'the eleventh never reached a handler');
        self::assertSame([['fd' => 1, 'code' => 4429, 'reason' => 'too many frames in flight']], $this->sender->disconnected);
    }

    #[Test]
    public function tenAtOnceIsAllowed(): void
    {
        $throttle = new Throttle();

        $this->nested($throttle, $this->socket(1), 10);

        self::assertCount(10, $this->handled);
        self::assertSame([], $this->sender->disconnected);
    }

    #[Test]
    public function answeredFramesNoLongerCount(): void
    {
        $throttle = new Throttle();
        $socket = $this->socket(1);

        for ($i = 0; $i < 50; $i++) {
            $throttle->process($this->message($socket, 'posts.read', $i), $this->handler());
        }

        self::assertCount(50, $this->handled);
        self::assertSame([], $this->sender->disconnected);
    }

    #[Test]
    public function aHandlerThatThrowsStillFreesItsPlace(): void
    {
        $throttle = new Throttle(most: 1);
        $socket = $this->socket(1);

        try {
            $throttle->process($this->message($socket, 'posts.read', 1), static fn(): never => throw new \RuntimeException('broke'));
        } catch (\RuntimeException) {
        }

        $throttle->process($this->message($socket, 'posts.read', 2), $this->handler());

        self::assertSame(['posts.read'], $this->handled);
        self::assertSame([], $this->sender->disconnected);
    }

    #[Test]
    public function oneSocketsFramesNeverCountAgainstAnother(): void
    {
        $throttle = new Throttle(most: 2);
        $one = $this->socket(1);
        $two = $this->socket(2);

        $throttle->process($this->message($one, 'a', 1), fn(SocketMessage $m): mixed => $throttle->process(
            $this->message($one, 'a', 2),
            fn(SocketMessage $m): mixed => $throttle->process($this->message($two, 'a', 3), $this->handler()),
        ));

        self::assertSame(['a'], $this->handled);
        self::assertSame([], $this->sender->disconnected);
    }

    #[Test]
    public function aSocketThatTakesAClosedOnesNumberStartsClean(): void
    {
        $throttle = new Throttle(most: 1, floor: 5.0);
        $first = $this->socket(1);
        $throttle->process($this->message($first, 'typing', 'on', answers: false), $this->handler());
        $this->hub->handleClose(1);
        unset($first);

        $throttle->process($this->message($this->socket(1), 'typing', 'on', answers: false), $this->handler());

        self::assertSame(['typing', 'typing'], $this->handled);
    }

    #[Test]
    public function aFireAndForgetFrameRepeatedFasterThanItsFloorIsDropped(): void
    {
        $throttle = new Throttle(floor: 0.05);
        $socket = $this->socket(1);
        $typing = ['subject' => 'p1', 'kind' => 'typing', 'state' => 'on'];

        $throttle->process($this->message($socket, 'activity', $typing, answers: false), $this->handler());
        $throttle->process($this->message($socket, 'activity', $typing, answers: false), $this->handler());
        self::assertCount(1, $this->handled);

        usleep(60_000);
        $throttle->process($this->message($socket, 'activity', $typing, answers: false), $this->handler());

        self::assertCount(2, $this->handled);
        self::assertSame([], $this->sender->disconnected, 'a dropped frame never closes the socket');
    }

    #[Test]
    public function anActivitysStopIsNeverLostToTheStartJustBeforeIt(): void
    {
        $throttle = new Throttle(floor: 5.0);
        $socket = $this->socket(1);

        $throttle->process($this->message($socket, 'activity', ['subject' => 'p1', 'state' => 'on'], answers: false), $this->handler());
        $throttle->process($this->message($socket, 'activity', ['subject' => 'p1', 'state' => 'off'], answers: false), $this->handler());
        $throttle->process($this->message($socket, 'activity', ['subject' => 'p2', 'state' => 'on'], answers: false), $this->handler());

        self::assertCount(3, $this->handled);
    }

    #[Test]
    public function anAnsweredFrameHasNoFloorUnlessItsEventIsGivenOne(): void
    {
        $throttle = new Throttle(floor: 5.0, floors: ['presence' => 5.0]);
        $socket = $this->socket(1);

        $throttle->process($this->message($socket, 'posts.read', 'p1'), $this->handler());
        $throttle->process($this->message($socket, 'posts.read', 'p1'), $this->handler());
        self::assertCount(2, $this->handled);

        $throttle->process($this->message($socket, 'presence', ['state' => 'away']), $this->handler());
        $throttle->process($this->message($socket, 'presence', ['state' => 'away']), $this->handler());
        $throttle->process($this->message($socket, 'presence', ['state' => 'online']), $this->handler());

        self::assertCount(4, $this->handled, 'idle and back are floored apart, so a return is never lost');
    }

    #[Test]
    public function anEventsOwnFloorWinsOverTheGeneralOne(): void
    {
        $throttle = new Throttle(floor: 5.0, floors: ['cursor' => 0.0]);
        $socket = $this->socket(1);

        $throttle->process($this->message($socket, 'cursor', [1, 2], answers: false), $this->handler());
        $throttle->process($this->message($socket, 'cursor', [1, 2], answers: false), $this->handler());

        self::assertCount(2, $this->handled);
    }

    #[Test]
    public function itRemembersSoManyFramesForOneSocketThenStartsOver(): void
    {
        $throttle = new Throttle(floor: 5.0, remembered: 3);
        $socket = $this->socket(1);

        foreach (['a', 'b', 'c', 'd'] as $subject) {
            $throttle->process($this->message($socket, 'activity', $subject, answers: false), $this->handler());
        }

        $throttle->process($this->message($socket, 'activity', 'a', answers: false), $this->handler());
        $throttle->process($this->message($socket, 'activity', 'd', answers: false), $this->handler());

        self::assertCount(5, $this->handled, 'the first three were forgotten; the fourth is still remembered');
    }

    #[Test]
    public function oneSocketsFloorNeverSilencesAnother(): void
    {
        $throttle = new Throttle(floor: 5.0);

        $throttle->process($this->message($this->socket(1), 'typing', 'on', answers: false), $this->handler());
        $throttle->process($this->message($this->socket(2), 'typing', 'on', answers: false), $this->handler());

        self::assertCount(2, $this->handled);
    }

    private function nested(Throttle $throttle, Socket $socket, int $depth): mixed
    {
        return $throttle->process($this->message($socket, 'posts.read', $depth), function (SocketMessage $message) use ($throttle, $socket, $depth): mixed {
            $this->handled[] = $message->event;

            return $depth > 1 ? $this->nested($throttle, $socket, $depth - 1) : 'done';
        });
    }

    /**
     * @return Closure(SocketMessage): mixed
     */
    private function handler(): Closure
    {
        return function (SocketMessage $message): mixed {
            $this->handled[] = $message->event;

            return 'done';
        };
    }

    private function socket(int $fd): Socket
    {
        $this->hub->handleOpen($fd, new ServerRequest('GET', '/rt'));
        $socket = $this->hub->socket($fd);
        self::assertInstanceOf(Socket::class, $socket);

        return $socket;
    }

    private function message(Socket $socket, string $event, mixed $data, bool $answers = true): SocketMessage
    {
        return new SocketMessage($event, $data, $socket, [], new SocketIdentity('u7'), $answers);
    }
}
