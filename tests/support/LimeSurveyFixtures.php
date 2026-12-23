<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Shared steps of the console fixture commands of local LimeSurvey stacks:
 * tests/integration/TestFixtureCommand.php (integration tests) and
 * dev/recordings-demo/RecordingsDemoCommand.php (Recordings page demo).
 *
 * Both run inside the LimeSurvey container with the repository mounted at
 * /workspace and use LimeSurvey's own models, so the data is the same as
 * what the admin interface would write. Each command checks in init() that
 * it runs on its disposable local stack before calling bootLimeSurvey().
 */
trait LimeSurveyFixtures
{
    /**
     * Load what LimeSurvey's web requests load but its console does not:
     * expression-manager helpers (needed to save questions), a logged-in
     * superadministrator (needed by permission checks) and the plugins.
     */
    protected function bootLimeSurvey()
    {
        Yii::import('application.helpers.common_helper', true);
        Yii::$classMap['EmCacheHelper'] = Yii::app()->basePath . '/helpers/expressions/emcache/em_cache_helper.php';
        Yii::app()->loadHelper('expressions.em_manager');
        Yii::app()->loadHelper('surveytranslator');
        Yii::app()->session['loginID'] = 1;
        Yii::app()->pluginManager->loadPlugins();
    }

    /** Save a model or fail loudly with its validation errors. */
    protected function saveModel($model)
    {
        if (!$model->save()) {
            throw new RuntimeException(get_class($model) . ': ' . json_encode($model->errors));
        }

        return $model;
    }

    /**
     * Install the plugin from its mounted directory (if not installed yet)
     * and activate it the way the plugin manager does, beforeActivate
     * included, so activation checks of the plugin run too.
     */
    protected function installAndActivatePlugin()
    {
        $name = 'MediaRecordingQuestion';
        $manager = Yii::app()->pluginManager;
        $record = Plugin::model()->findByAttributes(array('name' => $name));
        if (!$record) {
            $config = new ExtensionConfig(simplexml_load_file(Yii::app()->basePath . '/../upload/plugins/' . $name . '/config.xml'));
            $result = $manager->installPlugin($config, 'user');
            $record = Plugin::model()->findByAttributes(array('name' => $name));
            if (!$record) {
                throw new RuntimeException('Plugin installation rejected: ' . json_encode($result));
            }
        }
        if (!$manager->loadPlugin($name, $record->id)) {
            throw new RuntimeException('Plugin load failed.');
        }
        $event = $manager->dispatchEvent(new PluginEvent('beforeActivate', $this), $name);
        if (!$event->get('success', true)) {
            throw new RuntimeException((string) $event->get('message'));
        }
        $record->active = 1;
        $this->saveModel($record);
    }

    /**
     * An inactive survey owned by the superadministrator, one title per
     * language (the first language is the base language).
     *
     * @param array<string,string> $titles language => survey title
     * @param array<string,string> $settings further survey settings, e.g. anonymized or template
     */
    protected function createSurvey($surveyId, array $titles, array $settings = array())
    {
        $languages = array_keys($titles);
        Survey::model()->insertNewSurvey($settings + array(
            'wishSID' => $surveyId, 'owner_id' => 1, 'active' => 'N',
            'language' => $languages[0], 'additional_languages' => implode(' ', array_slice($languages, 1)),
            'format' => 'G', 'template' => Yii::app()->getConfig('defaulttheme'),
            'showwelcome' => 'N', 'allowprev' => 'Y', 'anonymized' => 'Y',
        ));
        foreach ($titles as $language => $title) {
            (new SurveyLanguageSetting())->insertNewSurvey(array(
                'surveyls_survey_id' => $surveyId, 'surveyls_title' => $title, 'surveyls_language' => $language,
            ));
        }
        Permission::model()->giveAllSurveyPermissions(1, $surveyId);
    }

