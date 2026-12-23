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
 * audio question for the test that deactivates its survey, 690002 eight
 * video questions for the crowd, 690003 one question per quality preset with
 * the longest duration, 680001+ the survey variants, 660001+ and 670001+ the
 * surveys respondent-paths.cjs and response-changes.cjs describe themselves.
 */
class TestFixtureCommand extends CConsoleCommand
{
    use LimeSurveyFixtures;

    public const BASELINE_SURVEY = 700001;
    public const RECORDING_SURVEY = 700002;
    public const FIRST_ATTRIBUTE_SURVEY = 700003;
    public const RUNS_SURVEY = 690001;
    public const CROWD_SURVEY = 690002;
    public const SIZES_SURVEY = 690003;
    public const FIRST_VARIANT_SURVEY = 680001;

    /**
     * Seed kinds: survey ID and the "Record the answer" value of each page's
     * question ('' = plain text), or all its recording attributes.
     */
    private const SEEDS = array(
        'baseline' => array(self::BASELINE_SURVEY, array('')),
        'recording' => array(self::RECORDING_SURVEY, array('', 'audio', 'video', '')),
        'runs' => array(self::RUNS_SURVEY, array('', 'audio')),
        'crowd' => array(self::CROWD_SURVEY, array('video', 'video', 'video', 'video', 'video', 'video', 'video', 'video')),
        'sizes' => array(self::SIZES_SURVEY, array(
            array('mrq_recording' => 'audio', 'mrq_quality' => 'standard', 'mrq_max_duration_seconds' => '300'),
            array('mrq_recording' => 'audio', 'mrq_quality' => 'high', 'mrq_max_duration_seconds' => '300'),
            array('mrq_recording' => 'video', 'mrq_quality' => 'standard', 'mrq_max_duration_seconds' => '300'),
            array('mrq_recording' => 'video', 'mrq_quality' => 'high', 'mrq_max_duration_seconds' => '300'),
        )),
    );

