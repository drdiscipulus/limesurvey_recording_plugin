<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * HTML of the per-survey Recordings page (its behaviour is in
 * assets/src/js/media-recording-recordings-page.js). Pure rendering: the plugin passes
 * one page of recordings, the LimeSurvey response IDs, permissions, URLs and
 * a translator, so the markup is testable without LimeSurvey.
 *
 * Built like LimeSurvey's Survey responses grid (classes of CLSGridView,
 * CLSYiiPager and the action dropdown): a filter row under sortable column
 * headers, checkboxes with bulk actions, an action menu per row, and the
 * footer "Displaying 1-20 of N result(s)." with rows per page and pager.
 */
class MediaRecordingQuestion_RecordingsPage
{
    /** Remaining days at or below which the deletion date is highlighted. */
    public const SOON_DAYS = 7;
    /** LimeSurvey's grid page sizes and default. */
    public const PAGE_SIZES = array(5, 10, 20, 50, 100, 250, 500);
    public const DEFAULT_PAGE_SIZE = 20;
    public const PAGER_WINDOW = 5;
    /** Sortable columns => label; the default is the newest upload first. */
    public const SORT_COLUMNS = array('response' => 'Response ID', 'question' => 'Question', 'uploaded' => 'Uploaded', 'size' => 'Size', 'duration' => 'Duration');
    public const DEFAULT_SORT = 'uploaded.desc';

    /** @var callable(string):string */
    private $translate;

    public function __construct(callable $translate)
    {
        $this->translate = $translate;
    }

    /**
     * @param array $view keys: surveyId, recordings (this page), total, pages, questions
     *   (question_id, question_code), recordingQuestions, retentionDays (int|null), storage,
     *   responseIds (ref => id), filters (question, response, sort, page, perPage),
     *   canDelete, now, timezone (IANA name the times are shown in), error, flash, csrfName, csrfToken,
     *   urls: page (callable(array overrides)), download (callable(ref)), archive (string: all),
     *   archiveSelected, delete, form (strings), formParams (fixed GET parameters), responses (string)
     *
     * @return string
     */
    public function render(array $view)
    {
        $html = '<div class="mrq-recordings" data-mrq-recordings data-mrq-page="' . $this->e($this->pageData($view)) . '">';
        $html .= '<h1 class="pagetitle h3 mb-3">' . $this->t('Recordings') . '</h1>';
        if (!empty($view['flash'])) {
            $html .= '<div class="alert alert-info" role="status" data-mrq-flash>' . $this->e($view['flash']) . '</div>';
        }
        $html .= $this->storageBanner(isset($view['storage']) ? $view['storage'] : null);
        if (!empty($view['warning'])) {
            $html .= '<div class="alert alert-warning" role="status" data-mrq-list-limit>' . $this->e($view['warning']) . '</div>';
        }
        if (!empty($view['error'])) {
            return $html . '<div class="alert alert-danger" role="alert" data-mrq-recordings-error>' . $this->e($view['error']) . '</div></div>';
        }
        $html .= $this->retentionLine($view) . $this->recordingQuestionsNotice($view);
        $html .= $this->grid($view);

        return $html . '</div>';
    }

    /**
     * One slim line: when recordings are deleted (never a guessed number) and
     * the ZIP of everything.
     */
    private function retentionLine(array $view)
    {
        $days = isset($view['retentionDays']) ? $view['retentionDays'] : null;
        if ($days === null) {
            $text = $this->t('How long recordings are kept could not be read from the upload service. Ask the administrator before you collect data, and download what you need in time.');
        } elseif ((int) $days > 0) {
            $text = '<strong data-mrq-retention>' . $this->e(sprintf($this->raw('Recordings are deleted automatically %d days after upload.'), (int) $days)) . '</strong> '
                . $this->t('Download what you need in time; deleted recordings cannot be restored.');
        } else {
            $text = $this->t('The upload service reports no automatic deletion period. Ask the administrator how long recordings are kept.');
        }

        return '<div class="d-flex align-items-center gap-3 mb-3" role="note" data-mrq-retention-notice>'
            . '<span class="flex-grow-1"><i class="ri-time-line me-1" aria-hidden="true"></i>' . $text . '</span>'
            . '<a class="btn btn-outline-secondary text-nowrap flex-shrink-0" data-mrq-archive href="' . $this->e($view['urls']['archive']) . '">'
            . '<i class="ri-download-2-fill me-1" aria-hidden="true"></i>' . $this->t('Download all recordings as ZIP') . '</a></div>';
    }