    /**
     * @param array<string,string> $names language => group name
     *
     * @return QuestionGroup
     */
    protected function addGroup($surveyId, $order, array $names)
    {
        $group = new QuestionGroup();
        $group->sid = $surveyId;
        $group->group_order = $order;
        $this->saveModel($group);
        foreach ($names as $language => $name) {
            $l10n = new QuestionGroupL10n();
            $l10n->gid = $group->gid;
            $l10n->language = $language;
            $l10n->group_name = $name;
            $this->saveModel($l10n);
        }

        return $group;
    }

    /**
     * A mandatory Short free text question with LimeSurvey's own theme. With
     * the attribute mrq_recording = audio or video it is a recording question.
     *
     * @param array<string,string> $texts language => question text
     * @param array<string,string> $attributes question attributes; empty values are skipped
     * @param array<string,string|int> $settings further question settings, e.g. encrypted or relevance
     *
     * @return Question
     */
    protected function addQuestion($surveyId, $groupId, $code, array $texts, array $attributes = array(), array $settings = array())
    {
        $question = new Question();
        $question->setAttributes($settings + array(
            'sid' => $surveyId, 'gid' => $groupId, 'parent_qid' => 0, 'type' => 'S', 'title' => $code,
            'question_order' => 0, 'mandatory' => 'Y', 'relevance' => '1', 'question_theme_name' => 'shortfreetext', 'other' => 'N',
        ), false);
        $this->saveModel($question);
        foreach ($texts as $language => $text) {
            $l10n = new QuestionL10n();
            $l10n->qid = $question->qid;
            $l10n->language = $language;
            $l10n->question = $text;
            $this->saveModel($l10n);
        }
        foreach ($attributes as $name => $value) {
            if ($value === '') {
                continue;
            }
            $attribute = new QuestionAttribute();
            $attribute->qid = $question->qid;
            $attribute->attribute = $name;
            $attribute->value = $value;
            $attribute->language = '';
            $this->saveModel($attribute);
        }

        return $question;
    }

    /** @return array LimeSurvey's activation result */
    protected function activateSurvey($surveyId)
    {
        $result = (new SurveyActivator(Survey::model()->findByPk($surveyId)))->activate();
        if (isset($result['error'])) {
            throw new RuntimeException(json_encode($result));
        }

        return $result;
    }

    /** @return array<string,array{qid:int,field:string}> question code => ID and answer column */
    protected function questionFields($surveyId)
    {
        $fields = array();
        foreach (Question::model()->findAllByAttributes(array('sid' => (int) $surveyId, 'parent_qid' => 0)) as $question) {
            $fields[$question->title] = array('qid' => (int) $question->qid, 'gid' => (int) $question->gid, 'field' => $question->getBasicFieldName());
        }

        return $fields;
    }

    /**
     * An internal-database user (created once, then reused) with an
     * interface language.
     *
     * @return int user ID
     */
    protected function ensureUser($name, $password, $language)
    {
        $user = User::model()->findByAttributes(array('users_name' => $name));
        $uid = $user ? (int) $user->uid : (int) User::insertUser($name, $password, ucfirst($name), 1, $name . '@example.test');
        if ($uid < 1) {
            throw new RuntimeException('Could not create ' . $name);
        }
        User::model()->updateByPk($uid, array('lang' => $language));
        if (!Permission::model()->findByAttributes(array('uid' => $uid, 'entity' => 'global', 'permission' => 'auth_db'))) {
            Permission::model()->setGlobalPermission($uid, 'auth_db');
        }

        return $uid;
    }

    /**
     * Survey permissions as LimeSurvey's survey permission editor writes them.
     *
     * @param array<string,array{0:int,1:int}> $permissions permission => [read, delete]
     */
    protected function grantSurveyPermissions($uid, $surveyId, array $permissions)
    {
        foreach ($permissions as $permission => list($read, $delete)) {
            $key = array('uid' => $uid, 'entity' => 'survey', 'entity_id' => $surveyId, 'permission' => $permission);
            $row = Permission::model()->findByAttributes($key) ?: new Permission();
            $row->setAttributes($key + array(
                'create_p' => 0, 'read_p' => $read, 'update_p' => 0, 'delete_p' => $delete, 'import_p' => 0, 'export_p' => 0,
            ), false);
            $this->saveModel($row);
        }
    }
}
