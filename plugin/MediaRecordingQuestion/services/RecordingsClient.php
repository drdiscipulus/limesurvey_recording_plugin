<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Server-to-server client for the upload service's admin routes. Every call
 * carries a fresh admin grant in the Authorization header; grants never go
 * into URLs. Downloads are relayed chunk by chunk, never held in memory
 * (services/CurlTransport.php); failures are RecordingsException.
 */
class MediaRecordingQuestion_RecordingsClient
{
    /** Most recordings one delete or ZIP request may name; the service has the same limit. */
    public const MAX_SELECTION = 500;

    /** Largest page the service's list route returns. */
    public const MAX_PAGE_SIZE = 500;

    /**
     * Safety stop of allRecordings(): 100 pages of 500 are 50,000 recordings,
     * far more than one page view should ever load.
     */
    private const MAX_LIST_PAGES = 100;

    /** A service that accepts the connection but never answers fails the call after this time. */
    private const TIMEOUT_SECONDS = 60;

    /** @var string */
    private $baseUrl;

    /** @var callable(int,string,string):string grant for (surveyId, action, reference or '') */
    private $grants;

    /** @var callable transport, see MediaRecordingQuestion_CurlTransport::__invoke() */
    private $transport;

    public function __construct($baseUrl, callable $grants, ?callable $transport = null)
    {
        $this->baseUrl = rtrim((string) $baseUrl, '/');
        $this->grants = $grants;
        $this->transport = $transport !== null ? $transport : new MediaRecordingQuestion_CurlTransport();
    }

    public static function isReference($reference)
    {
        return preg_match('/\A' . MediaRecordingQuestion_SignedFileReference::PATTERN . '\z/', (string) $reference) === 1;
    }

    /**
     * One page of recordings. $filters: question_id, page, per_page, search,
     * references (string[]); empty values are left out.
     *
     * @return array decoded list (retention_days, total, page, per_page, pages, questions, recordings)
     */
    public function listRecordings($surveyId, array $filters = array())
    {
        $query = array();
        foreach (array('question_id', 'page', 'per_page', 'search') as $name) {
            if (isset($filters[$name]) && (string) $filters[$name] !== '') {
                $query[$name] = (string) $filters[$name];
            }
        }
        if (!empty($filters['references'])) {
            $query['references'] = implode(',', array_filter((array) $filters['references'], array(__CLASS__, 'isReference')));
        }
        if (!empty($filters['include_superseded'])) {
            $query['include_superseded'] = '1';
        }

        return $this->json('GET', $this->surveyPath($surveyId, '/recordings', $query), $surveyId, 'list');
    }

    /**
     * Every recording of a survey, each once. Pages are cut from a list that
     * changes while it is read: an upload meanwhile repeats a recording on the
     * next page, a deletion skips one. After a deletion the list is read
     * again, at most twice.
     *
     * @param array $filters listRecordings() filters except page and per_page
     *
     * @return array{0:array, 1:array, 2:bool} the recordings, the last list
     *   payload (questions, retention days) and whether the list is complete
     *   (false when MAX_LIST_PAGES stopped it)
     */
    public function allRecordings($surveyId, array $filters = array())
    {
        $attempts = 0;
        do {
            $all = array();
            $page = 1;
            $total = 0;
            $shrunk = false;
            do {
                $list = $this->listRecordings($surveyId, array('page' => $page, 'per_page' => self::MAX_PAGE_SIZE) + $filters);
                foreach (isset($list['recordings']) && is_array($list['recordings']) ? $list['recordings'] : array() as $recording) {
                    $all[(string) $recording['file_reference']] = $recording;
                }
                $shrunk = $shrunk || (int) ($list['total'] ?? 0) < $total;
                $total = (int) ($list['total'] ?? 0);
                $pages = (int) ($list['pages'] ?? 1);
                $page++;
            } while ($page <= $pages && $page <= self::MAX_LIST_PAGES);
            $attempts++;
        } while ($shrunk && $attempts < 3);

        return array(array_values($all), $list, $page > $pages);
    }

    /**
     * Decoded /health payload (no grant needed; 5-second timeout), or null
     * when the service cannot be reached. MediaRecordingQuestion_ServiceHealth
     * caches and interprets it.
     *
     * @return array|null
     */
    public function health()
    {
        if (!MediaRecordingQuestion_UploadConfiguration::isEndpointUsable($this->baseUrl)) {
            return null;
        }
        try {
            $result = call_user_func($this->transport, 'GET', $this->baseUrl . '/health', array('Accept: application/json'), null, null, 5);
        } catch (MediaRecordingQuestion_RecordingsException $exception) {
            return null;
        }
        $payload = json_decode((string) $result['body'], true);

        return is_array($payload) ? $payload : null;
    }

    /**
     * The takes the saved answer $reference replaced are deleted by the
     * service; the answer's own recording stays. Short time limit: this runs
     * while the respondent's final page is being built.
     *
     * @return string[] deleted references
     */
    public function discardReplaced($surveyId, $reference)
    {
        $this->assertReference($reference);
        $result = $this->json('POST', $this->surveyPath($surveyId, '/recordings/' . $reference . '/discard-replaced'), $surveyId, 'delete', 5, $reference);

        return isset($result['deleted']) && is_array($result['deleted']) ? $result['deleted'] : array();
    }

