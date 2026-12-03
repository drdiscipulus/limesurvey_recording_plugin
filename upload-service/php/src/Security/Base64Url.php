<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Security;

/**
 * Base64url without padding (RFC 4648 section 5), the encoding of upload
 * grants, admin grants and file references. Decoding is strict: any
 * character outside the alphabet makes the value invalid, so a tampered
 * token can never decode to something partially meaningful.
 */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return string|null the bytes, or null for an empty or malformed value */
    public static function decode(string $value): ?string
    {
        if ($value === '' || preg_match('/[^A-Za-z0-9_-]/', $value)) {
            return null;
        }
        $padded = strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4);
        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
