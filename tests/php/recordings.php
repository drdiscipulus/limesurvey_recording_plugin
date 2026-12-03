<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Recordings page: admin grant contract with the upload service, the
 * server-to-server client and the page markup. Included by run.php.
 */

require_once __DIR__ . '/../../upload-service/php/src/autoload.php';

$recordingsSecret = str_repeat('recordings-secret-', 3);

// The grant the plugin issues is accepted by the service's own guard, for
// exactly one survey and action, and is rejected as an upload grant.
putenv('MEDIA_RECORDING_UPLOAD_SIGNING_SECRET=' . $recordingsSecret);
putenv('MEDIA_RECORDING_ALLOWED_ORIGINS=https://survey.example.test');
putenv('MEDIA_RECORDING_RETENTION_DAYS=30');
putenv('MEDIA_RECORDING_MEDIA_PROCESSING=0'); // the service tests check ffmpeg
$serviceRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mrq-plugin-admin-' . bin2hex(random_bytes(4));
putenv('MEDIA_RECORDING_STORAGE_ROOT=' . $serviceRoot . DIRECTORY_SEPARATOR . 'media');
putenv('MEDIA_RECORDING_STATE_ROOT=' . $serviceRoot . DIRECTORY_SEPARATOR . 'state');
$grant = (new MediaRecordingQuestion_AdminGrant($recordingsSecret))->create(42, 'list', 5);
$bearer = function ($token) {
    return \MediaRecordingUpload\Http\Request::fromArrays('GET', '/', array(), array(), array('HTTP_AUTHORIZATION' => 'Bearer ' . $token));
};
$guard = new \MediaRecordingUpload\Security\AdminGrantGuard(new \MediaRecordingUpload\Config());
$accepted = $guard->authorize($bearer($grant), '42', 'list');
assertSameValue(array('42', 'list', '5'), array($accepted['survey_id'], $accepted['action'], $accepted['user_id']), 'The service accepts the plugin admin grant.');
foreach (array(array('43', 'list'), array('42', 'download')) as $scope) {
    $rejected = '';
    try {
        $guard->authorize($bearer($grant), $scope[0], $scope[1]);
    } catch (\MediaRecordingUpload\HttpException $exception) {
        $rejected = $exception->getErrorCode();
    }
    assertSameValue('ADMIN_SCOPE_MISMATCH', $rejected, 'An admin grant covers one survey and one action.');
}
$asUpload = '';
try {
    (new \MediaRecordingUpload\Security\AuthGuard(new \MediaRecordingUpload\Config()))->authorize($bearer($grant));
} catch (\MediaRecordingUpload\HttpException $exception) {
    $asUpload = $exception->getErrorCode();
}
assertSameValue('UNAUTHORIZED', $asUpload, 'An admin grant is never an upload grant.');
$claims = json_decode(base64_decode(strtr(explode('.', $grant)[1], '-_', '+/')), true);
assertSameValue(60, $claims['exp'] - $claims['iat'], 'Admin grants live 60 seconds.');
assertSameValue('', (new MediaRecordingQuestion_AdminGrant('short'))->create(42, 'list', 5), 'No grant without a usable secret.');
assertSameValue('', (new MediaRecordingQuestion_AdminGrant($recordingsSecret))->create(42, 'upload', 5), 'No grant for unknown actions.');

// Internal service URL: explicit setting, else the upload endpoint without its path.
putenv('MEDIA_RECORDING_SERVICE_INTERNAL_URL');
putenv('MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT=https://survey.example.test/mrq-upload/api/v1/recordings');
$configuration = new MediaRecordingQuestion_UploadConfiguration();
assertSameValue('https://survey.example.test/mrq-upload', $configuration->serviceUrl(), 'The service URL defaults to the upload endpoint base.');
putenv('MEDIA_RECORDING_SERVICE_INTERNAL_URL=http://media-recording-upload/');
assertSameValue('http://media-recording-upload', $configuration->serviceUrl(), 'The internal service URL wins.');
putenv('MEDIA_RECORDING_SERVICE_INTERNAL_URL');
putenv('MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT');

