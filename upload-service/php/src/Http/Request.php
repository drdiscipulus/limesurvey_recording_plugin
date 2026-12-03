<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Http;

/**
 * Read-only view of one HTTP request: method, path, query, form fields,
 * uploaded files and headers. Built from PHP's globals in production and
 * from arrays in the tests (fromArrays), so no class reads globals itself.
 */
class Request
{
    /**
     * @var string
     */
    private $method;

    /**
     * @var string
     */
    private $path;

    /**
     * @var array
     */
    private $post;

    /**
     * @var array
     */
    private $files;

    /**
     * @var array
     */
    private $server;

    /**
     * @var array
     */
    private $query;

    private function __construct(string $method, string $path, array $post, array $files, array $server, array $query = array())
    {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->post = $post;
        $this->files = $files;
        $this->server = $server;
        $this->query = $query;
    }

    public static function fromGlobals(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);

        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            is_string($path) ? $path : '/',
            $_POST,
            $_FILES,
            $_SERVER,
            $_GET
        );
    }

    /**
     * Construct a request without mutating PHP globals. This is intentionally
     * part of the small HTTP abstraction so contract tests can exercise the
     * same validation and authentication paths as Apache.
     */
    public static function fromArrays(
        string $method,
        string $path,
        array $post = array(),
        array $files = array(),
        array $server = array(),
        array $query = array()
    ): self {
        return new self($method, $path, $post, $files, $server, $query);
    }

    public function getQuery(string $key, string $default = ''): string
    {
        $value = $this->query[$key] ?? $default;

        return is_scalar($value) ? trim((string) $value) : $default;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getPost(string $key, string $default = ''): string
    {
        $value = $this->post[$key] ?? $default;

        return is_scalar($value) ? trim((string) $value) : $default;
    }

    public function getFile(string $key): ?array
    {
        $file = $this->files[$key] ?? null;

        return is_array($file) ? $file : null;
    }

    /**
     * Whether the request passed a reverse proxy: proxies add forwarding
     * headers, LimeSurvey's direct calls on the internal network do not.
     */
    public function cameThroughProxy(): bool
    {
        return $this->getHeader('X-Forwarded-For') !== '' || $this->getHeader('Forwarded') !== '';
    }

    public function getHeader(string $name): string
    {
        $normalized = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

        if (isset($this->server[$normalized])) {
            return trim((string) $this->server[$normalized]);
        }

        if ($name === 'Content-Type' && isset($this->server['CONTENT_TYPE'])) {
            return trim((string) $this->server['CONTENT_TYPE']);
        }

        if ($name === 'Content-Length' && isset($this->server['CONTENT_LENGTH'])) {
            return trim((string) $this->server['CONTENT_LENGTH']);
        }

        if ($name === 'Authorization' && isset($this->server['REDIRECT_HTTP_AUTHORIZATION'])) {
            return trim((string) $this->server['REDIRECT_HTTP_AUTHORIZATION']);
        }

        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $headerName => $headerValue) {
                    if (strcasecmp((string) $headerName, $name) === 0) {
                        return is_scalar($headerValue) ? trim((string) $headerValue) : '';
                    }
                }
            }
        }

        if (function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (is_array($headers)) {
                foreach ($headers as $headerName => $headerValue) {
                    if (strcasecmp((string) $headerName, $name) === 0) {
                        return is_scalar($headerValue) ? trim((string) $headerValue) : '';
                    }
                }
            }
        }

        return '';
    }
}
