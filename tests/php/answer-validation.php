<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * The plugin boundary: forged or foreign answers are cleared before
 * LimeSurvey stores them, across LimeSurvey's session formats.
 * Included by run.php.
 */

// Exercise the plugin boundary with a minimal LimeSurvey-shaped session. Raw
// request fields must have no effect, and forged short-text answers must be
// cleared before native survey processing.
Yii::$application = new PluginSecurityTestApplication();
Yii::$application->request->parameters = array(
    'sid' => (string) $surveyId,
    'srid' => '999999',
    'token' => 'request-controlled-token',
);

$recordingQuestion = (object) array(
    'sid' => $surveyId,
    'gid' => 11,
    'qid' => $questionId,
    'parent_qid' => 0,
    'type' => 'S',
    'title' => 'audio_message',
    'question_theme_name' => MediaRecordingQuestion_QuestionVariant::CORE_THEME,
);
Question::$records = array($recordingQuestion);
// "Record the answer" = audio makes the Short free text question record.
QuestionAttribute::$records[$questionId] = array(MediaRecordingQuestion_QuestionVariant::MARKER_ATTRIBUTE => 'audio');

$recordingField = 'Q' . $questionId;
Yii::$application->session['responses_' . $surveyId] = array(
    'srid' => '42',
    $recordingField => $previousReference,
);

$plugin = new PluginSecurityTestPlugin();
assertSameValue($secret, $plugin->signingSecret(), 'The signing secret comes from the environment.');
putenv('MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT= https://survey.example.test/api/v1/recordings ');
assertSameValue('https://survey.example.test/api/v1/recordings', $plugin->uploadEndpoint(), 'The endpoint comes from the environment, trimmed.');
putenv('MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT');
assertSameValue('', $plugin->uploadEndpoint(), 'Without the variable there is no endpoint (uploads fail closed).');
assertTrue($plugin->endpointIsUsable('https://survey.example.test/api/v1/recordings'), 'An absolute HTTPS upload endpoint must be accepted.');
assertTrue(!$plugin->endpointIsUsable('/api/v1/recordings'), 'A relative upload endpoint must fail closed.');
$pluginSubject = $plugin->responseSubject($surveyId);
assertSameValue(
    MediaRecordingQuestion_ResponseSubject::resolve($secret, $surveyId, '42'),
    $pluginSubject,
    'The subject comes from the response ID in the survey session, not from the request (srid 999999).'
);
assertSameValue(
    $pluginSubject,
    Yii::$application->session['responses_' . $surveyId]['_mediaRecordingSubject'],
    'The plugin must persist its opaque response subject in the survey session.'
);

putenv('MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS=300');
$environmentTtlGrant = $plugin->createSignedUploadGrant(array(
    'surveyId' => $surveyId,
    'questionId' => $questionId,
    'questionCode' => 'audio_message',
    'variant' => MediaRecordingQuestion_QuestionVariant::AUDIO,
    'responseSubject' => $pluginSubject,
));
putenv('MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS');
$environmentTtlParts = explode('.', $environmentTtlGrant);
$environmentTtlPayload = json_decode(base64UrlDecode($environmentTtlParts[1]), true);
assertSameValue(
    300,
    $environmentTtlPayload['exp'] - $environmentTtlPayload['iat'],
    'The grant lifetime comes from the environment.'
);
putenv('MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS=30');
$shortTtl = json_decode(base64UrlDecode(explode('.', $plugin->createSignedUploadGrant(array(
    'surveyId' => $surveyId, 'questionId' => $questionId, 'questionCode' => 'audio_message',
    'variant' => MediaRecordingQuestion_QuestionVariant::AUDIO, 'responseSubject' => $pluginSubject,
)))[1]), true);
putenv('MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS');
assertSameValue(7200, $shortTtl['exp'] - $shortTtl['iat'], 'A lifetime under a minute falls back to the default of two hours.');

