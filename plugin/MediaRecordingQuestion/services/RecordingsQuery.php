<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * List state of the Recordings page: which question and response ID to show,
 * the sort order and the page. The state travels in GET (page view) and in
 * POST (delete and ZIP forms, so the page reopens where the user was).
 *
 * Filtering and sorting happen here rather than in the upload service,
 * because the LimeSurvey response ID of a recording is only known to
 * LimeSurvey. Kept free of Yii so the unit tests can call it directly.
 */
class MediaRecordingQuestion_RecordingsQuery
{
    /** Response and question IDs: positive integers up to ten digits. */
    public const ID_PATTERN = '/\A[1-9][0-9]{0,9}\z/';

    /**
     * Validated list state; anything unexpected falls back to the default.
     *
     * @param callable(string):string $read raw request value by name ('' if absent)
     *
     * @return array{question:string, response:string, sort:string, page:int, perPage:int}
     */
    public static function fromRequest(callable $read)
    {
        $value = function ($name) use ($read) {
            $raw = $read($name);

            return is_scalar($raw) ? trim((string) $raw) : '';
        };
        $sort = $value('sort');
        $page = $value('page');
        $perPage = (int) $value('per_page');

        return array(
            'question' => preg_match(self::ID_PATTERN, $value('question')) ? $value('question') : '',
            'response' => preg_match(self::ID_PATTERN, $value('response')) ? $value('response') : '',
            'sort' => self::isValidSort($sort) ? $sort : MediaRecordingQuestion_RecordingsPage::DEFAULT_SORT,
            'page' => preg_match('/\A[1-9][0-9]{0,5}\z/', $page) ? (int) $page : 1,
            'perPage' => in_array($perPage, MediaRecordingQuestion_RecordingsPage::PAGE_SIZES, true)
                ? $perPage
                : MediaRecordingQuestion_RecordingsPage::DEFAULT_PAGE_SIZE,
        );
    }

    /**
     * The list state as page URL parameters. Defaults are left out so the
     * URLs stay short; RecordingsController::pageUrl() drops empty values.
     *
     * @return array<string,string|int>
     */
    public static function urlParameters(array $filters)
    {
        return array(
            'question' => $filters['question'],
            'response' => $filters['response'],
            'sort' => $filters['sort'] !== MediaRecordingQuestion_RecordingsPage::DEFAULT_SORT ? $filters['sort'] : '',
            'page' => $filters['page'],
            'per_page' => $filters['perPage'] !== MediaRecordingQuestion_RecordingsPage::DEFAULT_PAGE_SIZE ? $filters['perPage'] : '',
        );
    }

    /**
     * Filter by question and exact LimeSurvey response ID, then sort.
     *
     * @param array $recordings admin list entries
     * @param array<string,int> $responseIds reference => response ID
     * @param array $filters fromRequest()
     *
     * @return array
     */
    public static function filterAndSort(array $recordings, array $responseIds, array $filters)
    {
        $matching = array_values(array_filter($recordings, function (array $recording) use ($filters, $responseIds) {
            return self::matches($recording, $responseIds, $filters);
        }));
        list($column, $direction) = explode('.', $filters['sort']);
        usort($matching, function (array $a, array $b) use ($column, $direction, $responseIds) {
            $order = self::sortKey($a, $column, $responseIds) <=> self::sortKey($b, $column, $responseIds);
            if ($order !== 0) {
                return $direction === 'desc' ? -$order : $order;
            }

            // Stable tie-break regardless of direction: newest upload first,
            // then the reference, so paging never shows a row twice.
            return -strcmp((string) $a['created_at'], (string) $b['created_at'])
                ?: strcmp((string) $a['file_reference'], (string) $b['file_reference']);
        });

        return $matching;
    }

    private static function matches(array $recording, array $responseIds, array $filters)
    {
        if ($filters['question'] !== '' && (string) $recording['question_id'] !== $filters['question']) {
            return false;
        }
        $responseId = (string) ($responseIds[(string) $recording['file_reference']] ?? '');

        return $filters['response'] === '' || $responseId === $filters['response'];
    }

    /** @return int|string the value a column sorts by */
    private static function sortKey(array $recording, $column, array $responseIds)
    {
        switch ($column) {
            case 'response':
                $id = $responseIds[(string) $recording['file_reference']] ?? null;

                return $id === null ? PHP_INT_MAX : (int) $id; // not saved in a response: last
            case 'question':
                return strtolower((string) $recording['question_code']);
            case 'size':
                return (int) $recording['file_size'];
            case 'duration':
                return (int) $recording['duration_ms'];
            default:
                return (string) $recording['created_at'];
        }
    }

    /** "column.asc" or "column.desc" for a column the page can sort by. */
    private static function isValidSort($sort)
    {
        $column = explode('.', $sort)[0];

        return isset(MediaRecordingQuestion_RecordingsPage::SORT_COLUMNS[$column])
            && preg_match('/\A[a-z]+\.(asc|desc)\z/', $sort);
    }
}
