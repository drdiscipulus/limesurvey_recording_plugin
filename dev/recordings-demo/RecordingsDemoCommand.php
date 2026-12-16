<?php

// SPDX-License-Identifier: GPL-3.0-only

require_once dirname(__DIR__, 2) . '/tests/support/LimeSurveyFixtures.php';

/**
 * Fixtures of the local Recordings page demo (dev/recordings-demo); run
 * through LimeSurvey's console by seed.cjs. Refuses to run anywhere else.
 *
 * Every action can run again: existing surveys and users are kept.
 */
class RecordingsDemoCommand extends CConsoleCommand
{
    use LimeSurveyFixtures;

    public const SURVEY_ID = 800001;
    public const ATTRIBUTE_SURVEY_ID = 800003;
    public const PRESETS_SURVEY_ID = 800004;
    public const TYPES_SURVEY_ID = 800005;

    /** Page names of the demo surveys, in English and German. */
    public const PAGE_NAMES = array('en' => 'Page %d', 'de' => 'Seite %d');

    public function init()
    {
        parent::init();
        if (getenv('MRQ_RECORDINGS_DEMO') !== '1' || getenv('PUBLIC_URL') !== 'http://localhost:8180') {
            throw new RuntimeException('Only for the local Recordings page demo stack.');
        }
        $this->bootLimeSurvey();
    }

    /** Install and activate the plugin. */
    public function actionInstall()
    {
        $this->installAndActivatePlugin();
        echo "plugin active\n";
    }

    /** Example survey: two audio recording questions; activated. */
    public function actionSurvey()
    {
        $sid = self::SURVEY_ID;
        if (!Survey::model()->findByPk($sid)) {
            $this->createSurvey(
                $sid,
                array('en' => 'Recordings demo: interview answers', 'de' => 'Aufnahmen-Demo: Interview-Antworten'),
                array('anonymized' => 'N')
            );
            $questions = array(
                array('AUDIO1', 'audio', 'Please describe your typical working day.', 'Bitte beschreiben Sie Ihren typischen Arbeitstag.'),
                array('AUDIO2', 'audio', 'What would you change about it?', 'Was würden Sie daran ändern?'),
            );
            foreach ($questions as $order => list($code, $recording, $english, $german)) {
                $group = $this->addGroup($sid, $order, self::pageNames($order));
                $this->addQuestion($sid, $group->gid, $code, array('en' => $english, 'de' => $german), array('mrq_recording' => $recording));
            }
            $this->activateSurvey($sid);
        }
        echo json_encode(array('sid' => $sid, 'questions' => $this->questionFields($sid))) . "\n";
    }

    /**
     * Attribute-mode examples: core Short text questions with "Record the
     * answer" set, editable in LimeSurvey's new editor. 800003: one audio and
     * one video question; 800004: one question per quality preset.
     */
    public function actionAttributeSurvey($sid = self::ATTRIBUTE_SURVEY_ID)
    {
        $sid = (int) $sid;
        $presets = $sid === self::PRESETS_SURVEY_ID;
        if (!Survey::model()->findByPk($sid)) {
            $titles = $presets
                ? array('en' => 'Recordings demo: quality presets', 'de' => 'Aufnahmen-Demo: Qualitätsstufen')
                : array('en' => 'Recordings demo: new editor (Record the answer)', 'de' => 'Aufnahmen-Demo: neuer Editor (Antwort aufnehmen)');
            $this->createSurvey($sid, $titles, array('anonymized' => 'N', 'template' => 'fruity_twentythree'));
            // code, recording marker, English text, German text, quality preset
            $questions = $presets ? array(
                array('AUDIOSTD', 'audio', 'Audio, quality Standard (transcription): tell us about your day.', 'Audio, Qualität Standard (Transkription): Erzählen Sie von Ihrem Tag.', 'standard'),
                array('AUDIOHIGH', 'audio', 'Audio, quality High (voice analysis, no browser processing): read a short sentence aloud.', 'Audio, Qualität Hoch (Stimmanalyse, ohne Browser-Verarbeitung): Lesen Sie einen kurzen Satz vor.', 'high'),
                array('VIDEOSTD', 'video', 'Video, quality Standard: say hello to the camera.', 'Video, Qualität Standard: Sagen Sie Hallo in die Kamera.', 'standard'),
                array('VIDEOHIGH', 'video', 'Video, quality High (facial expressions, 720p): smile, then look surprised.', 'Video, Qualität Hoch (Mimik, 720p): Lächeln Sie, dann schauen Sie überrascht.', 'high'),
            ) : array(
                array('VOICE', 'audio', 'Please introduce yourself in a few sentences.', 'Bitte stellen Sie sich in ein paar Sätzen vor.', ''),
                array('CAMERA', 'video', 'Please say hello to the camera.', 'Bitte sagen Sie kurz Hallo in die Kamera.', ''),
            );
            foreach ($questions as $order => list($code, $marker, $english, $german, $quality)) {
                $group = $this->addGroup($sid, $order, self::pageNames($order));
                $this->addQuestion($sid, $group->gid, $code, array('en' => $english, 'de' => $german), array(
                    'mrq_recording' => $marker,
                    'mrq_quality' => $quality,
                    // Short limit on the preset survey, so trying all four stays quick.
                    'mrq_max_duration_seconds' => $quality !== '' ? '60' : '',
                ));
            }
            $this->activateSurvey($sid);
            // The demo reader may read this survey's responses too.
            $reader = User::model()->findByAttributes(array('users_name' => 'reader'));
            if ($reader) {
                $this->grantSurveyPermissions((int) $reader->uid, $sid, array('survey' => array(1, 0), 'responses' => array(1, 0)));
            }
        }
        echo json_encode(array('sid' => $sid, 'questions' => $this->questionFields($sid))) . PHP_EOL;
    }

