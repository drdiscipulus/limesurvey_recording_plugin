<?php

// SPDX-License-Identifier: GPL-3.0-only

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once __DIR__ . '/helpers/QuestionVariant.php';
require_once __DIR__ . '/helpers/Environment.php';
require_once __DIR__ . '/helpers/Signing.php';
require_once __DIR__ . '/helpers/ByteFormat.php';
require_once __DIR__ . '/helpers/QualityPresets.php';
require_once __DIR__ . '/helpers/RecordingAttributes.php';
require_once __DIR__ . '/services/Diagnostic.php';
require_once __DIR__ . '/services/AssetPublisher.php';
require_once __DIR__ . '/services/AssetRegistry.php';
require_once __DIR__ . '/services/SurveySession.php';
require_once __DIR__ . '/services/ResponseSubject.php';
require_once __DIR__ . '/services/QuestionContextResolver.php';
require_once __DIR__ . '/services/QuestionConfigBuilder.php';
require_once __DIR__ . '/services/SignedUploadGrant.php';
require_once __DIR__ . '/services/SignedFileReference.php';
require_once __DIR__ . '/services/UploadConfiguration.php';
require_once __DIR__ . '/services/PostedRecordingValidator.php';
require_once __DIR__ . '/services/TechnicalCheck.php';
require_once __DIR__ . '/services/AdminGrant.php';
require_once __DIR__ . '/services/RecordingsException.php';
require_once __DIR__ . '/services/CurlTransport.php';
require_once __DIR__ . '/services/RecordingsClient.php';
require_once __DIR__ . '/services/ServiceHealth.php';
require_once __DIR__ . '/services/RecordingsPage.php';
require_once __DIR__ . '/services/RecordingsQuery.php';
require_once __DIR__ . '/services/ResponseArchives.php';
require_once __DIR__ . '/services/StoredAnswers.php';
require_once __DIR__ . '/services/RecordingsController.php';
require_once __DIR__ . '/services/RecorderShell.php';
require_once __DIR__ . '/services/SizeCheck.php';
require_once __DIR__ . '/services/StorageGuard.php';
require_once __DIR__ . '/services/StorageIncident.php';
require_once __DIR__ . '/services/StorageIncidentMail.php';
require_once __DIR__ . '/services/ParticipantAdmission.php';
require_once __DIR__ . '/services/QuestionEditorNotices.php';
require_once __DIR__ . '/services/OrphanCleanup.php';
require_once __DIR__ . '/services/Retention.php';
require_once __DIR__ . '/services/QuestionThemeInstaller.php';

/**
 * LimeSurvey 7 plugin for audio and video recording questions.
 *
 * Adapts LimeSurvey events to the services; the services own the domain
 * logic. Respondents record in the browser and upload to the separate upload
 * service; LimeSurvey stores only the returned signed file reference.
 * Researchers list and download recordings on the survey's Recordings page,
 * authorised by LimeSurvey's own survey permissions.
 */
class MediaRecordingQuestion extends PluginBase
{
    protected static $name = 'MediaRecordingQuestion';
    protected static $description = 'Reusable audio and video recording question support for LimeSurvey 7.';
    protected $storage = 'DbStorage';

    public const CONTROLLER_QUESTION_ADMINISTRATION = 'questionAdministration';
    public const CONTROLLER_SURVEY = 'survey';
    public const CONTROLLER_RESPONSES = 'responses';
    /** LimeSurvey's controller for files uploaded on survey pages. */
    public const CONTROLLER_UPLOADER = 'uploader';
    public const ACTION_SURVEY_INDEX = 'index';

    /**
     * The only methods LimeSurvey's plugin helper may call (admin login
     * required by LimeSurvey; survey permissions checked by each method).
     *
     * @var string[]
     */
    public $allowedPublicMethods = array('recordingsPage', 'recordingsDownload', 'recordingsArchive', 'recordingsDelete');