    /**
     * Survey settings that change how LimeSurvey stores or walks responses,
     * for survey-variants.cjs. "survey" and "question" are LimeSurvey's own
     * settings, "pages" the recorders per page, "tokens" the number of
     * access codes.
     */
    private const VARIANTS = array(
        'question-by-question' => array('survey' => array('format' => 'S'), 'pages' => array(array('audio', 'video', 'audio', 'video'), array('video', 'audio', 'video', 'audio'))),
        'group-by-group' => array('survey' => array('format' => 'G'), 'pages' => array(array('audio', 'video'), array('video', 'audio'))),
        'all-in-one' => array('survey' => array('format' => 'A'), 'pages' => array(array('video', 'video', 'video', 'video'), array('video', 'video', 'video', 'video'))),
        'encrypted-answers' => array('question' => array('encrypted' => 'Y')),
        'access-codes' => array('survey' => array('anonymized' => 'N'), 'tokens' => 10),
        'access-codes-anonymous' => array('survey' => array('anonymized' => 'Y'), 'tokens' => 10),
        'metadata-on' => array('survey' => array('anonymized' => 'N', 'datestamp' => 'Y', 'ipaddr' => 'Y', 'refurl' => 'Y', 'savetimings' => 'Y')),
        'question-types' => array('theme' => true),
        'two-languages' => array('languages' => array('en', 'de')),
        'optional' => array('question' => array('mandatory' => 'N')),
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
        foreach ($recordings as $index => $attributes) {
            $attributes = is_array($attributes) ? $attributes : array('mrq_recording' => $attributes);
            $recording = $attributes['mrq_recording'];
            $group = $this->addGroup($sid, $index, array('en' => 'Page ' . ($index + 1)));
            $question = $this->addQuestion(
                $sid,
                $group->gid,
                'Q' . $index,
                array('en' => $recording !== '' ? ucfirst($recording) . ' recording question' : 'Enter a test value'),
                $attributes
            );
            $questions[] = array('qid' => $question->qid, 'field' => $question->getBasicFieldName(), 'recording' => $recording);
        }
        $result = $this->activateSurvey($sid);
        echo json_encode(array('sid' => $sid, 'questions' => $questions, 'activation' => $result), JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * Create and activate every survey of VARIANTS that does not exist yet.
     * Prints name => {sid, codes (question code => answer field), tokens}.
     */
    public function actionVariants()
    {
        $out = array();
        $sid = self::FIRST_VARIANT_SURVEY;
        foreach (self::VARIANTS as $name => $variant) {
            if (Survey::model()->findByPk($sid) === null) {
                $this->createVariant($sid, $name, $variant);
            }
            $tokens = array();
            for ($number = 1; $number <= ($variant['tokens'] ?? 0); $number++) {
                $tokens[] = 'code' . $number;
            }
            $out[$name] = array('sid' => $sid, 'codes' => array_map(function ($question) {
                return $question['field'];
            }, $this->questionFields($sid)), 'tokens' => $tokens);
            $sid++;
        }
        echo json_encode($out) . "\n";
    }

    private function createVariant($sid, $name, array $variant)
    {
        $languages = $variant['languages'] ?? array('en');
        $this->createSurvey($sid, array_fill_keys($languages, 'Variant ' . $name), ($variant['survey'] ?? array()) + array('allowsave' => 'Y', 'datestamp' => 'N'));
        $number = 1;
        foreach ($variant['pages'] ?? array(array('audio'), array('video')) as $index => $recorders) {
            $group = $this->addGroup($sid, $index, array_fill_keys($languages, 'Page ' . ($index + 1)));
            foreach ($recorders as $order => $media) {
                $theme = !empty($variant['theme']) ? array('question_theme_name' => 'mediarecording_' . $media) : array();
                $this->addQuestion(
                    $sid,
                    $group->gid,
                    'REC' . $number,
                    array_fill_keys($languages, 'Recording ' . $number),
                    $theme === array() ? array('mrq_recording' => $media) : array(),
                    $theme + ($variant['question'] ?? array()) + array('question_order' => $order)
                );
                $number++;
            }
        }
        $this->activateSurvey($sid);
        $this->addTokens($sid, (int) ($variant['tokens'] ?? 0));
    }

    /**
     * Create one survey from a JSON description (base64, so no shell quoting
     * is needed) and print question code => {qid, gid, field}. Keys: sid,
     * survey (settings), pages (list of question lists), active, tokens
     * (number of access codes), fullQuota (yes/no question whose "yes" ends
     * the survey), urlParameters (names for {PASSTHRU:...}). A
     * question has code, text, attributes (e.g. mrq_recording) and settings
     * (e.g. mandatory, relevance, type).
     */
    public function actionSurvey($spec)
    {
        $spec = json_decode((string) base64_decode($spec), true);
        $sid = (int) $spec['sid'];
        if (Survey::model()->findByPk($sid) === null) {
            $languages = $spec['languages'] ?? array('en');
            $this->createSurvey($sid, array_fill_keys($languages, 'Survey ' . $sid), $spec['survey'] ?? array());
            foreach ($spec['pages'] as $page => $questions) {
                $group = $this->addGroup($sid, $page, array_fill_keys($languages, 'Page ' . ($page + 1)));
                foreach ($questions as $order => $question) {
                    $texts = array();
                    foreach ($languages as $language) {
                        $texts[$language] = $question['text'] ?? 'Question ' . $question['code'] . ' (' . $language . ')';
                    }
                    $this->addQuestion($sid, $group->gid, $question['code'], $texts, $question['attributes'] ?? array(), ($question['settings'] ?? array()) + array('question_order' => $order));
                }
            }
            foreach ($spec['urlParameters'] ?? array() as $name) {
                $parameter = new SurveyURLParameter();
                $parameter->setAttributes(array('sid' => $sid, 'parameter' => $name));
                $this->saveModel($parameter);
            }
            if (isset($spec['fullQuota'])) {
                $this->addFullQuota($sid, $spec['fullQuota'], $languages);
            }
            if ($spec['active'] ?? true) {
                $this->activateSurvey($sid);
            }
            $this->addTokens($sid, (int) ($spec['tokens'] ?? 0));
        }
        echo json_encode($this->questionFields($sid)) . "\n";
    }

    /** A quota of 0 participants who answer this yes/no question with yes. */
    private function addFullQuota($sid, $code, array $languages)
    {
        $quota = new Quota();
        $quota->setAttributes(array('sid' => $sid, 'name' => 'Full', 'qlimit' => 0, 'action' => Quota::TERMINATE_VISIBLE_QUOTA_QUESTIONS, 'active' => 1, 'autoload_url' => 0), false);
        $this->saveModel($quota);
        foreach ($languages as $language) {
            $texts = new QuotaLanguageSetting();
            $texts->setAttributes(array('quotals_quota_id' => $quota->id, 'quotals_language' => $language, 'quotals_name' => 'Full', 'quotals_message' => 'The quota is full.', 'quotals_url' => '', 'quotals_urldescrip' => ''), false);
            $this->saveModel($texts);
        }
        $member = new QuotaMember();
        $member->setAttributes(array('sid' => $sid, 'qid' => Question::model()->findByAttributes(array('sid' => $sid, 'title' => $code))->qid, 'quota_id' => $quota->id, 'code' => 'Y'), false);
        $this->saveModel($member);
    }

    /** Access codes code1, code2, ... */
    private function addTokens($sid, $count)
    {
        if ($count < 1) {
            return;
        }
        Token::createTable($sid);
        for ($number = 1; $number <= $count; $number++) {
            $token = Token::create($sid);
            $token->token = 'code' . $number;
            $this->saveModel($token);
        }
    }

    /** Every response, decrypted by LimeSurvey itself. */
    public function actionResponses($sid)
    {
        $rows = array_map(function ($row) {
            return $row->decrypt()->attributes;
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

    /** Activate a survey; $firstId makes LimeSurvey count its responses from there. */
    public function actionActivate($sid, $firstId = 0)
    {
        if ((int) $firstId > 0) {
            Survey::model()->updateByPk((int) $sid, array('autonumber_start' => (int) $firstId));
        }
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