    /** Disk protection state of the upload service (see StorageGuard). */
    private function storageBanner($storage)
    {
        if (!MediaRecordingQuestion_StorageGuard::isPaused($storage)) {
            return '';
        }
        $full = $storage['state'] === 'full';
        $text = $full
            ? $this->raw('Recording storage is full: uploads are refused, also for participants who already started, and new participants of surveys with recording questions see "temporarily unavailable".')
            : $this->raw('Recording storage is low: new participants of surveys with recording questions see "temporarily unavailable". Participants who already started can finish.');
        if ($storage['free_bytes'] !== null && $storage['pause_below_bytes'] !== null) {
            $text .= ' ' . sprintf(
                $this->raw('Free: %1$s, participants are admitted again above %2$s.'),
                MediaRecordingQuestion_ByteFormat::gigabytes($storage['free_bytes']),
                MediaRecordingQuestion_ByteFormat::gigabytes($storage['pause_below_bytes'])
            );
        }
        $text .= ' ' . $this->raw('Please ask the administrator to free space on the recordings volume.');

        return '<div class="alert ' . ($full ? 'alert-danger' : 'alert-warning') . '" role="alert" data-mrq-storage="' . $this->e($storage['state']) . '">'
            . $this->e($text) . '</div>';
    }

    /**
     * Warnings only: no recording questions, size or duration problems, and
     * recorded questions that no longer record. The list of recording
     * questions itself is the question filter.
     */
    private function recordingQuestionsNotice(array $view)
    {
        $configured = isset($view['recordingQuestions']) ? (array) $view['recordingQuestions'] : array();
        if ($configured === array()) {
            return '<div class="alert alert-warning" role="status" data-mrq-no-recording-questions>'
                . $this->t('This survey has no recording questions. Add a Short text question and set "Record the answer" to audio or video.')
                . '</div>';
        }
        $configuredIds = array();
        $sizeProblems = array();
        foreach ($configured as $question) {
            $configuredIds[(string) $question['questionId']] = true;
            if (!empty($question['durationClampedFrom'])) {
                $sizeProblems[] = $this->e(sprintf(
                    $this->raw('%1$s: the maximum duration of %2$d seconds is shortened to %3$d seconds, the limit on this server for this quality.'),
                    $question['code'],
                    (int) $question['durationClampedFrom'],
                    (int) $question['maxDurationSeconds']
                ));
            }
            if (!empty($question['sizeProblem'])) {
                $sizeProblems[] = $this->e(sprintf(
                    $this->raw('%1$s: up to %2$s per recording at this quality and %3$d seconds, but the upload limit is %4$s.'),
                    $question['code'],
                    MediaRecordingQuestion_ByteFormat::megabytesRoundedUp($question['sizeProblem']['expectedBytes']),
                    (int) $question['maxDurationSeconds'],
                    MediaRecordingQuestion_ByteFormat::megabytesRoundedUp($question['sizeProblem']['limitBytes'])
                ));
            }
        }
        $html = '';
        if ($sizeProblems !== array()) {
            $html .= '<div class="alert alert-warning" role="alert" data-mrq-size-problems>' . implode('<br>', $sizeProblems) . '<br>'
                . $this->t('Shorten the maximum duration, choose Standard, or raise the PHP and proxy upload limits of the upload service.')
                . '</div>';
        }
        $orphaned = array();
        foreach ((array) $view['questions'] as $question) {
            if (!isset($configuredIds[(string) $question['question_id']])) {
                $orphaned[] = (string) $question['question_code'];
            }
        }
        if ($orphaned !== array()) {
            $html .= '<div class="alert alert-warning" role="status" data-mrq-orphaned-questions>'
                . $this->e(sprintf($this->raw('These questions have recordings but no longer record: %s. Check "Record the answer" or the question type.'), implode(', ', $orphaned)))
                . '</div>';
        }

        return $html;
    }

