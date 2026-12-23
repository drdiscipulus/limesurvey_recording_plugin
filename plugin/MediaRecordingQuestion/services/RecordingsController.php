<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * LimeSurvey glue of the Recordings page: permission checks, URLs, the
 * response IDs of saved recordings and relaying downloads. The list state
 * (filters, sort, page) is RecordingsQuery, the HTML is RecordingsPage. Each request
 * checks LimeSurvey's own survey permissions (owner, superadministrator,
 * user and group permissions) before it asks the upload service for a grant.
 *
 *   menu entry, list, download, ZIP   responses / read
 *   delete                            responses / delete (POST, CSRF-checked by LimeSurvey)
 */
class MediaRecordingQuestion_RecordingsController
{
    public const PLUGIN = 'MediaRecordingQuestion';

    /**
     * Safety stop for fetching a survey's list: 100 pages of 500 are 50,000
     * recordings, far more than one page view should ever load. Beyond it the
     * page says so instead of silently showing fewer.
     */
    private const MAX_LIST_PAGES = 100;

    /** @var MediaRecordingQuestion_UploadConfiguration */
    private $configuration;

    /** @var callable(string):string */
    private $translate;

    public function __construct(MediaRecordingQuestion_UploadConfiguration $configuration, callable $translate)
    {
        $this->configuration = $configuration;
        $this->translate = $translate;
    }

    public static function can($surveyId, $crud)
    {
        $surveyId = (int) $surveyId;

        return $surveyId > 0
            && Survey::model()->findByPk($surveyId) !== null
            && Permission::model()->hasSurveyPermission($surveyId, 'responses', $crud);
    }

    /**
     * URL of the Recordings page; $params may hold question, search, page, per_page.
     */
    public function pageUrl($surveyId, array $params = array())
    {
        $query = array('sa' => 'sidebody', 'plugin' => self::PLUGIN, 'method' => 'recordingsPage', 'surveyId' => (int) $surveyId);
        foreach (array('question', 'response', 'sort', 'page', 'per_page', 'deleted', 'not_deleted', 'error_code') as $name) {
            if (isset($params[$name]) && (string) $params[$name] !== '' && !($name === 'page' && (int) $params[$name] === 1)) {
                $query[$name] = (string) $params[$name];
            }
        }

        return Yii::app()->createUrl('admin/pluginhelper', $query);
    }

    /**
     * HTML for the plugin helper's side body. All active recordings of the
     * survey are fetched (500 per request) because sorting and filtering by
     * LimeSurvey response ID need LimeSurvey's data; the page is cut here.
     */
    public function page($surveyId)
    {
        $surveyId = (int) $surveyId;
        $this->assertAllowed($surveyId, 'read');
        $filters = $this->listFilters(Yii::app()->request);
        $view = array(
            'surveyId' => $surveyId, 'recordings' => array(), 'total' => 0, 'pages' => 1, 'questions' => array(),
            'retentionDays' => null, 'responseIds' => array(), 'filters' => $filters,
            'recordingQuestions' => $this->recordingQuestions($surveyId),
            'storage' => MediaRecordingQuestion_StorageGuard::status($this->configuration),
            'canDelete' => self::can($surveyId, 'delete'), 'now' => time(),
            'timezone' => $this->configuration->displayTimezone(),
            'error' => '', 'warning' => '', 'flash' => $this->deletionMessage(Yii::app()->request),
            'csrfName' => Yii::app()->request->csrfTokenName, 'csrfToken' => Yii::app()->request->csrfToken,
            'urls' => $this->pageUrls($surveyId, $filters),
        );
        try {
            list($all, $list, $complete) = $this->allRecordings($surveyId);
            if (!$complete) {
                Yii::log('recordings list cut at ' . count($all) . ' ' . json_encode(array('surveyId' => $surveyId)), 'warning', 'plugin.MediaRecordingQuestion');
                $view['warning'] = sprintf($this->t('This survey has more recordings than the page can load. Only the first %d are listed and searched.'), count($all));
            }
            $view['questions'] = isset($list['questions']) && is_array($list['questions']) ? $list['questions'] : array();
            $view['retentionDays'] = isset($list['retention_days']) ? (int) $list['retention_days'] : null;
            $responseIds = $this->responseIds($surveyId, $all);
            $matching = MediaRecordingQuestion_RecordingsQuery::filterAndSort($all, $responseIds, $filters);
            $view['total'] = count($matching);
            $view['pages'] = max(1, (int) ceil($view['total'] / $filters['perPage']));
            $view['filters']['page'] = min($filters['page'], $view['pages']);
            $view['recordings'] = array_slice($matching, ($view['filters']['page'] - 1) * $filters['perPage'], $filters['perPage']);
            $view['responseIds'] = $responseIds;
        } catch (MediaRecordingQuestion_RecordingsException $exception) {
            $this->logFailure('list', $surveyId, $exception);
            $view['error'] = $this->t('The recordings could not be loaded. Please try again later or contact the administrator.')
                . ' (' . $exception->getErrorCode() . ')';
        }

        return (new MediaRecordingQuestion_RecordingsPage($this->translate))->render($view);
    }

