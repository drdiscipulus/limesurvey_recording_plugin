<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

/**
 * Minimal filesystem transaction helper used for private service state.
 * Locks are advisory, so all service writers must go through this class.
 */
class AtomicJsonStore
{
    private const DIRECTORY_PERMISSIONS = 02770;
    private const FILE_PERMISSIONS = 0660;
    /** Name of a write that is not committed yet. */
    public const TEMPORARY_PREFIX = '.tmp-';

    public function read(string $path): ?array
    {
        if (!is_file($path) || is_link($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if (!is_string($contents)) {
            return null;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function write(string $path, array $payload): void
    {
        $directory = dirname($path);
        $this->ensureDirectory($directory);

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new \RuntimeException('Unable to encode private service state.');
        }

        $temporaryPath = $directory . DIRECTORY_SEPARATOR . self::TEMPORARY_PREFIX . bin2hex(random_bytes(12));
        $handle = @fopen($temporaryPath, 'xb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to create a private state transaction.');
        }

        try {
            $remaining = $json;
            while ($remaining !== '') {
                $written = fwrite($handle, $remaining);
                if ($written === false || $written === 0) {
                    throw new \RuntimeException('Unable to persist private service state.');
                }
                $remaining = substr($remaining, $written);
            }
            if (!fflush($handle)) {
                throw new \RuntimeException('Unable to persist private service state.');
            }
        } finally {
            fclose($handle);
        }

        @chmod($temporaryPath, self::FILE_PERMISSIONS);

        if (!@rename($temporaryPath, $path)) {
            // rename() replaces atomically on the Linux production target. The
            // fallback exists for Windows development where replacement fails.
            if (!is_file($path) || !@unlink($path) || !@rename($temporaryPath, $path)) {
                @unlink($temporaryPath);
                throw new \RuntimeException('Unable to commit private service state.');
            }
        }

        @chmod($path, self::FILE_PERMISSIONS);
    }

    public function delete(string $path): bool
    {
        return !file_exists($path) || (!is_link($path) && @unlink($path));
    }

    /** @return mixed */
    public function withLock(string $lockPath, callable $callback)
    {
        $this->ensureDirectory(dirname($lockPath));
        $handle = @fopen($lockPath, 'c+b');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open a private state lock.');
        }

        @chmod($lockPath, self::FILE_PERMISSIONS);

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Unable to acquire a private state lock.');
            }

            return $callback();
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function ensureDirectory(string $path): void
    {
        if (is_link($path)) {
            throw new \RuntimeException('Private state directories cannot be symbolic links.');
        }

        if (!is_dir($path) && !@mkdir($path, self::DIRECTORY_PERMISSIONS, true) && !is_dir($path)) {
            throw new \RuntimeException('Unable to create a private state directory.');
        }

        @chmod($path, self::DIRECTORY_PERMISSIONS);
    }
}
