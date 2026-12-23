<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;

/**
 * Retention cleanup, run periodically by the cleanup container. Recordings
 * expire a fixed number of days after upload (superseded ones too); media
 * without metadata, expired idempotency/grant records and stale locks are
 * removed as well. A dry run only counts.
 */
class CleanupService
{
    /** Unfinished state writes older than a day belong to a request that was killed. */
    private const TEMPORARY_MAX_AGE_SECONDS = 86400;

    private Config $config;
    private AtomicJsonStore $state;
    private RecordingStorage $recordings;
    private MediaLayout $layout;

    public function __construct(
        Config $config,
        ?AtomicJsonStore $state = null,
        ?RecordingStorage $recordings = null
    ) {
        $this->config = $config;
        $this->state = $state ?? new AtomicJsonStore();
        $this->recordings = $recordings ?? new RecordingStorage($config, $this->state);
        $this->layout = new MediaLayout($config);
    }

    /** @return array<string,int|bool|string> */
    public function run(bool $dryRun = false, ?int $now = null): array
    {
        $retentionDays = $this->config->getRetentionDays();
        if ($retentionDays < 1) {
            throw new \RuntimeException('MEDIA_RECORDING_RETENTION_DAYS must be a positive integer.');
        }

        $now = $now ?? time();
        $cutoff = $now - ($retentionDays * 86400);
        $stats = array(
            'dry_run' => $dryRun,
            'retention_days' => $retentionDays,
            'expired_recordings' => 0,
            'superseded_recordings' => 0,
            'missing_media_state' => 0,
            'orphan_media' => 0,
            'idempotency_records' => 0,
            'grant_records' => 0,
            'lock_files' => 0,
            'temporary_files' => 0,
            'invalid_state' => 0,
            'errors' => 0,
        );

        $referencedMedia = $this->processMetadata($cutoff, $dryRun, $stats);
        $this->processOrphanMedia($referencedMedia, $cutoff, $dryRun, $stats);
        $this->processJsonState($this->config->getIdempotencyRoot(), 'created_at', $cutoff, $dryRun, 'idempotency_records', $stats);
        $this->processJsonState(
            $this->config->getGrantUseRoot(),
            'expires_at',
            $now - $this->config->getUploadTokenLeewaySeconds(),
            $dryRun,
            'grant_records',
            $stats
        );
        $this->processLockFiles($cutoff, $dryRun, $stats);
        $this->processTemporaryFiles($now - self::TEMPORARY_MAX_AGE_SECONDS, $dryRun, $stats);

        if (!$dryRun) {
            $this->pruneEmptyMediaDirectories();
        }

        return $stats;
    }

    /**
     * Delete expired recordings and state whose media is gone.
     *
     * @param array<string,int|bool|string> $stats
     * @return array<string,bool> Media paths (relative) still referenced by metadata
     */
    private function processMetadata(int $cutoff, bool $dryRun, array &$stats): array
    {
        $referenced = array();
        $root = $this->config->getMetadataRoot();
        foreach (is_dir($root) ? (glob($root . DIRECTORY_SEPARATOR . '*.json') ?: array()) : array() as $path) {
            if (is_link($path)) {
                $stats['errors']++;
                continue;
            }

            $metadata = $this->state->read($path);
            if ($metadata === null || empty($metadata['file_reference'])) {
                $this->removeInvalidState($path, $cutoff, $dryRun, $stats);
                continue;
            }

            $mediaPath = $this->recordings->resolveMediaPath($metadata);
            $relative = $mediaPath !== null ? $this->layout->relativeToRoot($mediaPath) : null;
            if ($relative !== null) {
                $referenced[$relative] = true;
            }

            $category = $this->classify($metadata, $path, $mediaPath, $cutoff);
            if ($category === '') {
                continue;
            }
            $stats[$category]++;
            if (!$dryRun && !$this->deleteUnderLock((string) $metadata['file_reference'])) {
                $stats['errors']++;
            }
        }

        return $referenced;
    }

    /**
     * Upload time that retention counts from: created_at, or the metadata
     * file's modification time for state without a readable timestamp.
     */
    public function uploadedAt(array $metadata, string $metadataPath): int
    {
        $createdAt = strtotime((string) ($metadata['created_at'] ?? ''));

        return $createdAt !== false ? $createdAt : (int) @filemtime($metadataPath);
    }

    /**
     * When the cleanup job deletes a recording: the first run at or after this
     * time removes it. The Recordings page shows this value, so it must stay
     * the same rule as classify().
     */
    public function deletionDueAt(array $metadata, string $metadataPath): int
    {
        return $this->uploadedAt($metadata, $metadataPath) + $this->config->getRetentionDays() * 86400;
    }

