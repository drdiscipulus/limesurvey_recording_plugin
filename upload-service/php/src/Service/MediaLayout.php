<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;

/**
 * Where recordings live below the storage root and how paths stay inside it.
 *
 * Layout: <survey>/<question>/<referenceId>.<ext>. Paths hold no respondent
 * data; readable names are given at download time (RecordingCatalog), when
 * LimeSurvey's response ID is known.
 * Every path is checked against the root and symbolic links are refused.
 */
class MediaLayout
{
    public const DIRECTORY_PERMISSIONS = 02770;

    private const EXTENSIONS = array(
        'audio/webm' => 'webm',
        'audio/mp4' => 'm4a',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'video/webm' => 'webm',
        'video/mp4' => 'mp4',
    );

    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Relative directory and file name for a new recording.
     *
     * @return array{directory:string, fileName:string}
     */
    public function plan(array $request, string $referenceId): array
    {
        return array(
            'directory' => $this->encodeContextSegment((string) $request['survey_id'])
                . '/' . $this->encodeContextSegment((string) $request['question_id']),
            'fileName' => $referenceId . '.' . (self::EXTENSIONS[(string) $request['mime_type']] ?? 'bin'),
        );
    }

    /** Create (if needed) a directory below the root and return its absolute path. */
    public function ensureDirectory(string $relativeDirectory = ''): string
    {
        $root = rtrim($this->config->getStorageRoot(), DIRECTORY_SEPARATOR);
        if (!is_dir($root) && !@mkdir($root, self::DIRECTORY_PERMISSIONS, true) && !is_dir($root)) {
            throw new HttpException(500, 'STORAGE_ERROR', 'Unable to create the recording storage root.');
        }
        $rootReal = is_link($root) ? false : realpath($root);
        if (!is_string($rootReal)) {
            throw new HttpException(500, 'STORAGE_ERROR', 'The recording storage root is unusable or a symbolic link.');
        }

        $current = $rootReal;
        foreach (array_filter(explode('/', $relativeDirectory), 'strlen') as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new HttpException(500, 'STORAGE_ERROR', 'Recording path contains an invalid segment.');
            }
            $current .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($current)) {
                throw new HttpException(500, 'STORAGE_ERROR', 'Recording directories cannot be symbolic links.');
            }
            if (!is_dir($current) && !@mkdir($current, self::DIRECTORY_PERMISSIONS) && !is_dir($current)) {
                throw new HttpException(500, 'STORAGE_ERROR', 'Unable to create the recording storage directory.');
            }
            $resolved = realpath($current);
            if (!is_string($resolved) || !$this->isContained($rootReal, $resolved)) {
                throw new HttpException(500, 'STORAGE_ERROR', 'Recording directory escaped its storage root.');
            }
            @chmod($current, self::DIRECTORY_PERMISSIONS);
        }
        @chmod($rootReal, self::DIRECTORY_PERMISSIONS);

        return $current;
    }

    /**
     * Absolute media path of a recording, or null if it would leave the root.
     * A missing directory still yields a contained path so cleanup can
     * discard state whose media was removed manually.
     */
    public function resolve(array $metadata): ?string
    {
        $root = realpath($this->config->getStorageRoot());
        if (!is_string($root)) {
            return null;
        }

        $relative = (string) ($metadata['media_path'] ?? '');
        if ($relative === '' && isset($metadata['storage_key'])) {
            // Metadata written before 1.2 stored a storage key instead.
            $relative = (string) preg_replace('#^recordings[/\\\\]#', '', (string) $metadata['storage_key']);
        }

        if ($relative !== '') {
            $relative = str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, $relative);
            if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $relative)
                || str_starts_with($relative, DIRECTORY_SEPARATOR)
                || preg_match('/^[A-Za-z]:/', $relative)) {
                return null;
            }
            $candidate = $root . DIRECTORY_SEPARATOR . $relative;
        } elseif (!empty($metadata['absolute_file_path'])) {
            // Metadata written before 1.2 stored an absolute path.
            $candidate = str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, (string) $metadata['absolute_file_path']);
        } else {
            return null;
        }

        $parent = realpath(dirname($candidate));
        if (!is_string($parent)) {
            return $this->isContained($root, dirname($candidate)) ? $candidate : null;
        }

        return $this->isContained($root, $parent) ? $parent . DIRECTORY_SEPARATOR . basename($candidate) : null;
    }

    /** Path relative to the root with forward slashes, or null when outside. */
    public function relativeToRoot(string $absolutePath): ?string
    {
        $root = realpath($this->config->getStorageRoot());
        if (!is_string($root) || !$this->isContained($root, dirname($absolutePath))) {
            return null;
        }

        return str_replace('\\', '/', substr($absolutePath, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1));
    }

    /** Case-insensitive so Windows test runs and Linux behave alike. */
    private function isContained(string $root, string $candidate): bool
    {
        $root = rtrim(strtolower($root), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $candidate = rtrim(strtolower($candidate), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return strpos($candidate, $root) === 0;
    }

    /** Survey/question IDs as safe path segments; unexpected values get a keyed suffix. */
    private function encodeContextSegment(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $value)) {
            return $value;
        }

        return $this->safeSlug($value, 48, 'unknown') . '-' . $this->keyedSuffix('context|' . $value, 12);
    }

    private function keyedSuffix(string $value, int $length): string
    {
        return substr(hash_hmac('sha256', $value, $this->config->getUploadSigningSecret()), 0, $length);
    }

    private function safeSlug(string $value, int $limit, string $fallback): string
    {
        $transliterated = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : $value;
        $value = is_string($transliterated) ? $transliterated : $value;
        $value = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $value), '-._');
        $value = substr($value, 0, $limit);

        return $value !== '' ? $value : $fallback;
    }
}