// Client: grant only in the Authorization header, fixed paths, validated input.
$calls = array();
$transport = function ($method, $url, array $headers, $onHeaders, $onChunk, $timeout = 0, $body = '') use (&$calls) {
    $calls[] = array($method, $url, $headers, $body);
    if (strpos($url, '/media') !== false) {
        call_user_func($onHeaders, array('content-type' => 'audio/webm'));
        call_user_func($onChunk, 'AB');
        call_user_func($onChunk, 'CD');
        return array('status' => 200, 'body' => '');
    }
    if (strpos($url, '/recordings.zip') !== false) {
        return array('status' => 403, 'body' => '{"success":false,"error_code":"ADMIN_SCOPE_MISMATCH"}');
    }
    return array('status' => 200, 'body' => '{"success":true,"retention_days":30,"recordings":[]}');
};
$client = new MediaRecordingQuestion_RecordingsClient('http://service.internal/', function ($surveyId, $action) {
    return 'grant-' . $surveyId . '-' . $action;
}, $transport);
assertSameValue(30, $client->listRecordings(42, array(
    'question_id' => '7', 'page' => 2, 'per_page' => 25, 'search' => 'P 01', 'references' => array('rec_aaaaaaaaaa', '../bad', 'rec_bbbbbbbbbb'),
))['retention_days'], 'The list is decoded.');
assertSameValue(
    array('GET', 'http://service.internal/api/v1/admin/surveys/42/recordings?question_id=7&page=2&per_page=25&search=P+01&references=rec_aaaaaaaaaa%2Crec_bbbbbbbbbb'),
    array($calls[0][0], $calls[0][1]),
    'List URL with paging, search and only well-formed references.'
);
assertTrue(in_array('Authorization: Bearer grant-42-list', $calls[0][2], true), 'The grant travels in the Authorization header.');
$bytes = '';
$relayed = array();
$client->streamRecording(42, 'rec_s1_abcdefghijklmnopqrstuv_x', 12, function ($headers) use (&$relayed) {
    $relayed = $headers;
}, function ($chunk) use (&$bytes) {
    $bytes .= $chunk;
});
assertSameValue(array('ABCD', 'audio/webm'), array($bytes, $relayed['content-type']), 'Downloads are relayed chunk by chunk.');
assertSameValue('http://service.internal/api/v1/admin/surveys/42/recordings/rec_s1_abcdefghijklmnopqrstuv_x/media?response_id=12', end($calls)[1], 'The response ID names the download.');
foreach ($calls as $call) {
    assertTrue(strpos($call[1], 'grant-') === false, 'Grants never appear in URLs.');
}
$failure = function (callable $call) {
    try {
        $call();
    } catch (MediaRecordingQuestion_RecordingsException $exception) {
        return array($exception->getStatus(), $exception->getErrorCode());
    }
    return array(0, '');
};
assertSameValue(array(403, 'ADMIN_SCOPE_MISMATCH'), $failure(function () use ($client) {
    $client->streamArchive(42, '7', array('rec_aaaaaaaaaa', '../bad'), array('rec_aaaaaaaaaa' => 12, 'rec_bbbbbbbbbb' => 0, '../bad' => 3), function () {
    }, function () {
    });
}), 'Service errors keep their code.');
assertSameValue(
    array('POST', 'http://service.internal/api/v1/admin/surveys/42/recordings.zip?question_id=7', 'references=rec_aaaaaaaaaa&response_ids=rec_aaaaaaaaaa%3A12'),
    array(end($calls)[0], end($calls)[1], end($calls)[3]),
    'ZIPs are POSTed with the selection and the response IDs that name the entries; malformed pairs stay out.'
);
$before = count($calls);
assertSameValue(array(404, 'RECORDING_NOT_FOUND'), $failure(function () use ($client) {
    $client->deleteRecording(42, '../../etc/passwd');
}), 'Malformed references never reach the service.');
assertSameValue($before, count($calls), 'No request for a malformed reference.');
$unconfigured = new MediaRecordingQuestion_RecordingsClient('', function () {
    return 'grant';
}, $transport);
assertSameValue(array(0, 'NOT_CONFIGURED'), $failure(function () use ($unconfigured) {
    $unconfigured->listRecordings(42);
}), 'A missing service URL is reported.');

