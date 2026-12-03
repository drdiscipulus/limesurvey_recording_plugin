<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

/**
 * How large an upload may be: derived from the duration cap and the preset
 * bit rates (RecordingLimits), so operators configure minutes, not bytes.
 * PHP's own upload_max_filesize and post_max_size can make the real limit
 * smaller; /health publishes that effective limit and warns when it is too
 * small for the duration cap.
 */
class UploadSizeLimits
{
    /** @var RecordingLimits */
    private $recordingLimits;

    public function __construct(?RecordingLimits $recordingLimits = null)
    {
        $this->recordingLimits = $recordingLimits ?? new RecordingLimits();
    }

    /** Largest accepted file of a media type: the limit of its largest preset. */
    public function maxBytes(string $mediaType): int
    {
        return $this->recordingLimits->mediaMaxBytes(self::media($mediaType));
    }

    /** Limit for one upload of a preset. */
    public function maxBytesForPreset(string $mediaType, string $preset): int
    {
        return $this->recordingLimits->maxBytes(self::media($mediaType), $preset);
    }

    /**
     * Largest file this service actually accepts: maxBytes(), or PHP's
     * request limits if they are smaller. Published on /health so the plugin
     * can warn authors before respondents fail.
     */
    public function effectiveMaxBytes(string $mediaType): int
    {
        return min($this->maxBytes($mediaType), $this->phpRequestLimitBytes() ?? PHP_INT_MAX);
    }

    /**
     * Configuration that works but cannot store every allowed recording:
     * PHP limits below what the duration cap needs.
     * Reported on /health without making the service unready, so other
     * presets keep working.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        $warnings = array();
        foreach (array('audio', 'video') as $media) {
            foreach (RecordingLimits::PRESETS as $preset) {
                $need = $this->recordingLimits->maxBytes($media, $preset);
                $accepted = min($this->maxBytesForPreset($media, $preset), $this->phpRequestLimitBytes() ?? PHP_INT_MAX);
                if ($accepted < $need) {
                    $warnings[] = sprintf(
                        '%s %s recordings of up to %d s need %d bytes, but only %d bytes are accepted; raise PHP upload_max_filesize/post_max_size (and the proxy body limit) or lower the duration cap.',
                        ucfirst($media),
                        $preset,
                        $this->recordingLimits->maxDurationSeconds(),
                        $need,
                        $accepted
                    );
                }
            }
        }

        return $warnings;
    }

    /** Anything other than "video" counts as audio, the smaller limit. */
    private static function media(string $mediaType): string
    {
        return $mediaType === 'video' ? 'video' : 'audio';
    }

    /** The smaller of upload_max_filesize and post_max_size; null when neither limits. */
    private function phpRequestLimitBytes(): ?int
    {
        $limit = null;
        foreach (array('upload_max_filesize', 'post_max_size') as $setting) {
            $bytes = self::iniBytes((string) ini_get($setting));
            if ($bytes > 0) {
                $limit = $limit === null ? $bytes : min($limit, $bytes);
            }
        }

        return $limit;
    }

    /** php.ini size such as "200M" in bytes (PHP's K/M/G are binary); 0 for none. */
    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || !preg_match('/^([0-9]+)\s*([KMG]?)/i', $value, $match)) {
            return 0;
        }
        $factor = array('' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824)[strtoupper($match[2])];

        return (int) $match[1] * $factor;
    }
}
