<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload;

use MediaRecordingUpload\Admin\AdminApi;
use MediaRecordingUpload\Http\JsonResponse;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\Security\AuthGuard;
use MediaRecordingUpload\Service\GrantUseStore;
use MediaRecordingUpload\Service\IdempotencyStore;
use MediaRecordingUpload\Service\MediaProcessor;
use MediaRecordingUpload\Service\RecordingStorage;
use MediaRecordingUpload\Service\StorageStatus;
use MediaRecordingUpload\Service\UploadSizeLimits;
use MediaRecordingUpload\Service\UploadValidator;

/**
 * HTTP entry point. Routes:
 *   GET  /health                    readiness (no secrets disclosed)
 *   POST /api/v1/recordings         upload (bearer grant, idempotent)
 *   POST /api/v1/recordings/delete  delete an owned recording
 *   /api/v1/admin/...               researcher routes for the LimeSurvey
 *                                   plugin, server to server (AdminApi)
 * Every response except admin downloads is JSON; send() ends the request.
 */
class Application
{
    private const UPLOAD_PATH = '/api/v1/recordings';
    private const DELETE_PATH = '/api/v1/recordings/delete';

    public function run(): void
    {
        $config = new Config();
        $request = Request::fromGlobals();

        try {
            if (AdminApi::handles($request->getPath())) {
                (new AdminApi($config))->handle($request)->send();

                return;
            }
            $this->applyCorsPolicy($config, $request);
            $this->route($config, $request);
        } catch (HttpException $exception) {
            Log::event('request rejected', array('status' => $exception->getStatusCode(), 'code' => $exception->getErrorCode()));
            JsonResponse::send($exception->getStatusCode(), array(
                'success' => false,
                'error_code' => $exception->getErrorCode(),
                'message' => $exception->getMessage(),
            ));
        } catch (\Throwable $exception) {
            // Type and place only: an exception message can quote paths or values.
            Log::event('unexpected failure', array(
                'type' => get_class($exception),
                'at' => basename($exception->getFile()) . ':' . $exception->getLine(),
            ));
            JsonResponse::send(500, array(
                'success' => false,
                'error_code' => 'INTERNAL_ERROR',
                'message' => 'An unexpected error occurred while handling the recording.',
            ));
        }
    }

    private function route(Config $config, Request $request): void
    {
        $method = $request->getMethod();
        $path = $request->getPath();

        if ($method === 'OPTIONS') {
            (new Readiness($config))->assertReady();
            http_response_code(204);

            return;
        }
        if ($method === 'GET' && $path === '/health') {
            $problems = (new Readiness($config))->problems();
            JsonResponse::send($problems === array() ? 200 : 503, array(
                'success' => $problems === array(),
                'status' => $problems === array() ? 'ready' : 'not_ready',
                'problems' => $problems,
                // Not secret: lets the LimeSurvey plugin warn authors about too long High recordings.
                'limits' => array(
                    'audio_max_bytes' => (new UploadSizeLimits())->effectiveMaxBytes('audio'),
                    'video_max_bytes' => (new UploadSizeLimits())->effectiveMaxBytes('video'),
                ),
                // Shown to survey authors so nobody is surprised when recordings disappear.
                'retention_days' => $config->getRetentionDays(),
            ) + ($request->cameThroughProxy() ? array() : array(
                // Only for LimeSurvey on the internal network: configuration warnings and disk state.
                'warnings' => (new UploadSizeLimits())->warnings(),
                'storage' => (new StorageStatus($config))->read(),
            )));

            return;
        }
        if ($method !== 'POST' || !in_array($path, array(self::UPLOAD_PATH, self::DELETE_PATH), true)) {
            JsonResponse::send(404, array(
                'success' => false,
                'error_code' => 'NOT_FOUND',
                'message' => 'No matching endpoint was found.',
            ));

            return;
        }

        $grant = (new AuthGuard($config))->authorize($request);
        if ($path === self::DELETE_PATH) {
            JsonResponse::send(200, (new RecordingStorage($config))->deleteAuthorized($request->getPost('file_reference'), $grant));

            return;
        }
        JsonResponse::send(201, $this->upload($config, $request, $grant));
    }

    /**
     * Store an upload once per Idempotency-Key. Each grant allows a limited
     * number of uploads; a failed store releases its reservation again.
     *
     * @return array<string,mixed>
     */
    private function upload(Config $config, Request $request, array $grant): array
    {
        $validated = (new UploadValidator($config))->validateUploadRequest($request, $grant);
        $idempotency = new IdempotencyStore($config);
        $grantUses = new GrantUseStore($config);
        $storage = new RecordingStorage($config);
        $processedFile = '';

        try {
            $response = $idempotency->execute(
                (string) $validated['idempotency_key'],
                $idempotency->buildRequestHash($validated),
                function () use ($config, $grantUses, $storage, $validated, &$processedFile): array {
                    // The grant's upload count is spent before ffmpeg runs and stays spent when
                    // the media check refuses the file, so neither a used-up grant nor repeated
                    // invalid files buy ffmpeg work. A replayed request (idempotency) is answered
                    // without running ffmpeg again.
                    $rollbackGrantUse = $grantUses->reserve((string) $validated['grant_id'], (int) $validated['grant_expires_at']);
                    try {
                        $validated = (new MediaProcessor($config))->process($validated);
                    } catch (HttpException $exception) {
                        if ($exception->getStatusCode() >= 500) {
                            // The server's fault, not the file's: the respondent may try again.
                            $rollbackGrantUse();
                        }
                        throw $exception;
                    }
                    $processedFile = !empty($validated['processed_file']) ? (string) $validated['tmp_name'] : '';
                    try {
                        return $storage->storeUpload($validated);
                    } catch (\Throwable $exception) {
                        try {
                            $rollbackGrantUse();
                        } catch (\Throwable $rollbackException) {
                            Log::event('failed to roll back a grant-use reservation');
                        }
                        throw $exception;
                    }
                }
            );
        } finally {
            if ($processedFile !== '' && is_file($processedFile)) {
                @unlink($processedFile); // left over only when storing failed
            }
        }

        // A replayed response must not resurrect a recording deleted since.
        $metadata = $storage->loadMetadata((string) $response['file_reference']);
        if ($metadata === null || ($metadata['status'] ?? '') === 'deleted') {
            throw new HttpException(409, 'RECORDING_DELETED', 'This recording was deleted. Start a new recording.');
        }

        return $response;
    }

    private function applyCorsPolicy(Config $config, Request $request): void
    {
        $origin = $request->getHeader('Origin');
        if ($origin !== '') {
            if (!$config->isAllowedOrigin($origin)) {
                throw new HttpException(403, 'ORIGIN_NOT_ALLOWED', 'The browser origin is not allowed.');
            }

            header('Access-Control-Allow-Origin: ' . rtrim($origin, '/'));
            header('Vary: Origin');
        }

        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Idempotency-Key');
        header('Access-Control-Max-Age: 600');
    }
}
