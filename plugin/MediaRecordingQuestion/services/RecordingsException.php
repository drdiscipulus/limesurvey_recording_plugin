<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * A failed call to the upload service's admin routes. Carries the HTTP
 * status (0 when the service could not be reached) and the service's error
 * code, so callers can log and show a fixed code instead of a response body.
 */
class MediaRecordingQuestion_RecordingsException extends RuntimeException
{
    /** @var int */
    private $status;

    /** @var string */
    private $errorCode;

    public function __construct($message, $status, $errorCode)
    {
        parent::__construct($message);
        $this->status = (int) $status;
        $this->errorCode = (string) $errorCode;
    }

    /** @return int HTTP status, 0 if there was no response */
    public function getStatus()
    {
        return $this->status;
    }

    /** @return string e.g. UNREACHABLE, NO_CURL or the service's error code */
    public function getErrorCode()
    {
        return $this->errorCode;
    }
}
