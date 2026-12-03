<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Technical check: TECHFAIL markers count only on check questions and
 * mark the screen-out as pending. Uses $recordingField and $validator
 * from answer-validation.php. Included by run.php.
 */

// Technical check: TECHFAIL markers are accepted only on check questions.
assertTrue(MediaRecordingQuestion_TechnicalCheck::isFailureMarker('TECHFAIL:NO_SOUND'), 'A well-formed failure marker is recognized.');
foreach (array('TECHFAIL:', 'TECHFAIL:no_sound', 'TECHFAIL:<script>', 'rec_TECHFAIL:X', ' TECHFAIL:NO_SOUND') as $marker) {
    assertTrue(!MediaRecordingQuestion_TechnicalCheck::isFailureMarker($marker), 'Malformed failure markers are rejected.');
}

$_POST = array($recordingField => 'TECHFAIL:NO_SOUND');
$result = $validator->validate($_POST, $secret);
assertSameValue('', $result['values'][$recordingField], 'A failure marker is rejected on an ordinary recording question.');
assertSameValue(0, $result['screenOutQuestionId'], 'An ordinary question never requests a screen-out.');

QuestionAttribute::$records[$questionId] = array(MediaRecordingQuestion_QuestionVariant::MARKER_ATTRIBUTE => 'audio', 'mrq_technical_check' => '1');
$result = $validator->validate($_POST, $secret);
assertSameValue('TECHFAIL:NO_SOUND', $result['values'][$recordingField], 'A failure marker is kept on a technical-check question.');
assertSameValue($questionId, $result['screenOutQuestionId'], 'A failure marker on a check question requests a screen-out.');
$_POST = array($recordingField => 'TECHFAIL:<script>');
$result = $validator->validate($_POST, $secret);
assertSameValue('', $result['values'][$recordingField], 'A malformed marker is rejected even on a check question.');

$plugin = new PluginSecurityTestPlugin();
$_POST = array($recordingField => 'TECHFAIL:UPLOAD_REJECTED');
$plugin->validatePostedReferences();
assertSameValue('TECHFAIL:UPLOAD_REJECTED', $_POST[$recordingField], 'The plugin passes an accepted marker to LimeSurvey.');
$technicalCheck = new MediaRecordingQuestion_TechnicalCheck();
assertSameValue($questionId, $technicalCheck->pendingQuestionId($surveyId), 'An accepted marker marks the screen-out as pending.');
$technicalCheck->clearPending($surveyId);
assertSameValue(0, $technicalCheck->pendingQuestionId($surveyId), 'A pending screen-out can be cleared.');
QuestionAttribute::$records[$questionId] = array(MediaRecordingQuestion_QuestionVariant::MARKER_ATTRIBUTE => 'audio');