    /** @var MediaRecordingQuestion_AssetRegistry|null */
    private $assetRegistry;

    /** @var MediaRecordingQuestion_QuestionContextResolver|null */
    private $contextResolver;

    /** @var MediaRecordingQuestion_UploadConfiguration|null */
    private $uploadConfiguration;

    /** @var MediaRecordingQuestion_TechnicalCheck|null */
    private $technicalCheck;

    public function init()
    {
        $this->subscribe('beforeSurveyPage');
        $this->subscribe('beforeQuestionRender');
        $this->subscribe('beforeControllerAction');
        $this->subscribe('beforeToolsMenuRender');
        $this->subscribe('newQuestionAttributes');
        $this->subscribe('afterSurveyComplete');
        $this->subscribe('beforeActivate');
    }

    /** Install the question types "Audio recording" / "Video recording" on activation. */
    public function beforeActivate()
    {
        $this->installQuestionThemes();
    }

    /**
     * Copy and register the plugin's question themes when they are missing
     * or outdated. Problems are logged: the Short free text way keeps working.
     */
    protected function installQuestionThemes()
    {
        try {
            $problems = MediaRecordingQuestion_QuestionThemeInstaller::forLimeSurvey(__DIR__)->ensureInstalled();
        } catch (Throwable $error) {
            $problems = array($error->getMessage());
        }
        foreach ($problems as $problem) {
            Yii::log('MediaRecordingQuestion: question theme not installed (' . $problem . ')', 'warning', 'plugin.MediaRecordingQuestion');
        }
    }

    /**
     * The recording settings as Short free text attributes, shown by
     * LimeSurvey's classic and new editor ("Record the answer" first).
     */
    public function newQuestionAttributes()
    {
        $translate = function ($text) {
            return $this->gT($text, 'unescaped');
        };
        // Authors see the retention period next to "Record the answer"; survey pages never ask for it.
        $controller = Yii::app()->getController();
        $notice = '';
        $caption = '';
        if ($controller === null || !in_array($controller->getId(), array(self::CONTROLLER_SURVEY, self::CONTROLLER_UPLOADER), true)) {
            $days = MediaRecordingQuestion_Retention::days($this->getUploadConfiguration());
            $notice = MediaRecordingQuestion_Retention::notice($days, $translate);
            $caption = MediaRecordingQuestion_Retention::caption($days, $translate);
        }
        $this->getEvent()->append('questionAttributes', MediaRecordingQuestion_RecordingAttributes::forLimeSurvey($translate, $notice, $caption));
    }

    /**
     * A response was submitted: the recordings its answers name are final, so
     * the takes they replaced (discarded re-recordings) are deleted now. A
     * failure only logs; `mediarecording orphans` removes leftovers later.
     */
    public function afterSurveyComplete()
    {
        $event = $this->getEvent();
        $surveyId = (int) $event->get('surveyId');
        $responseId = (int) $event->get('responseId');
        $survey = $surveyId > 0 && $responseId > 0 ? Survey::model()->findByPk($surveyId) : null;
        if ($survey === null || $survey->active !== 'Y') {
            return;
        }
        $columns = array();
        foreach (Question::model()->findAllByAttributes(array('sid' => $surveyId, 'parent_qid' => 0)) as $question) {
            if ($this->getContextResolver()->resolveVariantFromQuestionModel($question) !== null) {
                $columns[] = $question->getBasicFieldName();
            }
        }
        if ($columns === array()) {
            return;
        }
        try {
            $row = Yii::app()->db->createCommand()->select($columns)->from($survey->responsesTableName)
                ->where('id = :id AND submitdate IS NOT NULL', array(':id' => $responseId))->queryRow();
        } catch (Exception $exception) {
            MediaRecordingQuestion_Diagnostic::warning('discard replaced takes', $exception, array('surveyId' => $surveyId));

            return;
        }
        // User 0: no LimeSurvey user is logged in when a respondent submits, so
        // the audit log shows this clean-up as done by user 0 (the plugin).
        $client = $this->getUploadConfiguration()->adminClient(0);
        $answers = MediaRecordingQuestion_StoredAnswers::forLimeSurvey();
        foreach (is_array($row) ? $row : array() as $value) {
            try {
                $reference = $answers->reference($value);
                if ($reference !== null) {
                    $client->discardReplaced($surveyId, $reference);
                }
            } catch (UnexpectedValueException $exception) {
                MediaRecordingQuestion_Diagnostic::warning('discard replaced takes', $exception, array('surveyId' => $surveyId));
            } catch (MediaRecordingQuestion_RecordingsException $exception) {
                MediaRecordingQuestion_Diagnostic::warning('discard replaced takes ' . preg_replace('/[^A-Z_]/', '', $exception->getErrorCode()), $exception, array('surveyId' => $surveyId));
                if ($exception->getStatus() === 0) {
                    // No answer at all: the respondent does not wait again for each further recording.
                    break;
                }
            }
        }
    }

