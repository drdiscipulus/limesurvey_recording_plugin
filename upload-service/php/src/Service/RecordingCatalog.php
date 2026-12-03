<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\Security\SignedFileReference;

/**
 * Read side for researchers: the recordings of one survey, their public
 * list fields, download names and the CSV index. Listing scans the metadata
 * directory like the cleanup job does; there is no separate index.
 *
 * Download names are "<response ID>_<question code>.<ext>". The service does
 * not know LimeSurvey's response IDs (the response row often does not exist
 * yet when a recording is uploaded), so the plugin passes them with every
 * download; a recording without a submitted response is named
 * "no-response_<question code>_<reference ID>.<ext>".
 */
class RecordingCatalog
{
    private const CSV_COLUMNS = array(
        'zip_entry', 'file_reference', 'response_id', 'question_id', 'question_code', 'media_type', 'mime_type', 'file_size', 'duration_ms', 'created_at', 'deletion_due_at', 'status', 'file_sha256',
        'quality_preset', 'capture_width', 'capture_height', 'capture_frame_rate', 'capture_sample_rate', 'capture_channels',
        'capture_echo_cancellation', 'capture_noise_suppression', 'capture_auto_gain_control',
    );
    /** CSV column => key in the recording's capture metadata. */
    private const CAPTURE_COLUMNS = array(
        'quality_preset' => 'preset', 'capture_width' => 'width', 'capture_height' => 'height', 'capture_frame_rate' => 'frameRate',
        'capture_sample_rate' => 'sampleRate', 'capture_channels' => 'channelCount', 'capture_echo_cancellation' => 'echoCancellation',
        'capture_noise_suppression' => 'noiseSuppression', 'capture_auto_gain_control' => 'autoGainControl',
    );
    private const EXTENSIONS = array(
        'audio/webm' => 'webm', 'audio/mp4' => 'm4a', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav',
        'video/webm' => 'webm', 'video/mp4' => 'mp4',
    );

    private Config $config;
    private AtomicJsonStore $state;
    private RecordingStorage $storage;
    private CleanupService $cleanup;

    public function __construct(Config $config, ?AtomicJsonStore $state = null, ?RecordingStorage $storage = null)
    {
        $this->config = $config;
        $this->state = $state ?? new AtomicJsonStore();
        $this->storage = $storage ?? new RecordingStorage($config, $this->state);
        $this->cleanup = new CleanupService($config, $this->state, $this->storage);
    }

    public function retentionDays(): int
    {
        return $this->config->getRetentionDays();
    }

    /**
     * When retention cleanup deletes the recording (ISO 8601, UTC), from the
     * same rule the cleanup job applies; null for deleted recordings.
     */
    public function deletionDueAt(array $metadata): ?string
    {
        if (($metadata['status'] ?? 'active') === 'deleted') {
            return null;
        }
        $path = $this->config->getMetadataRoot() . DIRECTORY_SEPARATOR . (string) $metadata['file_reference'] . '.json';

        return gmdate('Y-m-d\TH:i:s\Z', $this->cleanup->deletionDueAt($metadata, $path));
    }

    /**
     * Metadata of every recording of one survey, oldest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function forSurvey(string $surveyId, string $questionId = ''): array
    {
        $root = $this->config->getMetadataRoot();
        $recordings = array();
        foreach (is_dir($root) ? (glob($root . DIRECTORY_SEPARATOR . 'rec_*.json') ?: array()) : array() as $path) {
            if (is_link($path)) {
                continue;
            }
            $metadata = $this->state->read($path);
            if ($metadata === null
                || (string) ($metadata['survey_id'] ?? '') !== $surveyId
                || ($questionId !== '' && (string) ($metadata['question_id'] ?? '') !== $questionId)
                || basename($path) !== (string) ($metadata['file_reference'] ?? '') . '.json') {
                continue;
            }
            $recordings[] = $metadata;
        }
        usort($recordings, function (array $a, array $b): int {
            return array((string) ($a['created_at'] ?? ''), (string) $a['file_reference'])
                <=> array((string) ($b['created_at'] ?? ''), (string) $b['file_reference']);
        });

        return $recordings;
    }

    /**
     * Recordings of one question and/or matching a search. The term matches
     * part of the reference (case-insensitive); with both a term and
     * references, either may match.
     *
     * @param string[] $references
     */
    public function filter(array $recordings, string $questionId, string $search, array $references): array
    {
        $term = strtolower(trim($search));

        return array_values(array_filter($recordings, function (array $metadata) use ($questionId, $term, $references): bool {
            if ($questionId !== '' && (string) ($metadata['question_id'] ?? '') !== $questionId) {
                return false;
            }
            if ($term === '' && $references === array()) {
                return true;
            }
            if (in_array((string) $metadata['file_reference'], $references, true)) {
                return true;
            }

            return $term !== '' && strpos(strtolower((string) $metadata['file_reference']), $term) !== false;
        }));
    }

    /** @return array<int,array{question_id:string, question_code:string}> every recorded question, by code */
    public function questions(array $recordings): array
    {
        $questions = array();
        foreach ($recordings as $metadata) {
            $questions[(string) ($metadata['question_id'] ?? '')] = (string) ($metadata['question_code'] ?? '');
        }
        $list = array();
        foreach ($questions as $questionId => $code) {
            $list[] = array('question_id' => (string) $questionId, 'question_code' => $code);
        }
        // By code, then by question ID, so equal codes keep a stable order.
        usort($list, function (array $a, array $b): int {
            return strnatcmp($a['question_code'], $b['question_code']) ?: ((int) $a['question_id'] <=> (int) $b['question_id']);
        });

        return $list;
    }