    /** Stats category of a recording due for deletion, or '' to keep it. */
    private function classify(array $metadata, string $metadataPath, ?string $mediaPath, int $cutoff): string
    {
        if ($mediaPath !== null && !is_file($mediaPath)) {
            return 'missing_media_state';
        }

        if ($this->uploadedAt($metadata, $metadataPath) >= $cutoff) {
            return '';
        }

        return ($metadata['status'] ?? 'active') === 'superseded' ? 'superseded_recordings' : 'expired_recordings';
    }

    /** Re-read under the recording lock: an upload may have changed it meanwhile. */
    private function deleteUnderLock(string $reference): bool
    {
        return $this->state->withLock($this->recordings->lockPath($reference), function () use ($reference): bool {
            $current = $this->recordings->loadMetadata($reference);

            return $current === null || $this->recordings->deleteRecording($current);
        });
    }

    /** @param array<string,int|bool|string> $stats */
    private function removeInvalidState(string $path, int $cutoff, bool $dryRun, array &$stats): void
    {
        if ((int) @filemtime($path) >= $cutoff) {
            return;
        }
        $stats['invalid_state']++;
        if (!$dryRun && !$this->state->delete($path)) {
            $stats['errors']++;
        }
    }

    /** @param array<string,bool> $referenced @param array<string,int|bool|string> $stats */
    private function processOrphanMedia(
        array $referenced,
        int $cutoff,
        bool $dryRun,
        array &$stats
    ): void {
        $root = realpath($this->config->getStorageRoot());
        if (!is_string($root) || is_link($root)) {
            return;
        }

        $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $iterator = new \RecursiveIteratorIterator($directory, \RecursiveIteratorIterator::LEAVES_ONLY);

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if (!$entry->isFile() || $entry->isLink()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
            if (isset($referenced[$relative]) || $entry->getMTime() >= $cutoff) {
                continue;
            }

            $stats['orphan_media']++;
            if (!$dryRun && !@unlink($entry->getPathname())) {
                $stats['errors']++;
            }
        }
    }

    /** @param array<string,int|bool|string> $stats */
    private function processJsonState(
        string $root,
        string $timestampField,
        int $cutoff,
        bool $dryRun,
        string $counter,
        array &$stats
    ): void {
        if (!is_dir($root)) {
            return;
        }

        foreach (glob($root . DIRECTORY_SEPARATOR . '*.json') ?: array() as $path) {
            if (is_link($path)) {
                $stats['errors']++;
                continue;
            }

            $record = $this->state->read($path);
            $timestamp = $record !== null ? ($record[$timestampField] ?? null) : null;
            if (is_numeric($timestamp)) {
                $recordedAt = (int) $timestamp;
            } else {
                $recordedAt = strtotime((string) $timestamp);
            }
            if ($recordedAt === false || $recordedAt === 0) {
                $recordedAt = (int) @filemtime($path);
            }

            if ($recordedAt >= $cutoff) {
                continue;
            }

            $stats[$counter]++;
            if (!$dryRun && !$this->state->delete($path)) {
                $stats['errors']++;
            }
        }
    }

    /** @param array<string,int|bool|string> $stats */
    private function processLockFiles(int $cutoff, bool $dryRun, array &$stats): void
    {
        $root = $this->config->getLockRoot();
        if (!is_dir($root)) {
            return;
        }

        foreach (glob($root . DIRECTORY_SEPARATOR . '*.lock') ?: array() as $path) {
            if (is_link($path) || (int) @filemtime($path) >= $cutoff) {
                continue;
            }

            $handle = @fopen($path, 'c+');
            if ($handle === false) {
                $stats['errors']++;
                continue;
            }

            if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                continue;
            }

            clearstatcache(true, $path);
            if (is_file($path) && (int) @filemtime($path) < $cutoff) {
                $stats['lock_files']++;
                if (!$dryRun && !@unlink($path)) {
                    $stats['errors']++;
                }
            }

            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Unfinished writes of AtomicJsonStore, left when a request was killed.
     *
     * @param array<string,int|bool|string> $stats
     */
    private function processTemporaryFiles(int $cutoff, bool $dryRun, array &$stats): void
    {
        foreach (array($this->config->getMetadataRoot(), $this->config->getIdempotencyRoot(), $this->config->getGrantUseRoot()) as $root) {
            foreach (glob($root . DIRECTORY_SEPARATOR . AtomicJsonStore::TEMPORARY_PREFIX . '*') ?: array() as $path) {
                if (is_link($path) || (int) @filemtime($path) >= $cutoff) {
                    continue;
                }
                $stats['temporary_files']++;
                if (!$dryRun && !@unlink($path)) {
                    $stats['errors']++;
                }
            }
        }
    }

    private function pruneEmptyMediaDirectories(): void
    {
        $root = realpath($this->config->getStorageRoot());
        if (!is_string($root) || is_link($root)) {
            return;
        }

        $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $iterator = new \RecursiveIteratorIterator($directory, \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if (!$entry->isDir() || $entry->isLink()) {
                continue;
            }
            $children = @scandir($entry->getPathname());
            if ($children === array('.', '..')) {
                @rmdir($entry->getPathname());
            }
        }
    }
}
