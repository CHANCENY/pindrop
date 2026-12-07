<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Message\Message;

final class MessageTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testSendReturnsAnEmptyListWhenThereAreNoMessages(): void
    {
        self::assertSame([], Message::send());
    }

    public function testSendInterpolatesOptionsAndConsumesMessages(): void
    {
        Message::info('Welcome, {name}!', ['{name}' => 'Ada']);

        self::assertSame(
            [['text' => 'Welcome, Ada!', 'type' => 'info']],
            Message::send()
        );
        self::assertArrayNotHasKey('messages', $_SESSION);
    }
}