    /** One recording, only if it belongs to the survey. */
    public function find(string $surveyId, string $reference): ?array
    {
        $metadata = $this->storage->loadMetadata($reference);

        return $metadata !== null && (string) ($metadata['survey_id'] ?? '') === $surveyId ? $metadata : null;
    }

    /** Absolute path of a recording's media if it exists inside the storage root. */
    public function mediaPath(array $metadata): ?string
    {
        if (($metadata['status'] ?? 'active') === 'deleted') {
            return null;
        }
        $path = $this->storage->resolveMediaPath($metadata);

        return $path !== null && is_file($path) && !is_link($path) ? $path : null;
    }

    /** @return array<string,mixed> fields the admin list exposes */
    public function listItem(array $metadata): array
    {
        return array(
            'file_reference' => (string) $metadata['file_reference'],
            'file_name' => (string) ($metadata['file_name'] ?? ''),
            'question_id' => (string) ($metadata['question_id'] ?? ''),
            'question_code' => (string) ($metadata['question_code'] ?? ''),
            'media_type' => (string) ($metadata['media_type'] ?? ''),
            'mime_type' => (string) ($metadata['mime_type'] ?? ''),
            'file_size' => (int) ($metadata['file_size'] ?? 0),
            'duration_ms' => (int) ($metadata['duration_ms'] ?? 0),
            'created_at' => (string) ($metadata['created_at'] ?? ''),
            'deletion_due_at' => $this->deletionDueAt($metadata),
            'status' => (string) ($metadata['status'] ?? 'active'),
            'replaced_by_file_reference' => $metadata['replaced_by_file_reference'] ?? null,
            'media_available' => $this->mediaPath($metadata) !== null,
            'capture' => isset($metadata['capture']) && is_array($metadata['capture']) ? $metadata['capture'] : null,
            'quality_preset' => isset($metadata['quality_preset']) ? (string) $metadata['quality_preset'] : null,
        );
    }

    /**
     * Download name of one recording.
     *
     * @param int|null $responseId LimeSurvey response whose answer holds the recording
     */
    public function downloadName(array $metadata, ?int $responseId): string
    {
        $code = $this->slug((string) ($metadata['question_code'] ?? ''), 'recording');
        $base = $responseId !== null ? $responseId . '_' . $code : 'no-response_' . $code . '_' . $this->referenceId($metadata);

        return $base . '.' . $this->extension($metadata);
    }

    /**
     * Archive plan with unique entry names (see downloadName()). Superseded
     * takes only on request, marked as such; deleted or missing media never.
     *
     * @param array<string,int> $responseIds reference => LimeSurvey response ID
     *
     * @return array<int,array{name:string, path:string, metadata:array, responseId:int|null}>
     */
    public function archiveEntries(array $recordings, bool $includeSuperseded, array $responseIds): array
    {
        $entries = array();
        $used = array('recordings.csv' => true);
        foreach ($recordings as $metadata) {
            $status = (string) ($metadata['status'] ?? 'active');
            $path = $this->mediaPath($metadata);
            if ($path === null || ($status !== 'active' && !($includeSuperseded && $status === 'superseded'))) {
                continue;
            }
            $responseId = $responseIds[(string) $metadata['file_reference']] ?? null;
            $name = $this->downloadName($metadata, $responseId);
            $extension = '.' . $this->extension($metadata);
            $base = substr($name, 0, -strlen($extension));
            if ($status === 'superseded') {
                $name = $base . '_superseded_' . $this->referenceId($metadata) . $extension;
            } elseif (isset($used[strtolower($name)])) {
                // Two active recordings of one response and question should not
                // exist; keep both, distinguished by their reference.
                $name = $base . '_' . $this->referenceId($metadata) . $extension;
            }
            $used[strtolower($name)] = true;
            $entries[] = array('name' => $name, 'path' => $path, 'metadata' => $metadata, 'responseId' => $responseId);
        }

        return $entries;
    }

    /** CSV index of an archive; cells that a spreadsheet would evaluate are made inert. */
    public function csvIndex(array $entries): string
    {
        $handle = fopen('php://temp', 'w+b');
        fputcsv($handle, self::CSV_COLUMNS, ',', '"', '');
        foreach ($entries as $entry) {
            $metadata = $entry['metadata'];
            $metadata['response_id'] = $entry['responseId'] ?? '';
            $metadata['deletion_due_at'] = $this->deletionDueAt($metadata);
            $capture = isset($metadata['capture']) && is_array($metadata['capture']) ? $metadata['capture'] : array();
            foreach (self::CAPTURE_COLUMNS as $column => $key) {
                // The signed preset of the upload grant wins over the browser's report.
                $value = $column === 'quality_preset' && !empty($metadata['quality_preset']) ? $metadata['quality_preset'] : ($capture[$key] ?? '');
                $metadata[$column] = is_bool($value) ? ($value ? 'on' : 'off') : $value;
            }
            $row = array($entry['name']);
            foreach (array_slice(self::CSV_COLUMNS, 1) as $column) {
                $row[] = $this->inertCell((string) ($metadata[$column] ?? ''));
            }
            fputcsv($handle, $row, ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function extension(array $metadata): string
    {
        return self::EXTENSIONS[(string) ($metadata['mime_type'] ?? '')] ?? 'bin';
    }

    private function referenceId(array $metadata): string
    {
        return SignedFileReference::randomPart((string) $metadata['file_reference']);
    }

    private function slug(string $value, string $fallback): string
    {
        $value = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $value), '-._');
        $value = substr($value, 0, 80);

        return $value !== '' ? $value : $fallback;
    }

    private function inertCell(string $value): string
    {
        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
    }
}
