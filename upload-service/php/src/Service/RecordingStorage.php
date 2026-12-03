<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Log;
use MediaRecordingUpload\Security\SignedFileReference;

/**
 * Lifecycle of stored recordings: commit an upload, replace a previous
 * recording, delete on request. Media files live under the storage root
 * (see MediaLayout); private metadata lives in the state root, one JSON
 * document per file reference. Operations on one reference run under its lock.
 *
 * Metadata status: active -> superseded (replaced) or deleted (tombstone
 * kept until retention cleanup).
 */
class RecordingStorage
{
    private const FILE_PERMISSIONS = 0660;

    private Config $config;
    private AtomicJsonStore $state;
    private SignedFileReference $references;
    private MediaLayout $layout;

    public function __construct(
        Config $config,
        ?AtomicJsonStore $state = null,
        ?SignedFileReference $references = null
    ) {
        $this->config = $config;
        $this->state = $state ?? new AtomicJsonStore();
        $this->references = $references ?? new SignedFileReference($config);
        $this->layout = new MediaLayout($config);
    }

    /**
     * Store a validated upload, replacing its previous recording if named.
     *
     * @return array<string,mixed> API response
     */
    public function storeUpload(array $request): array
    {
        $this->layout->ensureDirectory();
        $this->assertFreeSpace((int) $request['actual_file_size']);

        $previousReference = (string) $request['previous_file_reference'];
        if ($previousReference === '') {
            return $this->commitUpload($request, null);
        }

        return $this->state->withLock($this->lockPath($previousReference), function () use ($request, $previousReference): array {
            return $this->commitUpload($request, $this->loadReplaceable($previousReference, $request));
        });
    }

    /**
     * Delete the takes a saved answer replaced. $reference is the recording
     * LimeSurvey stored in a submitted response; every take it replaced
     * (directly or through a chain of re-recordings) that is still marked
     * superseded is deleted. The named recording itself always stays.
     *
     * @return array{success:bool, file_reference:string, deleted:string[]}
     */
    public function discardReplaced(string $surveyId, string $reference, string $userId): array
    {
        if (!$this->isSafeReference($reference)) {
            throw new HttpException(404, 'RECORDING_NOT_FOUND', 'No such recording in this survey.');
        }
        $current = $this->loadMetadata($reference);
        if ($current === null || (string) ($current['survey_id'] ?? '') !== $surveyId || ($current['status'] ?? 'active') !== 'active') {
            throw new HttpException(404, 'RECORDING_NOT_FOUND', 'No such recording in this survey.');
        }
        $deleted = array();
        $seen = array($reference => true);
        $previous = (string) ($current['replaces_file_reference'] ?? '');
        for ($step = 0; $previous !== '' && !isset($seen[$previous]) && $step < 100; $step++) {
            $seen[$previous] = true;
            if (!$this->isSafeReference($previous)) {
                break;
            }
            $next = $this->state->withLock($this->lockPath($previous), function () use ($previous, $current, $reference, $userId, &$deleted): string {
                $metadata = $this->loadMetadata($previous);
                if ($metadata === null
                    || (string) ($metadata['survey_id'] ?? '') !== (string) $current['survey_id']
                    || (string) ($metadata['question_id'] ?? '') !== (string) $current['question_id']) {
                    return '';
                }
                if (($metadata['status'] ?? 'active') === 'superseded' && $this->removeMedia($metadata)) {
                    $this->markDeleted($metadata, array('deleted_by' => 'replaced:' . $userId, 'deleted_because_replaced_by' => $reference));
                    $deleted[] = $previous;
                }

                return (string) ($metadata['replaces_file_reference'] ?? '');
            });
            $previous = $next;
        }

        return array('success' => true, 'file_reference' => $reference, 'deleted' => $deleted);
    }

