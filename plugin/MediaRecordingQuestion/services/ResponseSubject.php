<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * The opaque response subject of a survey session: a keyed hash that binds
 * upload grants and signed file references to one response without telling
 * the upload service who the respondent is.
 *
 * With a LimeSurvey response ID the subject is derived from it; before the
 * response exists (a recording on the first page) a random subject is used.
 * Either way it is stored in the survey session, so it stays the same for the
 * whole session even after LimeSurvey assigns the response ID.
 *
 * Raw request parameters deliberately do not enter this class; the plugin
 * passes only values from LimeSurvey's survey session.
 */
class MediaRecordingQuestion_ResponseSubject
{
    /** base64url of a SHA-256 HMAC: 43 characters. */
    public const PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

    /**
     * @param string $secret upload signing secret
     * @param int $surveyId
     * @param string $responseId LimeSurvey response ID, '' before it exists
     * @param string $existingSubject subject already stored in the survey session
     *
     * @return string the subject, or '' when the secret is unusable
     */
    public static function resolve($secret, $surveyId, $responseId, $existingSubject = '')
    {
        $surveyId = (int) $surveyId;
        if (!MediaRecordingQuestion_Signing::isSecretUsable((string) $secret) || $surveyId <= 0) {
            return '';
        }
        if (self::isValid($existingSubject)) {
            return (string) $existingSubject;
        }
        $responseId = trim((string) $responseId);
        if (ctype_digit($responseId) && (int) $responseId > 0) {
            return MediaRecordingQuestion_Signing::hmacBase64Url($secret, 'v1|subject|' . $surveyId . '|response|' . (int) $responseId);
        }

        return MediaRecordingQuestion_Signing::hmacBase64Url($secret, 'v1|subject|' . $surveyId . '|anonymous|' . random_bytes(32));
    }

    /** @return bool */
    public static function isValid($subject)
    {
        return preg_match(self::PATTERN, (string) $subject) === 1;
    }
}
