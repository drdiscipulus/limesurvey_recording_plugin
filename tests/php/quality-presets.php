<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Quality presets: what the browser is asked for, size limits, migration of
 * questions saved before presets. Included by run.php.
 */

$builderContext = array(
    'questionId' => 7, 'surveyId' => 8, 'questionCode' => 'V1', 'variant' => MediaRecordingQuestion_QuestionVariant::VIDEO,
    'required' => true, 'questionLanguage' => 'de', 'responseSubject' => 'subject-x', 'quality' => 'high',
);
$builderUpload = array('endpoint' => 'https://upload.example/api', 'securityReady' => true, 'configurationError' => '', 'authToken' => 'grant');
$build = function (array $context, array $attributes, array $upload = array()) use ($builderContext, $builderUpload) {
    return (new MediaRecordingQuestion_QuestionConfigBuilder())->build($context + $builderContext, $attributes, $upload + $builderUpload);
};

// Video High: 720p, 30 fps, 2.5 Mbit/s; its sound is Audio Standard.
$videoHigh = $build(array(), array('mrq_max_duration_seconds' => '90', 'mrq_allow_rerecord' => '0', 'mrq_technical_check' => '1'));
assertSameValue(array(1280, 720, 30, 2500000), array(
    $videoHigh['media']['video']['width'], $videoHigh['media']['video']['height'], $videoHigh['media']['video']['frameRate'],
    $videoHigh['media']['video']['videoBitsPerSecond'],
), 'Video High asks for 720p, 30 fps, 2.5 Mbit/s.');
assertSameValue(array(48000, true, true, true), array(
    $videoHigh['media']['audio']['bitsPerSecond'], $videoHigh['media']['audio']['echoCancellation'],
    $videoHigh['media']['audio']['noiseSuppression'], $videoHigh['media']['audio']['autoGainControl'],
), 'The sound of a video uses Audio Standard.');
assertSameValue(array(90, false, true, 3, 'high'), array(
    $videoHigh['constraints']['maxDurationSeconds'], $videoHigh['allowReRecord'], $videoHigh['technicalCheck']['enabled'],
    $videoHigh['technicalCheck']['minDurationSeconds'], $videoHigh['quality'],
), 'Duration, re-recording, technical check and quality reach the browser.');
assertSameValue(array(true, true), array($videoHigh['ui']['showTimer'], $videoHigh['ui']['showStatus']), 'Timer and status are always shown.');
// 90 s x (2.5 + 0.048) Mbit/s / 8 x 1.25 + 1 MiB
assertSameValue((int) ceil(2548000 / 8 * 90 * 1.25) + 1048576, $videoHigh['constraints']['maxFileSizeBytes'], 'Size limit = duration x bit rate x 1.25 + 1 MiB.');
assertSameValue('subject-x', $videoHigh['upload']['responseSubject'], 'The response subject is added to the upload settings.');
assertSameValue('grant', $videoHigh['upload']['authToken'], 'The upload grant reaches the browser.');

$videoStandard = $build(array('quality' => 'standard'), array());
assertSameValue(array(640, 360, 24, 500000, 180), array(
    $videoStandard['media']['video']['width'], $videoStandard['media']['video']['height'], $videoStandard['media']['video']['frameRate'],
    $videoStandard['media']['video']['videoBitsPerSecond'], $videoStandard['constraints']['maxDurationSeconds'],
), 'Video Standard asks for 360p, 24 fps, 500 kbit/s; empty duration means 180 s.');