    private function pageUrls($surveyId, array $filters)
    {
        $state = MediaRecordingQuestion_RecordingsQuery::urlParameters($filters);

        return array(
            'page' => function (array $overrides) use ($surveyId, $state) {
                return $this->pageUrl($surveyId, array_merge($state, $overrides));
            },
            'download' => function ($reference) use ($surveyId) {
                return $this->actionUrl('recordingsDownload', array('surveyId' => $surveyId, 'reference' => $reference));
            },
            'archive' => $this->actionUrl('recordingsArchive', array('surveyId' => $surveyId)),
            'archiveSelected' => $this->actionUrl('recordingsArchive', array()),
            'delete' => $this->actionUrl('recordingsDelete', array()),
            'form' => Yii::app()->createUrl('admin/pluginhelper'),
            'formParams' => array('sa' => 'sidebody', 'plugin' => self::PLUGIN, 'method' => 'recordingsPage', 'surveyId' => (int) $surveyId),
            'responses' => Yii::app()->createUrl('responses/browse', array('surveyId' => (int) $surveyId)),
        );
    }

    /** One recording, named "<response ID>_<question code>.<ext>" by the service. */
    public function download()
    {
        $surveyId = (int) Yii::app()->request->getParam('surveyId');
        $this->assertAllowed($surveyId, 'read');
        $reference = (string) Yii::app()->request->getParam('reference');
        $this->relay('download', $surveyId, function ($onHeaders, $onChunk) use ($surveyId, $reference) {
            $listed = $this->client()->listRecordings($surveyId, array('references' => array($reference)));
            $responseIds = $this->responseIds($surveyId, isset($listed['recordings']) ? (array) $listed['recordings'] : array());
            $this->client()->streamRecording($surveyId, $reference, $responseIds[$reference] ?? null, $onHeaders, $onChunk);
        });
    }

    /**
     * GET: every recording (of one question); POST: the selected ones
     * (CSRF-checked by LimeSurvey). Either way the ZIP entries are named by
     * the LimeSurvey response IDs, which only LimeSurvey knows.
     */
    public function archive()
    {
        $request = Yii::app()->request;
        $selected = $request->getIsPostRequest();
        $surveyId = (int) ($selected ? $request->getPost('surveyId') : $request->getParam('surveyId'));
        $this->assertAllowed($surveyId, 'read');
        $references = $selected ? $this->postedReferences() : array();
        $questionId = $selected ? '' : $this->questionParam();
        $this->relay('archive', $surveyId, function ($onHeaders, $onChunk) use ($surveyId, $questionId, $references) {
            list($all) = $this->allRecordings($surveyId);
            $this->client()->streamArchive($surveyId, $questionId, $references, $this->responseIds($surveyId, $all), $onHeaders, $onChunk);
        });
    }

    /**
     * Every active recording of the survey (MAX_PAGE_SIZE per request), the
     * last list payload (questions, retention days) and whether the list is
     * complete (false when MAX_LIST_PAGES stopped it).
     *
     * @return array{0:array, 1:array, 2:bool}
     */
    private function allRecordings($surveyId)
    {
        $all = array();
        $page = 1;
        do {
            $list = $this->client()->listRecordings($surveyId, array('page' => $page, 'per_page' => MediaRecordingQuestion_RecordingsClient::MAX_PAGE_SIZE));
            $all = array_merge($all, isset($list['recordings']) && is_array($list['recordings']) ? $list['recordings'] : array());
            $page++;
            $pages = (int) ($list['pages'] ?? 1);
        } while ($page <= $pages && $page <= self::MAX_LIST_PAGES);

        return array($all, $list, $page > $pages);
    }

