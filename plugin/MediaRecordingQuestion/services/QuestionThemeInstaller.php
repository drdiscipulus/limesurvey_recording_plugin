<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Installs the plugin's question themes "Audio recording" / "Video recording"
 * (question types in LimeSurvey's classic editor) from the plugin folder, so
 * administrators deploy one folder. The themes are copied to LimeSurvey's
 * user question theme directory and registered like an installed theme.
 *
 * Runs when the plugin is activated and when the classic question editor
 * opens; a fingerprint of the theme files keeps repeated runs to one stat
 * per theme. A failure (for example an upload directory that is not
 * writable) is logged and leaves the Short free text way unaffected.
 */
class MediaRecordingQuestion_QuestionThemeInstaller
{
    public const SOURCE_DIRECTORY = 'question-themes';
    public const XML_SUBPATH = 'survey/questions/answer/shortfreetext';
    public const FINGERPRINT_FILE = '.mrq-fingerprint';

    /** @var string */
    private $sourceRoot;

    /** @var string */
    private $targetRoot;

    /**
     * @param string $pluginDirectory
     * @param string $targetRoot LimeSurvey's user question theme directory
     */
    public function __construct($pluginDirectory, $targetRoot)
    {
        $this->sourceRoot = rtrim((string) $pluginDirectory, '/\\') . DIRECTORY_SEPARATOR . self::SOURCE_DIRECTORY;
        $this->targetRoot = rtrim((string) $targetRoot, '/\\');
    }

    /** @return self for this LimeSurvey installation */
    public static function forLimeSurvey($pluginDirectory)
    {
        return new self($pluginDirectory, (string) Yii::app()->getConfig('userquestionthemerootdir'));
    }

    /**
     * Copy and register every theme whose installed files differ from the
     * plugin's.
     *
     * @return string[] problems, empty when all themes are installed
     */
    public function ensureInstalled()
    {
        $problems = array();
        foreach (array_keys(MediaRecordingQuestion_QuestionVariant::themes()) as $name) {
            try {
                $this->ensureTheme($name);
            } catch (Throwable $error) {
                $problems[] = $name . ': ' . $error->getMessage();
            }
        }

        return $problems;
    }

    /**
     * @param string $name
     *
     * @return bool true when the theme was (re)installed
     */
    public function ensureTheme($name)
    {
        $source = $this->sourceRoot . DIRECTORY_SEPARATOR . $name;
        $target = $this->targetRoot . DIRECTORY_SEPARATOR . $name;
        $fingerprint = self::fingerprint($source);
        $marker = $target . DIRECTORY_SEPARATOR . self::FINGERPRINT_FILE;
        $current = is_file($marker) ? trim((string) file_get_contents($marker)) : '';
        if ($current === $fingerprint && $this->isRegistered($name)) {
            return false;
        }
        if ($this->targetRoot === '' || (!is_dir($this->targetRoot) && !@mkdir($this->targetRoot, 0775, true))) {
            throw new RuntimeException('question theme directory missing: ' . $this->targetRoot);
        }
        self::copyDirectory($source, $target);
        $this->register($target . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::XML_SUBPATH));
        if (@file_put_contents($marker, $fingerprint . "\n") === false) {
            throw new RuntimeException('cannot write ' . $marker);
        }

        return true;
    }

    /**
     * Hash over the relative paths and contents of a theme's files.
     *
     * @param string $directory
     *
     * @return string
     */
    public static function fingerprint($directory)
    {
        $files = array();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getFilename() !== self::FINGERPRINT_FILE) {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
                $files[$relative] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return hash('sha256', json_encode($files));
    }

    /**
     * @param string $source
     * @param string $target
     */
    private static function copyDirectory($source, $target)
    {
        if (!is_dir($source)) {
            throw new RuntimeException('theme files missing in the plugin: ' . $source);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        if (!is_dir($target) && !@mkdir($target, 0775, true)) {
            throw new RuntimeException('cannot create ' . $target);
        }
        foreach ($iterator as $item) {
            $path = $target . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($source) + 1);
            if ($item->isDir()) {
                if (!is_dir($path) && !@mkdir($path, 0775, true)) {
                    throw new RuntimeException('cannot create ' . $path);
                }
            } elseif (!@copy($item->getPathname(), $path)) {
                throw new RuntimeException('cannot write ' . $path);
            }
        }
    }

    /** @param string $name */
    protected function isRegistered($name)
    {
        return QuestionTheme::model()->findByAttributes(array('name' => $name)) !== null;
    }

    /**
     * Register (or refresh) the theme in LimeSurvey's question theme table,
     * as the Theme options page does when a theme is installed.
     *
     * @param string $xmlDirectory
     */
    protected function register($xmlDirectory)
    {
        $metadata = simplexml_load_string((string) file_get_contents($xmlDirectory . DIRECTORY_SEPARATOR . 'config.xml'));
        $name = $metadata !== false ? (string) $metadata->metadata->name : '';
        $theme = $name !== '' ? QuestionTheme::model()->findByAttributes(array('name' => $name)) : null;
        if ($theme === null) {
            $theme = new QuestionTheme();
        }
        $theme->importManifest($xmlDirectory, true, true);
    }
}
