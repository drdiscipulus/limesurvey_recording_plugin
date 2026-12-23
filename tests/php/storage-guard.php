<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Disk protection: entry decision, storage state from /health, one mail per
 * incident and the Recordings page banner. Included by run.php.
 */

// Entry decision: only new participants of active recording surveys while paused.
$newParticipant = array(
    'storagePaused' => true, 'surveyActive' => true, 'preview' => false, 'isPost' => false,
    'hasSessionStep' => false, 'hasResponseId' => false, 'resuming' => false,
    'tokenHasOpenResponse' => false, 'hasRecordingQuestion' => true,
);
assertSameValue(true, MediaRecordingQuestion_StorageGuard::blocksEntry($newParticipant), 'A new participant is refused while storage is paused.');
foreach (array(
    'storagePaused' => false, 'surveyActive' => false, 'preview' => true, 'isPost' => true,
    'hasSessionStep' => true, 'hasResponseId' => true, 'resuming' => true,
    'tokenHasOpenResponse' => true, 'hasRecordingQuestion' => false,
) as $fact => $value) {
    assertSameValue(false, MediaRecordingQuestion_StorageGuard::blocksEntry(array_merge($newParticipant, array($fact => $value))), 'Entry allowed when ' . $fact . ' is ' . var_export($value, true) . '.');
}
assertSameValue(true, MediaRecordingQuestion_StorageGuard::isPaused(array('state' => 'full')), 'Full storage also pauses entry.');
assertSameValue(false, MediaRecordingQuestion_StorageGuard::isPaused(array('state' => 'unknown')), 'Unknown never blocks.');
assertSameValue(false, MediaRecordingQuestion_StorageGuard::isPaused(null), 'An unreachable service never blocks.');
assertSameValue('4.2 GB', MediaRecordingQuestion_ByteFormat::gigabytes(4200000000), 'Gigabytes are decimal, like the setting.');

// The client reads the storage block of /health, with or without numbers.
$healthBody = '';
$healthClient = new MediaRecordingQuestion_RecordingsClient('http://media-recording-upload', function () {
    return '';
}, function ($method, $url, array $headers) use (&$healthBody) {
    assertSameValue('http://media-recording-upload/health', $url, 'Storage comes from /health.');
    return array('status' => 200, 'headers' => array(), 'body' => $healthBody);
});
$healthBody = json_encode(array('storage' => array('state' => 'paused', 'free_bytes' => 4000000000, 'pause_below_bytes' => 5000000000, 'reserve_bytes' => 1073741824)));
assertSameValue(array('state' => 'paused', 'free_bytes' => 4000000000, 'pause_below_bytes' => 5000000000, 'reserve_bytes' => 1073741824), MediaRecordingQuestion_ServiceHealth::storage($healthClient->health()), 'Storage numbers are read.');
$healthBody = json_encode(array('storage' => array('state' => 'ok')));
assertSameValue(array('state' => 'ok', 'free_bytes' => null, 'pause_below_bytes' => null, 'reserve_bytes' => null), MediaRecordingQuestion_ServiceHealth::storage($healthClient->health()), 'A proxied /health gives the state only.');
$healthBody = json_encode(array('status' => 'ready'));
assertSameValue(null, MediaRecordingQuestion_ServiceHealth::storage($healthClient->health()), 'An older service without storage is unknown.');
$healthBody = 'not json';
assertSameValue(null, MediaRecordingQuestion_ServiceHealth::storage($healthClient->health()), 'Garbage is unknown.');

// One mail per address and incident; ok closes the incident.
$stored = null;
$mails = array();
$sendResult = true;
$incident = new MediaRecordingQuestion_StorageIncident(function () use (&$stored) {
    return $stored;
}, function ($value) use (&$stored) {
    $stored = $value;
}, function ($to, $subject, $body) use (&$mails, &$sendResult) {
    $mails[] = array($to, $subject, $body);
    return $sendResult;
});
$compose = function (array $status) {
    return array('Storage ' . $status['state'], 'body');
};
$paused = array('state' => 'paused', 'free_bytes' => 4000000000, 'pause_below_bytes' => 5000000000, 'reserve_bytes' => 1000000000);
$recipients = array('site' => 'admin@example.test', 'survey:1' => 'Owner@example.test');
assertSameValue(array('site', 'survey:1'), $incident->observe($paused, $recipients, $compose), 'Site and survey admin are mailed when the incident starts.');
assertSameValue(array(), $incident->observe($paused, $recipients, $compose), 'No second mail in the same incident.');
assertSameValue(array('survey:2'), $incident->observe(array('state' => 'full') + $paused, array('site' => 'admin@example.test', 'survey:2' => 'other@example.test'), $compose), 'Another survey admin is mailed once; full continues the incident.');
assertSameValue(array(), $incident->observe($paused, array('site' => 'admin@example.test', 'survey:3' => 'ADMIN@example.test'), $compose), 'A survey admin who is the site admin gets no second mail.');
assertSameValue(3, count($mails), 'Three mails in one incident.');
assertSameValue(array(), $incident->observe(array('state' => 'unknown'), $recipients, $compose), 'Unknown changes nothing.');
assertSameValue(true, is_array($stored), 'Unknown keeps the incident open.');
$incident->observe(array('state' => 'ok'), $recipients, $compose);
assertSameValue(null, $stored, 'Ok closes the incident.');
$sendResult = false;
assertSameValue(array(), $incident->observe($paused, array('site' => 'admin@example.test'), $compose), 'A failed mail is not counted.');
$sendResult = true;
assertSameValue(array('site'), $incident->observe($paused, array('site' => 'admin@example.test'), $compose), 'A failed mail is retried at the next observation.');
assertSameValue(array(), $incident->observe(null, $recipients, $compose), 'No status, no mail.');

