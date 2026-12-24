<?php

namespace Pstk\Paystack\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

class FailureLayoutTest extends TestCase
{
    public function testTheFailurePageIsNeverServedFromTheFullPageCache(): void
    {
        $layout = simplexml_load_file(dirname(__DIR__, 3) . '/view/frontend/layout/checkout_onepage_failure.xml');

        $blocks = $layout->xpath('//block[@cacheable="false"]');

        $this->assertCount(1, $blocks);
        $this->assertFalse(isset($blocks[0]['template']), 'The block renders nothing');
    }
}
