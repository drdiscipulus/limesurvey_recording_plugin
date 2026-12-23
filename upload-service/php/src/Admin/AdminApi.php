<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Admin;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\Http\Response;
use MediaRecordingUpload\Log;
use MediaRecordingUpload\Security\AdminGrantGuard;
use MediaRecordingUpload\Security\SignedFileReference;
use MediaRecordingUpload\Service\RecordingCatalog;
use MediaRecordingUpload\Service\RecordingStorage;
use MediaRecordingUpload\Service\ZipStreamWriter;

/**
 * Researcher routes, called server to server by the LimeSurvey plugin after
 * its permission check (see docs/developer/decisions/recordings-page.md):
 *
 *   GET  /api/v1/admin/surveys/{sid}/recordings                          list            (action list)
 *   GET  /api/v1/admin/surveys/{sid}/recordings/{ref}/media              one file        (action download)
 *   POST /api/v1/admin/surveys/{sid}/recordings.zip                      archive         (action download)
 *   POST /api/v1/admin/surveys/{sid}/recordings/{ref}/delete             delete          (action delete)
 *   POST /api/v1/admin/surveys/{sid}/recordings/{ref}/discard-replaced   replaced takes  (action delete)
 *
 * Downloads are named by the LimeSurvey response IDs the plugin passes
 * (RecordingCatalog::downloadName()); the service itself knows no respondent.
 *
 * Browser requests (with an Origin header) are refused: admin grants never
 * reach a browser, so these routes need no CORS.
 */
class AdminApi
{
    public const PATH_PREFIX = '/api/v1/admin/';
    private const SURVEY = '([1-9][0-9]{0,9})';
    private const REFERENCE = '(' . SignedFileReference::PATTERN . ')';
    /** LimeSurvey's grid page sizes. */
    private const PAGE_SIZES = array(5, 10, 20, 50, 100, 250, 500);
    private const DEFAULT_PAGE_SIZE = 20;
    /** Most references one selection ZIP may name. */
    private const MAX_SELECTED = 500;
    private const MEDIA_TYPES = array('audio/webm', 'audio/mp4', 'audio/ogg', 'audio/wav', 'video/webm', 'video/mp4');

    private Config $config;
    private RecordingCatalog $catalog;
    private RecordingStorage $storage;
    private int $zip64Threshold;

    public function __construct(Config $config, int $zip64Threshold = 0xFFFFFFFF)
    {
        $this->config = $config;
        $this->storage = new RecordingStorage($config);
        $this->catalog = new RecordingCatalog($config, null, $this->storage);
        $this->zip64Threshold = $zip64Threshold;
    }

    public static function handles(string $path): bool
    {
        return strpos($path, self::PATH_PREFIX) === 0;
    }

    public function handle(Request $request): Response
    {
        if ($request->getHeader('Origin') !== '') {
            throw new HttpException(403, 'ADMIN_BROWSER_REQUEST_REFUSED', 'Admin routes are for the LimeSurvey server only.');
        }
        // LimeSurvey calls these routes directly on the internal network. A request
        // that passed a reverse proxy carries forwarding headers and is refused, so a
        // proxy rule that exposes the routes by mistake still exposes nothing.
        if (!$this->config->allowsProxiedAdminRequests() && $request->cameThroughProxy()) {
            throw new HttpException(403, 'ADMIN_PROXIED_REQUEST_REFUSED', 'Admin routes are only reachable on the internal network.');
        }
        $method = $request->getMethod();
        $path = $request->getPath();
        $prefix = '#^' . self::PATH_PREFIX . 'surveys/' . self::SURVEY;

        if ($method === 'GET' && preg_match($prefix . '/recordings$#', $path, $m)) {
            return $this->listRecordings($request, $m[1]);
        }
        if ($method === 'POST' && preg_match($prefix . '/recordings\.zip$#', $path, $m)) {
            return $this->archive($request, $m[1]);
        }
        if ($method === 'GET' && preg_match($prefix . '/recordings/' . self::REFERENCE . '/media$#', $path, $m)) {
            return $this->download($request, $m[1], $m[2]);
        }
        if ($method === 'POST' && preg_match($prefix . '/recordings/' . self::REFERENCE . '/delete$#', $path, $m)) {
            return $this->delete($request, $m[1], $m[2]);
        }
        if ($method === 'POST' && preg_match($prefix . '/recordings/' . self::REFERENCE . '/discard-replaced$#', $path, $m)) {
            return $this->discardReplaced($request, $m[1], $m[2]);
        }

        throw new HttpException(404, 'NOT_FOUND', 'No matching endpoint was found.');
    }

