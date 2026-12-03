<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Security;

use MediaRecordingUpload\Config;

/**
 * Creates and verifies the compact answer value shared with the LimeSurvey
 * plugin. Fixed component lengths avoid ambiguity because '_' is base64url.
 */
class SignedFileReference
{
    /**
     * Shape of every reference the service accepts in a URL, a form field or
     * a file name (signed references of version 1 are a stricter subset).
     * The LimeSurvey plugin uses the same pattern
     * (MediaRecordingQuestion_SignedFileReference::PATTERN).
     */
    public const PATTERN = 'rec_[A-Za-z0-9_-]{8,120}';

    private Config $config;

    /**
     * The random, non-secret part of a reference (22 characters after
     * "rec_s1_"): stored file names and readable names use it to tell
     * recordings apart without private metadata.
     */
    public static function randomPart(string $reference): string
    {
        return substr($reference, strlen('rec_s1_'), 22);
    }

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function create(string $surveyId, string $questionId, string $subject): string
    {
        $base = 'rec_s1_' . Base64Url::encode(random_bytes(16));
        $signature = hash_hmac(
            'sha256',
            $this->signatureMessage($base, $surveyId, $questionId, $subject),
            $this->config->getUploadSigningSecret(),
            true
        );

        return $base . '_' . Base64Url::encode($signature);
    }

    public function isBoundTo(
        string $reference,
        string $surveyId,
        string $questionId,
        string $subject
    ): bool {
        if (!preg_match('/^(rec_s1_[A-Za-z0-9_-]{22})_([A-Za-z0-9_-]{43})$/', $reference, $matches)) {
            return false;
        }

        $expected = hash_hmac(
            'sha256',
            $this->signatureMessage($matches[1], $surveyId, $questionId, $subject),
            $this->config->getUploadSigningSecret(),
            true
        );
        $provided = Base64Url::decode($matches[2]);

        return $provided !== null && hash_equals($expected, $provided);
    }

    private function signatureMessage(string $base, string $surveyId, string $questionId, string $subject): string
    {
        return implode('|', array('v1', $base, $surveyId, $questionId, $subject));
    }
}