    /** Table with sort links, filter row, rows, bulk actions and footer, as in LimeSurvey's grids. */
    private function grid(array $view)
    {
        $filters = $view['filters'];
        $canDelete = !empty($view['canDelete']);
        $hidden = '';
        foreach ((array) $view['urls']['formParams'] + array('sort' => $filters['sort']) as $name => $value) {
            $hidden .= '<input type="hidden" name="' . $this->e($name) . '" value="' . $this->e($value) . '">';
        }
        // The filter row belongs to a GET form; checkboxes belong to the POST form of the bulk actions.
        $html = '<form method="get" action="' . $this->e($view['urls']['form']) . '" id="mrq-filter-form" role="search" data-mrq-search-form>' . $hidden . '<button type="submit" class="d-none" tabindex="-1" aria-hidden="true"></button></form>';
        $html .= $this->bulkForm($view);
        $html .= '<div id="mrq-recordings-grid" class="grid-view-ls bg-white p-3" data-mrq-grid>';
        $html .= '<div class="mb-2 d-none" data-mrq-bulk><span class="me-2" data-mrq-selected-count></span>'
            . '<button type="submit" form="mrq-bulk-form" class="btn btn-outline-secondary btn-sm me-1" formaction="' . $this->e($view['urls']['archiveSelected']) . '" data-mrq-bulk-download>'
            . '<i class="ri-download-2-fill me-1" aria-hidden="true"></i>' . $this->t('Download selected as ZIP') . '</button>';
        if ($canDelete) {
            $html .= '<button type="submit" form="mrq-bulk-form" class="btn btn-outline-secondary btn-sm" formaction="' . $this->e($view['urls']['delete']) . '" data-mrq-bulk-delete data-confirm="'
                . $this->t('Delete the selected recordings permanently? This cannot be undone.') . '">'
                . '<i class="ri-delete-bin-fill text-danger me-1" aria-hidden="true"></i>' . $this->t('Delete selected') . '</button>';
        }
        $html .= '</div>';
        $html .= '<div class="content-right scrolling-wrapper"><table class="items table table-hover" data-mrq-recordings-table><thead><tr>';
        $html .= '<th class="ls-sticky-column"><input type="checkbox" aria-label="' . $this->e($this->core('Select all')) . '" data-mrq-select-all></th>';
        // The two date columns name their time zone: researchers compare them with
        // LimeSurvey's own times, which may be in another zone.
        $zone = ' <span class="text-muted fw-normal" data-mrq-timezone>(' . $this->e($this->timezone($view)) . ')</span>';
        foreach (array('response' => 'Response ID', 'question' => 'Question', 'uploaded' => 'Uploaded', 'size' => 'Size', 'duration' => 'Duration', 'due' => 'Deleted on') as $column => $label) {
            $html .= '<th>' . (isset(self::SORT_COLUMNS[$column]) ? $this->sortLink($view, $column, $label) : $this->t($label))
                . (in_array($column, array('uploaded', 'due'), true) ? $zone : '') . '</th>';
        }
        $html .= '<th class="ls-sticky-column">' . $this->e($this->core('Action')) . '</th></tr>';
        $html .= '<tr class="filters"><td class="ls-sticky-column">&nbsp;</td>'
            . '<td><div class="filter-container"><input form="mrq-filter-form" class="form-control" type="text" inputmode="numeric" name="response" maxlength="10" aria-label="' . $this->t('Response ID') . '" value="' . $this->e($filters['response']) . '" data-mrq-filter-response></div></td>'
            . '<td><div class="filter-container">' . $this->questionSelect($view) . '</div></td>'
            . '<td></td><td></td><td></td><td></td><td class="ls-sticky-column"><div class="filter-container">&nbsp;</div></td></tr></thead><tbody>';
        $recordings = (array) $view['recordings'];
        if ($recordings === array()) {
            $html .= '<tr><td colspan="8" class="text-muted" data-mrq-recordings-empty>' . $this->t('No recordings found.') . '</td></tr>';
        }
        foreach ($recordings as $index => $recording) {
            $html .= $this->row($view, $recording, $index);
        }
        $html .= '</tbody></table></div>';

        return $html . $this->footer($view) . '</div>';
    }

    /** POST form of the bulk actions and the single delete; checkboxes join it through form="". */
    private function bulkForm(array $view)
    {
        $filters = $view['filters'];
        $fields = array(
            $view['csrfName'] => $view['csrfToken'],
            'surveyId' => (int) $view['surveyId'],
            'question' => $filters['question'], 'response' => $filters['response'],
            'sort' => $filters['sort'], 'page' => $filters['page'], 'per_page' => $filters['perPage'],
        );
        $html = '<form method="post" id="mrq-bulk-form" action="' . $this->e($view['urls']['delete']) . '" data-mrq-bulk-form>';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . $this->e($name) . '" value="' . $this->e($value) . '">';
        }