$_POST = array($recordingField => 'rec_forged_reference');
Yii::$application->request->parameters['sid'] = '654321';
$plugin->validatePostedReferences();
assertSameValue('', $_POST[$recordingField], 'A forged request sid must not bypass unsigned-reference validation.');

$_POST = array($recordingField => $previousReference);
$plugin->validatePostedReferences();
assertSameValue($previousReference, $_POST[$recordingField], 'The exact legacy reference loaded by LimeSurvey must survive validation.');

$pluginSignedReference = signedReference(1, $secret, $surveyId, $questionId, $pluginSubject);
$_POST = array($recordingField => $pluginSignedReference);
$plugin->validatePostedReferences();
assertSameValue($pluginSignedReference, $_POST[$recordingField], 'A new reference signed for this response and question must survive validation.');

$_POST = array($recordingField => array('unexpected-array'));
$plugin->validatePostedReferences();
assertSameValue('', $_POST[$recordingField], 'Non-scalar answers must be normalized to empty.');

foreach (array('7.7.0' => 'responses_') as $version => $prefix) {
    Yii::$application = new PluginSecurityTestApplication();
    Yii::$application->config['versionnumber'] = $version;
    Yii::$application->request->parameters['sid'] = '654321';
    $recordingField = 'Q' . $questionId;
    Yii::$application->session[$prefix . $surveyId] = array('srid' => '42', $recordingField => $previousReference);
    $plugin = new PluginSecurityTestPlugin();
    $sessionSubject = $plugin->responseSubject($surveyId);
    assertSameValue($pluginSubject, $sessionSubject, "$version reads the native response session.");
    assertSameValue($sessionSubject, Yii::$application->session[$prefix . $surveyId]['_mediaRecordingSubject'], "$version persists in the same session.");
    assertSameValue(1, count(Yii::$application->session), "$version must not create a shadow session.");
    $reload = new PluginSecurityTestPlugin();
    assertSameValue($sessionSubject, $reload->responseSubject($surveyId), "$version subject survives a new request.");
    foreach (array('rec_forged_reference' => '', $previousReference => $previousReference, $pluginSignedReference => $pluginSignedReference) as $posted => $expected) {
        $_POST = array($recordingField => $posted);
        $plugin->validatePostedReferences();
        assertSameValue($expected, $_POST[$recordingField], "$version validates native POST fields despite a forged sid.");
    }
    $_POST = array($recordingField => array('malformed'));
    $plugin->validatePostedReferences();
    assertSameValue('', $_POST[$recordingField], "$version rejects non-scalar native answers.");
}

$resolver = new MediaRecordingQuestion_QuestionContextResolver(function () use ($secret) {
    return $secret;
});
$firstSubject = $resolver->responseSubject($surveyId);
Yii::$application->session['responses_' . $surveyId]['srid'] = '43';
assertSameValue($firstSubject, $resolver->responseSubject($surveyId), 'The subject stays stable within a lifecycle stage.');
$resolver->resetSubjectCache();
assertSameValue($firstSubject, $resolver->responseSubject($surveyId), 'Assigning a response ID keeps the current survey-session subject stable.');
unset(Yii::$application->session['responses_' . $surveyId]['_mediaRecordingSubject']);
$resolver->resetSubjectCache();
$freshSubject = $resolver->responseSubject($surveyId);
assertTrue($firstSubject !== $freshSubject, 'A new response session receives its own subject.');
$validator = new MediaRecordingQuestion_PostedRecordingValidator($resolver);
$input = array($recordingField => 'rec_forged_reference', 'unrelated' => 'keep');
$_POST = array('sentinel' => 'unchanged');
$result = $validator->validate($input, $secret);
assertSameValue(array($recordingField => ''), $result['values'], 'Only submitted recording fields are returned.');
assertSameValue(array($recordingField), $result['rejectedFields'], 'Rejected fields are observable without logging answer values.');
assertSameValue(array('sentinel' => 'unchanged'), $_POST, 'The validator never mutates request globals.');
assertSameValue('rec_forged_reference', $input[$recordingField], 'The validator never mutates its input.');
