<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload;

/**
 * The service's configuration, read from environment variables on every call
 * (docs/admin/configuration.md lists them). Invalid values fall back to the
 * documented defaults instead of failing, so a typo in an optional setting
 * never takes the service down; required settings are checked by Readiness.
 * Size limits are in Service\UploadSizeLimits and Service\RecordingLimits.
 */
class Config
{
    public const MINIMUM_SIGNING_SECRET_BYTES = 32;

    public function getStorageRoot(): string
    {
        return $this->environmentPath(
            'MEDIA_RECORDING_STORAGE_ROOT',
            dirname(__DIR__) . '/var/recordings'
        );
    }

    public function getStateRoot(): string
    {
        return $this->environmentPath(
            'MEDIA_RECORDING_STATE_ROOT',
            dirname(__DIR__) . '/var/state'
        );
    }

    public function getMetadataRoot(): string
    {
        return $this->getStateRoot() . DIRECTORY_SEPARATOR . 'metadata';
    }

    public function getIdempotencyRoot(): string
    {
        return $this->getStateRoot() . DIRECTORY_SEPARATOR . 'idempotency';
    }

    public function getGrantUseRoot(): string
    {
        return $this->getStateRoot() . DIRECTORY_SEPARATOR . 'grant-uses';
    }

    public function getLockRoot(): string
    {
        return $this->getStateRoot() . DIRECTORY_SEPARATOR . 'locks';
    }

    public function getUploadSigningSecret(): string
    {
        $secret = getenv('MEDIA_RECORDING_UPLOAD_SIGNING_SECRET');

        return is_string($secret) ? trim($secret) : '';
    }

    public function getUploadTokenLeewaySeconds(): int
    {
        return $this->positiveInt('MEDIA_RECORDING_UPLOAD_TOKEN_LEEWAY_SECONDS', 30, true);
    }

    /** @return string[] */
    public function getAllowedOrigins(): array
    {
        $configured = getenv('MEDIA_RECORDING_ALLOWED_ORIGINS');

        if (!is_string($configured) || trim($configured) === '') {
            return array();
        }

        $origins = array();
        foreach (explode(',', $configured) as $origin) {
            $origin = rtrim(trim($origin), '/');
            if ($origin !== '') {
                $origins[$origin] = true;
            }
        }

        return array_keys($origins);
    }

    public function isAllowedOrigin(string $origin): bool
    {
        return in_array(rtrim(trim($origin), '/'), $this->getAllowedOrigins(), true);
    }

    /** @return string[] */
    public function getAllowedMimeTypes(string $mediaType): array
    {
        if ($mediaType === 'video') {
            return array('video/webm', 'video/mp4');
        }

        return array('audio/webm', 'audio/mp4', 'audio/ogg', 'audio/wav');
    }

    public function getMaxUploadsPerGrant(): int
    {
        return $this->positiveInt('MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT', 10);
    }

    /** ffmpeg check and remux of every upload (MediaProcessor); MEDIA_RECORDING_MEDIA_PROCESSING=0 switches it off. */
    public function isMediaProcessingEnabled(): bool
    {
        return trim((string) getenv('MEDIA_RECORDING_MEDIA_PROCESSING')) !== '0';
    }

    public function getFfmpegPath(): string
    {
        $path = trim((string) getenv('MEDIA_RECORDING_FFMPEG'));

        return $path !== '' ? $path : '/usr/bin/ffmpeg';
    }

    public function getFfprobePath(): string
    {
        $path = trim((string) getenv('MEDIA_RECORDING_FFPROBE'));

        return $path !== '' ? $path : '/usr/bin/ffprobe';
    }

    public function getFfmpegTimeoutSeconds(): int
    {
        return min(600, $this->positiveInt('MEDIA_RECORDING_FFMPEG_TIMEOUT_SECONDS', 60));
    }

    /** Escape hatch for setups where LimeSurvey can only reach the service through a proxy. */
    public function allowsProxiedAdminRequests(): bool
    {
        return trim((string) getenv('MEDIA_RECORDING_ADMIN_ALLOW_PROXIED')) === '1';
    }

    public function getMinimumFreeBytes(): int
    {
        return $this->positiveInt('MEDIA_RECORDING_MIN_FREE_BYTES', 1024 * 1024 * 1024, true);
    }

    /**
     * Pause threshold (MEDIA_RECORDING_MIN_FREE_GB, default 5, decimals
     * allowed, 0 switches the pause off): below it /health reports "paused"
     * and the plugin admits no new participants. Never below the hard reserve.
     */
    public function getPauseFreeBytes(): int
    {
        $value = trim((string) getenv('MEDIA_RECORDING_MIN_FREE_GB'));
        $gigabytes = $value === '' ? 5.0 : filter_var($value, FILTER_VALIDATE_FLOAT);
        if ($gigabytes === false || $gigabytes < 0 || $gigabytes > 100000) {
            $gigabytes = 5.0;
        }

        return (int) round($gigabytes * 1000 * 1000 * 1000);
    }

    public function getRetentionDays(): int
    {
        return $this->positiveInt('MEDIA_RECORDING_RETENTION_DAYS', 0);
    }

    private function environmentPath(string $name, string $fallback): string
    {
        $configured = getenv($name);
        $path = is_string($configured) && trim($configured) !== '' ? trim($configured) : $fallback;

        return rtrim(str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    }

    private function positiveInt(string $name, int $fallback, bool $allowZero = false): int
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            return $fallback;
        }

        $normalized = filter_var($value, FILTER_VALIDATE_INT);
        if ($normalized === false || (!$allowZero && (int) $normalized < 1) || ($allowZero && (int) $normalized < 0)) {
            return $fallback;
        }

        return (int) $normalized;
    }
}
