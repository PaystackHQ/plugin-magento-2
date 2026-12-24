<?php

namespace Pstk\Paystack\Test\Unit\Dev;

use PHPUnit\Framework\TestCase;

class ComposeFileTest extends TestCase
{
    /**
     * @return string[] Lines of dev/docker-compose.yml that are not comments
     */
    private static function lines(): array
    {
        $lines = file(__DIR__ . '/../../../dev/docker-compose.yml', FILE_IGNORE_NEW_LINES);

        return array_values(preg_grep('/\A\s*#/', array_map('trim', $lines), PREG_GREP_INVERT));
    }

    public function testStoreIsOnlyReachableFromThisMachine(): void
    {
        // The default admin login is public, and the store holds Paystack test keys.
        $this->assertContains('- "127.0.0.1:8080:80"', self::lines());
        $this->assertNotContains('- "8080:80"', self::lines());
    }

    public function testNoPaystackValueIsPassedToAContainer(): void
    {
        // Container environment is readable with docker inspect.
        $this->assertSame([], array_values(preg_grep('/PAYSTACK_/', self::lines())));
    }
}
