<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Disk protection at survey entry. While the upload service reports paused
 * or full storage, a new participant of an active survey with recording
 * questions gets LimeSurvey's own exit page ("temporarily unavailable")
 * before the first question; the survey itself is not changed. Participants
 * who are already inside continue (running session, response ID, an access
 * code with an unfinished response, or loading a saved response).
 *
 * Called from the plugin's beforeSurveyPage event, which LimeSurvey fires
 * before its own entry checks, so renderExitMessage() works without a core
 * patch.
 */
class MediaRecordingQuestion_ParticipantAdmission
{
    /** @var MediaRecordingQuestion_UploadConfiguration */
    private $configuration;

    /** @var MediaRecordingQuestion_QuestionContextResolver */
    private $resolver;

    /** @var callable(string $text, string $escapeMode):string PluginBase::gT() */
    private $translate;

    /** @var callable(array|null $status, int $surveyId):void reports every status read */
    private $onStorageStatus;

    public function __construct(
        MediaRecordingQuestion_UploadConfiguration $configuration,
        MediaRecordingQuestion_QuestionContextResolver $resolver,
        callable $translate,
        callable $onStorageStatus
    ) {
        $this->configuration = $configuration;
        $this->resolver = $resolver;
        $this->translate = $translate;
        $this->onStorageStatus = $onStorageStatus;
    }

    /**
     * Disk protection: while the upload service reports paused or full
     * storage, a new participant of a survey with recording questions gets
     * LimeSurvey's own exit page ("temporarily unavailable") before the first
     * question. Participants with a running session, a response ID, a token
     * with an unfinished response, or loading a saved response continue.
     * Cheap checks run first; the service is asked at most every 30 seconds.
     */
    public function refuseNewParticipantWhilePaused($surveyId)
    {
        $app = Yii::app();
        $controller = $app->getController();
        if ($controller === null || $controller->getId() !== 'survey' || !method_exists($controller, 'renderExitMessage')) {
            return; // e.g. the file uploader, which fires the same event mid-survey
        }
        $survey = Survey::model()->findByPk($surveyId);
        if ($survey === null) {
            return;
        }
        $request = $app->getRequest();
        $session = $this->surveySessionFacts($surveyId);
        $facts = array(
            'storagePaused' => true,
            'surveyActive' => $survey->active === 'Y',
            'preview' => in_array((string) $request->getParam('action'), array('previewgroup', 'previewquestion'), true),
            // A POST continues a running session or submits the "load saved response" form;
            // anything else (a crafted POST without session) is treated like a new entry.
            'isPost' => $request->getIsPostRequest()
                && ($session['step'] || $session['responseId'] || (string) $request->getPost('loadname', '') !== ''),
            'hasSessionStep' => $session['step'],
            'hasResponseId' => $session['responseId'],
            // The "load saved response" form itself (it shows no question), or a valid saved-response ID.
            'resuming' => (string) $request->getParam('loadall') === 'reload'
                || $this->isSavedResponse($surveyId, (string) $request->getParam('scid', '')),
            'tokenHasOpenResponse' => false,
            'hasRecordingQuestion' => true,
        );
        if (!MediaRecordingQuestion_StorageGuard::blocksEntry($facts)) {
            return;
        }
        $facts['hasRecordingQuestion'] = $this->surveyHasRecordingQuestion($surveyId);
        if (!MediaRecordingQuestion_StorageGuard::blocksEntry($facts)) {
            return;
        }
        $status = MediaRecordingQuestion_StorageGuard::status($this->configuration);
        call_user_func($this->onStorageStatus, $status, $surveyId);
        $facts['storagePaused'] = MediaRecordingQuestion_StorageGuard::isPaused($status);
        if (!MediaRecordingQuestion_StorageGuard::blocksEntry($facts)) {
            return;
        }
        $facts['tokenHasOpenResponse'] = $this->tokenHasOpenResponse($survey, (string) $request->getParam('token', ''));
        if (!MediaRecordingQuestion_StorageGuard::blocksEntry($facts)) {
            return;
        }

        $denied = new PluginEvent('onSurveyDenied');
        $denied->set('surveyId', $surveyId);
        $denied->set('reason', 'mediaRecordingStoragePaused');
        $app->getPluginManager()->dispatchEvent($denied);
        $controller->renderExitMessage(
            $surveyId,
            'survey-notstart',
            array(
                $this->html('This survey is temporarily unavailable.'),
                $this->html('Please try again later. Nothing has been recorded or saved. If you were invited through a recruitment platform, you can return the study there or contact the study team.'),
            ),
            null,
            array($this->html('Temporarily unavailable'))
        );
    }

    private function isSavedResponse($surveyId, $savedId)
    {
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/', $savedId)) {
            return false;
        }
        try {
            return (int) Yii::app()->db->createCommand()->select('COUNT(*)')->from('{{saved_control}}')
                ->where('scid = :scid AND sid = :sid', array(':scid' => (int) $savedId, ':sid' => (int) $surveyId))
                ->queryScalar() > 0;
        } catch (Exception $exception) {
            return false;
        }
    }

    /** @return array{step:bool, responseId:bool} */
    private function surveySessionFacts($surveyId)
    {
        $class = 'LimeSurvey\Models\Services\SurveySessionState';
        if (class_exists($class)) {
            $state = $class::forSurvey((int) $surveyId);

            return array('step' => $state->getStep() !== null, 'responseId' => $state->getResponseId() !== null);
        }
        // Earlier LimeSurvey versions keep the survey session under "survey_<sid>" (7.12: "responses_<sid>").
        foreach (array('responses_', 'survey_') as $prefix) {
            $session = $_SESSION[$prefix . (int) $surveyId] ?? null;
            if (is_array($session) && (isset($session['step']) || !empty($session['srid']))) {
                return array('step' => isset($session['step']), 'responseId' => !empty($session['srid']));
            }
        }

        return array('step' => false, 'responseId' => false);
    }

    private function surveyHasRecordingQuestion($surveyId)
    {
        foreach (Question::model()->findAllByAttributes(array('sid' => (int) $surveyId, 'parent_qid' => 0)) as $question) {
            if ($this->resolver->resolveVariantFromQuestionModel($question) !== null) {
                return true;
            }
        }

        return false;
    }

    /** A participant who returns with their access code to an unfinished response may finish. */
    private function tokenHasOpenResponse($survey, $token)
    {
        if ($token === '' || $survey->anonymized === 'Y' || !$survey->hasTokensTable) {
            return false;
        }
        try {
            return (int) Yii::app()->db->createCommand()
                ->select('COUNT(*)')
                ->from($survey->responsesTableName)
                ->where('token = :token AND submitdate IS NULL', array(':token' => $token))
                ->queryScalar() > 0;
        } catch (Exception $exception) {
            return false;
        }
    }

    /** Translated text escaped for HTML (LimeSurvey's exit page). */
    private function html($text)
    {
        return (string) call_user_func($this->translate, $text, 'html');
    }
}
