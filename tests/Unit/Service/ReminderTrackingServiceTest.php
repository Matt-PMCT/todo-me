<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\RedisService;
use App\Service\ReminderTrackingService;
use App\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ReminderTrackingServiceTest extends UnitTestCase
{
    #[DataProvider('claimProvider')]
    public function testClaim(?string $stored, bool $canStore, bool $expected): void
    {
        $redis = $this->createStub(RedisService::class);
        $redis->method('get')->willReturn($stored);
        $redis->method('set')->willReturn($canStore);

        $this->assertSame($expected, (new ReminderTrackingService($redis))->claim('task-1:due_soon'));
    }

    /**
     * @return iterable<string, array{string|null, bool, bool}>
     */
    public static function claimProvider(): iterable
    {
        yield 'new' => [null, true, true];
        yield 'already sent' => ['1234567890', true, false];
        yield 'Redis unavailable' => [null, false, false];
    }
}
