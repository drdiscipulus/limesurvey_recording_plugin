<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Security;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Readiness;

/**
 * Verifies the short-lived admin grants the LimeSurvey plugin issues after
 * its own survey permission check. Admin grants are kept apart from
 * respondent upload grants three ways, so neither can stand in for the other:
 * a different header type, a key derived from the shared secret instead of
 * the secret itself, and an audience claim. A grant is scoped to one survey
 * and one action.
 */
class AdminGrantGuard
{
    public const TYPE = 'MRQ-ADMIN';
    public const AUDIENCE = 'mrq-admin';
    public const VERSION = 1;
    public const MAX_LIFETIME_SECONDS = 300;
    public const ACTIONS = array('list', 'download', 'delete');
    private const KEY_CONTEXT = 'MediaRecordingQuestion admin grant v1';

    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /** Derived signing key; the plugin derives the same key from the same secret. */
    public static function signingKey(string $secret): string
    {
        return hash_hmac('sha256', self::KEY_CONTEXT, $secret, true);
    }

    /**
     * A grant covers one survey and one action; for a route about a single
     * recording ($reference) it must also name that recording, so within its
     * short lifetime it cannot fetch or delete any other file.
     *
     * @return array{grant_id:string, survey_id:string, action:string, user_id:string}
     */
    public function authorize(Request $request, string $surveyId, string $action, string $reference = ''): array
    {
        (new Readiness($this->config))->assertReady();
        $token = preg_match('/^Bearer\s+([^\s]+)$/i', $request->getHeader('Authorization'), $matches) ? $matches[1] : '';
        if ($token === '') {
            throw $this->unauthorized();
        }

        $claims = $this->verify($token);
        if ((string) $claims['sid'] !== $surveyId || (string) $claims['act'] !== $action
            || (string) ($claims['ref'] ?? '') !== $reference) {
            // Never reveal which part of the scope did not match.
            throw new HttpException(403, 'ADMIN_SCOPE_MISMATCH', 'The admin grant does not cover this survey or action.');
        }

        return array(
            'grant_id' => (string) $claims['jti'],
            'survey_id' => (string) $claims['sid'],
            'action' => (string) $claims['act'],
            'user_id' => (string) $claims['uid'],
        );
    }

    /** @return array<string,mixed> */
    private function verify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw $this->unauthorized();
        }
        $header = json_decode((string) Base64Url::decode($parts[0]), true);
        $claims = json_decode((string) Base64Url::decode($parts[1]), true);
        $signature = Base64Url::decode($parts[2]);
        if (!is_array($header) || !is_array($claims) || $signature === null) {
            throw $this->unauthorized();
        }

        $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], self::signingKey($this->config->getUploadSigningSecret()), true);
        if (!hash_equals($expected, $signature)
            || ($header['alg'] ?? '') !== 'HS256'
            || ($header['typ'] ?? '') !== self::TYPE
            || ($claims['iss'] ?? '') !== 'MediaRecordingQuestion'
            || ($claims['aud'] ?? '') !== self::AUDIENCE
            || ($claims['ver'] ?? null) !== self::VERSION) {
            throw $this->unauthorized();
        }

        foreach (array('jti', 'sid', 'act', 'uid') as $name) {
            if (!isset($claims[$name]) || !is_scalar($claims[$name]) || trim((string) $claims[$name]) === '') {
                throw $this->unauthorized();
            }
        }
        if (isset($claims['ref']) && !is_string($claims['ref'])) {
            throw $this->unauthorized();
        }
        if (!preg_match('/^[1-9][0-9]{0,9}$/', (string) $claims['sid'])
            || !preg_match('/^[0-9]{1,10}$/', (string) $claims['uid'])
            || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', (string) $claims['jti'])
            || !in_array($claims['act'], self::ACTIONS, true)) {
            throw $this->unauthorized();
        }

        $now = time();
        $leeway = $this->config->getUploadTokenLeewaySeconds();
        $issuedAt = $claims['iat'] ?? null;
        $expiresAt = $claims['exp'] ?? null;
        if (!is_int($issuedAt) || !is_int($expiresAt) || $issuedAt > $now + $leeway
            || $expiresAt <= $issuedAt || $expiresAt - $issuedAt > self::MAX_LIFETIME_SECONDS) {
            throw $this->unauthorized();
        }
        if ($expiresAt + $leeway < $now) {
            throw new HttpException(401, 'ADMIN_GRANT_EXPIRED', 'The admin grant has expired.');
        }

        return $claims;
    }

    private function unauthorized(): HttpException
    {
        return new HttpException(401, 'ADMIN_UNAUTHORIZED', 'Missing or invalid admin grant.');
    }
}
