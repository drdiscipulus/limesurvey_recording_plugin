<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload;

/**
 * Whether the service is configured well enough to accept requests. Every
 * upload, admin and CORS preflight request checks it first, and /health
 * lists the problems.
 *
 * All problems are collected at once so an operator sees the full diagnosis
 * in one look. The texts name the variable to fix but never its value, and
 * never show file system contents.
 */
class Readiness
{
    /** @var Config */
    private $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /** @return string[] empty when the service is ready */
    public function problems(): array
    {
        $problems = array();

        if (strlen($this->config->getUploadSigningSecret()) < Config::MINIMUM_SIGNING_SECRET_BYTES) {
            $problems[] = 'MEDIA_RECORDING_UPLOAD_SIGNING_SECRET must contain at least 32 bytes.';
        }

        $origins = $this->config->getAllowedOrigins();
        if ($origins === array()) {
            $problems[] = 'MEDIA_RECORDING_ALLOWED_ORIGINS must contain at least one exact origin.';
        }
        foreach ($origins as $origin) {
            if (!self::isExactOrigin($origin)) {
                $problems[] = 'MEDIA_RECORDING_ALLOWED_ORIGINS contains an invalid origin.';
                break;
            }
        }

        if ($this->config->getRetentionDays() < 1) {
            $problems[] = 'MEDIA_RECORDING_RETENTION_DAYS must be a positive integer.';
        }

        // Media and private state (grants, idempotency records, locks) must
        // not share a directory: media is served for download, state never.
        $storageRoot = $this->config->getStorageRoot();
        $stateRoot = $this->config->getStateRoot();
        if (self::pathsOverlap($storageRoot, $stateRoot)) {
            $problems[] = 'Media and private state roots must be separate directories.';
        }
        foreach (array($storageRoot, $stateRoot) as $path) {
            if (!self::prepareWritableDirectory($path)) {
                $problems[] = 'A configured storage directory is not writable.';
            }
        }

        $problems = array_merge($problems, Service\MediaProcessor::readinessProblems($this->config));

        return array_values(array_unique($problems));
    }

    /** @throws HttpException 503 SERVICE_NOT_READY with all problems */
    public function assertReady(): void
    {
        $problems = $this->problems();
        if ($problems !== array()) {
            throw new HttpException(503, 'SERVICE_NOT_READY', implode(' ', $problems));
        }
    }

    /** scheme://host[:port] only; CORS compares origins exactly, so wildcards and paths are mistakes. */
    private static function isExactOrigin(string $origin): bool
    {
        $parts = parse_url($origin);

        return is_array($parts)
            && in_array($parts['scheme'] ?? '', array('http', 'https'), true)
            && !empty($parts['host'])
            && !str_contains((string) $parts['host'], '*')
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && (!isset($parts['port']) || ((int) $parts['port'] >= 1 && (int) $parts['port'] <= 65535))
            && !isset($parts['path'])
            && !isset($parts['query'])
            && !isset($parts['fragment']);
    }

    /**
     * Create the directory if needed, group-writable with setgid (02770) so
     * the web server and the cleanup job can share it. A symlink is refused.
     */
    private static function prepareWritableDirectory(string $path): bool
    {
        if (!is_dir($path) && !@mkdir($path, 02770, true) && !is_dir($path)) {
            return false;
        }

        @chmod($path, 02770);

        return is_dir($path) && is_writable($path) && !is_link($path);
    }

    /** True when one path contains the other (compared case-insensitively). */
    private static function pathsOverlap(string $first, string $second): bool
    {
        $first = strtolower(rtrim($first, DIRECTORY_SEPARATOR)) . DIRECTORY_SEPARATOR;
        $second = strtolower(rtrim($second, DIRECTORY_SEPARATOR)) . DIRECTORY_SEPARATOR;

        return strpos($first, $second) === 0 || strpos($second, $first) === 0;
    }
}
