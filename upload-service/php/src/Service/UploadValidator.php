<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\Log;
use MediaRecordingUpload\Security\SignedFileReference;

/**
 * Validates one upload request against its verified grant before anything
 * is stored: the received file, its real container (magic bytes, not the
 * declared type), size and duration limits of the preset, and a replaced
 * recording (previous_file_reference) that must belong to the same
 * respondent and question. Returns the request context the storage uses.
 */
class UploadValidator
{
    private Config $config;
    private SignedFileReference $references;

    public function __construct(Config $config, ?SignedFileReference $references = null)
    {
        $this->config = $config;
        $this->references = $references ?? new SignedFileReference($config);
    }

    /**
     * Validate an upload against its grant. Survey, question and identity
     * always come from the grant; the request contributes only the file,
     * its duration, the idempotency key and an optional replacement.
     *
     * @return array<string,mixed> Canonical upload request for RecordingStorage
     */
    public function validateUploadRequest(Request $request, array $grant): array
    {
        if (!preg_match('/^multipart\/form-data(?:\s*;|$)/i', $request->getHeader('Content-Type'))) {
            throw new HttpException(400, 'INVALID_REQUEST', 'Content-Type must be multipart/form-data.');
        }

        $mediaType = (string) $grant['media_type'];
        $file = $this->requireReceivedFile($request, $mediaType);
        $durationMs = $this->requirePositiveInteger($request, 'duration_ms');
        $preset = (string) ($grant['quality_preset'] ?? 'standard');
        $maxDurationMs = (new RecordingLimits())->maxDurationSeconds() * 1000 + RecordingLimits::DURATION_TOLERANCE_MS;
        if ($durationMs > $maxDurationMs) {
            throw new HttpException(413, 'RECORDING_TOO_LONG', 'The recording is longer than this server allows.');
        }
        $idempotencyKey = $request->getHeader('Idempotency-Key');
        if (!preg_match('/^[A-Za-z0-9._:-]{8,200}$/', $idempotencyKey)) {
            throw new HttpException(400, 'INVALID_REQUEST', 'Idempotency-Key must contain 8 to 200 safe characters.');
        }
        [$previousReference, $previousAuthorization] = $this->resolveReplacement($request, $grant);

        $tmpName = $this->requireUploadedTempFile($file);
        $fileSize = $this->requireAllowedSize($request, $tmpName, $mediaType, (string) ($file['type'] ?? ''), $preset);
        $declaredMimeType = $this->requireAllowedDeclaredMimeType($request, $file, $mediaType);
        // Browsers may report the requested recorder MIME type while writing a
        // different container (seen with iOS Safari). The inspected container
        // is authoritative; the declared type only has to be a permitted one.
        $mimeType = $this->resolveContainerMimeType($tmpName, $declaredMimeType, $mediaType, $fileSize);

        $declaredFileName = trim($request->getPost('file_name'));
        if ($declaredFileName === '') {
            $declaredFileName = isset($file['name']) && is_scalar($file['name']) ? trim((string) $file['name']) : 'recording';
        }

        return array(
            'idempotency_key' => $idempotencyKey,
            'grant_id' => (string) $grant['grant_id'],
            'grant_expires_at' => (int) $grant['expires_at'],
            'survey_id' => (string) $grant['survey_id'],
            'question_id' => (string) $grant['question_id'],
            'question_code' => (string) $grant['question_code'],
            'media_type' => $mediaType,
            'subject' => (string) $grant['subject'],
            'duration_ms' => $durationMs,
            'mime_type' => $mimeType,
            'declared_file_name' => basename(str_replace('\\', '/', $declaredFileName)),
            'actual_file_size' => $fileSize,
            'tmp_name' => $tmpName,
            'replace_existing' => $previousReference !== '',
            'previous_file_reference' => $previousReference,
            'previous_reference_authorization' => $previousAuthorization,
            'file_sha256' => hash_file('sha256', $tmpName),
            'capture' => self::sanitizeCapture($request->getPost('capture')),
            'quality_preset' => $preset,
        );
    }

    /**
     * What the respondent's devices delivered, as reported by the browser
     * (informational, for researchers judging a recording's use for analysis).
     * Only known keys with plausible values are kept; anything else is dropped
     * without failing the upload.
     *
     * @return array<string,int|float|bool|string>
     */
    public static function sanitizeCapture(string $json): array
    {
        $data = strlen($json) <= 2048 ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return array();
        }
        $capture = array();
        if (in_array($data['preset'] ?? null, array('standard', 'high'), true)) {
            $capture['preset'] = $data['preset'];
        }
        $integers = array('sampleRate' => array(1000, 384000), 'channelCount' => array(1, 8), 'width' => array(1, 8192), 'height' => array(1, 8192));
        foreach ($integers as $key => [$min, $max]) {
            if (isset($data[$key]) && is_numeric($data[$key]) && $data[$key] >= $min && $data[$key] <= $max) {
                $capture[$key] = (int) round((float) $data[$key]);
            }
        }
        if (isset($data['frameRate']) && is_numeric($data['frameRate']) && $data['frameRate'] > 0 && $data['frameRate'] <= 240) {
            $capture['frameRate'] = round((float) $data['frameRate'], 2);
        }
        foreach (array('echoCancellation', 'noiseSuppression', 'autoGainControl') as $key) {
            if (isset($data[$key]) && is_bool($data[$key])) {
                $capture[$key] = $data[$key];
            }
        }