    /**
     * "Recording demo" (800005): the classic editor's question types Audio
     * recording and Video recording, and a Short text question with "Record
     * the answer" = video (the new editor's way); activated.
     */
    public function actionTypesSurvey()
    {
        $sid = self::TYPES_SURVEY_ID;
        require_once '/var/www/html/upload/plugins/MediaRecordingQuestion/MediaRecordingQuestion.php';
        $problems = MediaRecordingQuestion_QuestionThemeInstaller::forLimeSurvey('/var/www/html/upload/plugins/MediaRecordingQuestion')->ensureInstalled();
        if ($problems !== array()) {
            throw new RuntimeException('Question types not installed: ' . implode('; ', $problems));
        }
        if (!Survey::model()->findByPk($sid)) {
            $this->createSurvey($sid, array('en' => 'Recording demo', 'de' => 'Aufnahme-Demo'), array('anonymized' => 'N'));
            // code, question theme, "Record the answer", English text, German text
            $questions = array(
                array('TYPEAUDIO', 'mediarecording_audio', '', 'Question type Audio recording: tell us about your day.', 'Fragetyp Audio recording: Erzählen Sie von Ihrem Tag.'),
                array('TYPEVIDEO', 'mediarecording_video', '', 'Question type Video recording: say hello to the camera.', 'Fragetyp Video recording: Sagen Sie Hallo in die Kamera.'),
                array('SHORTVIDEO', 'shortfreetext', 'video', 'Short text with "Record the answer" = Video: wave at the camera.', 'Kurzer Text mit „Antwort aufnehmen“ = Video: Winken Sie in die Kamera.'),
            );
            foreach ($questions as $order => list($code, $theme, $marker, $english, $german)) {
                $group = $this->addGroup($sid, $order, self::pageNames($order));
                $question = $this->addQuestion($sid, $group->gid, $code, array('en' => $english, 'de' => $german), array('mrq_recording' => $marker));
                $question->question_theme_name = $theme;
                $this->saveModel($question);
            }
            $this->activateSurvey($sid);
        }
        echo json_encode(array('sid' => $sid, 'questions' => $this->questionFields($sid))) . PHP_EOL;
    }

    /** "reader": responses read on the demo survey (German admin UI); "outsider": no survey permission. */
    public function actionUsers($readerPassword, $outsiderPassword)
    {
        $reader = $this->ensureUser('reader', $readerPassword, 'de');
        $this->grantSurveyPermissions($reader, self::SURVEY_ID, array('survey' => array(1, 0), 'responses' => array(1, 0)));
        $outsider = $this->ensureUser('outsider', $outsiderPassword, 'en');
        echo json_encode(array('reader' => $reader, 'outsider' => $outsider)) . "\n";
    }

    /** Completed responses from JSON on stdin: [{"submitdate": "...", "AUDIO1": "rec_...", ...}]. */
    public function actionResponses($sid = self::SURVEY_ID)
    {
        $survey = Survey::model()->findByPk((int) $sid);
        $rows = json_decode((string) stream_get_contents(STDIN), true);
        if (!is_array($rows)) {
            throw new RuntimeException('Expected a JSON list on stdin.');
        }
        $fields = array_map(function (array $question) {
            return $question['field'];
        }, $this->questionFields($sid));
        $db = Yii::app()->db;
        $db->createCommand()->delete($survey->responsesTableName);
        foreach ($rows as $row) {
            // One question per page, so the last page is the number of questions.
            $values = array('submitdate' => $row['submitdate'], 'lastpage' => count($fields), 'startlanguage' => 'en', 'seed' => (string) random_int(1, 999999999));
            if ($survey->datestamp === 'Y') {
                $values['startdate'] = $row['submitdate'];
                $values['datestamp'] = $row['submitdate'];
            }
            foreach ($fields as $code => $field) {
                if (isset($row[$code])) {
                    $values[$field] = (string) $row[$code];
                }
            }
            $db->createCommand()->insert($survey->responsesTableName, $values);
        }
        echo count($rows) . " responses\n";
    }

    /** @return array<string,string> language => name of page $order + 1 */
    private static function pageNames($order)
    {
        return array_map(function ($pattern) use ($order) {
            return sprintf($pattern, $order + 1);
        }, self::PAGE_NAMES);
    }
}
