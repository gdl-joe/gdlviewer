<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Http\RateLimiter;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    public function testLimitsPerClientAndMinute(): void
    {
        $dir = sys_get_temp_dir() . '/gdlweb-rl-' . bin2hex(random_bytes(4));
        $rl = new RateLimiter($dir, 3);
        $t = 1_000_000_020;
        self::assertTrue($rl->allow('1.2.3.4', $t));
        self::assertTrue($rl->allow('1.2.3.4', $t));
        self::assertTrue($rl->allow('1.2.3.4', $t));
        self::assertFalse($rl->allow('1.2.3.4', $t));
        self::assertTrue($rl->allow('5.6.7.8', $t), 'other client');
        self::assertTrue($rl->allow('1.2.3.4', $t + 60), 'next minute');
        foreach (glob("$dir/*") as $f) {
            self::assertStringNotContainsString('1.2.3.4', $f);
        }
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
