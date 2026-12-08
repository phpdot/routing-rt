<?php

declare(strict_types=1);

namespace PHPdot\Routing\RouterRT\Tests\Unit;

use PHPdot\Routing\RouterRT\Error\RealtimeErrors;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranslationsTest extends TestCase
{
    #[Test]
    public function everyErrorOfTheRouterHasEnglishTextUnderTheKeyItNames(): void
    {
        $texts = require dirname(__DIR__, 2) . '/translations/en/realtime.php';
        $named = [];

        foreach (RealtimeErrors::cases() as $error) {
            $named[] = $error->getDetails()['description'];
        }

        self::assertIsArray($texts);
        self::assertIsArray($texts['errors'] ?? null);
        self::assertSame($named, array_map(static fn(string $key): string => 'realtime.errors.' . $key, array_keys($texts['errors'])));
        self::assertNotContains('', $texts['errors']);
    }
}
