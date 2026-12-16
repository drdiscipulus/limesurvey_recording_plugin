<?php

// SPDX-License-Identifier: GPL-3.0-only

/** Publishes and registers the frontend and question-editor assets. */
class MediaRecordingQuestion_AssetRegistry
{
    public const STYLESHEET = 'css/media-recording-question.css';
    public const ADMIN_SCRIPT = 'js/media-recording-admin.js';
    public const RECORDINGS_PAGE_SCRIPT = 'js/media-recording-recordings-page.js';
    public const RESPONSES_LINK_SCRIPT = 'js/media-recording-responses-link.js';

    /**
     * Respondent scripts in load order: each module only uses modules listed
     * before it, and the bootstrap starts the controllers last.
     */
    public const FRONTEND_SCRIPTS = array(
        'js/media-recording-i18n.js',
        'js/media-recording-config.js',
        'js/media-recording-dom.js',
        'js/media-recording-state-rules.js',
        'js/media-recording-recorder.js',
        'js/media-recording-level-meter.js',
        'js/media-recording-upload-service.js',
        'js/media-recording-recovery-store.js',
        'js/media-recording-technical-check.js',
        'js/media-recording-touch-safety.js',
        'js/media-recording-layout-debug.js',
        // The controller core, then its prototype extensions (one concern each).
        'js/media-recording-question.js',
        'js/media-recording-status-view.js',
        'js/media-recording-capture.js',
        'js/media-recording-review.js',
        'js/media-recording-answer.js',
        'js/media-recording-bootstrap.js',
    );

    /** @var string */
    private $pluginPath;

    /** @var bool */
    private $registered = false;

    /** @var bool */
    private $adminRegistered = false;

    /** @var string|null Published asset base URL, cached per request. */
    private $baseUrl;

    /** @var string|null Cache-busting query string. */
    private $urlSuffix;

    /**
     * @param string $pluginPath Absolute plugin directory path
     */
    public function __construct($pluginPath)
    {
        $this->pluginPath = $pluginPath;
    }

    /**
     * Register CSS/JS once per request, only on pages with a recording question.
     *
     * @return void
     */
    public function registerFrontendAssets()
    {
        if ($this->registered) {
            return;
        }

        $clientScript = Yii::app()->getClientScript();
        $clientScript->registerCssFile($this->assetUrl(self::STYLESHEET));
        foreach (self::FRONTEND_SCRIPTS as $script) {
            $clientScript->registerScriptFile($this->assetUrl($script), CClientScript::POS_END);
        }

        $this->registered = true;
    }

    /**
     * Register admin-only enhancements for the LimeSurvey question editor.
     *
     * @return void
     */
    public function registerAdminAssets()
    {
        if ($this->adminRegistered) {
            return;
        }

        Yii::app()->getClientScript()->registerScriptFile($this->assetUrl(self::ADMIN_SCRIPT), CClientScript::POS_END);
        $this->adminRegistered = true;
    }

    /** Script of the Recordings page (selection, menus, filters, header). */
    public function registerRecordingsPageAssets()
    {
        Yii::app()->getClientScript()->registerScriptFile($this->assetUrl(self::RECORDINGS_PAGE_SCRIPT), CClientScript::POS_END);
    }

    /**
     * Link to the Recordings page at the top of LimeSurvey's Responses page.
     *
     * @param array{href:string, label:string, text:string} $link
     */
    public function registerRecordingsLink(array $link)
    {
        $clientScript = Yii::app()->getClientScript();
        $clientScript->registerScript('mediaRecordingQuestionRecordingsLink', 'window.MediaRecordingQuestionRecordingsLink = ' . CJSON::encode($link) . ';', CClientScript::POS_HEAD);
        $clientScript->registerScriptFile($this->assetUrl(self::RESPONSES_LINK_SCRIPT), CClientScript::POS_END);
    }

    /**
     * Published URL with a cache-busting version. Yii's asset manager hashes
     * the directory path, not file contents, so without the version browsers
     * could keep stale assets after an update.
     *
     * @param string $relativePath
     *
     * @return string
     */
    private function assetUrl($relativePath)
    {
        if ($this->baseUrl === null) {
            $this->baseUrl = $this->publishAssets();
            $this->urlSuffix = '?v=' . rawurlencode($this->buildAssetVersion());
        }

        return $this->baseUrl . '/' . $relativePath . $this->urlSuffix;
    }

    /**
     * Publish the source asset directory through Yii's asset manager. Debug
     * mode force-copies so local edits are always served.
     *
     * @return string
     */
    private function publishAssets()
    {
        $forceCopy = defined('YII_DEBUG') && YII_DEBUG;

        return Yii::app()->assetManager->publish($this->pluginPath . '/assets/src', false, -1, $forceCopy);
    }

    /**
     * @return string
     */
    private function buildAssetVersion()
    {
        $files = array_merge(array(self::STYLESHEET, self::ADMIN_SCRIPT, self::RECORDINGS_PAGE_SCRIPT), self::FRONTEND_SCRIPTS);
        $timestamps = array();
        foreach ($files as $file) {
            $mtime = @filemtime($this->pluginPath . '/assets/src/' . $file);
            if ($mtime !== false) {
                $timestamps[] = (string) $mtime;
            }
        }

        return empty($timestamps) ? '1' : sha1(implode('|', $timestamps));
    }
}