    /** Delete only the exact active recording owned by the authenticated response. */
    public function deleteAuthorized(string $reference, array $grant): array
    {
        if (!$this->isSafeReference($reference)) {
            throw new HttpException(403, 'DELETE_FORBIDDEN', 'This recording cannot be deleted with this grant.');
        }

        return $this->state->withLock($this->lockPath($reference), function () use ($reference, $grant): array {
            $metadata = $this->loadMetadata($reference);
            if ($metadata === null || !$this->isOwnedByGrant($metadata, $grant)) {
                throw new HttpException(403, 'DELETE_FORBIDDEN', 'This recording cannot be deleted with this grant.');
            }

            $status = (string) ($metadata['status'] ?? 'active');
            if ($status === 'active') {
                if (!$this->removeMedia($metadata)) {
                    throw new HttpException(500, 'DELETE_FAILED', 'The recording could not be deleted. Please try again.');
                }
                $this->markDeleted($metadata);
            } elseif ($status !== 'deleted') {
                throw new HttpException(409, 'DELETE_CONFLICT', 'This recording has already been replaced. Reload the survey page.');
            }

            return array('success' => true, 'file_reference' => $reference, 'deleted' => true);
        });
    }

    /**
     * Researcher deletion through the LimeSurvey Recordings page: removes the
     * media of an active or superseded recording of the granted survey and
     * keeps a tombstone, like respondent deletion. Retrying is safe.
     */
    public function deleteByAdmin(string $surveyId, string $reference, string $userId): array
    {
        if (!$this->isSafeReference($reference)) {
            throw new HttpException(404, 'RECORDING_NOT_FOUND', 'No such recording in this survey.');
        }

        return $this->state->withLock($this->lockPath($reference), function () use ($surveyId, $reference, $userId): array {
            $metadata = $this->loadMetadata($reference);
            if ($metadata === null || (string) ($metadata['survey_id'] ?? '') !== $surveyId) {
                throw new HttpException(404, 'RECORDING_NOT_FOUND', 'No such recording in this survey.');
            }
            if (($metadata['status'] ?? 'active') !== 'deleted') {
                if (!$this->removeMedia($metadata)) {
                    throw new HttpException(500, 'DELETE_FAILED', 'The recording could not be deleted. Please try again.');
                }
                $this->markDeleted($metadata, array('deleted_by' => 'admin:' . $userId));
            }

            return array('success' => true, 'file_reference' => $reference, 'deleted' => true);
        });
    }

    /**
     * Delete media and metadata together (retention cleanup). A false result
     * leaves metadata in place so a later pass can retry safely.
     */
    public function deleteRecording(array $metadata): bool
    {
        $mediaPath = $this->layout->resolve($metadata);
        if ($mediaPath === null || is_link($mediaPath) || (is_file($mediaPath) && !@unlink($mediaPath))) {
            return false;
        }

        $reference = (string) $metadata['file_reference'];

        return $this->isSafeReference($reference) && $this->state->delete($this->metadataPath($reference));
    }

    public function loadMetadata(string $fileReference): ?array
    {
        if (!$this->isSafeReference($fileReference)) {
            return null;
        }

        $metadata = $this->state->read($this->metadataPath($fileReference));

        return $metadata !== null && (string) ($metadata['file_reference'] ?? '') === $fileReference ? $metadata : null;
    }

    public function saveMetadata(array $metadata): void
    {
        $reference = (string) ($metadata['file_reference'] ?? '');
        if (!$this->isSafeReference($reference)) {
            throw new \RuntimeException('Refusing to persist metadata with an invalid reference.');
        }

        $this->state->write($this->metadataPath($reference), $metadata);
    }

    public function resolveMediaPath(array $metadata): ?string
    {
        return $this->layout->resolve($metadata);
    }

    /** Lock file serializing every operation on one recording reference. */
    public function lockPath(string $reference): string
    {
        return $this->config->getLockRoot() . DIRECTORY_SEPARATOR . 'recording-' . hash('sha256', $reference) . '.lock';
    }

    /** @return array<string,mixed> */
    public function metadataToApiResponse(array $metadata): array
    {
        $response = array(
            'success' => true,
            'file_reference' => (string) $metadata['file_reference'],
            'file_name' => (string) $metadata['file_name'],
            'mime_type' => (string) $metadata['mime_type'],
            'file_size' => (int) $metadata['file_size'],
            'created_at' => (string) $metadata['created_at'],
        );
        if (!empty($metadata['replaces_file_reference'])) {
            $response['replaces_file_reference'] = (string) $metadata['replaces_file_reference'];
        }

        return $response;
    }