    /** Add "Recordings" to the survey's Tools menu for users who may read responses. */
    public function beforeToolsMenuRender()
    {
        $event = $this->getEvent();
        $surveyId = (int) $event->get('surveyId');
        if (!MediaRecordingQuestion_RecordingsController::can($surveyId, 'read')) {
            return;
        }
        $event->append('menuItems', array(new \LimeSurvey\Menu\MenuItem(array(
            'label' => $this->gT('Recordings'),
            'iconClass' => 'ri-mic-line',
            'href' => $this->getRecordingsController()->pageUrl($surveyId),
            'id' => 'mrq-recordings-menu',
        ))));
    }

    /** Plugin helper side body: the Recordings page of one survey. */
    public function recordingsPage($surveyId)
    {
        if (MediaRecordingQuestion_RecordingsController::can((int) $surveyId, 'read')) {
            $this->storageIncidentMail()->observe(MediaRecordingQuestion_StorageGuard::status($this->getUploadConfiguration()), (int) $surveyId);
        }

        $this->getAssetRegistry()->registerRecordingsPageAssets();

        return $this->getRecordingsController()->page($surveyId);
    }

    public function recordingsDownload()
    {
        $this->getRecordingsController()->download();
    }

    public function recordingsArchive()
    {
        $this->getRecordingsController()->archive();
    }

    public function recordingsDelete()
    {
        $this->getRecordingsController()->delete();
    }

    /**
     * Register assets and the configuration of every recording question in
     * the survey. Kept besides beforeQuestionRender because LimeSurvey's render
     * paths differ in hook timing; the browser ignores questions it does not
     * render.
     */
    public function beforeSurveyPage()
    {
        $surveyId = (int) $this->getEvent()->get('surveyId');
        if ($surveyId <= 0) {
            return;
        }
        $this->participantAdmission()->refuseNewParticipantWhilePaused($surveyId);

        // The submitted page is not stored yet; never discard a pending screen-out here.
        $this->getTechnicalCheck()->completePendingScreenOut($surveyId, $this->getContextResolver(), false);
        foreach ($this->getContextResolver()->loadRecordingQuestionContextsForSurvey($surveyId) as $context) {
            $this->registerQuestion($context);
        }
    }

    /** Register assets and configuration of one rendered recording question. */
    public function beforeQuestionRender()
    {
        $event = $this->getEvent();
        // LimeSurvey has stored the previous page (including a TECHFAIL answer)
        // by now, so the response subject and pending screen-outs are re-read here.
        $this->getContextResolver()->resetSubjectCache();
        $this->getTechnicalCheck()->completePendingScreenOut((int) $event->get('surveyId'), $this->getContextResolver(), true);

        $context = $this->getContextResolver()->resolveQuestionContext($event);
        if ($context === null) {
            return;
        }

        $event->set('class', trim($event->get('class') . ' media-recording-question media-recording-question--' . $context['variant']));
        // The recorder replaces the text input; its hidden input keeps the answer field name.
        $event->set('answers', MediaRecordingQuestion_RecorderShell::render(array(
            'variant' => $context['variant'],
            'questionId' => $context['questionId'],
            'surveyId' => $context['surveyId'],
            'questionCode' => $context['questionCode'],
            'value' => (string) $context['previousFileReference'],
            'required' => $context['required'],
            'fieldName' => $context['fieldName'],
        )));
        $this->registerQuestion($context);
    }

