<?php

// SPDX-License-Identifier: GPL-3.0-only

require_once dirname(__DIR__) . '/support/LimeSurveyFixtures.php';

/**
 * Fixtures and checks of the disposable integration stack, run through
 * LimeSurvey's console by scripts/test-integration.ps1 and the
 * tests/integration/*.cjs files:
 *
 *   YII_CONSOLE_COMMANDS=/workspace/tests/integration php application/commands/console.php testfixture <action>
 *
 * Surveys: 700001 baseline (no recording), 700002 recording questions
 * (audio, video), 700003+ one empty survey per new-editor run, 690001 one
 * audio question for the test that deactivates its survey.
 */
class TestFixtureCommand extends CConsoleCommand
{
    use LimeSurveyFixtures;

    public const BASELINE_SURVEY = 700001;
    public const RECORDING_SURVEY = 700002;
    public const FIRST_ATTRIBUTE_SURVEY = 700003;
    public const RUNS_SURVEY = 690001;

    /** Seed kinds: survey ID and the "Record the answer" value of each page's question ('' = plain text). */
    private const SEEDS = array(
        'baseline' => array(self::BASELINE_SURVEY, array('')),
        'recording' => array(self::RECORDING_SURVEY, array('', 'audio', 'video', '')),
        'runs' => array(self::RUNS_SURVEY, array('', 'audio')),
    );

    public function init()
    {
        parent::init();
        // Only on the stack test-integration.ps1 creates: it changes users,
        // plugins and surveys.
        if (getenv('PLUGIN_TEST_STACK') !== '1' || !preg_match('~^http://localhost:[0-9]+$~', getenv('PUBLIC_URL'))) {
            throw new RuntimeException('Test fixtures require the dedicated localhost test stack.');
        }
        $this->bootLimeSurvey();
    }

    /** Create and activate one of the surveys in SEEDS. */
    public function actionSeed($kind = 'baseline')
    {
        if (!isset(self::SEEDS[$kind])) {
            throw new InvalidArgumentException('Unknown fixture');
        }
        list($sid, $recordings) = self::SEEDS[$kind];
        $empty = Survey::model()->findByPk($sid);
        if ($empty && $empty->active === 'N' && QuestionGroup::model()->countByAttributes(array('sid' => $sid)) === 0) {
            $empty->delete(); // Recover only a fixture interrupted before question creation.
        }
        if (Survey::model()->findByPk($sid)) {
            throw new RuntimeException('Fixture already exists; use a clean test database.');
        }
        $this->createSurvey($sid, array('en' => 'Compatibility ' . $kind));
        // One question per page.
        $questions = array();
        foreach ($recordings as $index => $recording) {
            $group = $this->addGroup($sid, $index, array('en' => 'Page ' . ($index + 1)));
            $question = $this->addQuestion(
                $sid,
                $group->gid,
                'Q' . $index,
                array('en' => $recording !== '' ? ucfirst($recording) . ' recording question' : 'Enter a test value'),
                array('mrq_recording' => $recording)
            );
            $questions[] = array('qid' => $question->qid, 'field' => $question->getBasicFieldName(), 'recording' => $recording);
        }
        $result = $this->activateSurvey($sid);
        echo json_encode(array('sid' => $sid, 'questions' => $questions, 'activation' => $result), JSON_PRETTY_PRINT) . "\n";
    }

    public function actionResponses($sid)
    {
        $rows = array_map(function ($row) {
            return $row->attributes;
        }, Response::model($sid)->findAll());
        echo json_encode($rows, JSON_PRETTY_PRINT) . "\n";
    }