    public function deleteRecording($surveyId, $reference)
    {
        $this->assertReference($reference);

        return $this->json('POST', $this->surveyPath($surveyId, '/recordings/' . $reference . '/delete'), $surveyId, 'delete', self::TIMEOUT_SECONDS, $reference);
    }

    /**
     * Relay one recording: $onHeaders(array $headers) is called once before
     * the first chunk, $onChunk(string $bytes) for every chunk. The service
     * names the file after $responseId (the LimeSurvey response whose answer
     * holds it; null when there is none).
     */
    public function streamRecording($surveyId, $reference, $responseId, callable $onHeaders, callable $onChunk)
    {
        $this->assertReference($reference);
        $query = $responseId !== null ? array('response_id' => (int) $responseId) : array();
        $result = call_user_func(
            $this->transport,
            'GET',
            $this->surveyPath($surveyId, '/recordings/' . $reference . '/media', $query),
            $this->headers($surveyId, 'download', $reference),
            $onHeaders,
            $onChunk
        );
        if ((int) $result['status'] !== 200) {
            throw $this->failure($result);
        }
    }

    /**
     * Relay a ZIP: every recording of the survey or of $questionId, or the
     * $references selected (at most MAX_SELECTION). $responseIds (reference =>
     * LimeSurvey response ID) names the entries. POST, so long lists fit.
     *
     * @param string[] $references empty for all recordings
     * @param array<string,int> $responseIds
     */
    public function streamArchive($surveyId, $questionId, array $references, array $responseIds, callable $onHeaders, callable $onChunk)
    {
        $references = array_values(array_unique(array_filter(array_map('strval', $references), array(__CLASS__, 'isReference'))));
        if (count($references) > self::MAX_SELECTION) {
            throw new MediaRecordingQuestion_RecordingsException('Select between 1 and ' . self::MAX_SELECTION . ' recordings.', 400, 'INVALID_SELECTION');
        }
        $pairs = array();
        foreach ($responseIds as $reference => $responseId) {
            if (self::isReference((string) $reference) && (int) $responseId > 0) {
                $pairs[] = $reference . ':' . (int) $responseId;
            }
        }
        $query = $questionId !== '' ? array('question_id' => (string) (int) $questionId) : array();
        $result = call_user_func(
            $this->transport,
            'POST',
            $this->surveyPath($surveyId, '/recordings.zip', $query),
            array_merge($this->headers($surveyId, 'download'), array('Content-Type: application/x-www-form-urlencoded')),
            $onHeaders,
            $onChunk,
            0,
            http_build_query(array('references' => implode(',', $references), 'response_ids' => implode(',', $pairs)))
        );
        if ((int) $result['status'] !== 200) {
            throw $this->failure($result);
        }
    }

    private function json($method, $url, $surveyId, $action, $timeoutSeconds = self::TIMEOUT_SECONDS, $reference = '')
    {
        $result = call_user_func($this->transport, $method, $url, $this->headers($surveyId, $action, $reference), null, null, $timeoutSeconds);
        $payload = json_decode((string) $result['body'], true);
        if ((int) $result['status'] !== 200 || !is_array($payload)) {
            throw $this->failure($result);
        }

        return $payload;
    }

    /** A fresh grant per request, bound to the one recording when $reference is set. */
    private function headers($surveyId, $action, $reference = '')
    {
        $grant = (string) call_user_func($this->grants, (int) $surveyId, $action, (string) $reference);
        if ($grant === '') {
            throw new MediaRecordingQuestion_RecordingsException('The recording service is not configured.', 0, 'NOT_CONFIGURED');
        }

        return array('Authorization: Bearer ' . $grant, 'Accept: application/json, application/octet-stream');
    }

    private function surveyPath($surveyId, $suffix, array $query = array())
    {
        if ((int) $surveyId < 1 || !MediaRecordingQuestion_UploadConfiguration::isEndpointUsable($this->baseUrl)) {
            throw new MediaRecordingQuestion_RecordingsException('The recording service is not configured.', 0, 'NOT_CONFIGURED');
        }

        return $this->baseUrl . '/api/v1/admin/surveys/' . (int) $surveyId . $suffix
            . ($query !== array() ? '?' . http_build_query($query) : '');
    }

    private function assertReference($reference)
    {
        if (!self::isReference($reference)) {
            throw new MediaRecordingQuestion_RecordingsException('No such recording.', 404, 'RECORDING_NOT_FOUND');
        }
    }

    private function failure(array $result)
    {
        $payload = json_decode((string) $result['body'], true);
        $code = is_array($payload) && isset($payload['error_code']) ? (string) $payload['error_code'] : 'SERVICE_ERROR';

        return new MediaRecordingQuestion_RecordingsException(
            'The recording service answered with an error (' . $code . ').',
            (int) $result['status'],
            $code
        );
    }
}
