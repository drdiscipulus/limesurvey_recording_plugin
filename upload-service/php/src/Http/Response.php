<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Http;

use MediaRecordingUpload\Log;

/**
 * A response that is built first and sent later, so admin handlers stay
 * testable. A streamed body is written chunk by chunk to the output and never
 * held in memory as a whole.
 */
class Response
{
    private int $status;
    /** @var array<string,string> */
    private array $headers;
    private ?array $json;
    /** @var callable|null fn(resource $output): void */
    private $stream;

    private function __construct(int $status, array $headers, ?array $json, ?callable $stream)
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->json = $json;
        $this->stream = $stream;
    }

    public static function json(int $status, array $payload): self
    {
        return new self($status, array('Content-Type' => 'application/json; charset=utf-8'), $payload, null);
    }

    /** @param array<string,string> $headers */
    public static function stream(int $status, array $headers, callable $writer): self
    {
        return new self($status, $headers, null, $writer);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** @return array<string,string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getJson(): ?array
    {
        return $this->json;
    }

    /** Write the body to an open stream (tests pass php://memory or php://temp). */
    public function writeBody($output): void
    {
        if ($this->stream !== null) {
            ($this->stream)($output);
            return;
        }
        fwrite($output, (string) json_encode($this->json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function send(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->stream !== null) {
            // php.ini's time limit is meant for uploads; a ZIP of many videos may take longer.
            set_time_limit(0);
        }
        $output = fopen('php://output', 'wb');
        if ($output !== false) {
            try {
                $this->writeBody($output);
            } catch (\Throwable $exception) {
                // The headers are out, so no error answer is possible. Ending
                // short of the announced length tells the receiver.
                Log::event('download ended early', array('type' => get_class($exception), 'at' => basename($exception->getFile()) . ':' . $exception->getLine()));
            }
            fclose($output);
        }
        exit;
    }
}