    /** Versions and schema of the stack, kept as test evidence. */
    public function actionEvidence()
    {
        $schema = array();
        foreach (array(Question::model(), QuestionL10n::model()) as $model) {
            foreach ($model->getTableSchema()->columns as $name => $column) {
                $schema[get_class($model)][$name] = $column->dbType;
            }
        }
        echo json_encode(array(
            'version' => Yii::app()->getConfig('versionnumber'), 'php' => PHP_VERSION,
            'database' => Yii::app()->db->createCommand('SELECT VERSION()')->queryScalar(),
            'response_table' => Response::model(self::RECORDING_SURVEY)->getTableSchema()->name,
            'schema' => $schema, 'recording_questions' => $this->questionFields(self::RECORDING_SURVEY),
            'plugins' => array_map(function ($plugin) {
                return array('name' => $plugin->name, 'active' => $plugin->active);
            }, Plugin::model()->findAll()),
        ), JSON_PRETTY_PRINT) . "\n";
    }

    public function actionInstall()
    {
        $this->installAndActivatePlugin();
        echo "MediaRecordingQuestion activated\n";
    }

    public function actionActivate($sid)
    {
        echo json_encode((new SurveyActivator(Survey::model()->findByPk($sid)))->activate()) . "\n";
    }

    /** Submitted responses, one per recording; $pattern gives the references for 1..$count. */
    public function actionSubmitRecordings($sid, $code, $pattern, $count)
    {
        $table = Survey::model()->findByPk((int) $sid)->responsesTableName;
        $field = $this->questionFields((int) $sid)[$code]['field'];
        $db = Yii::app()->db;
        $now = date('Y-m-d H:i:s');
        $ids = array();
        for ($number = 1; $number <= (int) $count; $number++) {
            $db->createCommand()->insert($table, array(
                'startdate' => $now, 'datestamp' => $now, 'submitdate' => $now,
                'lastpage' => 2, 'startlanguage' => 'en', 'seed' => (string) $number,
                $field => sprintf($pattern, $number),
            ));
            $ids[] = (int) $db->getLastInsertID();
        }
        echo json_encode(array('ids' => $ids)) . "\n";
    }

    /**
     * Recordings page fixtures: "researcher" may read (not delete) responses of
     * the recording survey, "outsider" has no permission on it.
     */
    public function actionUsers($password)
    {
        // The reader works in German, so the page translation is checked as well.
        $researcher = $this->ensureUser('researcher', $password, 'de');
        $this->grantSurveyPermissions($researcher, self::RECORDING_SURVEY, array('survey' => array(1, 0), 'responses' => array(1, 0)));
        $outsider = $this->ensureUser('outsider', $password, 'en');
        echo json_encode(array('researcher' => $researcher, 'outsider' => $outsider)) . "\n";
    }

    /**
     * Editor fixture: a fresh inactive survey per run (700003, 700004, ...)
     * with one empty group; the editor tests add the questions.
     */
    public function actionAttributeSurvey()
    {
        $sid = self::FIRST_ATTRIBUTE_SURVEY;
        while (Survey::model()->findByPk($sid)) {
            $sid++;
        }
        $this->createSurvey($sid, array('en' => 'Editor test'), array('template' => 'fruity_twentythree'));
        $this->addGroup($sid, 0, array('en' => 'Page 1'));
        echo json_encode(array('sid' => $sid)) . PHP_EOL;
    }

    /**
     * Classic-editor fixture: a plain Short text question ("Record the answer"
     * off) in the first group of a survey from actionAttributeSurvey().
     */
    public function actionShortTextQuestion($sid)
    {
        $group = QuestionGroup::model()->findByAttributes(array('sid' => (int) $sid), array('order' => 'group_order'));
        if ($group === null) {
            throw new RuntimeException('Survey ' . (int) $sid . ' has no question group.');
        }
        $question = $this->addQuestion((int) $sid, (int) $group->gid, 'CLASSIC1', array('en' => 'Please say a few words.'));
        echo json_encode(array('qid' => (int) $question->qid, 'code' => 'CLASSIC1')) . "\n";
    }

