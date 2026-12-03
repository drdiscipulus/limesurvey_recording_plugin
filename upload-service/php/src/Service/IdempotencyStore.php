<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;

/**
 * Makes uploads safe to retry. The browser sends an Idempotency-Key per
 * take; the first request with a key stores its response, a retry with the
 * same key and the same content gets that response again (no second
 * recording), and the same key with other content is refused (409).
 */
class IdempotencyStore
{
    private Config $config;
    private AtomicJsonStore $store;

    public function __construct(Config $config, ?AtomicJsonStore $store = null)
    {
        $this->config = $config;
        $this->store = $store ?? new AtomicJsonStore();
    }

    public function buildRequestHash(array $request): string
    {
        $signature = array(
            'grant_id' => $request['grant_id'],
            'survey_id' => $request['survey_id'],
            'question_id' => $request['question_id'],
            'subject' => $request['subject'],
            'media_type' => $request['media_type'],
            'duration_ms' => $request['duration_ms'],
            'mime_type' => $request['mime_type'],
            'file_size' => $request['actual_file_size'],
            'file_sha256' => $request['file_sha256'],
            'previous_file_reference' => $request['previous_file_reference'],
        );

        return hash('sha256', (string) json_encode($signature, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Execute and persist one upload while holding the key lock. Concurrent
     * identical requests replay the committed response; conflicting payloads
     * never race past the first read.
     *
     * @return array<string,mixed>
     */
    public function execute(string $key, string $requestHash, callable $operation): array
    {
        $hash = hash('sha256', $key);
        $lockPath = $this->config->getLockRoot() . DIRECTORY_SEPARATOR . 'idempotency-' . $hash . '.lock';

        return $this->store->withLock($lockPath, function () use ($hash, $requestHash, $operation): array {
            $path = $this->config->getIdempotencyRoot() . DIRECTORY_SEPARATOR . $hash . '.json';
            $existing = $this->store->read($path);
            if ($existing !== null) {
                if (!hash_equals((string) ($existing['request_hash'] ?? ''), $requestHash)) {
                    throw new HttpException(
                        409,
                        'IDEMPOTENCY_CONFLICT',
                        'This idempotency key was already used with a different payload.'
                    );
                }

                if (!isset($existing['response']) || !is_array($existing['response'])) {
                    throw new \RuntimeException('The idempotency receipt is invalid.');
                }

                return $existing['response'];
            }

            $response = $operation();
            if (!is_array($response)) {
                throw new \RuntimeException('The idempotent operation returned an invalid response.');
            }

            $this->store->write($path, array(
                'request_hash' => $requestHash,
                'response' => $response,
                'created_at' => gmdate('c'),
            ));

            return $response;
        });
    }
}
