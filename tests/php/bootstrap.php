<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Shared set-up of the plugin tests: minimal stand-ins for the LimeSurvey
 * classes the plugin touches (PluginBase, Yii, Question, QuestionAttribute),
 * a test subclass of the plugin, assertion functions and the fixtures all
 * topic files use ($secret, $surveyId, $questionId). Zero dependencies.
 */
require_once __DIR__ . '/../../plugin/MediaRecordingQuestion/helpers/QuestionVariant.php';
require_once __DIR__ . '/../../plugin/MediaRecordingQuestion/helpers/Signing.php';
require_once __DIR__ . '/../../plugin/MediaRecordingQuestion/services/ResponseSubject.php';
require_once __DIR__ . '/../../plugin/MediaRecordingQuestion/services/SignedFileReference.php';
require_once __DIR__ . '/../../plugin/MediaRecordingQuestion/services/SignedUploadGrant.php';

if (!defined('BASEPATH')) {
    define('BASEPATH', __DIR__);
}

class PluginBase
{
    public function get($key, $model = null, $id = null, $default = null)
    {
        return $default;
    }
}

class PluginSecurityTestRequest
{
    public $parameters = array();

    public function getParam($name, $default = null)
    {
        return array_key_exists($name, $this->parameters) ? $this->parameters[$name] : $default;
    }
}

class PluginSecurityTestApplication
{
    public $session = array();
    public $request;
    public $config = array();

    public function __construct()
    {
        $this->request = new PluginSecurityTestRequest();
    }

    public function getRequest()
    {
        return $this->request;
    }

    public function getConfig($name)
    {
        return array_key_exists($name, $this->config) ? $this->config[$name] : null;
    }
}

class Yii
{
    public static $application;

    public static function app()
    {
        return self::$application;
    }
}

class Question
{
    public static $records = array();
    public $sid;
    public $gid;
    public $qid;
    public $parent_qid;

    public function getBasicFieldName()
    {
        return 'Q' . $this->qid;
    }

    public static function model()
    {
        return new self();
    }

    public function findAllByAttributes($attributes)
    {
        return array_values(array_filter(self::$records, function ($record) use ($attributes) {
            foreach ($attributes as $key => $value) {
                if (!isset($record->{$key}) || (string) $record->{$key} !== (string) $value) {
                    return false;
                }
            }

            return true;
        }));
    }

    public function findByAttributes($attributes)
    {
        $matches = $this->findAllByAttributes($attributes);

        return !empty($matches) ? $matches[0] : null;
    }
}

class QuestionAttribute
{
    /** @var array<int,array<string,mixed>> */
    public static $records = array();

    public static function model()
    {
        return new self();
    }

    public function getQuestionAttributes($questionId)
    {
        return isset(self::$records[$questionId]) ? self::$records[$questionId] : array();
    }

    /** One stored attribute row (qid + attribute), as the resolver reads the marker. */
    public function findByAttributes($attributes)
    {
        $questionId = (int) $attributes['qid'];
        $name = (string) $attributes['attribute'];

        return isset(self::$records[$questionId][$name]) ? (object) array('value' => self::$records[$questionId][$name]) : null;
    }
}

require_once __DIR__ . '/../../plugin/MediaRecordingQuestion/MediaRecordingQuestion.php';

class PluginSecurityTestPlugin extends MediaRecordingQuestion
{
    /** Values the plugin stores in LimeSurvey (the storage incident); configuration is environment only. */
    public $storedValues = array();

    public function get($key, $model = null, $id = null, $default = null)
    {
        return array_key_exists($key, $this->storedValues) ? $this->storedValues[$key] : $default;
    }

    public function responseSubject($surveyId)
    {
        return $this->getContextResolver()->responseSubject($surveyId);
    }

    public function validatePostedReferences()
    {
        $this->validatePostedRecordingReferences();
    }

    public function signingSecret()
    {
        return $this->getUploadConfiguration()->signingSecret();
    }

    public function uploadEndpoint()
    {
        return $this->getUploadConfiguration()->endpoint();
    }

    public function endpointIsUsable($endpoint)
    {
        return MediaRecordingQuestion_UploadConfiguration::isEndpointUsable($endpoint);
    }

    public function createSignedUploadGrant(array $context)
    {
        return $this->getUploadConfiguration()->createGrant($context);
    }
}

$assertions = 0;

function assertTrue($condition, $message)
{
    global $assertions;
    $assertions++;

    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSameValue($expected, $actual, $message)
{
    assertTrue(
        $expected === $actual,
        $message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . '.'
    );
}

function base64UrlDecode($value)
{
    $padding = strlen($value) % 4;
    if ($padding !== 0) {
        $value .= str_repeat('=', 4 - $padding);
    }

    return base64_decode(strtr($value, '-_', '+/'), true);
}

function signedReference($version, $secret, $surveyId, $questionId, $subject = '')
{
    $base = 'rec_s' . $version . '_abcdefghijklmnopqrstuv';
    $message = 'v' . $version . '|' . $base . '|' . $surveyId . '|' . $questionId;
    if ($version === 1) {
        $message .= '|' . $subject;
    }

    return $base . '_' . MediaRecordingQuestion_Signing::hmacBase64Url($secret, $message);
}

$secret = str_repeat('plugin-test-secret-', 2);
// The plugin reads its configuration from the environment only.
putenv('MEDIA_RECORDING_UPLOAD_SIGNING_SECRET=' . $secret);
$surveyId = 123456;
$questionId = 789;