$audioContext = array('variant' => MediaRecordingQuestion_QuestionVariant::AUDIO);
$audioStandard = $build($audioContext + array('quality' => 'standard'), array('mrq_max_duration_seconds' => ''));
assertSameValue(array(48000, 1, true, true, true, 120, array()), array(
    $audioStandard['media']['audio']['bitsPerSecond'], $audioStandard['media']['audio']['channelCount'],
    $audioStandard['media']['audio']['echoCancellation'], $audioStandard['media']['audio']['noiseSuppression'],
    $audioStandard['media']['audio']['autoGainControl'], $audioStandard['constraints']['maxDurationSeconds'], $audioStandard['media']['video'],
), 'Audio Standard: Opus mono 48 kbit/s with browser processing on; 120 s default.');
$audioHigh = $build($audioContext + array('quality' => 'high'), array());
assertSameValue(array(128000, false, false, false), array(
    $audioHigh['media']['audio']['bitsPerSecond'], $audioHigh['media']['audio']['echoCancellation'],
    $audioHigh['media']['audio']['noiseSuppression'], $audioHigh['media']['audio']['autoGainControl'],
), 'Audio High: 128 kbit/s, all browser processing off.');
assertSameValue('standard', $build($audioContext + array('quality' => 'ultra'), array())['quality'], 'Unknown presets fall back to Standard.');
assertSameValue(300, $build($audioContext, array('mrq_max_duration_seconds' => '99999'))['constraints']['maxDurationSeconds'], 'Durations are capped at the operator cap.');
assertSameValue(0, $build($audioContext, array())['constraints']['minDurationSeconds'], 'Without a minimum the minimum is 0.');
assertSameValue(20, $build($audioContext, array('mrq_min_duration_seconds' => '20'))['constraints']['minDurationSeconds'], 'The minimum duration is passed on.');
assertSameValue(120, $build($audioContext, array('mrq_min_duration_seconds' => '500'))['constraints']['minDurationSeconds'], 'The minimum never exceeds the maximum duration.');
assertSameValue(0, $build($audioContext, array('mrq_min_duration_seconds' => '-5'))['constraints']['minDurationSeconds'], 'Invalid minimum values are ignored.');
assertSameValue(
    array('seconds' => 300, 'requested' => 600, 'cap' => 300, 'clamped' => true),
    MediaRecordingQuestion_QuestionConfigBuilder::effectiveDuration(array('mrq_max_duration_seconds' => '600'), 'video', 'high'),
    'Longer durations are clamped and reported.'
);
assertSameValue(false, MediaRecordingQuestion_QuestionConfigBuilder::effectiveDuration(array('mrq_max_duration_seconds' => '300'), 'video', 'high')['clamped'], 'The cap itself is allowed.');
putenv('MEDIA_RECORDING_MAX_DURATION_SECONDS=600');
assertSameValue(600, $build($audioContext, array('mrq_max_duration_seconds' => '99999'))['constraints']['maxDurationSeconds'], 'Operators set the cap.');
putenv('MEDIA_RECORDING_MAX_DURATION_SECONDS');
$durationHelp = MediaRecordingQuestion_RecordingAttributes::forLimeSurvey(function ($text) {
    return $text;
})['mrq_max_duration_seconds']['help'];
assertTrue(strpos($durationHelp, 'On this server at most 300 seconds; longer values are shortened.') !== false, 'The duration help states the cap.');

// The upload grant carries the preset so the service can enforce duration and size.
$grantContext = array(
    'surveyId' => 8, 'questionId' => 7, 'questionCode' => 'V1', 'variant' => MediaRecordingQuestion_QuestionVariant::VIDEO,
    'responseSubject' => str_repeat('s', 43), 'quality' => 'high',
);
$grantToken = (new MediaRecordingQuestion_SignedUploadGrant(str_repeat('k', 32), 600))->create($grantContext);
$grantClaims = json_decode(base64_decode(strtr(explode('.', $grantToken)[1], '-_', '+/')), true);
assertSameValue('high', $grantClaims['qp'], 'The grant names the quality preset.');

// The service limit caps the browser's size limit.
$capped = $build(array(), array('mrq_max_duration_seconds' => '180'), array('maxBytes' => 50 * 1048576));
assertSameValue(50 * 1048576, $capped['constraints']['maxFileSizeBytes'], 'The upload service limit caps the size limit.');
assertTrue(!isset($capped['upload']['maxBytes']), 'The service limit is not passed on as an upload setting.');

// Operator overrides of the preset numbers.
putenv('MEDIA_RECORDING_AUDIO_STANDARD_KBPS=64');
putenv('MEDIA_RECORDING_VIDEO_HIGH_HEIGHT=1080');
putenv('MEDIA_RECORDING_VIDEO_HIGH_KBPS=999999');
assertSameValue(64000, MediaRecordingQuestion_QualityPresets::audio('standard')['bitsPerSecond'], 'Operators can change preset bit rates.');
assertSameValue(array(1920, 1080, 2500000), array(
    MediaRecordingQuestion_QualityPresets::video('high')['width'], MediaRecordingQuestion_QualityPresets::video('high')['height'],
    MediaRecordingQuestion_QualityPresets::video('high')['videoBitsPerSecond'],
), 'Overrides change the profile; out-of-range values are ignored.');
putenv('MEDIA_RECORDING_AUDIO_STANDARD_KBPS');
putenv('MEDIA_RECORDING_VIDEO_HIGH_HEIGHT');
putenv('MEDIA_RECORDING_VIDEO_HIGH_KBPS');

