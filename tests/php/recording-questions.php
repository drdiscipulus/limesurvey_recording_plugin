<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Recording questions ("Record the answer" on Short free text), their
 * settings and the recorder shell. Included by run.php.
 */

// Marker: only core Short free text with audio/video selects a variant.
assertSameValue(MediaRecordingQuestion_QuestionVariant::AUDIO, MediaRecordingQuestion_QuestionVariant::fromMarker('S', 'shortfreetext', 'audio'), 'Audio marker.');
assertSameValue(MediaRecordingQuestion_QuestionVariant::VIDEO, MediaRecordingQuestion_QuestionVariant::fromMarker('S', '', ' video '), 'Video marker, untrimmed.');
foreach (array(array('S', 'shortfreetext', ''), array('S', 'shortfreetext', 'yes'), array('T', 'longfreetext', 'audio'), array('S', 'browserdetect', 'audio')) as $case) {
    assertSameValue(null, call_user_func_array(array('MediaRecordingQuestion_QuestionVariant', 'fromMarker'), $case), 'No recording for ' . json_encode($case));
}

// Question types "Audio/Video recording": the theme fixes the media and wins over a marker value.
$variant = 'MediaRecordingQuestion_QuestionVariant';
assertSameValue($variant::AUDIO, $variant::fromTheme('S', 'mediarecording_audio'), 'Audio question type.');
assertSameValue($variant::VIDEO, $variant::fromTheme('S', ' mediarecording_video '), 'Video question type, untrimmed.');
assertSameValue(null, $variant::fromTheme('T', 'mediarecording_audio'), 'Only on Short free text.');
assertSameValue(null, $variant::fromTheme('S', 'shortfreetext'), 'The core theme fixes nothing.');
// The marker counts only on the core theme, so a value left on a question type cannot contradict it.
assertSameValue(null, $variant::fromMarker('S', 'mediarecording_video', 'audio'), 'A leftover marker on a question type is ignored.');
assertSameValue($variant::AUDIO, $variant::fromMarker('S', 'shortfreetext', 'audio'), 'On the core theme the marker decides.');
assertSameValue(null, $variant::fromMarker('S', 'browserdetect', 'video'), 'Other themes do not record.');

