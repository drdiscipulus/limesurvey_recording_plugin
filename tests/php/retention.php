<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Retention notice for authors and the deletion of replaced takes when a
 * response is submitted. Included by run.php.
 */

$echo = function ($text) {
    return $text;
};

// The notice names the real period, or says honestly that it is unknown.
assertSameValue(true, strpos(MediaRecordingQuestion_Retention::notice(60, $echo), 'deleted automatically 60 days after upload') !== false, 'The configured period is named.');
assertSameValue(true, strpos(MediaRecordingQuestion_Retention::notice(null, $echo), 'could not be read') !== false, 'An unknown period is not guessed.');
assertSameValue(true, strpos(MediaRecordingQuestion_Retention::notice(0, $echo), 'without automatic deletion') !== false, 'No deletion is stated as such.');
$notice = MediaRecordingQuestion_Retention::notice(60, $echo);
$attributes = MediaRecordingQuestion_RecordingAttributes::forLimeSurvey($echo, $notice);
assertSameValue(true, substr($attributes['mrq_recording']['help'], -strlen($notice)) === $notice, '"Record the answer" carries the notice in both editors.');
$captioned = MediaRecordingQuestion_RecordingAttributes::forLimeSurvey($echo, $notice, MediaRecordingQuestion_Retention::caption(60, $echo));
assertSameValue('Record the answer (deleted after 60 days)', $captioned['mrq_recording']['caption'], 'The new editor shows captions only, so the period is in the caption.');
assertSameValue('Record the answer (retention period unknown)', MediaRecordingQuestion_Retention::caption(null, $echo), 'Unknown stays unknown in the caption.');
$plain = MediaRecordingQuestion_RecordingAttributes::forLimeSurvey($echo);
assertSameValue('Record the answer', $plain['mrq_recording']['caption'], 'Survey pages keep the plain caption.');
assertSameValue(false, strpos($plain['mrq_recording']['help'], 'deleted automatically') !== false, 'Survey pages get no notice.');

// Client: retention from /health, discard route, superseded only on request.
$calls = array();
$healthPayload = array('retention_days' => 60);
$client = new MediaRecordingQuestion_RecordingsClient('http://media-recording-upload', function ($surveyId, $action) {
    return 'grant-' . $surveyId . '-' . $action;
}, function ($method, $url, array $headers, $onHeaders, $onChunk, $timeout = 0) use (&$calls, &$healthPayload) {
    $calls[] = array($method, $url, $headers, $timeout);
    if (substr($url, -7) === '/health') {
        return array('status' => 200, 'headers' => array(), 'body' => json_encode($healthPayload));
    }
    return array('status' => 200, 'headers' => array(), 'body' => json_encode(array('success' => true, 'deleted' => array('rec_old_take_aaaaaaa'), 'recordings' => array())));
});
assertSameValue(60, MediaRecordingQuestion_ServiceHealth::retentionDays($client->health()), 'Retention comes from /health.');
$healthPayload = array('status' => 'ready');
assertSameValue(null, MediaRecordingQuestion_ServiceHealth::retentionDays($client->health()), 'An older service gives no retention.');
$calls = array();
assertSameValue(array('rec_old_take_aaaaaaa'), $client->discardReplaced(42, 'rec_final_take_aaaaa'), 'Deleted takes are returned.');
assertSameValue(array('POST', 'http://media-recording-upload/api/v1/admin/surveys/42/recordings/rec_final_take_aaaaa/discard-replaced', 5), array($calls[0][0], $calls[0][1], $calls[0][3]), 'Discard is a POST with a short time limit.');
assertSameValue(true, in_array('Authorization: Bearer grant-42-delete', $calls[0][2], true), 'Discard needs a delete grant.');
$client->listRecordings(42, array('include_superseded' => true));
assertSameValue(true, strpos($calls[1][1], 'include_superseded=1') !== false, 'The orphan command asks for replaced takes.');
$client->listRecordings(42, array());
assertSameValue(false, strpos($calls[2][1], 'include_superseded') !== false, 'The Recordings page does not.');

// Orphans also catch replaced takes nobody deleted.
$old = gmdate('c', time() - 72 * 3600);
$orphans = MediaRecordingQuestion_OrphanCleanup::select(array(
    array('file_reference' => 'rec_replaced_aaaaaaa', 'question_id' => 7, 'created_at' => $old, 'status' => 'superseded'),
    array('file_reference' => 'rec_deleted_aaaaaaaa', 'question_id' => 7, 'created_at' => $old, 'status' => 'deleted'),
), array(), array(7), time() - 48 * 3600);
assertSameValue(array('rec_replaced_aaaaaaa'), array_column($orphans, 'file_reference'), 'Leftover replaced takes are orphans.');

// Recordings page: prominent notice, honest when no period is known.
$retentionView = $view;
$retentionView['error'] = '';
$retentionView['retentionDays'] = 60;
$html = (new MediaRecordingQuestion_RecordingsPage($echo))->render($retentionView);
assertSameValue(true, strpos($html, 'data-mrq-retention-notice') < strpos($html, 'data-mrq-recordings-table') && strpos($html, 'Recordings are deleted automatically 60 days after upload.') !== false, 'The notice comes before the table.');
$retentionView['retentionDays'] = 0;
$html = (new MediaRecordingQuestion_RecordingsPage($echo))->render($retentionView);
assertSameValue(true, strpos($html, 'reports no automatic deletion period') !== false, 'No number is invented.');
