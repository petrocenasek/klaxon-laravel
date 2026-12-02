<?php

namespace Klaxon\Laravel\Transport;

use Illuminate\Http\Client\Factory;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Support\Text;
use Throwable;

/**
 * HTTP call to the server (protocol ch. 1): gzip, Bearer key, short timeouts. Never throws.
 * Called only from the flusher and from klaxon:test - never during capture.
 */
final class Transport
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $url,
        private readonly string $key,
        private readonly float $connectTimeout = 2,
        private readonly float $timeout = 5,
    ) {}

    /** @param  array<string, mixed>  $payload */
    public function send(string $path, array $payload, ?float $timeout = null): TransportResult
    {
        try {
            $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            $headers = [
                'Authorization' => 'Bearer '.$this->key,
                'Accept' => 'application/json',
                'User-Agent' => Klaxon::SDK_NAME.'/'.Klaxon::VERSION,
            ];

            // gzip is optional in the protocol - without the zlib extension the body is sent uncompressed.
            $body = function_exists('gzencode') ? gzencode($json, 6) : false;
            if ($body === false) {
                $body = $json;
            } else {
                $headers['Content-Encoding'] = 'gzip';
            }

            $response = $this->http
                ->withHeaders($headers)
                ->connectTimeout((int) max(1, ceil($this->connectTimeout)))
                ->timeout((int) max(1, ceil(min($timeout ?? $this->timeout, $this->timeout))))
                ->withBody($body, 'application/json')
                ->post(rtrim($this->url, '/').$path);

            $decoded = json_decode($response->body(), true);

            return new TransportResult(
                $response->status(),
                is_array($decoded) ? $decoded : null,
                $this->retryAfter($response->header('Retry-After')),
                null,
                Text::limit($response->body(), 2000),
            );
        } catch (Throwable $error) {
            return new TransportResult(0, error: Text::limit(get_class($error).': '.$error->getMessage(), 300));
        }
    }

    private function retryAfter(mixed $value): ?int
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        if (ctype_digit(trim($value))) {
            return (int) trim($value);
        }

        $time = strtotime($value);

        return $time === false ? null : max(0, $time - time());
    }
}
