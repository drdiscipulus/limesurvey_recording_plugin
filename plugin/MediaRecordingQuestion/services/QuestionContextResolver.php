<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Builds the context of a recording question from LimeSurvey's question
 * models and the trusted survey session.
 *
 * Context contract (all fields present):
 * @phpstan-type QuestionContext array{questionId:int, surveyId:int, groupId:int,
 *   questionCode:string, variant:string, quality:string, fieldName:string,
 *   required:bool, questionLanguage:string, responseSubject:string,
 *   previousFileReference:string}
 *
 * quality is the preset name (QualityPresets), fieldName LimeSurvey's
 * response column (SGQA) that stores the file reference.
 *
 * The response subject is cached only until resetSubjectCache(), called
 * before each question render because LimeSurvey may consume the preceding
 * POST (and assign the response ID) after beforeSurveyPage.
 */
class MediaRecordingQuestion_QuestionContextResolver
{
    public const SUPPORTED_LANGUAGES = array('en', 'de');

    /** @var callable():string|null Reads the upload signing secret; null when only questions are looked up. */
    private $signingSecret;

    /** @var MediaRecordingQuestion_SurveySession */
    private $session;

    /** @var array<int,string> survey ID => response subject */
    private $subjects = array();

    /**
     * @param callable():string|null $signingSecret needed for question contexts
     *                                              (response subject); lookups of
     *                                              variants and attributes work without
     */
    public function __construct(?callable $signingSecret = null, ?MediaRecordingQuestion_SurveySession $session = null)
    {
        $this->signingSecret = $signingSecret;
        $this->session = $session ?: new MediaRecordingQuestion_SurveySession();
    }

    /** @return MediaRecordingQuestion_SurveySession */
    public function session()
    {
        return $this->session;
    }

    public function resetSubjectCache()
    {
        $this->subjects = array();
    }

    /**
     * Context of the question rendered by a beforeQuestionRender event, or
     * null when it is not a recording question.
     *
     * @return array|null
     */
    public function resolveQuestionContext(PluginEvent $event)
    {
        $question = $this->loadQuestionModel((int) $event->get('qid'));

        return $question ? $this->buildContext($question) : null;
    }

    /**
     * Contexts of all recording questions in a survey. Registered at page
     * level as well because LimeSurvey's render paths differ in hook timing.
     *
     * @param int $surveyId
     *
     * @return array[]
     */
    public function loadRecordingQuestionContextsForSurvey($surveyId)
    {
        if ($surveyId <= 0 || !class_exists('Question')) {
            return array();
        }

        $contexts = array();
        foreach ((array) Question::model()->findAllByAttributes(array('sid' => (int) $surveyId)) as $question) {
            $context = (int) $question->parent_qid === 0 ? $this->buildContext($question) : null;
            if ($context !== null) {
                $contexts[] = $context;
            }
        }

        return $contexts;
    }

    /** @return array|null */
    private function buildContext($question)
    {
        $variant = $this->resolveVariantFromQuestionModel($question);
        if (!MediaRecordingQuestion_QuestionVariant::isSupported($variant)) {
            return null;
        }

        $surveyId = (int) $question->sid;
        $groupId = (int) $question->gid;
        $questionId = (int) $question->qid;

        return array(
            'questionId' => $questionId,
            'surveyId' => $surveyId,
            'groupId' => $groupId,
            'questionCode' => isset($question->title) ? trim((string) $question->title) : '',
            'variant' => $variant,
            'quality' => MediaRecordingQuestion_QualityPresets::ofQuestion($this->loadQuestionAttributes($questionId)),
            'fieldName' => method_exists($question, 'getBasicFieldName') ? $question->getBasicFieldName() : 'Q' . $questionId,
            'required' => isset($question->mandatory) && in_array($question->mandatory, array('Y', 'y', 1, '1', true, 'true'), true),
            'questionLanguage' => $this->resolveQuestionLanguage($surveyId),
            'responseSubject' => $this->responseSubject($surveyId),
            'previousFileReference' => $this->session->storedRecordingReference($surveyId, $groupId, $questionId),
        );
    }