    /** The previous recording if this request may replace it; must run under its lock. */
    private function loadReplaceable(string $reference, array $request): array
    {
        $previous = $this->loadMetadata($reference);
        if ($previous === null) {
            throw new HttpException(409, 'REPLACEMENT_CONFLICT', 'The previous recording does not exist.');
        }

        // A superseded recording may be replaced again only when the grant
        // itself names it (the respondent resumed with an older saved answer).
        $status = (string) ($previous['status'] ?? 'active');
        $isAuthorizedResume = $status === 'superseded' && ($request['previous_reference_authorization'] ?? '') === 'grant';
        if ($status !== 'active' && !$isAuthorizedResume) {
            throw new HttpException(409, 'REPLACEMENT_CONFLICT', 'The previous recording is not replaceable.');
        }
        if (!$this->belongsToGrant($previous, $request)) {
            throw new HttpException(409, 'REPLACEMENT_CONFLICT', 'The previous recording belongs to different survey context.');
        }

        return $previous;
    }

    /** @return array<string,mixed> */
    private function commitUpload(array $request, ?array $previous): array
    {
        $fileReference = $this->references->create(
            (string) $request['survey_id'],
            (string) $request['question_id'],
            (string) $request['subject']
        );
        // Stored under the random part of the reference: unique, and nothing
        // about the respondent. Readable names are given at download.
        $plan = $this->layout->plan($request, SignedFileReference::randomPart($fileReference));
        $finalPath = $this->writeMedia((string) $request['tmp_name'], $plan['directory'], $plan['fileName'], !empty($request['processed_file']));

        $metadata = $this->buildMetadata($request, $fileReference, $plan, (int) filesize($finalPath), $previous);
        try {
            $this->saveMetadata($metadata);
        } catch (\Throwable $exception) {
            @unlink($finalPath);
            throw new HttpException(500, 'STORAGE_ERROR', 'Unable to persist recording state.');
        }

        if ($previous !== null) {
            $this->markSuperseded($previous, $fileReference, $metadata['created_at']);
        }

        return $this->metadataToApiResponse($metadata);
    }

    /** Stage next to the target and rename, so a file is never visible half-written. */
    private function writeMedia(string $uploadedFile, string $directory, string $fileName, bool $processed = false): string
    {
        $absoluteDirectory = $this->layout->ensureDirectory($directory);
        $finalPath = $absoluteDirectory . DIRECTORY_SEPARATOR . $fileName;
        $stagedPath = $absoluteDirectory . DIRECTORY_SEPARATOR . '.upload-' . bin2hex(random_bytes(12));

        if (file_exists($finalPath) || !$this->moveUpload($uploadedFile, $stagedPath, $processed)) {
            throw new HttpException(500, 'STORAGE_ERROR', 'Unable to stage the uploaded recording.');
        }
        @chmod($stagedPath, self::FILE_PERMISSIONS);
        if (!@rename($stagedPath, $finalPath)) {
            @unlink($stagedPath);
            throw new HttpException(500, 'STORAGE_ERROR', 'Unable to commit the uploaded recording.');
        }
        @chmod($finalPath, self::FILE_PERMISSIONS);

        return $finalPath;
    }

    /** @return array<string,mixed> */
    private function buildMetadata(array $request, string $fileReference, array $plan, int $fileSize, ?array $previous): array
    {
        return array(
            'schema_version' => 2,
            'file_reference' => $fileReference,
            'file_name' => $plan['fileName'],
            'mime_type' => (string) $request['mime_type'],
            'file_size' => $fileSize,
            'media_path' => $plan['directory'] . '/' . $plan['fileName'],
            'survey_id' => (string) $request['survey_id'],
            'question_id' => (string) $request['question_id'],
            'question_code' => (string) $request['question_code'],
            'subject' => (string) $request['subject'],
            'media_type' => (string) $request['media_type'],
            'duration_ms' => (int) $request['duration_ms'],
            // Set when ffmpeg checked the upload: the browser's value and the received file's hash.
            'reported_duration_ms' => isset($request['reported_duration_ms']) ? (int) $request['reported_duration_ms'] : null,
            'upload_sha256' => isset($request['upload_sha256']) ? (string) $request['upload_sha256'] : null,
            'capture' => !empty($request['capture']) ? $request['capture'] : null,
            'quality_preset' => (string) ($request['quality_preset'] ?? 'standard'),
            'file_sha256' => (string) $request['file_sha256'],
            'created_at' => gmdate('c'),
            'status' => 'active',
            'idempotency_key' => (string) $request['idempotency_key'],
            'replaces_file_reference' => $previous !== null ? (string) $previous['file_reference'] : null,
            'replaced_by_file_reference' => null,
        );
    }

