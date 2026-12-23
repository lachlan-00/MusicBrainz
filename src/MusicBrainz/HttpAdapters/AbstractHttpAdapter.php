<?php

namespace MusicBrainz\HttpAdapters;

use MusicBrainz\Exception;

/**
 * MusicBrainz HTTP Client interface
 */
abstract class AbstractHttpAdapter
{
    public string $endpoint = 'https://musicbrainz.org/ws/2';

    /**
     * Perform an HTTP request on MusicBrainz
     *
     * @throws Exception
     */
    abstract public function call(
        string $path,
        array $params = [],
        array $options = [],
        bool $isAuthRequired = false,
        bool $returnArray = false,
    ): array|object;

    /**
     * Decode a response body
     *
     * A 429 or 5xx status, or a body that is not a JSON object or array, throws an exception with the status as its code.
     * For any other status (e.g. 404 for an unknown MBID) the error object that MusicBrainz sends is returned.
     *
     * @return array<array-key, mixed>|object
     * @throws Exception
     */
    protected function decodeResponse(
        string $body,
        int $status,
        bool $returnArray = false,
    ): array|object {
        $result = json_decode($body, $returnArray);

        // a busy or unavailable server may send JSON, HTML or plain text
        if ($status === 429 || $status >= 500) {
            $error = $this->getErrorText($result);

            throw new Exception(
                sprintf('MusicBrainz request failed with HTTP status %d', $status) . ($error === '' ? '' : ': ' . $error),
                $status
            );
        }

        if (!is_array($result) && !is_object($result)) {
            $reason = json_last_error() === JSON_ERROR_NONE
                ? 'expected a JSON object or array'
                : json_last_error_msg();

            throw new Exception(
                sprintf('MusicBrainz sent an invalid response with HTTP status %d: %s', $status, $reason),
                $status
            );
        }

        return $result;
    }

    /**
     * Get the error text from a decoded response, on one line and with a limited length so it is safe to log
     */
    private function getErrorText(mixed $result): string
    {
        $error = is_array($result) || is_object($result)
            ? ((array) $result)['error'] ?? null
            : null;
        if (!is_string($error)) {
            return '';
        }

        $error = trim((string) preg_replace('/\p{Cc}+/u', ' ', $error));

        return (string) preg_replace('/^(.{200}).+$/su', '$1...', $error);
    }
}
