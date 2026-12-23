<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * HTTP transport of RecordingsClient, with PHP's curl extension. A separate
 * callable so the unit tests can replace it with a fake.
 *
 * Successful downloads (status 200 with $onChunk) are passed on chunk by
 * chunk and never held in memory; ZIP archives can be large. Successful
 * JSON answers are buffered completely: the recordings list grows with the
 * survey. Error bodies are buffered only up to MAX_ERROR_BODY_BYTES, because
 * only their error code is needed.
 */
class MediaRecordingQuestion_CurlTransport
{
    public const MAX_ERROR_BODY_BYTES = 65536;

    public const CONNECT_TIMEOUT_SECONDS = 10;

    /** Response headers relayed to the browser for downloads. */
    public const RELAYED_HEADERS = array('content-type', 'content-length', 'content-disposition');

    /**
     * @param string $method GET, POST or DELETE
     * @param string $url
     * @param string[] $headers request headers ("Name: value")
     * @param callable(array<string,string>):void|null $onHeaders gets the relayed headers before the first chunk
     * @param callable(string):void|null $onChunk gets the body of a 200 response; null buffers it
     * @param int $timeoutSeconds 0 for no limit (long downloads)
     * @param string $requestBody body of a POST
     *
     * @return array{status:int, body:string}
     */
    public function __invoke($method, $url, array $headers, ?callable $onHeaders, ?callable $onChunk, $timeoutSeconds = 0, $requestBody = '')
    {
        if (!function_exists('curl_init')) {
            throw new MediaRecordingQuestion_RecordingsException('PHP curl is required for the Recordings page.', 0, 'NO_CURL');
        }
        $handle = curl_init($url);
        $responseHeaders = array();
        $body = '';
        $started = false;
        $relayHeaders = function () use (&$responseHeaders, $onHeaders) {
            call_user_func($onHeaders, array_intersect_key($responseHeaders, array_flip(self::RELAYED_HEADERS)));
        };
        curl_setopt_array($handle, array(
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            // The service URL is configured by the operator; a redirect
            // would carry the admin grant somewhere else.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$body, &$started, $onChunk, $relayHeaders) {
                $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                if ($status === 200 && $onChunk !== null) {
                    if (!$started) {
                        $started = true;
                        $relayHeaders();
                    }
                    call_user_func($onChunk, $chunk);
                } elseif ($status === 200) {
                    $body .= $chunk;
                } elseif (strlen($body) < self::MAX_ERROR_BODY_BYTES) {
                    $body .= substr($chunk, 0, self::MAX_ERROR_BODY_BYTES - strlen($body));
                }

                return strlen($chunk);
            },
        ));
        if ($method === 'POST') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, (string) $requestBody);
        }
        if ($timeoutSeconds > 0) {
            curl_setopt($handle, CURLOPT_TIMEOUT, (int) $timeoutSeconds);
        }
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        // No curl_close(): since PHP 8.0 the handle is freed with the object,
        // and PHP 8.5 deprecates the call.
        if ($ok === false) {
            // Also in the middle of a download: the browser then receives fewer
            // bytes than announced and reports the download as failed.
            throw new MediaRecordingQuestion_RecordingsException(
                $started ? 'The recording service ended the download early.' : 'The recording service is unreachable.',
                0,
                $started ? 'INTERRUPTED' : 'UNREACHABLE'
            );
        }
        if ($status === 200 && $onChunk !== null && !$started) {
            // An empty 200 body still needs the download headers.
            $relayHeaders();
        }

        return array('status' => $status, 'body' => $body);
    }
}
