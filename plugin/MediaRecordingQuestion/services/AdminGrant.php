<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Short-lived grant for the upload service's admin routes, issued only after
 * the LimeSurvey permission check of the current request. It is used server
 * to server and never sent to a browser.
 *
 * Kept apart from respondent upload grants (see SignedUploadGrant): header
 * type MRQ-ADMIN, a key derived from the shared secret, audience mrq-admin,
 * and one survey plus one action per grant.
 */
class MediaRecordingQuestion_AdminGrant
{
    public const TYPE = 'MRQ-ADMIN';
    public const AUDIENCE = 'mrq-admin';
    public const KEY_CONTEXT = 'MediaRecordingQuestion admin grant v1';
    public const TTL_SECONDS = 60;
    public const ACTIONS = array('list', 'download', 'delete');

    /** @var string */
    private $secret;

    /** @param string $secret the shared upload signing secret */
    public function __construct($secret)
    {
        $this->secret = trim((string) $secret);
    }

    /**
     * @param int $surveyId
     * @param string $action list, download or delete
     * @param int $userId LimeSurvey user ID, written to the service's audit log
     * @param string $reference the one recording the request is about (download
     *                          or delete of a single file); '' for lists and ZIPs.
     *                          The service accepts the grant only for that recording.
     *
     * @return string '' when the secret is unusable or the input is invalid
     */
    public function create($surveyId, $action, $userId, $reference = '')
    {
        if (!MediaRecordingQuestion_Signing::isSecretUsable($this->secret)
            || (int) $surveyId < 1
            || !in_array($action, self::ACTIONS, true)
            || ($reference !== '' && !MediaRecordingQuestion_RecordingsClient::isReference($reference))) {
            return '';
        }
        $scope = $reference !== '' ? array('ref' => (string) $reference) : array();

        $issuedAt = time();
        $header = MediaRecordingQuestion_Signing::base64UrlEncode(json_encode(array('alg' => 'HS256', 'typ' => self::TYPE)));
        $payload = MediaRecordingQuestion_Signing::base64UrlEncode(json_encode(array(
            'iss' => 'MediaRecordingQuestion',
            'aud' => self::AUDIENCE,
            'ver' => 1,
            'iat' => $issuedAt,
            'exp' => $issuedAt + self::TTL_SECONDS,
            'jti' => MediaRecordingQuestion_Signing::base64UrlEncode(random_bytes(16)),
            'sid' => (string) (int) $surveyId,
            'act' => $action,
            'uid' => (string) max(0, (int) $userId),
        ) + $scope));
        $key = hash_hmac('sha256', self::KEY_CONTEXT, $this->secret, true);

        return $header . '.' . $payload . '.' . MediaRecordingQuestion_Signing::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, $key, true));
    }
}