// Page markup.
$now = strtotime('2026-11-30T12:00:00Z');
$recording = function ($reference, $due, array $extra = array()) {
    return $extra + array(
        'file_reference' => $reference, 'question_id' => '7', 'question_code' => 'AUDIO1',
        'created_at' => '2026-11-01T10:00:00Z', 'file_size' => 2048, 'duration_ms' => 61000, 'status' => 'active',
        'deletion_due_at' => $due, 'media_available' => true,
    );
};
$pageUrl = function (array $overrides) {
    return '/page?' . http_build_query(array_merge(array('question' => '', 'response' => '12', 'sort' => '', 'page' => 3, 'per_page' => 20), $overrides));
};
$view = array(
    'surveyId' => 42, 'retentionDays' => 30, 'canDelete' => false, 'now' => $now, 'error' => '',
    'flash' => '', 'csrfName' => 'YII_CSRF_TOKEN', 'csrfToken' => 'csrf"value',
    'total' => 130, 'pages' => 7,
    'filters' => array('question' => '', 'response' => '12', 'sort' => 'uploaded.desc', 'page' => 3, 'perPage' => 20),
    'questions' => array(array('question_id' => '7', 'question_code' => 'AUDIO1'), array('question_id' => '8', 'question_code' => 'AUDIO2')),
    'recordingQuestions' => array(
        array('questionId' => 7, 'code' => 'AUDIO1', 'media' => 'audio', 'quality' => 'standard', 'maxDurationSeconds' => 120, 'sizeProblem' => null),
        array('questionId' => 8, 'code' => 'AUDIO2', 'media' => 'audio', 'quality' => 'high', 'maxDurationSeconds' => 120, 'sizeProblem' => null),
    ),
    'responseIds' => array('rec_aaaaaaaaaa' => 12),
    'recordings' => array(
        $recording('rec_aaaaaaaaaa', '2026-12-31T10:00:00Z'),
        $recording('rec_bbbbbbbbbb', '2026-12-05T10:00:00Z', array('question_code' => 'A<1>')),
    ),
    'urls' => array(
        'page' => $pageUrl,
        'download' => function ($reference) {
            return '/download?reference=' . $reference;
        },
        'archive' => '/archive?surveyId=42',
        'archiveSelected' => '/archive',
        'delete' => '/delete',
        'form' => '/form',
        'formParams' => array('sa' => 'sidebody', 'surveyId' => 42),
        'responses' => '/responses?surveyId=42',
    ),
);
$page = new MediaRecordingQuestion_RecordingsPage(function ($text) {
    return $text;
});
$html = $page->render($view);
assertTrue(strpos($html, 'Recordings are deleted automatically 30 days after upload.') !== false, 'The retention period is stated.');
assertTrue(strpos($html, 'data-mrq-retention-notice') < strpos($html, 'data-mrq-archive') && strpos($html, 'data-mrq-archive') < strpos($html, 'data-mrq-recordings-table'), 'One line on top: retention and the ZIP of everything.');
assertTrue(strpos($html, 'href="/archive?surveyId=42"') !== false && strpos($html, 'btn-success') === false, 'The ZIP button uses a standard style.');
assertTrue(strpos($html, 'A&lt;1&gt;') !== false && strpos($html, 'A<1>') === false, 'Values are escaped.');
assertTrue(strpos($html, 'Identity') === false && strpos($html, 'name="identity"') === false, 'No identity column or filter.');
assertTrue(strpos($html, 'data-mrq-days-left="31" title="in 31 days">2026-12-31</span>') !== false, 'Deleted on shows the date, the remaining days as tooltip.');
// Times are shown in the configured zone, and the headers name it.
assertTrue(substr_count($html, 'data-mrq-timezone>(UTC)<') === 2, 'Uploaded and Deleted on name their time zone (UTC by default).');
assertTrue(strpos($html, '2026-11-01 10:00') !== false, 'Upload times in UTC by default.');
$berlin = $page->render(array_merge($view, array('timezone' => 'Europe/Berlin')));
assertTrue(strpos($berlin, '2026-11-01 11:00') !== false && strpos($berlin, 'data-mrq-timezone>(Europe/Berlin)<') !== false, 'Times follow the configured zone.');
putenv('MEDIA_RECORDING_DISPLAY_TIMEZONE=Europe/Berlin');
assertSameValue('Europe/Berlin', (new MediaRecordingQuestion_UploadConfiguration())->displayTimezone(), 'The display zone comes from the environment.');
putenv('MEDIA_RECORDING_DISPLAY_TIMEZONE=Mars/Olympus');
assertSameValue('UTC', (new MediaRecordingQuestion_UploadConfiguration())->displayTimezone(), 'An unknown zone falls back to UTC.');
putenv('MEDIA_RECORDING_DISPLAY_TIMEZONE');
assertTrue(preg_match('/data-mrq-days-left="5" title="in 5 days" class="[^"]*mrq-recordings__due--soon/', $html) === 1, 'Five remaining days are highlighted.');
assertTrue(strpos($html, '>Status<') === false, 'No status column.');
assertTrue(strpos($html, 'data-mrq-recording-questions') === false && strpos($html, 'btn-primary') === false, 'No badge row, no filter buttons.');
assertTrue(strpos($html, '<option value="8" data-mrq-filter="8" data-mrq-recording-question="AUDIO2">AUDIO2 (Audio recording, High)</option>') !== false, 'The question filter names medium and quality.');
assertTrue(strpos($html, 'name="response" maxlength="10" aria-label="Response ID" value="12"') !== false, 'The response ID filter keeps its value.');
assertTrue(strpos($html, 'name="response"') !== false && strpos($html, '<tr class="filters">') !== false, 'Filters are a row under the headers, as in LimeSurvey.');
assertTrue(strpos($html, '<input type="hidden" name="sa" value="sidebody">') !== false && strpos($html, '<input type="hidden" name="sort" value="uploaded.desc">') !== false, 'The filter form keeps the plugin route and sort.');
assertTrue(strpos($html, 'data-mrq-sort="uploaded" aria-sort="descending"') !== false, 'The current sort is marked.');
assertTrue(strpos($html, 'href="/page?question=&amp;response=12&amp;sort=uploaded.asc&amp;page=1&amp;per_page=20"') !== false, 'Clicking the sorted column reverses it and starts at page 1.');
assertTrue(strpos($html, 'data-mrq-sort="response"') !== false && strpos($html, 'sort=response.asc') !== false, 'Response IDs sort ascending first.');
assertSameValue(2, substr_count($html, 'data-mrq-download'), 'Every row has Download in its action menu.');
assertSameValue(1, substr_count($html, 'ls-action_dropdown') === 2 ? 1 : 0, 'One action menu per row.');
assertSameValue(0, substr_count($html, 'data-mrq-delete data-confirm'), 'No delete without delete permission.');
assertTrue(strpos($html, 'data-mrq-bulk-delete') === false && strpos($html, 'data-mrq-bulk-download') !== false, 'Without delete permission only the ZIP of the selection.');
assertTrue(strpos($html, '<td>12</td>') !== false, 'The LimeSurvey response ID is shown.');
assertTrue(strpos($html, 'Displaying 41-60 of 130 result(s).') !== false, 'The summary counts the page, as in LimeSurvey.');
assertTrue(preg_match('/<li class="page-item active"><a class="page-link" data-mrq-page="3" aria-current="page"/', $html) === 1, 'The current page is marked like in LimeSurvey grids.');
foreach (array(1, 2, 4, 5) as $number) {
    assertTrue(strpos($html, 'data-mrq-page="' . $number . '"') !== false, 'Pager links to page ' . $number);
}
assertTrue(strpos($html, 'page=4&amp;per_page=20') !== false && strpos($html, 'response=12') !== false, 'Pager links keep filters and page size.');
foreach (array(5, 10, 20, 50, 100, 250, 500) as $size) {
    assertTrue(strpos($html, '<option value="' . $size . '"' . ($size === 20 ? ' selected' : '') . '>' . $size . '</option>') !== false, 'Rows per page ' . $size);
}
assertTrue(strpos($html, 'data-mrq-select-all') !== false && substr_count($html, 'name="references[]"') === 2, 'Checkboxes with select-all.');
assertTrue(strpos($html, '&quot;responsesUrl&quot;:&quot;/responses?surveyId=42&quot;') !== false && strpos($html, '&quot;backLabel&quot;:&quot;Back to responses&quot;') !== false, 'Header data: back to the responses.');
assertTrue(strpos($html, '<script') === false, 'No inline script; the behaviour is a published asset.');
$view['canDelete'] = true;
$html = $page->render($view);
assertSameValue(2, substr_count($html, 'data-mrq-delete data-confirm'), 'Delete in the action menu with delete permission.');
assertTrue(strpos($html, 'data-mrq-bulk-delete') !== false, 'Delete selected with delete permission.');
assertTrue(strpos($html, 'name="YII_CSRF_TOKEN" value="csrf&quot;value"') !== false, 'The POST form carries the CSRF token.');
assertTrue(strpos($html, '<input type="hidden" name="page" value="3">') !== false && strpos($html, '<input type="hidden" name="response" value="12">') !== false, 'Deleting returns to the same list state.');
$single = $view;
$single['pages'] = 1;
$single['total'] = 2;
$single['filters']['page'] = 1;
assertTrue(strpos($page->render($single), 'data-mrq-pager') === false, 'No pager for a single page.');
$empty = $single;
$empty['recordings'] = array();
$empty['total'] = 0;
assertTrue(strpos($page->render($empty), 'data-mrq-recordings-empty') !== false && strpos($page->render($empty), 'Displaying 0-0 of 0 result(s).') !== false, 'An empty list keeps filters and footer.');
$unknown = $view;
$unknown['retentionDays'] = null;
assertTrue(strpos($page->render($unknown), 'could not be read from the upload service') !== false, 'An unknown retention period is said, not guessed.');
$view['error'] = 'Service <down>';
$html = $page->render($view);
assertTrue(strpos($html, 'Service &lt;down&gt;') !== false && strpos($html, 'data-mrq-recordings-table') === false, 'Errors replace the table.');