        return $html . '</form>';
    }

    private function questionSelect(array $view)
    {
        $current = (string) $view['filters']['question'];
        $details = array();
        foreach (isset($view['recordingQuestions']) ? (array) $view['recordingQuestions'] : array() as $question) {
            $details[(string) $question['questionId']] = $this->raw($question['media'] === 'video' ? 'Video recording' : 'Audio recording')
                . ', ' . $this->raw(isset($question['quality']) && $question['quality'] === 'high' ? 'High' : 'Standard');
        }
        $html = '<select form="mrq-filter-form" class="form-select form-control" name="question" aria-label="' . $this->t('Question') . '" data-mrq-question-filter>'
            . '<option value="">' . $this->t('All') . '</option>';
        foreach ((array) $view['questions'] as $question) {
            $id = (string) $question['question_id'];
            $label = (string) $question['question_code'] . (isset($details[$id]) ? ' (' . $details[$id] . ')' : '');
            $html .= '<option value="' . $this->e($id) . '"' . ($id === $current ? ' selected' : '') . ' data-mrq-filter="' . $this->e($id) . '"'
                . ' data-mrq-recording-question="' . $this->e($question['question_code']) . '">' . $this->e($label) . '</option>';
        }

        return $html . '</select>';
    }

    private function sortLink(array $view, $column, $label)
    {
        list($current, $direction) = array_pad(explode('.', (string) $view['filters']['sort'], 2), 2, 'asc');
        $active = $current === $column;
        $next = $active && $direction === 'asc' ? 'desc' : ($active ? 'asc' : ($column === 'uploaded' ? 'desc' : 'asc'));
        $icon = $active ? ($direction === 'asc' ? 'ri-sort-asc' : 'ri-sort-desc') : 'ri-sort-desc opacity-50';

        return '<a class="sort-link' . ($active ? ' active' : '') . '" role="button" data-mrq-sort="' . $this->e($column) . '"'
            . ($active ? ' aria-sort="' . ($direction === 'asc' ? 'ascending' : 'descending') . '"' : '')
            . ' href="' . $this->e(call_user_func($view['urls']['page'], array('sort' => $column . '.' . $next, 'page' => 1))) . '">'
            . $this->t($label) . '<i class="' . $icon . ' ms-2" aria-hidden="true"></i></a>';
    }

    private function row(array $view, array $recording, $index)
    {
        $reference = (string) $recording['file_reference'];
        $responseId = isset($view['responseIds'][$reference]) ? (string) $view['responseIds'][$reference] : '';
        $html = '<tr class="' . ($index % 2 === 0 ? 'odd' : 'even') . '" data-mrq-recording="' . $this->e($reference) . '">';
        $html .= '<td class="ls-sticky-column"><input type="checkbox" form="mrq-bulk-form" name="references[]" value="' . $this->e($reference) . '" aria-label="'
            . $this->e(sprintf($this->raw('Select recording %s'), trim($responseId . ' ' . $recording['question_code']))) . '" data-mrq-select></td>';
        $html .= '<td>' . ($responseId !== '' ? $this->e($responseId) : '<span class="text-muted" title="' . $this->t('Not saved in a response') . '">–</span>') . '</td>';
        $html .= '<td class="text-nowrap">' . $this->e($recording['question_code']) . $this->captureInfo($recording) . '</td>';
        $html .= '<td class="text-nowrap">' . $this->e($this->formatTime((string) $recording['created_at'], $this->timezone($view))) . '</td>';
        $html .= '<td class="text-nowrap">' . $this->e(MediaRecordingQuestion_ByteFormat::size((int) $recording['file_size'])) . '</td>';
        $html .= '<td class="text-nowrap">' . $this->e($this->formatDuration((int) $recording['duration_ms'])) . '</td>';
        $html .= '<td class="text-nowrap">' . $this->deletionCell($recording, (int) $view['now'], $this->timezone($view)) . '</td>';

        return $html . '<td class="text-center ls-sticky-column">' . $this->actionMenu($view, $recording) . '</td></tr>';
    }

    /** "..." menu as in LimeSurvey's grids: Download, Delete. */
    private function actionMenu(array $view, array $recording)
    {
        if (empty($recording['media_available'])) {
            return '';
        }
        $reference = (string) $recording['file_reference'];
        $html = '<div class="dropdown ls-action_dropdown" data-mrq-actions><button class="ls-dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="'
            . $this->t('Action menu') . '"><i class="ri-more-fill" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end">';
        $html .= '<li><a class="dropdown-item" data-mrq-download href="' . $this->e(call_user_func($view['urls']['download'], $reference)) . '">'
            . '<i class="ri-download-2-fill me-2" aria-hidden="true"></i>' . $this->t('Download') . '</a></li>';
        if (!empty($view['canDelete'])) {
            $html .= '<li><button type="submit" form="mrq-bulk-form" class="dropdown-item" name="reference" value="' . $this->e($reference) . '" formaction="'
                . $this->e($view['urls']['delete']) . '" data-mrq-delete data-confirm="' . $this->t('Delete this recording permanently? This cannot be undone.') . '">'
                . '<i class="ri-delete-bin-fill text-danger me-2" aria-hidden="true"></i>' . $this->t('Delete') . '</button></li>';
        }

        return $html . '</ul></div>';
    }

    /** Date of automatic deletion, highlighted when it is close; the remaining days as tooltip. */
    private function deletionCell(array $recording, $now, $timezone)
    {
        $due = !empty($recording['deletion_due_at']) ? strtotime((string) $recording['deletion_due_at']) : false;
        if ($due === false) {
            return '<span class="text-muted">–</span>';
        }
        $remaining = (int) ceil(($due - $now) / 86400);
        $soon = $remaining <= self::SOON_DAYS;
        $label = $remaining > 1 ? sprintf($this->raw('in %d days'), $remaining)
            : ($remaining === 1 ? $this->raw('in 1 day') : $this->raw('at the next cleanup run'));

        return '<span data-mrq-deletion data-mrq-days-left="' . $remaining . '" title="' . $this->e($label) . '"' . ($soon ? ' class="badge bg-warning text-dark mrq-recordings__due--soon"' : '') . '>'
            . $this->e($this->formatTimestamp($due, 'Y-m-d', $timezone)) . '</span>';
    }

    /**
     * "Displaying 1-20 of 62 result(s)." with rows per page, and the pager,
     * in the markup of LimeSurvey's grid footer (CLSGridView, CLSYiiPager).
     */
    private function footer(array $view)
    {
        $page = (int) $view['filters']['page'];
        $perPage = (int) $view['filters']['perPage'];
        $total = (int) $view['total'];
        $pages = max(1, (int) $view['pages']);
        $from = $total > 0 ? ($page - 1) * $perPage + 1 : 0;
        $to = min($total, $page * $perPage);
        $html = '<div class="grid-view-ls-footer"><div class="massive-action-container"></div><div class="pagination-container">';
        if ($pages > 1) {
            $html .= '<nav class="pagination-container" aria-label="' . $this->t('Pages') . '"><ul class="pagination" data-mrq-pager>';
            $start = max(1, min($page - intdiv(self::PAGER_WINDOW, 2), $pages - self::PAGER_WINDOW + 1));
            $end = min($pages, $start + self::PAGER_WINDOW - 1);
            $html .= $this->pagerLink($view, 1, '«', $page === 1, false, $this->core('Go to first page'));
            $html .= $this->pagerLink($view, max(1, $page - 1), '‹', $page === 1, false, $this->core('Go to previous page'));
            for ($number = $start; $number <= $end; $number++) {
                $html .= $this->pagerLink($view, $number, (string) $number, false, $number === $page, '');
            }
            $html .= $this->pagerLink($view, min($pages, $page + 1), '›', $page === $pages, false, $this->core('Go to next page'));
            $html .= $this->pagerLink($view, $pages, '»', $page === $pages, false, $this->core('Go to last page'));
            $html .= '</ul></nav>';
        }
        $html .= '</div><div class="summary-container"><div class="summary" data-mrq-summary>'
            . $this->e(strtr($this->core('Displaying {start}-{end} of {count} result(s).'), array('{start}' => $from, '{end}' => $to, '{count}' => $total)))
            . ' <select form="mrq-filter-form" class="changePageSize form-select" style="display: inline; width: auto" name="per_page" aria-label="' . $this->e($this->core('Rows per page')) . '" data-mrq-page-size>';
        foreach (self::PAGE_SIZES as $size) {
            $html .= '<option value="' . $size . '"' . ($perPage === $size ? ' selected' : '') . '>' . $size . '</option>';
        }

        return $html . '</select> ' . $this->e($this->core('rows per page')) . '</div></div></div>';
    }

    private function pagerLink(array $view, $number, $label, $disabled, $active, $title)
    {
        if ($disabled) {
            return '<li class="page-item disabled"><span class="page-link" role="link" aria-disabled="true" tabindex="-1"'
                . ($title !== '' ? ' aria-label="' . $this->e($title) . '"' : '') . '>' . $this->e($label) . '</span></li>';
        }
        $aria = $title !== '' ? $title : sprintf($this->core($active ? 'Page %s, current page' : 'Go to page %s'), $number);

        return '<li class="page-item' . ($active ? ' active' : '') . '"><a class="page-link" data-mrq-page="' . (int) $number . '"'
            . ($active ? ' aria-current="page"' : '') . ' aria-label="' . $this->e($aria) . '" href="'
            . $this->e(call_user_func($view['urls']['page'], array('page' => (int) $number))) . '">' . $this->e($label) . '</a></li>';
    }

    /**
     * Texts and URLs for assets/src/js/media-recording-recordings-page.js,
     * which adjusts the header and runs selection, menus and filters.
     */
    private function pageData(array $view)
    {
        return (string) json_encode(array(
            'responsesUrl' => (string) $view['urls']['responses'],
            'responsesLabel' => $this->core('Responses and statistics'),
            'currentLabel' => $this->raw('Recordings'),
            'backLabel' => $this->raw('Back to responses'),
            'selectedLabel' => $this->core('%s selected'),
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Technical details of the recording behind an info icon; the CSV keeps them in full. */
    private function captureInfo(array $recording)
    {
        $text = $this->captureText($recording);
        if ($text === '') {
            return '';
        }

        return ' <i class="ri-information-line text-muted" role="img" tabindex="0" data-bs-toggle="tooltip" title="' . $this->e($this->raw('Recorded with') . ': ' . $text) . '"'
            . ' aria-label="' . $this->e($this->raw('Recorded with') . ': ' . $text) . '" data-mrq-capture></i>';
    }

    /**
     * What the devices delivered: "High, 1280×720, 30 fps" or "Standard,
     * 48 kHz mono, processing on"; empty for recordings made before 1.4.
     */
    private function captureText(array $recording)
    {
        $capture = isset($recording['capture']) && is_array($recording['capture']) ? $recording['capture'] : array();
        if ($capture === array()) {
            return '';
        }
        $parts = array();
        // The preset of the signed upload grant wins over what the browser reported.
        $preset = !empty($recording['quality_preset']) ? $recording['quality_preset'] : (isset($capture['preset']) ? $capture['preset'] : '');
        if ($preset !== '') {
            $parts[] = $this->raw($preset === 'high' ? 'High' : 'Standard');
        }
        if (isset($capture['width'], $capture['height'])) {
            $parts[] = (int) $capture['width'] . '×' . (int) $capture['height'] . (isset($capture['frameRate']) ? ', ' . round((float) $capture['frameRate']) . ' fps' : '');
        } elseif (isset($capture['sampleRate'])) {
            $parts[] = round($capture['sampleRate'] / 1000, 1) . ' kHz' . (isset($capture['channelCount']) ? ' ' . ((int) $capture['channelCount'] === 1 ? 'mono' : (int) $capture['channelCount'] . ' ch') : '');
            $processing = array_filter(array('echoCancellation', 'noiseSuppression', 'autoGainControl'), function ($key) use ($capture) {
                return !empty($capture[$key]);
            });
            $parts[] = $this->raw($processing === array() ? 'processing off' : 'processing on');
        }

        return implode(', ', $parts);
    }

    private function formatTime($iso, $timezone)
    {
        $time = strtotime($iso);

        return $time !== false ? $this->formatTimestamp($time, 'Y-m-d H:i', $timezone) : '';
    }

    /** Format a Unix time in the page's time zone, independent of PHP's default zone. */
    private function formatTimestamp($time, $format, $timezone)
    {
        return (new DateTimeImmutable('@' . (int) $time))->setTimezone(new DateTimeZone($timezone))->format($format);
    }

    /** @return string the time zone of the page; UTC when the view names none */
    private function timezone(array $view)
    {
        return isset($view['timezone']) && is_string($view['timezone']) && $view['timezone'] !== '' ? $view['timezone'] : 'UTC';
    }

    private function formatDuration($milliseconds)
    {
        $seconds = (int) round($milliseconds / 1000);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /** Texts LimeSurvey's own grids use: LimeSurvey's translation, so both pages read the same. */
    private function core($text)
    {
        return function_exists('gT') ? (string) gT($text, 'unescaped') : $text;
    }

    private function t($text)
    {
        return $this->e($this->raw($text));
    }

    private function raw($text)
    {
        return (string) call_user_func($this->translate, $text);
    }

    private function e($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