// The bundled themes extend Short free text, carry their own name and are
// installed into the user theme directory once per content change.
$pluginDirectory = dirname(__DIR__, 2) . '/plugin/MediaRecordingQuestion';
foreach ($variant::themes() as $themeName => $themeVariant) {
    $xml = simplexml_load_file($pluginDirectory . '/question-themes/' . $themeName . '/' . MediaRecordingQuestion_QuestionThemeInstaller::XML_SUBPATH . '/config.xml');
    assertSameValue($themeName, (string) $xml->metadata->name, $themeName . ' config names itself.');
    assertSameValue('S', (string) $xml->metadata->questionType, $themeName . ' extends Short free text.');
    assertSameValue('Recordings', (string) $xml->metadata->group, $themeName . ' is grouped under Recordings.');
    // One attribute only (LimeSurvey 7.13 fails on an extended theme without any): "Record the answer" with its own media.
    assertSameValue(1, count($xml->attributes->attribute), $themeName . ' repeats only "Record the answer".');
    assertSameValue($variant::MARKER_ATTRIBUTE, (string) $xml->attributes->attribute->name, $themeName . ' attribute is the marker.');
    assertSameValue($variant::media($themeVariant), (string) $xml->attributes->attribute->default, $themeName . ' marker default is its media.');
    $preview = $pluginDirectory . '/question-themes/' . $themeName . '/' . MediaRecordingQuestion_QuestionThemeInstaller::XML_SUBPATH . '/assets/' . (string) $xml->files->preview->filename;
    assertTrue(is_file($preview) && getimagesize($preview) !== false, $themeName . ' has its preview picture for the type selector.');
}
// The two theme folders differ only in config.xml and the preview picture; the templates are the same.
foreach (array('answer.twig', 'answers.twig', 'text/item.twig') as $template) {
    $folder = $pluginDirectory . '/question-themes/%s/' . MediaRecordingQuestion_QuestionThemeInstaller::XML_SUBPATH . '/' . $template;
    assertSameValue(file_get_contents(sprintf($folder, 'mediarecording_audio')), file_get_contents(sprintf($folder, 'mediarecording_video')), $template . ' is the same in both themes.');
}
$installer = new class ($pluginDirectory, sys_get_temp_dir() . '/mrq-themes-' . getmypid()) extends MediaRecordingQuestion_QuestionThemeInstaller {
    /** @var string[] */
    public $registered = array();

    protected function isRegistered($name)
    {
        return in_array($name, $this->registered, true);
    }

    protected function register($name, $xmlDirectory)
    {
        assertTrue(is_file($xmlDirectory . '/config.xml'), $name . ' is registered from its copied config.xml.');
        $this->registered[] = $name;
    }
};
$targetRoot = sys_get_temp_dir() . '/mrq-themes-' . getmypid();
assertSameValue(array(), $installer->ensureInstalled(), 'Themes install without problems.');
assertSameValue(array('mediarecording_audio', 'mediarecording_video'), $installer->registered, 'Both themes are registered.');
assertTrue(is_file($targetRoot . '/mediarecording_video/' . MediaRecordingQuestion_QuestionThemeInstaller::XML_SUBPATH . '/text/item.twig'), 'Theme files are copied.');
assertSameValue(false, $installer->ensureTheme('mediarecording_video'), 'An unchanged installed theme is left alone.');
file_put_contents($targetRoot . '/mediarecording_video/' . MediaRecordingQuestion_QuestionThemeInstaller::FINGERPRINT_FILE, "old\n");
assertSameValue(true, $installer->ensureTheme('mediarecording_video'), 'Changed theme files are installed again.');
$cleanup = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($targetRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($cleanup as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($targetRoot);

// Shell: one template for both variants.
$shell = function (array $overrides) {
    return MediaRecordingQuestion_RecorderShell::render($overrides + array(
        'variant' => MediaRecordingQuestion_QuestionVariant::AUDIO, 'questionId' => 7, 'surveyId' => 8, 'questionCode' => 'Q"1',
        'value' => 'rec_x<y', 'required' => true, 'fieldName' => 'Q7',
    ));
};
$audio = $shell(array());
assertTrue(strpos($audio, 'data-mrq-variant="audiorecording"') !== false && strpos($audio, 'data-mrq-audio-preview') !== false, 'Audio shell.');
assertTrue(strpos($audio, '<video') === false && strpos($audio, '<!--') === false, 'Audio shell has no video block and no template comments.');
assertTrue(strpos($audio, 'name="Q7"') !== false && strpos($audio, 'id="answerQ7"') !== false, 'The hidden input keeps the answer field name.');
assertTrue(strpos($audio, 'value="rec_x&lt;y"') !== false && strpos($audio, 'data-mrq-question-code="Q&quot;1"') !== false, 'Values are escaped.');
assertTrue(strpos($audio, 'data-mrq-required="1"') !== false && strpos($audio, '{{') === false, 'All tokens are replaced.');
$video = $shell(array('variant' => MediaRecordingQuestion_QuestionVariant::VIDEO, 'required' => false));
assertTrue(strpos($video, 'data-mrq-video-live') !== false && strpos($video, 'data-mrq-video-recorded') !== false && strpos($video, '<audio') === false, 'Video shell.');
assertTrue(strpos($video, 'data-mrq-required="0"') !== false && strpos($video, 'Video recording controls') !== false, 'Video labels.');
$unknown = '';
try {
    $shell(array('variant' => 'text'));
} catch (InvalidArgumentException $exception) {
    $unknown = 'rejected';
}
assertSameValue('rejected', $unknown, 'Unknown variants are rejected.');

// Every recording setting is complete: input type, caption, help and a
// default that is one of its options.
$definitions = MediaRecordingQuestion_RecordingAttributes::definitions();
assertSameValue(MediaRecordingQuestion_QuestionVariant::MARKER_ATTRIBUTE, array_keys($definitions)[0], '"Record the answer" comes first.');
foreach ($definitions as $name => $definition) {
    assertTrue(strpos($name, 'mrq_') === 0, $name . ' uses the plugin prefix.');
    foreach (array('category', 'sortorder', 'inputtype', 'default', 'caption', 'help') as $key) {
        assertTrue(isset($definition[$key]), $name . ' has ' . $key . '.');
    }
    if (isset($definition['options'])) {
        assertTrue(array_key_exists($definition['default'], $definition['options']), $name . ' default is an option.');
    }
}
// One settings section: the technical check only applies to recording
// questions, so its settings come last in "Recording", after Quality.
$sortorders = array();
foreach ($definitions as $name => $definition) {
    assertSameValue('Recording', $definition['category'], $name . ' is in the section Recording.');
    $sortorders[$name] = $definition['sortorder'];
}
asort($sortorders);
assertSameValue(array('mrq_quality', 'mrq_technical_check', 'mrq_screenout_url'), array_slice(array_keys($sortorders), -3), 'Technical check and screen-out URL follow Quality.');
$forLimeSurvey = MediaRecordingQuestion_RecordingAttributes::forLimeSurvey(function ($text) {
    return 'T:' . $text;
});
assertSameValue('S', $forLimeSurvey['mrq_recording']['types'], 'Plugin attributes belong to Short free text.');
assertSameValue('T:Record the answer', $forLimeSurvey['mrq_recording']['caption'], 'Captions are translated.');
assertSameValue('T:Audio recording', $forLimeSurvey['mrq_recording']['options']['audio'], 'Options are translated.');

// Recordings page: overview of recording questions and recordings of questions that no longer record.
$pageView = $view;
$pageView['error'] = '';
$pageView['recordingQuestions'] = array(
    array('questionId' => 7, 'code' => 'AUDIO1', 'media' => 'audio', 'quality' => 'standard', 'maxDurationSeconds' => 120, 'sizeProblem' => null),
    array('questionId' => 9, 'code' => 'VOICE1', 'media' => 'video', 'quality' => 'high', 'maxDurationSeconds' => 180,
        'sizeProblem' => array('expectedBytes' => 57330000, 'limitBytes' => 52428800)),
);
$pageView['recordings'][0]['capture'] = array('preset' => 'high', 'width' => 1280, 'height' => 720, 'frameRate' => 29.97);
$pageView['recordings'][1]['capture'] = array('preset' => 'high', 'sampleRate' => 48000, 'channelCount' => 1,
    'echoCancellation' => false, 'noiseSuppression' => false, 'autoGainControl' => false);
$html = $page->render($pageView);
assertTrue(strpos($html, '>AUDIO1 (Audio recording, Standard)</option>') !== false, 'The question filter names medium and quality.');
assertTrue(strpos($html, 'VOICE1: up to 58 MB per recording at this quality and 180 seconds, but the upload limit is 53 MB.') !== false, 'Size problems are pointed out.');
assertTrue(strpos($html, 'title="Recorded with: High, 1280×720, 30 fps"') !== false, 'Delivered video settings are behind the info icon.');
assertTrue(strpos($html, 'title="Recorded with: High, 48 kHz mono, processing off"') !== false, 'Delivered audio settings are behind the info icon.');
assertTrue(strpos($html, 'These questions have recordings but no longer record: AUDIO2.') !== false, 'Question 8 has recordings but no longer records.');
$pageView['recordingQuestions'] = array();
assertTrue(strpos($page->render($pageView), 'data-mrq-no-recording-questions') !== false, 'A survey without recording questions is pointed out.');