    /**
     * Validate posted recording answers before LimeSurvey consumes the POST,
     * and enhance the question editor.
     *
     * Invalid references are cleared rather than short-circuiting the request,
     * so LimeSurvey applies its native mandatory-question handling.
     */
    public function beforeControllerAction()
    {
        $event = $this->getEvent();
        $controller = (string) $event->get('controller');

        if ($controller === self::CONTROLLER_QUESTION_ADMINISTRATION) {
            $this->installQuestionThemes();
            $this->getAssetRegistry()->registerAdminAssets();
            $this->questionEditorNotices()->showConfigurationProblems();
            $this->questionEditorNotices()->showQuestionNotices();

            return;
        }

        if ($controller === self::CONTROLLER_RESPONSES && (string) $event->get('action') === 'browse') {
            $this->addRecordingsLinkToResponses();

            return;
        }

        if ($controller === self::CONTROLLER_SURVEY
            && (string) $event->get('action') === self::ACTION_SURVEY_INDEX
            && Yii::app()->getRequest()->getIsPostRequest()) {
            $this->validatePostedRecordingReferences();
        }
    }

    /**
     * LimeSurvey 7.12's survey side menu is a fixed list and the Tools menu
     * only appears on settings pages, so researchers who may only read
     * responses would not find the Recordings page. Their entry point is a
     * link at the top of the Responses page.
     */
    protected function addRecordingsLinkToResponses()
    {
        $surveyId = (int) Yii::app()->getRequest()->getParam('surveyId', Yii::app()->getRequest()->getParam('surveyid'));
        if (!MediaRecordingQuestion_RecordingsController::can($surveyId, 'read')) {
            return;
        }
        $this->getAssetRegistry()->registerRecordingsLink(array(
            'href' => $this->getRecordingsController()->pageUrl($surveyId),
            'label' => $this->gT('Recordings', 'unescaped'),
            'text' => $this->gT('Audio and video recordings of this survey', 'unescaped'),
        ));
    }

    /** Push one question's configuration to the browser bootstrap. */
    protected function registerQuestion(array $context)
    {
        $uploadConfiguration = $this->getUploadConfiguration();
        $upload = $uploadConfiguration->frontendSettings();
        $upload['authToken'] = $uploadConfiguration->createGrant($context);
        $limits = MediaRecordingQuestion_SizeCheck::limits($uploadConfiguration);
        $media = $context['variant'] === MediaRecordingQuestion_QuestionVariant::VIDEO ? 'video' : 'audio';
        if (is_array($limits) && !empty($limits[$media])) {
            $upload['maxBytes'] = (int) $limits[$media];
        }
        $config = (new MediaRecordingQuestion_QuestionConfigBuilder())->build(
            $context,
            $this->getContextResolver()->loadQuestionAttributes($context['questionId']),
            $upload
        );

        $this->getAssetRegistry()->registerFrontendAssets();
        $json = CJSON::encode($config);
        // The bootstrap script may not have run yet; it drains the queue on load.
        $script = <<<JS
if (window.MediaRecordingQuestion && typeof window.MediaRecordingQuestion.bootstrapQuestion === 'function') {
    window.MediaRecordingQuestion.bootstrapQuestion({$json});
} else {
    window.MediaRecordingQuestionBootstrap = window.MediaRecordingQuestionBootstrap || [];
    window.MediaRecordingQuestionBootstrap.push({$json});
}
JS;
        Yii::app()->getClientScript()->registerScript(
            'mediaRecordingQuestionBootstrap' . (int) $config['questionId'],
            $script,
            CClientScript::POS_END
        );
    }