// Filtering and sorting (all recordings are fetched; the page is cut in the plugin).
$items = array(
    $recording('rec_one_aaaaaaaa', null, array('question_id' => '7', 'question_code' => 'B', 'created_at' => '2026-11-03T10:00:00Z', 'file_size' => 300, 'duration_ms' => 2000)),
    $recording('rec_two_aaaaaaaa', null, array('question_id' => '8', 'question_code' => 'A', 'created_at' => '2026-11-01T10:00:00Z', 'file_size' => 100, 'duration_ms' => 9000)),
    $recording('rec_three_aaaaaa', null, array('question_id' => '7', 'question_code' => 'B', 'created_at' => '2026-11-02T10:00:00Z', 'file_size' => 200, 'duration_ms' => 5000)),
);
$ids = array('rec_one_aaaaaaaa' => 9, 'rec_two_aaaaaaaa' => 3);
$base = array('question' => '', 'response' => '', 'sort' => 'uploaded.desc', 'page' => 1, 'perPage' => 20);
// Short names for the three references above.
$order = function (array $filters) use ($items, $ids) {
    return array_map(function ($reference) {
        return explode('_', $reference)[1];
    }, array_column(MediaRecordingQuestion_RecordingsQuery::filterAndSort($items, $ids, $filters), 'file_reference'));
};
assertSameValue(array('one', 'three', 'two'), $order($base), 'Newest upload first by default.');
assertSameValue(array('two', 'one', 'three'), $order(array('sort' => 'response.asc') + $base), 'Response ID ascending; recordings not saved in a response last.');
assertSameValue(array('two', 'one', 'three'), $order(array('sort' => 'question.asc') + $base), 'By question code.');
assertSameValue(array('one', 'three', 'two'), $order(array('sort' => 'size.desc') + $base), 'By size.');
assertSameValue(array('one', 'three', 'two'), $order(array('sort' => 'duration.asc') + $base), 'By duration.');
assertSameValue(array('one', 'three'), $order(array('question' => '7') + $base), 'Question filter.');
assertSameValue(array('one'), $order(array('response' => '9') + $base), 'Exact LimeSurvey response ID.');
assertSameValue(array(), $order(array('response' => '9', 'question' => '8') + $base), 'Filters combine.');

