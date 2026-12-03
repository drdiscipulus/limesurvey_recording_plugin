<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Http;

/**
 * Sends a JSON body with a status code and ends the request. All API
 * answers except media downloads and ZIP archives (streamed by AdminApi)
 * go through here, errors included, so clients can always parse them.
 */
class JsonResponse
{
    public static function send(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}
