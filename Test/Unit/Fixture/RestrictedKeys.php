<?php

namespace Pstk\Paystack\Test\Unit\Fixture;

/**
 * Key-like values, concatenated so secret scanning never sees a whole one.
 */
class RestrictedKeys
{
    public static function restricted(string $mode = 'test'): string
    {
        return 'rk_' . $mode . '_' . str_repeat('ef56', 8);
    }

    public static function punctuated(string $mode = 'test'): string
    {
        return 'rk_' . $mode . '_' . 'aB3$x&y;(z)!#%*+,-./:=?@[]^_`{|}~';
    }

    public static function secret(string $mode = 'test'): string
    {
        return 'sk_' . $mode . '_' . str_repeat('cd34', 8);
    }

    public static function publicKey(string $mode = 'test'): string
    {
        return 'pk_' . $mode . '_' . str_repeat('ab12', 8);
    }
}