// German: every text the page and controller use has a translation in de.po
// (the .mo files are checked against it by npm run check:translations).
// Line endings are normalised first: a Windows checkout without the
// .gitattributes rule writes CRLF, and the pattern below expects LF.
$po = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../plugin/MediaRecordingQuestion/locale/de/de.po'));
preg_match_all('/^msgid "(.+)"\nmsgstr "(.+)"$/m', $po, $pairs);
$german = array_combine(array_map('stripcslashes', $pairs[1]), array_map('stripcslashes', $pairs[2]));
$sources = file_get_contents(__DIR__ . '/../../plugin/MediaRecordingQuestion/services/RecordingsPage.php')
    . file_get_contents(__DIR__ . '/../../plugin/MediaRecordingQuestion/services/RecordingsController.php');
preg_match_all('/\$this->(?:t|raw)\(\'([^\']+)\'\)/', $sources, $used);
$labels = array('Response ID', 'Question', 'Uploaded', 'Size', 'Duration', 'Deleted on', 'Audio recording', 'Video recording', 'High', 'Standard');
foreach (array_unique(array_merge($used[1], $labels)) as $text) {
    assertTrue(isset($german[$text]), 'German translation for: ' . $text);
}
$view['error'] = '';
$view['canDelete'] = true;
$html = (new MediaRecordingQuestion_RecordingsPage(function ($text) use ($german) {
    return isset($german[$text]) ? $german[$text] : $text;
}))->render($view);
foreach (array('Aufnahmen werden 30 Tage nach dem Hochladen automatisch gelöscht.', 'Gelöscht am', 'Antwort-ID',
    'Herunterladen', 'Diese Aufnahme endgültig löschen?', 'Alle Aufnahmen als ZIP herunterladen', 'Auswahl als ZIP herunterladen', 'Zurück zu den Antworten') as $text) {
    assertTrue(strpos($html, $text) !== false, 'German page shows: ' . $text);
}