    /**
     * The replaced recording stays until the response that names its
     * replacement is submitted (discardReplaced()), or at the latest until its
     * retention deadline, so an interrupted LimeSurvey save never loses the
     * only copy.
     */
    private function markSuperseded(array $previous, string $replacedBy, string $at): void
    {
        $previous['status'] = 'superseded';
        $previous['superseded_at'] = $at;
        $previous['replaced_by_file_reference'] = $replacedBy;
        try {
            $this->saveMetadata($previous);
        } catch (\Throwable $exception) {
            // Both recordings stay durable; a failed annotation must not fail the upload.
            Log::event('unable to mark a replaced recording as superseded');
        }
    }

    private function belongsToGrant(array $metadata, array $request): bool
    {
        if ((string) ($metadata['survey_id'] ?? '') !== (string) $request['survey_id']
            || (string) ($metadata['question_id'] ?? '') !== (string) $request['question_id']) {
            return false;
        }

        // The grant's exact previous reference came from trusted LimeSurvey
        // state. It stays authoritative when a resumed session derived a new
        // subject or the recording has none. Same-page chained
        // references not named by the grant still require subject binding in
        // UploadValidator.
        return hash_equals((string) ($metadata['subject'] ?? ''), (string) $request['subject'])
            || (string) $request['previous_file_reference'] === (string) ($metadata['file_reference'] ?? '');
    }

    /** previous_ref is signed by LimeSurvey and may authorize a resumed response. */
    private function isOwnedByGrant(array $metadata, array $grant): bool
    {
        return (string) $metadata['survey_id'] === (string) $grant['survey_id']
            && (string) $metadata['question_id'] === (string) $grant['question_id']
            && ((string) ($grant['previous_file_reference'] ?? '') === (string) $metadata['file_reference']
                || (!empty($metadata['subject']) && hash_equals((string) $metadata['subject'], (string) $grant['subject'])));
    }

    private function assertFreeSpace(int $incomingBytes): void
    {
        $minimum = $this->config->getMinimumFreeBytes();
        if ($minimum === 0) {
            return;
        }

        $available = @disk_free_space($this->config->getStorageRoot());
        if (!is_float($available) && !is_int($available)) {
            throw new HttpException(503, 'STORAGE_UNAVAILABLE', 'Recording storage capacity could not be determined.');
        }
        if ($available - $incomingBytes < $minimum) {
            throw new HttpException(507, 'INSUFFICIENT_STORAGE', 'Recording storage is below its configured free-space reserve.');
        }
    }

    /**
     * Move the received file into storage. The CLI branch exists for the test
     * runner, which has no real PHP uploads; web requests never run as CLI.
     */
    private function moveUpload(string $source, string $destination, bool $processed = false): bool
    {
        // A file remuxed by MediaProcessor is the service's own temporary file.
        if ($processed) {
            return is_file($source) && !is_link($source) && @rename($source, $destination);
        }

        return move_uploaded_file($source, $destination)
            || (PHP_SAPI === 'cli' && is_file($source) && !is_link($source) && @rename($source, $destination));
    }

    /** Remove the media file; true when it is gone. Refuses links and paths outside the root. */
    private function removeMedia(array $metadata): bool
    {
        $path = $this->layout->resolve($metadata);

        return $path !== null && !is_link($path) && (!file_exists($path) || @unlink($path));
    }

    /**
     * Keep the metadata as a tombstone: retries of a deletion stay safe, and a
     * deleted reference can neither be downloaded nor replaced again.
     *
     * @param array<string,string> $details who or what deleted it
     */
    private function markDeleted(array $metadata, array $details = array()): void
    {
        $this->saveMetadata(array_merge($metadata, array('status' => 'deleted', 'deleted_at' => gmdate('c')), $details));
    }

    private function metadataPath(string $fileReference): string
    {
        return $this->config->getMetadataRoot() . DIRECTORY_SEPARATOR . $fileReference . '.json';
    }

    private function isSafeReference(string $reference): bool
    {
        return (bool) preg_match('/^' . SignedFileReference::PATTERN . '$/', $reference);
    }
}
