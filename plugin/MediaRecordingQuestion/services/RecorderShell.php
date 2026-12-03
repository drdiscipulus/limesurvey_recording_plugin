<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Renders the recorder shell (views/recorder-shell.html) that replaces the
 * answer HTML of every recording question. The hidden input keeps LimeSurvey's answer field name, so the
 * file reference is stored as the ordinary Short free text answer.
 */
class MediaRecordingQuestion_RecorderShell
{
    public const TOKENS = array('coreClass', 'media', 'variant', 'questionId', 'surveyId', 'questionCode', 'value', 'required', 'fieldName');

    /** @var string|null */
    private static $template;

    /**
     * @param array $values variant, questionId, surveyId, questionCode, value, required (bool), fieldName, coreClass
     *
     * @return string
     */
    public static function render(array $values)
    {
        $variant = (string) $values['variant'];
        if (!MediaRecordingQuestion_QuestionVariant::isSupported($variant)) {
            throw new InvalidArgumentException('Unknown recording variant.');
        }
        $media = $variant === MediaRecordingQuestion_QuestionVariant::VIDEO ? 'video' : 'audio';
        $other = $media === 'video' ? 'audio' : 'video';
        $html = self::template();
        $html = preg_replace('/<!-- ' . $other . ' -->.*?<!-- \/' . $other . ' -->/s', '', $html);
        $html = str_replace(array('<!-- ' . $media . ' -->', '<!-- /' . $media . ' -->'), '', $html);

        $tokens = array(
            'coreClass' => isset($values['coreClass']) ? $values['coreClass'] : 'ls-answers answer-item text-item',
            'media' => $media,
            'variant' => $variant,
            'questionId' => (int) $values['questionId'],
            'surveyId' => (int) $values['surveyId'],
            'questionCode' => (string) $values['questionCode'],
            'value' => (string) $values['value'],
            'required' => !empty($values['required']) ? '1' : '0',
            'fieldName' => (string) $values['fieldName'],
        );

        return preg_replace_callback('/\{\{([A-Za-z]+)\}\}/', function ($match) use ($tokens) {
            if (!array_key_exists($match[1], $tokens)) {
                throw new RuntimeException('Unknown recorder shell token ' . $match[1]);
            }

            return htmlspecialchars((string) $tokens[$match[1]], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, $html);
    }

    private static function template()
    {
        if (self::$template === null) {
            $template = (string) file_get_contents(dirname(__DIR__) . '/views/recorder-shell.html');
            // The header comment documents the template and is not part of the page.
            self::$template = (string) preg_replace('/\A<!--.*?-->\s*/s', '', $template);
        }

        return self::$template;
    }
}