    /**
     * @param int $questionId
     *
     * @return Question|null
     */
    public function loadQuestionModel($questionId)
    {
        if ($questionId <= 0 || !class_exists('Question')) {
            return null;
        }

        return Question::model()->findByPk($questionId);
    }

    /**
     * The recording variant of a question: fixed by the question type "Audio
     * recording" / "Video recording", or set by the plugin attribute "Record
     * the answer" on a Short free text question, otherwise null.
     *
     * @param Question|null $question
     *
     * @return string|null
     */
    public function resolveVariantFromQuestionModel($question)
    {
        if (!$question) {
            return null;
        }
        $themeName = isset($question->question_theme_name) ? $question->question_theme_name : '';
        // The question type "Audio/Video recording" decides without a query.
        $fromTheme = MediaRecordingQuestion_QuestionVariant::fromTheme($question->type ?? '', $themeName);
        if ($fromTheme !== null) {
            return $fromTheme;
        }
        // Only Short free text questions can carry the attribute; skip the query for the rest.
        if ((string) ($question->type ?? '') !== 'S' || !class_exists('QuestionAttribute')) {
            return null;
        }
        $marker = QuestionAttribute::model()->findByAttributes(array(
            'qid' => (int) $question->qid,
            'attribute' => MediaRecordingQuestion_QuestionVariant::MARKER_ATTRIBUTE,
        ));

        return MediaRecordingQuestion_QuestionVariant::fromMarker(
            $question->type,
            $themeName,
            $marker !== null ? $marker->value : ''
        );
    }

    /**
     * @param int $questionId
     *
     * @return array
     */
    public function loadQuestionAttributes($questionId)
    {
        if ($questionId <= 0 || !class_exists('QuestionAttribute')) {
            return array();
        }

        return (array) QuestionAttribute::model()->getQuestionAttributes($questionId);
    }

    /**
     * Respondent-facing recorder language: the active survey language, else
     * the survey's base language, limited to the supported translations.
     *
     * @param int $surveyId
     *
     * @return string
     */
    public function resolveQuestionLanguage($surveyId = 0)
    {
        $language = '';
        try {
            $language = class_exists('Yii') ? (string) Yii::app()->getLanguage() : '';
        } catch (Exception $exception) {
            MediaRecordingQuestion_Diagnostic::warning('resolve_language', $exception);
        }

        if (trim($language) === '' && $surveyId > 0 && class_exists('Survey')) {
            $survey = Survey::model()->findByPk((int) $surveyId);
            $language = $survey && isset($survey->language) ? (string) $survey->language : '';
        }

        return $this->normalizeQuestionLanguage($language);
    }

    /**
     * @param string $language
     *
     * @return string Supported base language; English otherwise
     */
    public function normalizeQuestionLanguage($language)
    {
        $parts = preg_split('/[-_]/', strtolower(trim((string) $language)));
        $base = is_array($parts) ? $parts[0] : '';

        return in_array($base, self::SUPPORTED_LANGUAGES, true) ? $base : 'en';
    }

    /**
     * The opaque response subject of the active survey session, stored in the
     * session so it stays the same for the whole session (see ResponseSubject).
     *
     * @param int $surveyId
     *
     * @return string '' when the signing secret is unusable
     */
    public function responseSubject($surveyId)
    {
        $surveyId = (int) $surveyId;
        if (isset($this->subjects[$surveyId])) {
            return $this->subjects[$surveyId];
        }

        if ($this->signingSecret === null) {
            throw new LogicException('A response subject needs the signing secret.');
        }
        $existing = $this->session->subject($surveyId);
        $subject = MediaRecordingQuestion_ResponseSubject::resolve(
            call_user_func($this->signingSecret),
            $surveyId,
            $this->session->responseId($surveyId),
            $existing
        );
        if ($subject !== '' && $subject !== $existing && class_exists('Yii')) {
            $this->session->storeSubject($surveyId, $subject);
        }

        return $this->subjects[$surveyId] = $subject;
    }
}