// Plugin and upload service are deployed separately but must agree on these
// rules; a change on one side only fails here.
assertSameValue(\MediaRecordingUpload\Security\SignedFileReference::PATTERN, MediaRecordingQuestion_SignedFileReference::PATTERN, 'Both sides accept the same reference shape.');
$subjectForParity = str_repeat('s', 43);
$serviceReference = (new \MediaRecordingUpload\Security\SignedFileReference(new \MediaRecordingUpload\Config()))->create('42', '7', $subjectForParity);
assertSameValue(true, MediaRecordingQuestion_SignedFileReference::verifySigned($serviceReference, $recordingsSecret, 42, 7, $subjectForParity), 'The plugin verifies references the service signs.');
assertSameValue(false, MediaRecordingQuestion_SignedFileReference::verifySigned($serviceReference, $recordingsSecret, 42, 8, $subjectForParity), 'A reference is bound to its question.');

// Grants for one recording name it; the service accepts them only for that recording.
$refGrant = (new MediaRecordingQuestion_AdminGrant($recordingsSecret))->create(42, 'delete', 5, $serviceReference);
$refGuard = new \MediaRecordingUpload\Security\AdminGrantGuard(new \MediaRecordingUpload\Config());
$refBearer = \MediaRecordingUpload\Http\Request::fromArrays('POST', '/', array(), array(), array('HTTP_AUTHORIZATION' => 'Bearer ' . $refGrant));
assertSameValue('delete', $refGuard->authorize($refBearer, '42', 'delete', $serviceReference)['action'], 'The service accepts a grant for its recording.');
$refRejected = '';
try {
    $refGuard->authorize($refBearer, '42', 'delete', 'rec_s1_' . str_repeat('b', 22) . substr($serviceReference, 29));
} catch (\MediaRecordingUpload\HttpException $exception) {
    $refRejected = $exception->getErrorCode();
}
assertSameValue('ADMIN_SCOPE_MISMATCH', $refRejected, 'A grant for one recording does not cover another.');
assertSameValue('', (new MediaRecordingQuestion_AdminGrant($recordingsSecret))->create(42, 'delete', 5, 'not-a-reference'), 'No grant for an invalid reference.');
foreach (array(array(), array('MEDIA_RECORDING_MAX_DURATION_SECONDS' => '120', 'MEDIA_RECORDING_VIDEO_HIGH_KBPS' => '3000', 'MEDIA_RECORDING_AUDIO_STANDARD_KBPS' => '32')) as $overrides) {
    foreach ($overrides as $name => $value) {
        putenv($name . '=' . $value);
    }
    $serviceLimits = new \MediaRecordingUpload\Service\RecordingLimits();
    foreach (array('audio', 'video') as $media) {
        foreach (array('standard', 'high') as $preset) {
            assertSameValue(
                $serviceLimits->maxBytes($media, $preset),
                MediaRecordingQuestion_QualityPresets::maxFileSizeBytes($media, $preset, MediaRecordingQuestion_QualityPresets::maxDurationCap()),
                "Plugin and service compute the same size ceiling for $media $preset."
            );
        }
    }
    foreach (array_keys($overrides) as $name) {
        putenv($name);
    }
}