        return $capture;
    }

    /** @return array<string,mixed> The PHP upload entry of the "file" field */
    private function requireReceivedFile(Request $request, string $mediaType): array
    {
        $file = $request->getFile('file');
        if ($file === null) {
            // PHP drops the whole body when it exceeds post_max_size.
            $contentLength = filter_var($request->getHeader('Content-Length'), FILTER_VALIDATE_INT);
            if ($contentLength !== false && (int) $contentLength > (new UploadSizeLimits())->maxBytes($mediaType)) {
                throw new HttpException(413, 'FILE_TOO_LARGE', 'The uploaded recording exceeds the server request limit.');
            }
            throw new HttpException(400, 'INVALID_REQUEST', 'file is required.');
        }

        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if (in_array($uploadError, array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) {
            throw new HttpException(413, 'FILE_TOO_LARGE', 'The uploaded recording exceeds the server request limit.');
        }
        if (in_array($uploadError, array(UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_NO_TMP_DIR), true)) {
            // The disk with PHP's temporary directory is full or missing: not the respondent's fault, and retrying can help.
            throw new HttpException(507, 'INSUFFICIENT_STORAGE', 'The server could not buffer the upload.');
        }
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw new HttpException(400, 'INVALID_REQUEST', 'The uploaded file could not be received.');
        }

        return $file;
    }

    /**
     * Which recording this upload replaces and why it may. The grant names the
     * saved answer LimeSurvey rendered ("grant"); a different request value is
     * allowed only as a same-page chain of a reference signed for this
     * respondent ("subject"). A grant reference that was deleted meanwhile no
     * longer counts as a replacement.
     *
     * @return array{0:string,1:string} [previous reference, authorization]
     */
    private function resolveReplacement(Request $request, array $grant): array
    {
        $fromRequest = trim($request->getPost('previous_file_reference'));
        $fromGrant = trim((string) ($grant['previous_file_reference'] ?? ''));
        if ($fromRequest === '' && $fromGrant !== '' && $this->isDeletedInGrantContext($fromGrant, $grant)) {
            $fromGrant = '';
        }

        $authorization = '';
        if ($fromRequest !== $fromGrant) {
            $isChained = $fromRequest !== '' && $this->references->isBoundTo(
                $fromRequest,
                (string) $grant['survey_id'],
                (string) $grant['question_id'],
                (string) $grant['subject']
            );
            if (!$isChained) {
                throw new HttpException(409, 'REPLACEMENT_CONFLICT', 'The requested replacement is not authorized by this upload grant.');
            }
            $authorization = 'subject';
        } elseif ($fromRequest !== '') {
            $authorization = 'grant';
        }

        $previous = $fromRequest !== '' ? $fromRequest : $fromGrant;
        if ($previous !== '' && !preg_match('/^' . SignedFileReference::PATTERN . '$/', $previous)) {
            throw new HttpException(400, 'INVALID_REQUEST', 'previous_file_reference has an invalid format.');
        }

        return array($previous, $authorization);
    }

    private function isDeletedInGrantContext(string $reference, array $grant): bool
    {
        $previous = (new RecordingStorage($this->config))->loadMetadata($reference);

        return $previous !== null && ($previous['status'] ?? '') === 'deleted'
            && (string) $previous['survey_id'] === (string) $grant['survey_id']
            && (string) $previous['question_id'] === (string) $grant['question_id'];
    }

    private function requireUploadedTempFile(array $file): string
    {
        $tmpName = (string) ($file['tmp_name'] ?? '');
        $isAvailable = PHP_SAPI === 'cli'
            ? $tmpName !== '' && is_file($tmpName) && !is_link($tmpName)
            : $tmpName !== '' && is_uploaded_file($tmpName);
        if (!$isAvailable) {
            throw new HttpException(400, 'INVALID_REQUEST', 'Uploaded file is not available on the server.');
        }

        return $tmpName;
    }

    private function requireAllowedSize(Request $request, string $tmpName, string $mediaType, string $declaredType, string $preset = 'standard'): int
    {
        // PHP caches stat results per path; a fresh size matters when a path is reused.
        clearstatcache(true, $tmpName);
        $size = filesize($tmpName);
        if (!is_int($size) || $size <= 0) {
            $this->logRejectedMedia('empty', $declaredType, '', $mediaType, 0, '');
            throw new HttpException(422, 'INVALID_MEDIA', 'The uploaded file is empty or unreadable.');
        }
        if ($size > (new UploadSizeLimits())->maxBytesForPreset($mediaType, $preset)) {
            throw new HttpException(413, 'FILE_TOO_LARGE', 'The uploaded recording exceeds the allowed size limit.');
        }

        $declaredSize = trim($request->getPost('file_size'));
        if ($declaredSize !== '' && filter_var($declaredSize, FILTER_VALIDATE_INT) !== $size) {
            throw new HttpException(400, 'INVALID_REQUEST', 'file_size does not match the uploaded file size.');
        }

        return $size;
    }

    private function requireAllowedDeclaredMimeType(Request $request, array $file, string $mediaType): string
    {
        $declared = trim($request->getPost('mime_type'));
        if ($declared === '' && isset($file['type']) && is_scalar($file['type'])) {
            $declared = (string) $file['type'];
        }
        $declared = $this->normalizeMimeType($declared, $mediaType);
        if (!in_array($declared, $this->config->getAllowedMimeTypes($mediaType), true)) {
            throw new HttpException(415, 'UNSUPPORTED_MEDIA_TYPE', 'The declared MIME type is not allowed for this recording.');
        }

        return $declared;
    }

    private function requirePositiveInteger(Request $request, string $fieldName): int
    {
        $value = $request->getPost($fieldName);
        $normalized = filter_var($value, FILTER_VALIDATE_INT);
        if ($normalized === false || (int) $normalized < 1) {
            throw new HttpException(400, 'INVALID_REQUEST', $fieldName . ' must be a positive integer.');
        }

        return (int) $normalized;
    }

    private function normalizeMimeType(string $mimeType, string $mediaType): string
    {
        $mimeType = strtolower(trim((string) preg_replace('/\s*;.*$/', '', $mimeType)));
        $aliases = array(
            'audio/x-wav' => 'audio/wav',
            'audio/wave' => 'audio/wav',
            'audio/x-pn-wav' => 'audio/wav',
            'audio/mp4a-latm' => 'audio/mp4',
            'audio/x-m4a' => 'audio/mp4',
            'audio/m4a' => 'audio/mp4',
            'video/x-m4v' => 'video/mp4',
            'application/ogg' => 'audio/ogg',
        );
        $mimeType = $aliases[$mimeType] ?? $mimeType;

        // Browser-recorded MP4 audio is occasionally surfaced as video/mp4.
        if ($mediaType === 'audio' && $mimeType === 'video/mp4') {
            return 'audio/mp4';
        }

        return $mimeType;
    }

    private function resolveContainerMimeType(string $path, string $declaredMimeType, string $mediaType, int $size): string
    {
        $handle = @fopen($path, 'rb');
        $prefix = $handle !== false ? fread($handle, 64) : false;
        if (is_resource($handle)) {
            fclose($handle);
        }
        if (!is_string($prefix)) {
            $this->logRejectedMedia('unreadable', $declaredMimeType, '', $mediaType, $size, '');
            throw new HttpException(422, 'INVALID_MEDIA', 'The uploaded recording could not be inspected.');
        }

        $container = '';
        if (strlen($prefix) >= 4 && substr($prefix, 0, 4) === "\x1A\x45\xDF\xA3") {
            $container = 'webm';
        } elseif (strlen($prefix) >= 4 && substr($prefix, 0, 4) === 'OggS') {
            $container = 'ogg';
        } elseif (strlen($prefix) >= 12 && substr($prefix, 0, 4) === 'RIFF' && substr($prefix, 8, 4) === 'WAVE') {
            $container = 'wav';
        } elseif (strlen($prefix) >= 12 && substr($prefix, 4, 4) === 'ftyp') {
            $container = 'mp4';
        }

        $containerMimeTypes = $mediaType === 'video'
            ? array('webm' => 'video/webm', 'mp4' => 'video/mp4')
            : array('webm' => 'audio/webm', 'mp4' => 'audio/mp4', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav');

        if (!isset($containerMimeTypes[$container])) {
            $this->logRejectedMedia('unsupported_container', $declaredMimeType, $container, $mediaType, $size, $prefix);
            throw new HttpException(422, 'INVALID_MEDIA', 'The uploaded file does not contain a supported media container.');
        }

        if ($containerMimeTypes[$container] !== $declaredMimeType) {
            Log::event('declared MIME type corrected', array('declared' => $declaredMimeType, 'container' => $container));
        }

        return $containerMimeTypes[$container];
    }

    /**
     * Log enough to identify a browser's container format. The leading bytes
     * are container magic only and contain no recorded content.
     */
    private function logRejectedMedia(string $reason, string $declaredMimeType, string $container, string $mediaType, int $size, string $prefix): void
    {
        Log::event('media rejected', array(
            'reason' => $reason,
            'media' => $mediaType,
            'declared' => $declaredMimeType,
            'container' => $container === '' ? 'unknown' : $container,
            'size' => $size,
            'head' => bin2hex(substr($prefix, 0, 16)),
        ));
    }
}