    /** Apply canonical answer values before native mandatory validation. */
    protected function validatePostedRecordingReferences()
    {
        $validator = new MediaRecordingQuestion_PostedRecordingValidator($this->getContextResolver());
        $result = $validator->validate($_POST, $this->getUploadConfiguration()->signingSecret());
        foreach ($result['values'] as $field => $value) {
            $_POST[$field] = $value;
        }
        if ($result['screenOutQuestionId'] > 0) {
            $surveyId = $this->getContextResolver()->session()->postedSurveyId($_POST);
            $this->getTechnicalCheck()->markPending($surveyId, $result['screenOutQuestionId']);
        }
    }

    /** @return MediaRecordingQuestion_ParticipantAdmission */
    protected function participantAdmission()
    {
        return new MediaRecordingQuestion_ParticipantAdmission(
            $this->getUploadConfiguration(),
            $this->getContextResolver(),
            array($this, 'translateText'),
            function ($status, $surveyId) {
                $this->storageIncidentMail()->observe($status, $surveyId);
            }
        );
    }

    /** @return MediaRecordingQuestion_StorageIncidentMail */
    protected function storageIncidentMail()
    {
        return new MediaRecordingQuestion_StorageIncidentMail(
            function () {
                return $this->get('storageIncident', null, null, null);
            },
            function ($value) {
                $this->set('storageIncident', $value);
            },
            array($this, 'translateText')
        );
    }

    /** @return MediaRecordingQuestion_QuestionEditorNotices */
    protected function questionEditorNotices()
    {
        return new MediaRecordingQuestion_QuestionEditorNotices($this->getUploadConfiguration(), $this->getContextResolver(), array($this, 'translateText'));
    }

    /**
     * PluginBase::gT() for the service classes (gT itself is protected).
     *
     * @param string $text
     * @param string $escapeMode html, unescaped or js
     *
     * @return string
     */
    public function translateText($text, $escapeMode = 'html')
    {
        return $this->gT($text, $escapeMode);
    }

    /** @return MediaRecordingQuestion_AssetRegistry */
    protected function getAssetRegistry()
    {
        if ($this->assetRegistry === null) {
            $this->assetRegistry = new MediaRecordingQuestion_AssetRegistry(__DIR__);
        }

        return $this->assetRegistry;
    }

    /** @return MediaRecordingQuestion_QuestionContextResolver */
    protected function getContextResolver()
    {
        if ($this->contextResolver === null) {
            $uploadConfiguration = $this->getUploadConfiguration();
            $this->contextResolver = new MediaRecordingQuestion_QuestionContextResolver(function () use ($uploadConfiguration) {
                return $uploadConfiguration->signingSecret();
            });
        }

        return $this->contextResolver;
    }

    /** @return MediaRecordingQuestion_UploadConfiguration */
    protected function getUploadConfiguration()
    {
        if ($this->uploadConfiguration === null) {
            $this->uploadConfiguration = new MediaRecordingQuestion_UploadConfiguration();
        }

        return $this->uploadConfiguration;
    }

    /** @return MediaRecordingQuestion_RecordingsController */
    protected function getRecordingsController()
    {
        return new MediaRecordingQuestion_RecordingsController($this->getUploadConfiguration(), function ($text) {
            return $this->gT($text, 'unescaped');
        });
    }

    /** @return MediaRecordingQuestion_TechnicalCheck */
    protected function getTechnicalCheck()
    {
        if ($this->technicalCheck === null) {
            $this->technicalCheck = new MediaRecordingQuestion_TechnicalCheck();
        }

        return $this->technicalCheck;
    }
}