    /** Questions of a survey with their stored attributes. */
    public function actionAttributes($sid)
    {
        $out = array();
        foreach (Question::model()->findAllByAttributes(array('sid' => (int) $sid, 'parent_qid' => 0)) as $question) {
            $attributes = array();
            foreach (QuestionAttribute::model()->findAllByAttributes(array('qid' => $question->qid)) as $attribute) {
                $attributes[$attribute->attribute] = $attribute->value;
            }
            $out[$question->title] = array(
                'qid' => (int) $question->qid, 'type' => $question->type, 'theme' => $question->question_theme_name,
                'mandatory' => $question->mandatory, 'field' => $question->getBasicFieldName(), 'attributes' => $attributes,
            );
        }
        echo json_encode($out) . "\n";
    }

    /** Question types test: the plugin's question themes registered in LimeSurvey. */
    public function actionQuestionThemes()
    {
        $out = array();
        foreach (QuestionTheme::model()->findAll() as $theme) {
            if (strpos((string) $theme->name, 'mediarecording_') === 0) {
                $out[$theme->name] = array(
                    'title' => $theme->title, 'type' => $theme->question_type, 'group' => $theme->group,
                    'extends' => $theme->extends, 'visible' => $theme->visible, 'xml_path' => $theme->xml_path,
                );
            }
        }
        echo json_encode($out) . "\n";
    }

    /** Storage pause test: forget cached /health answers of the plugin. */
    public function actionFlushCache()
    {
        echo json_encode(array('flushed' => (bool) Yii::app()->cache->flush())) . "\n";
    }

    /** Storage pause test: the plugin's incident record (plugin setting storageIncident). */
    public function actionStorageIncident($clear = 0)
    {
        $plugin = Plugin::model()->findByAttributes(array('name' => 'MediaRecordingQuestion'));
        $row = $plugin ? PluginSetting::model()->findByAttributes(array('plugin_id' => $plugin->id, 'key' => 'storageIncident')) : null;
        if ($clear && $row) {
            $row->delete();
            $row = null;
        }
        echo json_encode(array('incident' => $row ? json_decode((string) $row->value, true) : null)) . "\n";
    }

    public function actionExists($sid)
    {
        echo Survey::model()->findByPk((int) $sid) ? '1' : '0';
    }

    /** The plugin's diagnostic log line reaches an enabled file log route. */
    public function actionDiagnostics()
    {
        $category = 'plugin.MediaRecordingQuestion';
        $marker = 'local-diagnostic-check-' . bin2hex(random_bytes(6));
        Yii::log($marker, 'warning', $category);
        Yii::getLogger()->flush(true);
        $found = false;
        $routes = 0;
        foreach (Yii::app()->log->getRoutes() as $route) {
            // Only routes that accept the plugin category count. LimeSurvey 7.12
            // enables a file route for the "remotecontrol" category alone.
            $categories = is_array($route->categories) ? $route->categories : preg_split('/\s*,\s*/', (string) $route->categories, -1, PREG_SPLIT_NO_EMPTY);
            $accepts = $categories === array() || array_filter($categories, function ($pattern) use ($category) {
                return $pattern === $category || (substr($pattern, -1) === '*' && strpos($category, substr($pattern, 0, -1)) === 0);
            }) !== array();
            if ($route instanceof CFileLogRoute && $route->enabled && $accepts) {
                $routes++;
                $file = $route->getLogPath() . DIRECTORY_SEPARATOR . $route->getLogFile();
                if (is_file($file) && strpos(file_get_contents($file), $marker) !== false) {
                    $found = true;
                }
            }
        }
        // LimeSurvey 7.5+ ships its plugin.log route commented out; then
        // diagnostics are intentionally not persisted and there is nothing to check.
        if ($routes === 0) {
            echo "Plugin diagnostic check skipped: no file log route is enabled.\n";
            return;
        }
        if (!$found) {
            throw new RuntimeException('Plugin diagnostic did not reach an enabled file log route.');
        }
        echo "Plugin diagnostic reached configured file log route.\n";
    }
}
