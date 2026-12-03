<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Security;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\Log;
use MediaRecordingUpload\Readiness;

/**
 * Checks upload grants: HMAC-signed, short-lived tokens the LimeSurvey
 * plugin issues per question and respondent (format MRQ, version 2). The
 * grant alone decides survey, question, respondent and limits of an upload;
 * form fields sent by the browser can never change them.
 */
class AuthGuard
{
    private Config $config;

    /**
     * Longest accepted grant (exp - iat): a leaked grant stays usable for at
     * most a day, whatever the plugin is configured to issue.
     */
    public const MAX_GRANT_LIFETIME_SECONDS = 86400;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Verify an upload grant and return canonical, trusted request context.
     * Grants travel only in the Authorization header; multipart context fields
     * are never authoritative.
     *
     * @return array<string,mixed>
     */
    public function authorize(Request $request): array
    {
        (new Readiness($this->config))->assertReady();
        $token = $this->extractBearerToken($request);

        if ($token === '') {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        try {
            $claims = $this->decodeAndVerify($token);
        } catch (HttpException $exception) {
            Log::event('upload grant rejected', array('code' => $exception->getErrorCode()));
            throw $exception;
        }

        if ((int) ($claims['ver'] ?? 0) !== 2) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Unsupported upload grant version.');
        }

        return $this->canonicalizeClaims($claims);
    }

    private function extractBearerToken(Request $request): string
    {
        return preg_match('/^Bearer\s+([^\s]+)$/i', $request->getHeader('Authorization'), $matches)
            ? trim($matches[1])
            : '';
    }

    /** @return array<string,mixed> */
    private function decodeAndVerify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        $headerJson = Base64Url::decode($parts[0]);
        $payloadJson = Base64Url::decode($parts[1]);
        $signature = Base64Url::decode($parts[2]);
        if ($headerJson === null || $payloadJson === null || $signature === null) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        $expectedSignature = hash_hmac(
            'sha256',
            $parts[0] . '.' . $parts[1],
            $this->config->getUploadSigningSecret(),
            true
        );
        if (!hash_equals($expectedSignature, $signature)) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($claims)) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        if (($header['alg'] ?? '') !== 'HS256' || ($header['typ'] ?? '') !== 'MRQ') {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        if (($claims['iss'] ?? '') !== 'MediaRecordingQuestion') {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        $now = time();
        $leeway = $this->config->getUploadTokenLeewaySeconds();
        $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
        if ($expiresAt === false || (int) $expiresAt + $leeway < $now) {
            throw new HttpException(401, 'UPLOAD_GRANT_EXPIRED', 'Upload grant expired. Reload the survey page and record again.');
        }

        $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
        if ($issuedAt === false || (int) $issuedAt > $now + $leeway
            || (int) $expiresAt - (int) $issuedAt > self::MAX_GRANT_LIFETIME_SECONDS) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Missing or invalid upload grant.');
        }

        return $claims;
    }

    /** @return array<string,mixed> */
    private function canonicalizeClaims(array $claims): array
    {
        $required = array('iat', 'exp', 'jti', 'sid', 'qid', 'qcode', 'med', 'sub');
        foreach ($required as $name) {
            if (!isset($claims[$name]) || !is_scalar($claims[$name]) || trim((string) $claims[$name]) === '') {
                throw new HttpException(401, 'UNAUTHORIZED', 'Upload grant is missing required claims.');
            }
        }

        $mediaType = (string) $claims['med'];
        if (!in_array($mediaType, array('audio', 'video'), true)) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Upload grant contains an invalid media type.');
        }

        if (!preg_match('/^[A-Za-z0-9._:-]{8,200}$/', (string) $claims['jti'])) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Upload grant contains an invalid identifier.');
        }
        if (
            !preg_match('/^[1-9][0-9]*$/', (string) $claims['sid'])
            || !preg_match('/^[1-9][0-9]*$/', (string) $claims['qid'])
            || !preg_match('/^[A-Za-z0-9_-]{43}$/', (string) $claims['sub'])
            || filter_var($claims['sid'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) === false
            || filter_var($claims['qid'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) === false
        ) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Upload grant contains invalid survey context.');
        }

        if (isset($claims['previous_ref']) && !is_scalar($claims['previous_ref'])) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Upload grant contains an invalid previous reference.');
        }

        return array(
            'grant_id' => (string) $claims['jti'],
            'expires_at' => (int) $claims['exp'],
            'survey_id' => (string) $claims['sid'],
            'question_id' => (string) $claims['qid'],
            'question_code' => (string) $claims['qcode'],
            'media_type' => $mediaType,
            'subject' => (string) $claims['sub'],
            'previous_file_reference' => isset($claims['previous_ref'])
                ? trim((string) $claims['previous_ref'])
                : '',
            // Quality preset chosen by the author (signed); grants without it count as Standard.
            'quality_preset' => isset($claims['qp']) && \MediaRecordingUpload\Service\RecordingLimits::isPreset((string) $claims['qp'])
                ? (string) $claims['qp']
                : 'standard',
        );
    }
}