// Expected sizes per minute (nominal): the numbers quoted in the docs.
assertSameValue(360000, MediaRecordingQuestion_QualityPresets::bitsPerSecond('audio', 'standard') * 60 / 8, 'Audio Standard: 0.36 MB per minute.');
assertSameValue(19110000, MediaRecordingQuestion_QualityPresets::bitsPerSecond('video', 'high') * 60 / 8, 'Video High: about 19 MB per minute.');

// The preset of a question is its "Quality" attribute; anything else is Standard.
foreach (array(array(array('mrq_quality' => 'high'), 'high'), array(array('mrq_quality' => ' HIGH '), 'high'),
    array(array('mrq_quality' => 'standard'), 'standard'), array(array('mrq_quality' => 'ultra'), 'standard'), array(array(), 'standard')) as [$attributes, $expected]) {
    assertSameValue($expected, MediaRecordingQuestion_QualityPresets::ofQuestion($attributes), 'Preset of ' . json_encode($attributes));
}

// Size check: authors are warned before respondents hit the upload limit.
$limits = array('audio' => 10485760, 'video' => 52428800);
$problem = MediaRecordingQuestion_SizeCheck::problem('video', 'high', 180, $limits);
assertSameValue(array('expectedBytes' => 57330000, 'limitBytes' => 52428800), $problem, 'Video High for 3 minutes exceeds 50 MiB.');
assertSameValue(null, MediaRecordingQuestion_SizeCheck::problem('video', 'high', 120, $limits), 'Two minutes of Video High fit.');
assertSameValue(null, MediaRecordingQuestion_SizeCheck::problem('video', 'standard', 600, $limits), 'Ten minutes of Video Standard fit.');
assertSameValue(null, MediaRecordingQuestion_SizeCheck::problem('video', 'high', 3600, null), 'Unknown limits do not warn.');
assertSameValue('58 MB', MediaRecordingQuestion_ByteFormat::megabytesRoundedUp(57330000), 'Limits are shown in whole MB, rounded up.');
assertSameValue(array('3 KB', '1.5 MB', '2.1 GB'), array_map(array('MediaRecordingQuestion_ByteFormat', 'size'), array(2048, 1500000, 2100000000)), 'File sizes use decimal units.');

// The service publishes its limits on /health; the client reads them without a grant.
$healthClient = new MediaRecordingQuestion_RecordingsClient('http://service.internal', function () {
    return '';
}, function ($method, $url, array $headers) {
    return array('status' => 200, 'body' => $url === 'http://service.internal/health'
        ? '{"success":true,"limits":{"audio_max_bytes":10485760,"video_max_bytes":52428800}}' : '');
});
assertSameValue($limits, MediaRecordingQuestion_ServiceHealth::limits($healthClient->health()), 'Limits are read from /health.');
$downClient = new MediaRecordingQuestion_RecordingsClient('http://service.internal', function () {
    return '';
}, function () {
    throw new MediaRecordingQuestion_RecordingsException('down', 0, 'UNREACHABLE');
});
assertSameValue(null, MediaRecordingQuestion_ServiceHealth::limits($downClient->health()), 'An unreachable service means unknown limits.');

// Operator values come from the environment; invalid ones fall back to the default.
putenv('MEDIA_RECORDING_MAX_DURATION_SECONDS=200');
assertSameValue(200, MediaRecordingQuestion_QualityPresets::maxDurationCap(), 'The duration cap comes from the environment.');
putenv('MEDIA_RECORDING_MAX_DURATION_SECONDS');
putenv('MEDIA_RECORDING_VIDEO_HIGH_KBPS=lots');
assertSameValue(2500000, MediaRecordingQuestion_QualityPresets::video('high')['videoBitsPerSecond'], 'An invalid value falls back to the default.');
putenv('MEDIA_RECORDING_VIDEO_HIGH_KBPS');
assertSameValue(300, MediaRecordingQuestion_QualityPresets::maxDurationCap(), 'Without the variable the default applies.');
