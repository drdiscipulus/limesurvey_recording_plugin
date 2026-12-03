<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload;

/**
 * An expected failure with an HTTP status and a stable error code (for
 * example 413 FILE_TOO_LARGE). Application turns it into a JSON error; the
 * plugin and the browser map the error code to guidance for people. The
 * message is shown to clients, so it never contains paths or secrets.
 */
class HttpException extends \RuntimeException
{
    /**
     * @var int
     */
    private $statusCode;

    /**
     * @var string
     */
    private $errorCode;

    public function __construct(int $statusCode, string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->errorCode = $errorCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
