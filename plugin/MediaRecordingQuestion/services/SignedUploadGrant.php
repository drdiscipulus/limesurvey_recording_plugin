<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Builds short-lived signed upload grants for the external upload service.
 *
 * The token format is intentionally simple and dependency-free:
 * base64url(json header).base64url(json payload).base64url(hmac sha256 signature)
 *
 * This is JWT-like, but private to this plugin/upload-service pair.
 */
class MediaRecordingQuestion_SignedUploadGrant
{
    /**
     * @var string
     */
    private $secret;

    /**
     * @var int
     */
    private $ttlSeconds;

    /**
     * @param string $secret
     * @param int $ttlSeconds
     */
    public function __construct($secret, $ttlSeconds)
    {
        $this->secret = trim((string) $secret);
        $this->ttlSeconds = max(60, (int) $ttlSeconds);
    }

    /**
     * @param array $questionContext
     *
     * @return string
     */
    public function create(array $questionContext)
    {
        if (!MediaRecordingQuestion_Signing::isSecretUsable($this->secret) || !$this->isGrantableContext($questionContext)) {
            return '';
        }

        $headerJson = $this->jsonEncode(array('alg' => 'HS256', 'typ' => 'MRQ'));
        $payloadJson = $this->jsonEncode($this->claims($questionContext));
        if ($headerJson === '' || $payloadJson === '') {
            return '';
        }

        $signedPart = MediaRecordingQuestion_Signing::base64UrlEncode($headerJson) . '.' . MediaRecordingQuestion_Signing::base64UrlEncode($payloadJson);

        return $signedPart . '.' . MediaRecordingQuestion_Signing::base64UrlEncode(hash_hmac('sha256', $signedPart, $this->secret, true));
    }

    /** The upload service rejects grants without these well-formed claims. */
    private function isGrantableContext(array $context)
    {
        return !empty($context['surveyId'])
            && !empty($context['questionId'])
            && trim((string) ($context['questionCode'] ?? '')) !== ''
            && MediaRecordingQuestion_ResponseSubject::isValid($context['responseSubject'] ?? '');
    }

    /** @return array<string,mixed> */
    private function claims(array $context)
    {
        $issuedAt = time();
        $claims = array(
            'iss' => 'MediaRecordingQuestion',
            'ver' => 2,
            'iat' => $issuedAt,
            'exp' => $issuedAt + $this->ttlSeconds,
            'jti' => MediaRecordingQuestion_Signing::base64UrlEncode(random_bytes(16)),
            'sid' => (string) $context['surveyId'],
            'qid' => (string) $context['questionId'],
            'qcode' => (string) $context['questionCode'],
            'med' => $context['variant'] === MediaRecordingQuestion_QuestionVariant::VIDEO ? 'video' : 'audio',
            // Opaque: binds the upload to this response without telling the service who answers.
            'sub' => (string) $context['responseSubject'],
        );
        // The quality preset lets the upload service enforce its duration and size limits.
        if (isset($context['quality']) && in_array($context['quality'], array('standard', 'high'), true)) {
            $claims['qp'] = $context['quality'];
        }
        if (!empty($context['previousFileReference'])) {
            $claims['previous_ref'] = (string) $context['previousFileReference'];
        }

        return $claims;
    }

    /** Kept for callers outside this class; the rule lives in MediaRecordingQuestion_Signing. */
    public static function isSecretUsable($secret)
    {
        return MediaRecordingQuestion_Signing::isSecretUsable($secret);
    }

    /**
     * CJSON is available in LimeSurvey; the native fallback keeps this small
     * service independently testable without bootstrapping Yii.
     *
     * @param array $value
     *
     * @return string
     */
    private function jsonEncode(array $value)
    {
        if (class_exists('CJSON')) {
            return (string) CJSON::encode($value);
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
