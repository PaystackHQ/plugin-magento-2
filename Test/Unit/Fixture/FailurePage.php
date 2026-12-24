<?php

namespace Pstk\Paystack\Test\Unit\Fixture;

/**
 * The message a test's checkout session holds for core's failure page. The session stores
 * it through a magic setter, which cannot be expected by name on the session mock itself.
 */
interface FailurePage
{
    public function setErrorMessage(string $message): void;
}
