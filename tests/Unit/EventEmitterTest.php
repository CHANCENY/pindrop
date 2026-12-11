<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Events\EventEmitter;

final class EventEmitterTest extends TestCase
{
    public function testPayloadPropertiesCanBeReadAndWritten(): void
    {
        $event = new EventEmitter();
        $event->raw = ['user_id' => 12, 'user' => ['name' => 'Ada']];

        self::assertSame(12, $event->user_id);

        $event->user_id = 13;
        $event->user['name'] = 'Grace';

        self::assertSame(
            ['user_id' => 13, 'user' => ['name' => 'Grace']],
            $event->raw
        );
    }

    public function testPayloadReferencesRemainMutable(): void
    {
        $payload = ['value' => 'before'];
        $event = new EventEmitter();
        $event->raw = ['payload' => &$payload];

        $event->payload['value'] = 'after';

        self::assertSame(['value' => 'after'], $payload);
    }
}
