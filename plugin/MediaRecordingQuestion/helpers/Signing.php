<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Shared primitives for everything the plugin signs with the upload signing
 * secret: upload grants, admin grants, file references and the response
 * subject. Keeping them in one place guarantees that every signer applies
 * the same secret rule and the same encoding as the upload service
 * (upload-service/php/src/Security/Base64Url.php).
 */
class MediaRecordingQuestion_Signing
{
    /** The service refuses to start with a shorter secret; the plugin then issues nothing. */
    public const MINIMUM_SECRET_BYTES = 32;

    /**
     * Whether a secret is long enough to sign with. Surrounding whitespace
     * does not count, because configuration files often add a newline.
     *
     * @param string $secret
     *
     * @return bool
     */
    public static function isSecretUsable($secret)
    {
        return strlen(trim((string) $secret)) >= self::MINIMUM_SECRET_BYTES;
    }

    /**
     * Base64url without padding (RFC 4648 section 5).
     *
     * @param string $bytes
     *
     * @return string
     */
    public static function base64UrlEncode($bytes)
    {
        return rtrim(strtr(base64_encode((string) $bytes), '+/', '-_'), '=');
    }

    /**
     * HMAC-SHA256 of a message, base64url-encoded.
     *
     * @param string $key
     * @param string $message
     *
     * @return string
     */
    public static function hmacBase64Url($key, $message)
    {
        return self::base64UrlEncode(hash_hmac('sha256', (string) $message, (string) $key, true));
    }
}