    /** One recording ("reference") or a selection ("references[]"), POST only. */
    public function delete()
    {
        $request = Yii::app()->request;
        if (!$request->getIsPostRequest()) {
            throw new CHttpException(405, 'POST required.');
        }
        $surveyId = (int) $request->getPost('surveyId');
        $this->assertAllowed($surveyId, 'delete');
        $references = (string) $request->getPost('reference', '') !== '' ? array((string) $request->getPost('reference')) : $this->postedReferences();
        $deleted = 0;
        $failure = '';
        foreach ($references as $reference) {
            try {
                $this->client()->deleteRecording($surveyId, $reference);
                $deleted++;
            } catch (MediaRecordingQuestion_RecordingsException $exception) {
                $this->logFailure('delete', $surveyId, $exception);
                $failure = $exception->getErrorCode();
            }
        }
        // The outcome travels in the redirect URL: LimeSurvey's admin layout consumes session flashes.
        Yii::app()->getController()->redirect($this->pageUrl($surveyId, MediaRecordingQuestion_RecordingsQuery::urlParameters($this->listFilters($request)) + array(
            'deleted' => $deleted,
            'not_deleted' => count($references) - $deleted,
            'error_code' => $failure,
        )));
    }

    /** List state from GET (page view) or POST (delete and ZIP forms). */
    private function listFilters($request)
    {
        return MediaRecordingQuestion_RecordingsQuery::fromRequest(function ($name) use ($request) {
            return $request->getIsPostRequest() ? $request->getPost($name, '') : $request->getParam($name, '');
        });
    }

    /** Message after a deletion, from the redirect parameters (numbers and a fixed error code only). */
    private function deletionMessage($request)
    {
        $deleted = (int) $request->getParam('deleted', 0);
        $failed = (int) $request->getParam('not_deleted', 0);
        $code = preg_replace('/[^A-Z_]/', '', (string) $request->getParam('error_code', ''));
        if ($failed > 0) {
            return sprintf($this->t('%1$d of %2$d recordings could not be deleted.'), $failed, $failed + $deleted) . ($code !== '' ? ' (' . $code . ')' : '');
        }
        if ($deleted > 0) {
            return $deleted === 1 ? $this->t('The recording was deleted.') : sprintf($this->t('%d recordings were deleted.'), $deleted);
        }

        return '';
    }

    /** @return string[] valid references of "references[]" (at most RecordingsClient::MAX_SELECTION) */
    private function postedReferences()
    {
        $posted = Yii::app()->request->getPost('references', array());
        $references = array_values(array_unique(array_filter(is_array($posted) ? array_map('strval', $posted) : array(), array('MediaRecordingQuestion_RecordingsClient', 'isReference'))));
        if ($references === array() || count($references) > MediaRecordingQuestion_RecordingsClient::MAX_SELECTION) {
            // The text is translated as it stands, so the number stays in it.
            throw new CHttpException(400, $this->t('Select between 1 and 500 recordings.'));
        }

        return $references;
    }

    /**
     * Relay a streamed download. Output buffers are dropped and the session
     * is released so a large ZIP neither fills memory nor blocks other tabs.
     */
    private function relay($action, $surveyId, callable $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        Yii::app()->session->close();
        @set_time_limit(0);
        try {
            call_user_func(
                $request,
                function (array $headers) {
                    foreach ($headers as $name => $value) {
                        header(ucwords($name, '-') . ': ' . $value);
                    }
                    header('X-Content-Type-Options: nosniff');
                    header('Cache-Control: no-store');
                },
                function ($chunk) {
                    echo $chunk;
                    flush();
                }
            );
        } catch (MediaRecordingQuestion_RecordingsException $exception) {
            $this->logFailure($action, $surveyId, $exception);
            if (headers_sent()) {
                Yii::app()->end();
            }
            throw new CHttpException($exception->getStatus() === 404 ? 404 : 502, $this->t('The recording service could not deliver this download.'));
        }
        Yii::app()->end();
    }

    /**
     * Recording questions of the survey with media, preset and effective
     * duration, so the page can describe each and warn about size limits.
     *
     * @return array<int,array{questionId:int, code:string, media:string, quality:string}>
     */
    private function recordingQuestions($surveyId)
    {
        $resolver = new MediaRecordingQuestion_QuestionContextResolver();
        $questions = array();
        foreach (Question::model()->findAllByAttributes(array('sid' => (int) $surveyId, 'parent_qid' => 0), array('order' => 'gid, question_order')) as $question) {
            $variant = $resolver->resolveVariantFromQuestionModel($question);
            if ($variant === null) {
                continue;
            }
            $media = MediaRecordingQuestion_QuestionVariant::media($variant);
            $attributes = $resolver->loadQuestionAttributes((int) $question->qid);
            $preset = MediaRecordingQuestion_QualityPresets::ofQuestion($attributes);
            $durationInfo = MediaRecordingQuestion_QuestionConfigBuilder::effectiveDuration($attributes, $media, $preset);
            $duration = $durationInfo['seconds'];
            $questions[] = array(
                'questionId' => (int) $question->qid,
                'code' => (string) $question->title,
                'media' => $media,
                'quality' => $preset,
                'maxDurationSeconds' => $duration,
                'durationClampedFrom' => $durationInfo['clamped'] ? $durationInfo['requested'] : null,
                'sizeProblem' => MediaRecordingQuestion_SizeCheck::problem($media, $preset, $duration, MediaRecordingQuestion_SizeCheck::limits($this->configuration)),
            );
        }

        return $questions;
    }

