<?php

/**
 * Shadows the curl functions for the Gateway namespace, so no test can reach the network.
 */

namespace Pstk\Paystack\Test\Unit\Fixture {
    class FakeCurl
    {
        /** @var array<int, array> Options in effect at each curl_exec */
        public static $requests = [];

        /** @var int */
        public static $handles = 0;

        /** @var array<int, array{status: int, body: string|false, errno: int, error: string}> */
        private static $responses = [];

        /** @var \SplObjectStorage|null */
        private static $state;

        private static function state(): \SplObjectStorage
        {
            return self::$state ?? (self::$state = new \SplObjectStorage());
        }

        public static function reset(): void
        {
            self::$requests = [];
            self::$responses = [];
            self::$handles = 0;
            self::$state = null;
        }

        public static function respond(int $status, string $body): void
        {
            self::$responses[] = ['status' => $status, 'body' => $body, 'errno' => 0, 'error' => ''];
        }

        public static function fail(string $error, int $status = 0, int $errno = 28): void
        {
            self::$responses[] = ['status' => $status, 'body' => false, 'errno' => $errno, 'error' => $error];
        }

        /** @return array<int, array> What each handle holds right now */
        public static function held(): array
        {
            $held = [];
            foreach (self::state() as $handle) {
                $held[] = self::state()[$handle];
            }

            return $held;
        }

        public static function open(): \CurlHandle
        {
            self::$handles++;
            $handle = \curl_init();
            self::state()[$handle] = ['options' => [], 'response' => null];

            return $handle;
        }

        // Options accumulate until curl_reset, as they do on a real handle.
        public static function set(\CurlHandle $handle, array $options): void
        {
            $state = self::state()[$handle];
            $state['options'] = $options + $state['options'];
            self::state()[$handle] = $state;
        }

        public static function clear(\CurlHandle $handle): void
        {
            self::state()[$handle] = ['options' => [], 'response' => null];
        }

        public static function exec(\CurlHandle $handle)
        {
            $state = self::state()[$handle];
            self::$requests[] = $state['options'];
            if (!self::$responses) {
                throw new \LogicException('Unscripted curl request');
            }
            $state['response'] = array_shift(self::$responses);
            self::state()[$handle] = $state;

            return $state['response']['body'];
        }

        public static function result(\CurlHandle $handle, string $key)
        {
            return self::state()[$handle]['response'][$key];
        }
    }
}

namespace Pstk\Paystack\Gateway {
    use Pstk\Paystack\Test\Unit\Fixture\FakeCurl;

    function curl_init()
    {
        return FakeCurl::open();
    }

    function curl_setopt_array(\CurlHandle $handle, array $options): bool
    {
        FakeCurl::set($handle, $options);

        return true;
    }

    function curl_setopt(\CurlHandle $handle, int $option, $value): bool
    {
        FakeCurl::set($handle, [$option => $value]);

        return true;
    }

    function curl_reset(\CurlHandle $handle): void
    {
        FakeCurl::clear($handle);
    }

    function curl_exec(\CurlHandle $handle)
    {
        return FakeCurl::exec($handle);
    }

    function curl_errno(\CurlHandle $handle): int
    {
        return FakeCurl::result($handle, 'errno');
    }

    function curl_error(\CurlHandle $handle): string
    {
        return FakeCurl::result($handle, 'error');
    }

    function curl_getinfo(\CurlHandle $handle, ?int $option = null)
    {
        if ($option !== CURLINFO_HTTP_CODE) {
            throw new \LogicException('Only CURLINFO_HTTP_CODE is faked');
        }

        return FakeCurl::result($handle, 'status');
    }

    function curl_close(\CurlHandle $handle): void
    {
        throw new \LogicException('curl_close() is deprecated on PHP 8.5');
    }
}
