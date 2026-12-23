<?php

// SPDX-License-Identifier: GPL-3.0-only

// Published scripts: a new version gets a new address even when only a file
// inside changed, every version is complete, and an unchanged one is reused.

require_once dirname(__DIR__, 2) . '/plugin/MediaRecordingQuestion/services/AssetPublisher.php';

$assetsRoot = sys_get_temp_dir() . '/mrq-assets-' . bin2hex(random_bytes(6));
mkdir($assetsRoot . '/source/js', 0777, true);
mkdir($assetsRoot . '/public');
file_put_contents($assetsRoot . '/source/js/recorder.js', 'first');
$directoryTime = filemtime($assetsRoot . '/source');

$firstVersion = MediaRecordingQuestion_AssetPublisher::publish($assetsRoot . '/source', $assetsRoot . '/public');
assertSameValue('first', file_get_contents($assetsRoot . '/public/' . $firstVersion . '/js/recorder.js'), 'The files are published.');
assertSameValue($firstVersion, MediaRecordingQuestion_AssetPublisher::publish($assetsRoot . '/source', $assetsRoot . '/public'), 'The same version keeps its address.');

file_put_contents($assetsRoot . '/source/js/recorder.js', 'other');
touch($assetsRoot . '/source/js/recorder.js', $directoryTime);
touch($assetsRoot . '/source', $directoryTime);
$secondVersion = MediaRecordingQuestion_AssetPublisher::publish($assetsRoot . '/source', $assetsRoot . '/public');
assertTrue($secondVersion !== $firstVersion, 'A replaced file gives a new address, whatever its size and times are.');
assertSameValue('other', file_get_contents($assetsRoot . '/public/' . $secondVersion . '/js/recorder.js'), 'The new version has the new file.');
assertSameValue('first', file_get_contents($assetsRoot . '/public/' . $firstVersion . '/js/recorder.js'), 'Pages that are still open keep their version.');

$published = array_values(array_diff(scandir($assetsRoot . '/public'), array('.', '..')));
sort($published);
$expectedVersions = array($firstVersion, $secondVersion);
sort($expectedVersions);
assertSameValue($expectedVersions, $published, 'No partial copies stay behind.');

$publishError = '';
try {
    MediaRecordingQuestion_AssetPublisher::publish($assetsRoot . '/source', $assetsRoot . '/source/js/recorder.js');
} catch (RuntimeException $exception) {
    $publishError = $exception->getMessage();
}
assertTrue(strpos($publishError, 'Cannot publish the recorder assets') === 0, 'A directory that is not writable is reported.');