    /**
     * LimeSurvey response IDs whose saved answers hold these recordings;
     * recordings without a saved answer have none.
     *
     * An active survey is read from its response table. A deactivated one
     * (authors often stop a survey before they download) is read from its
     * newest archive that knows any of the recordings. IDs of several tables
     * are never mixed: every activation counts its responses from 1 again.
     *
     * @return array<string,int> reference => response ID
     */
    private function responseIds($surveyId, array $recordings)
    {
        $survey = Survey::model()->findByPk((int) $surveyId);
        if ($survey === null || $recordings === array()) {
            return array();
        }
        $byQuestion = array();
        foreach ($recordings as $recording) {
            $byQuestion[(int) $recording['question_id']][] = (string) $recording['file_reference'];
        }
        $columns = $this->recordingColumns($surveyId, array_keys($byQuestion));
        $tables = $survey->active === 'Y' ? array($survey->responsesTableName) : MediaRecordingQuestion_ResponseArchives::tables($surveyId);
        foreach ($tables as $table) {
            $ids = $this->responseIdsInTable($table, $columns, $byQuestion);
            if ($ids !== array()) {
                return $ids;
            }
        }

        return array();
    }

    /**
     * @param string $table response table, or an archive with the same columns
     * @param array<int,string> $columns recordingColumns()
     * @param array<int,string[]> $byQuestion question ID => references (queried in chunks of 500)
     *
     * @return array<string,int> reference => response ID
     */
    private function responseIdsInTable($table, array $columns, array $byQuestion)
    {
        // Read afresh: LimeSurvey may cache the columns of an earlier activation.
        $schema = Yii::app()->db->schema->getTable($table, true);
        $ids = array();
        foreach ($columns as $questionId => $field) {
            if ($schema === null || !isset($schema->columns[$field])) {
                // A question added after activation has no column; its
                // recordings are listed without a response ID.
                continue;
            }
            foreach (array_chunk($byQuestion[$questionId], 500) as $chunk) {
                // select() quotes the column itself; the WHERE clause is built by Yii with parameters.
                $rows = Yii::app()->db->createCommand()
                    ->select(array('id', $field))
                    ->from($table)
                    ->where(array('in', $field, $chunk))
                    ->queryAll();
                foreach ($rows as $row) {
                    $ids[(string) $row[$field]] = (int) $row['id'];
                }
            }
        }

        return $ids;
    }

    /**
     * Response column of each question; question IDs from the service that are
     * not in this survey are left out.
     *
     * @return array<int,string> question ID => response column
     */
    private function recordingColumns($surveyId, array $questionIds)
    {
        if ($questionIds === array()) {
            return array();
        }
        $criteria = new CDbCriteria();
        $criteria->compare('sid', (int) $surveyId);
        $criteria->addInCondition('qid', array_map('intval', $questionIds));
        $columns = array();
        foreach (Question::model()->findAll($criteria) as $question) {
            $columns[(int) $question->qid] = $question->getBasicFieldName();
        }

        return $columns;
    }

    /** Admin client acting for the logged-in LimeSurvey user. */
    private function client()
    {
        return $this->configuration->adminClient((int) Yii::app()->user->getId());
    }

    private function assertAllowed($surveyId, $crud)
    {
        if (!self::can($surveyId, $crud)) {
            throw new CHttpException(403, $this->t('You do not have permission to access the recordings of this survey.'));
        }
    }

    private function actionUrl($method, array $params)
    {
        return Yii::app()->createUrl('admin/pluginhelper', array_merge(
            array('sa' => 'ajax', 'plugin' => self::PLUGIN, 'method' => $method),
            $params
        ));
    }

    private function questionParam()
    {
        $value = (string) Yii::app()->request->getParam('question', '');

        return preg_match('/\A[1-9][0-9]{0,9}\z/', $value) ? $value : '';
    }

    private function logFailure($action, $surveyId, MediaRecordingQuestion_RecordingsException $exception)
    {
        // The error code is the service's fixed code, never participant data.
        MediaRecordingQuestion_Diagnostic::warning(
            'recordings ' . $action . ' ' . preg_replace('/[^A-Z_]/', '', $exception->getErrorCode()),
            $exception,
            array('surveyId' => $surveyId)
        );
    }

    private function t($text)
    {
        return (string) call_user_func($this->translate, $text);
    }
}