    /**
     * One page of a survey's recordings, newest upload first. Filters: question,
     * a search term (part of the reference) and exact references
     * (the plugin passes those of a LimeSurvey response ID). "questions" lists
     * every recorded question of the survey, independent of filters.
     */
    private function listRecordings(Request $request, string $surveyId): Response
    {
        $grant = $this->authorize($request, $surveyId, 'list');
        $questionId = $this->questionFilter($request);
        [$page, $perPage] = $this->paging($request);
        $search = $this->searchTerm($request);
        $references = $this->referenceFilter($request);

        $all = $this->catalog->forSurvey($surveyId);
        // Deleted recordings are gone for researchers (the audit log keeps the deletion);
        // replaced takes are discarded data that only the orphan cleanup asks for.
        $includeSuperseded = $request->getQuery('include_superseded') === '1';
        $listed = array_values(array_filter($all, function (array $metadata) use ($includeSuperseded): bool {
            $status = $metadata['status'] ?? 'active';

            return $status === 'active' || ($includeSuperseded && $status === 'superseded');
        }));
        $matching = array_reverse($this->catalog->filter($listed, $questionId, $search, $references));
        $total = count($matching);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $items = array_map(array($this->catalog, 'listItem'), array_slice($matching, ($page - 1) * $perPage, $perPage));
        $this->log($grant, count($items));

        return Response::json(200, array(
            'success' => true,
            'survey_id' => $surveyId,
            'retention_days' => $this->catalog->retentionDays(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
            'questions' => $this->catalog->questions($all),
            'recordings' => $items,
        ));
    }

    /** @return array{0:int,1:int} page (1-based) and page size */
    private function paging(Request $request): array
    {
        $page = $request->getQuery('page', '1');
        $perPage = $request->getQuery('per_page', (string) self::DEFAULT_PAGE_SIZE);
        if (!preg_match('/^[1-9][0-9]{0,5}$/', $page) || !in_array((int) $perPage, self::PAGE_SIZES, true) || (string) (int) $perPage !== $perPage) {
            throw new HttpException(400, 'INVALID_PAGING', 'page must be a positive number and per_page one of ' . implode(', ', self::PAGE_SIZES) . '.');
        }

        return array((int) $page, (int) $perPage);
    }

    private function searchTerm(Request $request): string
    {
        $search = $request->getQuery('search');
        if (strlen($search) > 100 || preg_match('/[[:cntrl:]]/', $search)) {
            throw new HttpException(400, 'INVALID_SEARCH', 'search must be at most 100 printable characters.');
        }

        return $search;
    }

    /** @return string[] */
    private function referenceFilter(Request $request): array
    {
        $value = $request->getQuery('references');
        if ($value === '') {
            return array();
        }
        $references = explode(',', $value);
        foreach ($references as $reference) {
            if (!preg_match('#^' . self::REFERENCE . '$#', $reference)) {
                throw new HttpException(400, 'INVALID_REFERENCE_FILTER', 'references must be file references separated by commas.');
            }
        }
        if (count($references) > 50) {
            throw new HttpException(400, 'INVALID_REFERENCE_FILTER', 'At most 50 references can be filtered.');
        }

        return $references;
    }

    /** @return string[] references named in the POST body ("references", comma separated) */
    private function selectedReferences(Request $request): array
    {
        $references = array_values(array_filter(explode(',', $request->getPost('references'))));
        if ($references === array() || count($references) > self::MAX_SELECTED) {
            throw new HttpException(400, 'INVALID_SELECTION', 'Select between 1 and 500 recordings.');
        }
        foreach ($references as $reference) {
            if (!preg_match('#^' . self::REFERENCE . '$#', $reference)) {
                throw new HttpException(400, 'INVALID_SELECTION', 'references must be file references separated by commas.');
            }
        }

        return $references;
    }

    /**
     * LimeSurvey response IDs for download names, as the plugin found them:
     * POST field "response_ids" = "<reference>:<id>,<reference>:<id>,...".
     *
     * @return array<string,int>
     */
    private function responseIdMap(Request $request): array
    {
        $map = array();
        foreach (array_filter(explode(',', $request->getPost('response_ids'))) as $pair) {
            $parts = explode(':', $pair, 2);
            if (count($parts) !== 2 || !preg_match('#^' . self::REFERENCE . '$#', $parts[0])) {
                throw new HttpException(400, 'INVALID_RESPONSE_IDS', 'response_ids must be pairs of reference:response ID separated by commas.');
            }
            $map[$parts[0]] = $this->responseIdParameter($parts[1]) ?? 0;
        }

        return array_filter($map);
    }

    /** A LimeSurvey response ID (positive integer), or null when absent. */
    private function responseIdParameter(string $value): ?int
    {
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^[1-9][0-9]{0,9}$/', $value)) {
            throw new HttpException(400, 'INVALID_RESPONSE_IDS', 'A response ID must be a positive number.');
        }

        return (int) $value;
    }

