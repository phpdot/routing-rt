<?php

declare(strict_types=1);

/**
 * How much one socket may cost its worker, and how long a frame waits for its socket's open, from
 * config/routing-rt.php.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\Routing\Exception\RoutingException;

#[Config('routing-rt')]
final readonly class RoutingRtConfig
{
    /**
     * @param int $throttleMost The most frames one socket may have unanswered at once; the next closes it
     * @param float $throttleFloor The fastest one socket may repeat one fire-and-forget frame, in seconds
     * @param array<string, float> $throttleFloors A floor of its own for an event, by the event's name
     * @param int $throttleRemembered How many recent frames per socket the floor remembers
     * @param float $openGateSeconds How long a frame or close waits for its socket's open to be decided
     */
    public function __construct(
        public int $throttleMost = 10,
        public float $throttleFloor = 0.04,
        public array $throttleFloors = [],
        public int $throttleRemembered = 64,
        public float $openGateSeconds = 10.0,
    ) {
        if ($throttleMost < 1 || $throttleRemembered < 1) {
            throw new RoutingException('config/routing-rt.php: throttleMost and throttleRemembered must be at least 1.');
        }

        if ($throttleFloor < 0.0 || $openGateSeconds <= 0.0 || min([0.0, ...array_values($throttleFloors)]) < 0.0) {
            throw new RoutingException('config/routing-rt.php: a floor cannot be negative and openGateSeconds must be above 0.');
        }
    }
}
