<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Upload service settings from the environment: endpoint, shared signing
 * secret, grant lifetime and the service URL for LimeSurvey itself. Uploads
 * fail closed: without a usable secret and endpoint no grant is issued.
 */
class MediaRecordingQuestion_UploadConfiguration
{
    public const ENV_ENDPOINT = 'MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT';
    public const ENV_SIGNING_SECRET = 'MEDIA_RECORDING_UPLOAD_SIGNING_SECRET';
    public const ENV_GRANT_TTL_SECONDS = 'MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS';
    public const ENV_SERVICE_INTERNAL_URL = 'MEDIA_RECORDING_SERVICE_INTERNAL_URL';
    public const ENV_DISPLAY_TIMEZONE = 'MEDIA_RECORDING_DISPLAY_TIMEZONE';
    public const UPLOAD_PATH = '/api/v1/recordings';

    public const DEFAULT_GRANT_TTL_SECONDS = 7200;
    public const MINIMUM_GRANT_TTL_SECONDS = 60;
    /** The upload service refuses grants that live longer (AuthGuard::MAX_GRANT_LIFETIME_SECONDS). */
    public const MAXIMUM_GRANT_TTL_SECONDS = 86400;
    public const UNAVAILABLE_MESSAGE = 'Recording uploads are temporarily unavailable. Please contact the survey administrator.';

    /** @return string */
    public function signingSecret()
    {
        return MediaRecordingQuestion_Environment::string(self::ENV_SIGNING_SECRET);
    }

    /** @return string */
    public function endpoint()
    {
        return MediaRecordingQuestion_Environment::string(self::ENV_ENDPOINT);
    }

    /**
     * Base URL under which LimeSurvey itself reaches the upload service for
     * the Recordings page (server to server). Defaults to the public upload
     * endpoint without its path, which works when LimeSurvey can reach that.
     *
     * @return string
     */
    /**
     * Time zone of the times on the Recordings page (an IANA name such as
     * Europe/Berlin). The service stores UTC; an unknown name falls back to
     * UTC, and the page always names the zone it shows.
     *
     * @return string
     */
    public function displayTimezone()
    {
        $name = MediaRecordingQuestion_Environment::string(self::ENV_DISPLAY_TIMEZONE);

        return $name !== '' && in_array($name, DateTimeZone::listIdentifiers(), true) ? $name : 'UTC';
    }

    public function serviceUrl()
    {
        $configured = MediaRecordingQuestion_Environment::string(self::ENV_SERVICE_INTERNAL_URL);
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        $endpoint = rtrim($this->endpoint(), '/');
        if (substr($endpoint, -strlen(self::UPLOAD_PATH)) === self::UPLOAD_PATH) {
            return substr($endpoint, 0, -strlen(self::UPLOAD_PATH));
        }

        return '';
    }

    /** @return int */
    public function grantTtlSeconds()
    {
        // Shorter than a minute would expire while a respondent records; out of
        // range falls back to the default.
        return MediaRecordingQuestion_Environment::integer(
            self::ENV_GRANT_TTL_SECONDS,
            self::DEFAULT_GRANT_TTL_SECONDS,
            self::MINIMUM_GRANT_TTL_SECONDS,
            self::MAXIMUM_GRANT_TTL_SECONDS
        );
    }

    /**
     * Client for the upload service's admin routes. Every request carries a
     * fresh admin grant for one survey and one action, signed with the shared
     * secret; $userId (0 for console commands and automatic clean-ups) goes
     * into the service's audit log.
     *
     * @param int $userId LimeSurvey user ID
     *
     * @return MediaRecordingQuestion_RecordingsClient
     */
    public function adminClient($userId)
    {
        $secret = $this->signingSecret();
        $userId = max(0, (int) $userId);

        return new MediaRecordingQuestion_RecordingsClient($this->serviceUrl(), function ($surveyId, $action, $reference = '') use ($secret, $userId) {
            return (new MediaRecordingQuestion_AdminGrant($secret))->create($surveyId, $action, $userId, $reference);
        });
    }

    /**
     * Absolute HTTP(S) URL without credentials or fragment.
     *
     * @param string $endpoint
     *
     * @return bool
     */
    public static function isEndpointUsable($endpoint)
    {
        $parts = parse_url(trim((string) $endpoint));

        return is_array($parts)
            && in_array(isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '', array('http', 'https'), true)
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['fragment']);
    }

    /**
     * Configuration problems in plain language for the administrator.
     *
     * @return string[]
     */
    public function problems()
    {
        $problems = array();
        if (!MediaRecordingQuestion_SignedUploadGrant::isSecretUsable($this->signingSecret())) {
            $problems[] = 'configure a matching upload signing secret of at least 32 bytes';
        }
        if (!self::isEndpointUsable($this->endpoint())) {
            $problems[] = 'configure an absolute HTTP(S) upload endpoint';
        }

        return $problems;
    }

    /**
     * Signed upload grant for one question context, or '' when not configured.
     *
     * @param array $questionContext
     *
     * @return string
     */
    public function createGrant(array $questionContext)
    {
        $secret = $this->signingSecret();
        if (!MediaRecordingQuestion_SignedUploadGrant::isSecretUsable($secret)) {
            return '';
        }

        return (new MediaRecordingQuestion_SignedUploadGrant($secret, $this->grantTtlSeconds()))->create($questionContext);
    }

    /**
     * Upload settings sent to the browser (without the grant).
     *
     * @return array{endpoint:string, securityReady:bool, configurationError:string}
     */
    public function frontendSettings()
    {
        $ready = $this->problems() === array();

        return array(
            'endpoint' => $this->endpoint(),
            'securityReady' => $ready,
            'configurationError' => $ready ? '' : self::UNAVAILABLE_MESSAGE,
        );
    }
}