// Recordings page banner.
$bannerPage = new MediaRecordingQuestion_RecordingsPage(function ($text) {
    return $text;
});
// The page view of recordings.php, without its error.
$bannerView = $view;
$bannerView['error'] = '';
$html = $bannerPage->render($bannerView + array('storage' => $paused));
assertSameValue(true, strpos($html, 'data-mrq-storage="paused"') !== false && strpos($html, 'Free: 4.0 GB') !== false, 'Paused storage shows a warning with the numbers.');
$html = $bannerPage->render($bannerView + array('storage' => array('state' => 'full', 'free_bytes' => null, 'pause_below_bytes' => null, 'reserve_bytes' => null)));
assertSameValue(true, strpos($html, 'data-mrq-storage="full"') !== false && strpos($html, 'alert-danger') !== false, 'Full storage shows a danger banner.');
$html = $bannerPage->render($bannerView + array('storage' => array('state' => 'ok') + $paused));
assertSameValue(false, strpos($html, 'data-mrq-storage') !== false, 'No banner while storage is ok.');

// Orphans: old, active, unreferenced recordings of known questions only.
$old = gmdate('c', time() - 72 * 3600);
$young = gmdate('c', time() - 3600);
$recording = function ($reference, $questionId, $created, $status = 'active') {
    return array('file_reference' => $reference, 'question_id' => $questionId, 'created_at' => $created, 'status' => $status, 'file_size' => 10);
};
$orphans = MediaRecordingQuestion_OrphanCleanup::select(array(
    $recording('rec_orphan_aaaaaaaa', 7, $old),
    $recording('rec_submitted_aaaaa', 7, $old),
    $recording('rec_young_aaaaaaaaa', 7, $young),
    $recording('rec_deleted_aaaaaaa', 7, $old, 'deleted'),
    $recording('rec_otherq_aaaaaaaa', 99, $old),
    $recording('not-a-reference', 7, $old),
    $recording('rec_nodate_aaaaaaaa', 7, ''),
), array('rec_submitted_aaaaa' => true), array(7, 8), time() - 48 * 3600);
assertSameValue(array('rec_orphan_aaaaaaaa'), array_column($orphans, 'file_reference'), 'Only old, active, unreferenced recordings of known questions are orphans.');

// Archived response tables: the names LimeSurvey 7 gives them, this survey only, newest first.
assertSameValue(
    array('lime_old_responses_12_20261224090000', 'lime_old_responses_12_20260101080000'),
    MediaRecordingQuestion_ResponseArchives::select(array(
        'lime_responses_12', 'lime_old_responses_12_20260101080000', 'lime_old_responses_123_20260101080000',
        'lime_old_timings_12_20260101080000', 'other_old_responses_12_20260101080000', 'lime_old_responses_12_20261224090000',
    ), 'lime_', 12),
    'Archives of one survey, newest first.'
);
putenv('MEDIA_RECORDING_ORPHAN_HOURS');
assertSameValue(48, MediaRecordingQuestion_OrphanCleanup::configuredHours(), 'Orphans go after 48 hours by default.');
putenv('MEDIA_RECORDING_ORPHAN_HOURS=0');
assertSameValue(0, MediaRecordingQuestion_OrphanCleanup::configuredHours(), '0 switches the cleanup off.');
putenv('MEDIA_RECORDING_ORPHAN_HOURS=soon');
assertSameValue(48, MediaRecordingQuestion_OrphanCleanup::configuredHours(), 'Invalid values fall back to 48.');
putenv('MEDIA_RECORDING_ORPHAN_HOURS');
