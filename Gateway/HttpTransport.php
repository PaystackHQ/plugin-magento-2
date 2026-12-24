<?php

namespace Pstk\Paystack\Gateway;

/**
 * Sends one authenticated request to the Paystack API.
 */
class HttpTransport
{
    private const BASE_URL = 'https://api.paystack.co';

    /** @var \CurlHandle|null */
    private $handle;

    /**
     * @param string      $method  GET or POST
     * @param string      $path    API path, starting with a slash
     * @param string      $key     Bearer key
     * @param string|null $body    JSON body of a POST
     * @param int         $timeout Seconds
     * @return array{status: int, body: string, error: string|null, errno: int} status is 0 whenever error is set
     * @throws \InvalidArgumentException
     */
    public function send(
        string $method,
        string $path,
        #[\SensitiveParameter]
        string $key,
        ?string $body,
        int $timeout
    ): array {
        // Without it the rest of the path is read as part of the host name, and the key goes there.
        if (strpos($path, '/') !== 0) {
            throw new \InvalidArgumentException('The API path must start with a slash.');
        }
        // A NUL makes curl_setopt_array() throw, with the Authorization header in the trace.
        if (preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new \InvalidArgumentException('The API path must not contain control characters.');
        }
        // curl collapses dot segments, %2e spellings included, which sends the request to another route.
        if (preg_match('~\A[^?#]*/(?:\.|%2e){1,2}(?:[/?#]|\z)~i', $path)) {
            throw new \InvalidArgumentException('The API path must not contain dot segments.');
        }
        if ($method !== 'GET' && $method !== 'POST') {
            throw new \InvalidArgumentException('The request method must be GET or POST.');
        }

        $this->handle = $this->handle ?? curl_init();

        $options = [
            CURLOPT_URL => self::BASE_URL . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $key,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
            // libcurl resends a POST when a kept-alive connection was dropped, which could submit it twice.
            $options[CURLOPT_FRESH_CONNECT] = true;
        }

        try {
            curl_setopt_array($this->handle, $options);
            $response = curl_exec($this->handle);
            $errno = curl_errno($this->handle);

            // A timeout can still leave a 200 or 403 behind, which must not be read as an answer.
            if ($errno) {
                return ['status' => 0, 'body' => '', 'error' => curl_error($this->handle), 'errno' => $errno];
            }

            // No curl_close(): deprecated on PHP 8.5, where Magento turns the notice into an exception.
            return [
                'status' => (int) curl_getinfo($this->handle, CURLINFO_HTTP_CODE),
                'body' => (string) $response,
                'error' => null,
                'errno' => 0,
            ];
        } finally {
            // Drops the key and body from the shared handle; PHP keeps the response buffered until the next request.
            curl_reset($this->handle);
        }
    }
}