    private function download(Request $request, string $surveyId, string $reference): Response
    {
        $grant = $this->authorize($request, $surveyId, 'download', $reference);
        $metadata = $this->catalog->find($surveyId, $reference);
        $path = $metadata !== null ? $this->catalog->mediaPath($metadata) : null;
        if ($path === null) {
            throw new HttpException(404, 'RECORDING_NOT_FOUND', 'No such recording in this survey.');
        }
        $this->log($grant, 1);
        $mimeType = in_array($metadata['mime_type'] ?? '', self::MEDIA_TYPES, true) ? (string) $metadata['mime_type'] : 'application/octet-stream';

        $name = $this->catalog->downloadName($metadata, $this->responseIdParameter($request->getQuery('response_id')));

        return Response::stream(200, $this->downloadHeaders($mimeType, $name, (string) filesize($path)), function ($output) use ($path): void {
            $input = fopen($path, 'rb');
            if ($input === false) {
                throw new \RuntimeException('Unable to open a recording for download.');
            }
            stream_copy_to_stream($input, $output);
            fclose($input);
        });
    }

    private function archive(Request $request, string $surveyId): Response
    {
        $grant = $this->authorize($request, $surveyId, 'download');
        $questionId = $this->questionFilter($request);
        $recordings = $this->catalog->forSurvey($surveyId, $questionId);
        if ($request->getPost('references') !== '') {
            // A selection from the Recordings page: references in the form body.
            $selected = array_flip($this->selectedReferences($request));
            $recordings = array_values(array_filter($recordings, function (array $metadata) use ($selected): bool {
                return isset($selected[(string) $metadata['file_reference']]);
            }));
        }
        $entries = $this->catalog->archiveEntries($recordings, $request->getQuery('include_superseded') === '1', $this->responseIdMap($request));
        $csv = $this->catalog->csvIndex($entries);
        $this->log($grant, count($entries));
        $name = 'survey-' . $surveyId . ($questionId !== '' ? '-question-' . $questionId : '') . '-recordings.zip';
        $threshold = $this->zip64Threshold;

        $sizes = array();
        foreach ($entries as $entry) {
            $sizes[$entry['name']] = (int) filesize($entry['path']);
        }
        $size = ZipStreamWriter::size($sizes + array('recordings.csv' => strlen($csv)), $threshold);

        return Response::stream(200, $this->downloadHeaders('application/zip', $name, (string) $size), function ($output) use ($entries, $csv, $threshold): void {
            $zip = new ZipStreamWriter($output, $threshold);
            foreach ($entries as $entry) {
                $zip->addFile($entry['name'], $entry['path'], (int) (strtotime((string) ($entry['metadata']['created_at'] ?? '')) ?: time()));
            }
            $zip->addString('recordings.csv', $csv, time());
            $zip->finish();
        });
    }

    private function delete(Request $request, string $surveyId, string $reference): Response
    {
        $grant = $this->authorize($request, $surveyId, 'delete', $reference);
        $result = $this->storage->deleteByAdmin($surveyId, $reference, $grant['user_id']);
        $this->log($grant, 1);

        return Response::json(200, $result);
    }

    /** The plugin calls this when a response is submitted: the takes its answers replaced go. */
    private function discardReplaced(Request $request, string $surveyId, string $reference): Response
    {
        $grant = $this->authorize($request, $surveyId, 'delete', $reference);
        $result = $this->storage->discardReplaced($surveyId, $reference, $grant['user_id']);
        $this->log($grant, count($result['deleted']));

        return Response::json(200, $result);
    }

    /** @return array<string,string> */
    private function authorize(Request $request, string $surveyId, string $action, string $reference = ''): array
    {
        try {
            return (new AdminGrantGuard($this->config))->authorize($request, $surveyId, $action, $reference);
        } catch (HttpException $exception) {
            Log::event('admin grant rejected', array('code' => $exception->getErrorCode(), 'survey' => $surveyId, 'action' => $action));
            throw $exception;
        }
    }

    private function questionFilter(Request $request): string
    {
        $questionId = $request->getQuery('question_id');
        if ($questionId !== '' && !preg_match('/^[1-9][0-9]{0,9}$/', $questionId)) {
            throw new HttpException(400, 'INVALID_QUESTION_FILTER', 'question_id must be a question ID.');
        }

        return $questionId;
    }

    /** @return array<string,string> */
    private function downloadHeaders(string $contentType, string $fileName, string $length): array
    {
        return array(
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'Content-Length' => $length,
        );
    }

    /** Audit line: who did what on which survey. Never the grant itself. */
    private function log(array $grant, int $count): void
    {
        Log::event('admin', array(
            'action' => $grant['action'],
            'survey' => $grant['survey_id'],
            'user' => $grant['user_id'],
            'recordings' => $count,
        ));
    }
}
