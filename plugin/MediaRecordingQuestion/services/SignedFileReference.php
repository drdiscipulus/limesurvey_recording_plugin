<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Verifies the compact recording references returned by the upload service.
 *
 * A reference is stored as a native LimeSurvey short-text answer. Verifying it
 * before LimeSurvey processes the survey POST prevents respondents from
 * inventing a reference to another recording.
 */
class MediaRecordingQuestion_SignedFileReference
{
    /**
     * Shape of a recording reference, shared with the upload service
     * (MediaRecordingUpload\Security\SignedFileReference::PATTERN).
     */
    public const PATTERN = 'rec_[A-Za-z0-9_-]{8,120}';

    /**
     * Validate a posted answer. A reference that does not verify for the
     * current subject is still accepted when LimeSurvey had already loaded
     * that exact value into its trusted survey session, e.g. a saved answer
     * after the respondent resumed in a new session with a new subject.
     *
     * @param string $value
     * @param string $secret
     * @param int $surveyId
     * @param int $questionId
     * @param string $subject
     * @param string $trustedExistingValue
     *
     * @return bool
     */
    public static function isValidPostedValue(
        $value,
        $secret,
        $surveyId,
        $questionId,
        $subject,
        $trustedExistingValue = ''
    ) {
        $value = trim((string) $value);

        if ($value === '') {
            return true;
        }

        if (self::verifySigned($value, $secret, $surveyId, $questionId, $subject)) {
            return true;
        }

        $trustedExistingValue = trim((string) $trustedExistingValue);

        return $trustedExistingValue !== ''
            && self::isPlausibleReference($value)
            && hash_equals($trustedExistingValue, $value);
    }

    /**
     * @param string $value
     * @param string $secret
     * @param int $surveyId
     * @param int $questionId
     * @param string $subject
     *
     * @return bool
     */
    public static function verifySigned($value, $secret, $surveyId, $questionId, $subject)
    {
        $value = trim((string) $value);
        $secret = (string) $secret;
        $surveyId = (int) $surveyId;
        $questionId = (int) $questionId;

        if (!MediaRecordingQuestion_Signing::isSecretUsable($secret) || $surveyId <= 0 || $questionId <= 0) {
            return false;
        }

        if (preg_match('/\A(rec_s1_[A-Za-z0-9_-]{22})_([A-Za-z0-9_-]{43})\z/', $value, $matches)) {
            if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', (string) $subject) !== 1) {
                return false;
            }

            $message = 'v1|' . $matches[1] . '|' . (string) $surveyId . '|' . (string) $questionId . '|' . (string) $subject;

            return hash_equals(MediaRecordingQuestion_Signing::hmacBase64Url($secret, $message), $matches[2]);
        }

        return false;
    }

    /**
     * @param string $value
     *
     * @return bool
     */
    public static function isPlausibleReference($value)
    {
        return preg_match('/\A' . self::PATTERN . '\z/', trim((string) $value)) === 1;
    }
}
