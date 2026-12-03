<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;

/**
 * Counts committed uploads per upload grant, so one grant cannot store more
 * than MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT recordings. The count is kept
 * under a file lock in the private state root; a failed upload gives its
 * slot back through the callback reserve() returns.
 */
class GrantUseStore
{
    private Config $config;
    private AtomicJsonStore $store;

    public function __construct(Config $config, ?AtomicJsonStore $store = null)
    {
        $this->config = $config;
        $this->store = $store ?? new AtomicJsonStore();
    }

    /**
     * Reserve a committed-upload slot and return a rollback callback. The
     * caller invokes the callback only when the media transaction fails.
     */
    public function reserve(string $grantId, int $expiresAt): callable
    {
        $hash = hash('sha256', $grantId);
        $path = $this->config->getGrantUseRoot() . DIRECTORY_SEPARATOR . $hash . '.json';
        $lockPath = $this->config->getLockRoot() . DIRECTORY_SEPARATOR . 'grant-' . $hash . '.lock';

        $this->store->withLock($lockPath, function () use ($path, $expiresAt): void {
            $record = $this->store->read($path) ?? array('committed_uploads' => 0);
            $count = max(0, (int) ($record['committed_uploads'] ?? 0));
            if ($count >= $this->config->getMaxUploadsPerGrant()) {
                throw new HttpException(429, 'GRANT_UPLOAD_LIMIT', 'This upload grant has reached its recording limit.');
            }

            $this->store->write($path, array(
                'committed_uploads' => $count + 1,
                'expires_at' => $expiresAt,
                'updated_at' => gmdate('c'),
            ));
        });

        $released = false;

        return function () use (&$released, $path, $lockPath): void {
            if ($released) {
                return;
            }
            $released = true;

            $this->store->withLock($lockPath, function () use ($path): void {
                $record = $this->store->read($path);
                if ($record === null) {
                    return;
                }

                $record['committed_uploads'] = max(0, (int) ($record['committed_uploads'] ?? 1) - 1);
                $record['updated_at'] = gmdate('c');
                $this->store->write($path, $record);
            });
        };
    }
}
