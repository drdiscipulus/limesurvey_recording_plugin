<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Admin\AdminApi;
use MediaRecordingUpload\Config;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Security\AuthGuard;
use MediaRecordingUpload\Service\CleanupService;
use MediaRecordingUpload\Service\RecordingStorage;
use MediaRecordingUpload\Service\UploadValidator;
use MediaRecordingUpload\Service\ZipStreamWriter;

/*
 * Admin routes of the Recordings page (AdminApi, AdminGrantGuard).
 * Registered with test(); tests/run.php runs them.
 */
test('admin grants are scoped to one survey and action and never interchangeable with upload grants', function () use ($secret): void {
    $api = new AdminApi(new Config());
    $list = '/api/v1/admin/surveys/123/recordings';
    assertSame(200, $api->handle(adminRequest('GET', $list, adminGrant(array(), $secret)))->getStatus());

    $cases = array(
        'ADMIN_SCOPE_MISMATCH' => array(adminGrant(array('sid' => '124'), $secret), adminGrant(array('act' => 'download'), $secret)),
        'ADMIN_GRANT_EXPIRED' => array(adminGrant(array('iat' => time() - 200, 'exp' => time() - 100), $secret)),
        'ADMIN_UNAUTHORIZED' => array(
            adminGrant(array('exp' => time() + 3600), $secret),                       // lifetime above 300 s
            adminGrant(array('aud' => 'other'), $secret),
            adminGrant(array('act' => 'upload'), $secret),
            adminGrant(array(), $secret, 'MRQ'),                                      // upload grant type
            adminGrant(array(), $secret, 'MRQ-ADMIN', $secret),                       // signed with the raw secret
            adminGrant(array(), str_repeat('other-secret-', 4)),
            signedGrant(array('iss' => 'MediaRecordingQuestion', 'ver' => 2, 'iat' => time(), 'exp' => time() + 600,
                'jti' => 'grant_12345678', 'sid' => '123', 'qid' => '456', 'qcode' => 'A1', 'med' => 'audio',
                'sub' => responseSubject()), $secret),
            'not-a-token',
        ),
    );
    foreach ($cases as $code => $tokens) {
        foreach ($tokens as $token) {
            assertThrows(fn () => $api->handle(adminRequest('GET', $list, $token)), HttpException::class, $code);
        }
    }
    assertThrows(fn () => $api->handle(Request::fromArrays('GET', $list)), HttpException::class, 'ADMIN_UNAUTHORIZED');
    assertThrows(
        fn () => $api->handle(adminRequest('GET', $list, adminGrant(array(), $secret), array(), array('HTTP_ORIGIN' => 'https://survey.example.test'))),
        HttpException::class,
        'ADMIN_BROWSER_REQUEST_REFUSED'
    );

    // The other direction: an admin grant is no upload grant.
    $asUpload = Request::fromArrays('POST', '/api/v1/recordings', array(), array(), array('HTTP_AUTHORIZATION' => 'Bearer ' . adminGrant(array(), $secret)));
    assertThrows(fn () => (new AuthGuard(new Config()))->authorize($asUpload), HttpException::class, 'UNAUTHORIZED');
});

test('admin list, download and delete stay inside the granted survey and storage root', function () use ($temporaryRoot, $secret): void {
    $mine = storeRecording($temporaryRoot, '321', '11', 'AUDIO1', str_repeat('a', 100));
    $other = storeRecording($temporaryRoot, '322', '11', 'AUDIO1', str_repeat('b', 100));
    $api = new AdminApi(new Config());

    $response = $api->handle(adminRequest('GET', '/api/v1/admin/surveys/321/recordings', adminGrant(array('sid' => '321'), $secret)));
    $payload = $response->getJson();
    assertSame(1, $payload['retention_days']);
    $references = array_column($payload['recordings'], 'file_reference');
    assertTrue(in_array($mine['file_reference'], $references, true) && !in_array($other['file_reference'], $references, true));
    $item = $payload['recordings'][array_search($mine['file_reference'], $references, true)];
    assertSame(array('AUDIO1', 1500, 'active', true), array($item['question_code'], $item['duration_ms'], $item['status'], $item['media_available']));
    assertTrue(!isset($item['media_path']) && !isset($item['subject']) && !isset($item['identity']), 'The list exposes no paths, subjects or identities.');

    $download = fn (string $sid, string $ref, array $query = array()) => $api->handle(adminRequest('GET', "/api/v1/admin/surveys/$sid/recordings/$ref/media", adminGrant(array('sid' => $sid, 'act' => 'download', 'ref' => $ref), $secret), $query));
    $file = $download('321', $mine['file_reference'], array('response_id' => '41'));
    assertSame('audio/webm', $file->getHeaders()['Content-Type']);
    assertSame('attachment; filename="41_AUDIO1.webm"', $file->getHeaders()['Content-Disposition'], 'Named by LimeSurvey response ID and question code.');
    assertSame("\x1A\x45\xDF\xA3" . str_repeat('a', 100), responseBody($file));
    $unsaved = $download('321', $mine['file_reference'])->getHeaders()['Content-Disposition'];
    assertSame('attachment; filename="no-response_AUDIO1_' . substr($mine['file_reference'], 7, 22) . '.webm"', $unsaved, 'Without a submitted response.');
    assertThrows(fn () => $download('321', $mine['file_reference'], array('response_id' => '0')), HttpException::class, 'INVALID_RESPONSE_IDS');
    assertThrows(fn () => $download('321', $other['file_reference']), HttpException::class, 'RECORDING_NOT_FOUND');

    // A grant for one recording covers only that recording, and a survey-wide
    // grant covers no single recording.
    $media = "/api/v1/admin/surveys/321/recordings/{$mine['file_reference']}/media";
    foreach (array(
        adminGrant(array('sid' => '321', 'act' => 'download'), $secret),
        adminGrant(array('sid' => '321', 'act' => 'download', 'ref' => $other['file_reference']), $secret),
    ) as $grant) {
        assertThrows(fn () => $api->handle(adminRequest('GET', $media, $grant)), HttpException::class, 'ADMIN_SCOPE_MISMATCH');
    }
    assertThrows(
        fn () => $api->handle(adminRequest('GET', '/api/v1/admin/surveys/321/recordings', adminGrant(array('sid' => '321', 'ref' => $mine['file_reference']), $secret))),
        HttpException::class,
        'ADMIN_SCOPE_MISMATCH'
    );

    foreach (array(
        '/api/v1/admin/surveys/321/recordings/../322/recordings',
        '/api/v1/admin/surveys/321/recordings/rec_..%2F..%2Fetc/media',
        '/api/v1/admin/surveys/321/recordings/' . $mine['file_reference'] . '/../media',
        '/api/v1/admin/surveys/0321/recordings',
    ) as $path) {
        assertThrows(fn () => $api->handle(adminRequest('GET', $path, adminGrant(array('sid' => '321', 'act' => 'download'), $secret))), HttpException::class, 'NOT_FOUND');
    }
    // Tampered metadata pointing outside the storage root is never served.
    $tampered = $mine;
    $tampered['media_path'] = '../../state/metadata/' . $mine['file_reference'] . '.json';
    (new RecordingStorage(new Config()))->saveMetadata($tampered);
    assertThrows(fn () => $download('321', $mine['file_reference']), HttpException::class, 'RECORDING_NOT_FOUND');
    (new RecordingStorage(new Config()))->saveMetadata($mine);
    assertThrows(
        fn () => $api->handle(adminRequest('GET', '/api/v1/admin/surveys/321/recordings', adminGrant(array('sid' => '321'), $secret), array('question_id' => '1 OR 1'))),
        HttpException::class,
        'INVALID_QUESTION_FILTER'
    );

    $delete = fn (string $sid, string $ref, string $act = 'delete') => $api->handle(adminRequest('POST', "/api/v1/admin/surveys/$sid/recordings/$ref/delete", adminGrant(array('sid' => $sid, 'act' => $act, 'ref' => $ref), $secret)));
    assertThrows(fn () => $delete('321', $mine['file_reference'], 'download'), HttpException::class, 'ADMIN_SCOPE_MISMATCH');
    assertThrows(fn () => $delete('321', $other['file_reference']), HttpException::class, 'RECORDING_NOT_FOUND');
    $mediaPath = (new RecordingStorage(new Config()))->resolveMediaPath($mine);
    assertSame(true, $delete('321', $mine['file_reference'])->getJson()['deleted']);
    assertTrue(!is_file((string) $mediaPath));
    $tombstone = (new RecordingStorage(new Config()))->loadMetadata($mine['file_reference']);
    assertSame(array('deleted', 'admin:7'), array($tombstone['status'], $tombstone['deleted_by']));
    assertSame(true, $delete('321', $mine['file_reference'])->getJson()['deleted'], 'Retrying a deletion succeeds.');
    assertThrows(fn () => $download('321', $mine['file_reference']), HttpException::class, 'RECORDING_NOT_FOUND');
    $otherPath = (new RecordingStorage(new Config()))->resolveMediaPath($other);
    assertTrue(is_file((string) $otherPath), 'Other surveys are untouched.');
});

test('list and CSV show the deletion deadline from the cleanup rule', function () use ($temporaryRoot, $secret): void {
    env('MEDIA_RECORDING_RETENTION_DAYS', '60');
    $recording = storeRecording($temporaryRoot, '323', '12', 'AUDIO1', 'x');
    $recording['created_at'] = '2026-01-10T08:30:00+00:00';
    (new RecordingStorage(new Config()))->saveMetadata($recording);
    $api = new AdminApi(new Config());

    $payload = $api->handle(adminRequest('GET', '/api/v1/admin/surveys/323/recordings', adminGrant(array('sid' => '323'), $secret)))->getJson();
    assertSame(60, $payload['retention_days']);
    assertSame('2026-03-11T08:30:00Z', $payload['recordings'][0]['deletion_due_at']);

    // Same source of truth: cleanup keeps it until the deadline and deletes it after.
    $cleanup = new CleanupService(new Config());
    $due = strtotime('2026-03-11T08:30:00Z');
    $path = (new Config())->getMetadataRoot() . DIRECTORY_SEPARATOR . $recording['file_reference'] . '.json';
    assertSame($due, $cleanup->deletionDueAt($recording, $path));
    $before = $cleanup->run(true, $due - 1);
    $after = $cleanup->run(true, $due + 1);
    assertSame(1, $after['expired_recordings'] - $before['expired_recordings']);

    $zip = readZip(responseBody($api->handle(archiveRequest('323', array(), $secret))));
    $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($zip['recordings.csv'])));
    $column = array_search('deletion_due_at', $rows[0], true);
    assertSame('2026-03-11T08:30:00Z', $rows[1][$column]);
    env('MEDIA_RECORDING_RETENTION_DAYS', '1');
});

test('survey archives name files by response ID, add a CSV index and use ZIP64 records when needed', function () use ($temporaryRoot, $secret): void {
    $first = storeRecording($temporaryRoot, '324', '21', 'AUDIO1', str_repeat('1', 300));
    $second = storeRecording($temporaryRoot, '324', '22', '=SUM(1)', str_repeat('2', 300));
    $third = storeRecording($temporaryRoot, '324', '21', 'AUDIO1', str_repeat('3', 300)); // same response and question as $first
    $unsaved = storeRecording($temporaryRoot, '324', '21', 'AUDIO1', str_repeat('4', 300));
    $responseIds = $first['file_reference'] . ':101,' . $second['file_reference'] . ':102,' . $third['file_reference'] . ':101';
    $archive = function (array $fields, int $threshold = 0xFFFFFFFF) use ($secret): array {
        $response = (new AdminApi(new Config(), $threshold))->handle(archiveRequest('324', $fields, $secret));
        assertSame('application/zip', $response->getHeaders()['Content-Type']);
        $body = responseBody($response);
        assertSame((string) strlen($body), $response->getHeaders()['Content-Length'], 'The announced size is exact, so an interrupted download is noticed.');
        return readZip($body);
    };

    $files = $archive(array('response_ids' => $responseIds));
    assertSame(5, count($files));
    assertSame("\x1A\x45\xDF\xA3" . str_repeat('2', 300), $files['102_SUM-1.webm'], '<response ID>_<question code>, code made file-safe.');
    // Same upload second: either take may get the plain name, the other a reference suffix.
    $suffixed = fn (array $metadata) => '101_AUDIO1_' . substr($metadata['file_reference'], 7, 22) . '.webm';
    $plainIsFirst = $files['101_AUDIO1.webm'] === "\x1A\x45\xDF\xA3" . str_repeat('1', 300);
    assertTrue($plainIsFirst ? isset($files[$suffixed($third)]) : isset($files[$suffixed($first)]), 'Clashing names get a reference suffix.');
    assertTrue(isset($files['no-response_AUDIO1_' . substr($unsaved['file_reference'], 7, 22) . '.webm']), 'Recordings without a submitted response.');

    $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($files['recordings.csv'])));
    assertSame(array('zip_entry', 'file_reference', 'response_id', 'question_id', 'question_code'), array_slice($rows[0], 0, 5));
    assertTrue(!in_array('identity', $rows[0], true) && !in_array('respondent_id', $rows[0], true), 'The CSV holds no identities.');
    $byReference = array_column(array_slice($rows, 1), null, 1);
    assertSame('102', $byReference[$second['file_reference']][2]);
    assertSame('', $byReference[$unsaved['file_reference']][2]);
    assertSame("'=SUM(1)", $byReference[$second['file_reference']][4], 'Formula-like cells are made inert.');
    foreach (array_keys($files) as $name) {
        assertTrue(strpos($name, '/') === false && strpos($name, '..') === false && strpos($name, '"') === false);
    }

    assertSame(2, count($archive(array('question_id' => '22', 'response_ids' => $responseIds))));
    $zip64 = $archive(array('response_ids' => $responseIds), 200);
    assertSame(array_keys($files), array_keys($zip64));
    assertSame($files['102_SUM-1.webm'], $zip64['102_SUM-1.webm']);
    foreach (array('rec_x:1', $first['file_reference'] . ':abc', $first['file_reference']) as $invalid) {
        assertThrows(fn () => $archive(array('response_ids' => $invalid)), HttpException::class, 'INVALID_RESPONSE_IDS');
    }
});

test('the announced archive size is exact beyond the 65,535 entries and 4 GB of plain ZIP', function (): void {
    $sizes = array();
    $output = fopen('php://temp', 'w+b');
    $zip = new ZipStreamWriter($output);
    for ($number = 0; $number < 70000; $number++) {
        $sizes['entry-' . $number . '.webm'] = 3;
        $zip->addString('entry-' . $number . '.webm', 'abc', 0);
    }
    $zip->finish();
    assertSame(fstat($output)['size'], ZipStreamWriter::size($sizes));
    fclose($output);

    // Two files of 3 GB: the second starts and the directory lies beyond 4 GB.
    $gigabytes = 3 * 1024 ** 3;
    $plain = ZipStreamWriter::size(array('a.webm' => 1, 'b.webm' => 1));
    $large = ZipStreamWriter::size(array('a.webm' => $gigabytes, 'b.webm' => $gigabytes, 'c.webm' => 1));
    $third = $plain - ZipStreamWriter::size(array('a.webm' => 1));
    // One entry more, one ZIP64 offset field (12 bytes) and the two ZIP64 end records (76 bytes).
    assertSame($plain - 2 + 2 * $gigabytes + $third + 12 + 76, $large);
});

test('admin list pages newest first and filters by question and search', function () use ($temporaryRoot, $secret): void {
    $storage = new RecordingStorage(new Config());
    $references = array();
    for ($i = 1; $i <= 30; $i++) {
        $recording = storeRecording($temporaryRoot, '325', $i % 2 ? '31' : '32', $i % 2 ? 'AUDIO1' : 'AUDIO2', 'x');
        $recording['created_at'] = gmdate('c', strtotime('2026-11-01T00:00:00Z') + $i * 3600);
        $storage->saveMetadata($recording);
        $references[$i] = $recording['file_reference'];
    }
    $api = new AdminApi(new Config());
    $list = function (array $query) use ($api, $secret): array {
        return $api->handle(adminRequest('GET', '/api/v1/admin/surveys/325/recordings', adminGrant(array('sid' => '325'), $secret), $query))->getJson();
    };

    $first = $list(array('per_page' => '20'));
    assertSame(array(30, 1, 20, 2), array($first['total'], $first['page'], $first['per_page'], $first['pages']));
    assertSame(20, count($first['recordings']));
    assertSame($references[30], $first['recordings'][0]['file_reference'], 'Newest upload first.');
    assertSame(array(array('question_id' => '31', 'question_code' => 'AUDIO1'), array('question_id' => '32', 'question_code' => 'AUDIO2')), $first['questions']);
    $second = $list(array('per_page' => '20', 'page' => '2'));
    assertSame(array($references[10], $references[1]), array($second['recordings'][0]['file_reference'], $second['recordings'][9]['file_reference']));
    assertSame(2, $list(array('per_page' => '20', 'page' => '99'))['page'], 'Pages beyond the end show the last page.');
    assertSame(20, $list(array())['per_page'], 'Default page size is 20, as in LimeSurvey.');
    assertSame(30, count($list(array('per_page' => '500'))['recordings']), "LimeSurvey's 500 per page are accepted.");

    $audio2 = $list(array('question_id' => '32'));
    assertSame(15, $audio2['total']);
    assertSame(2, count($audio2['questions']), 'The question list ignores the filter.');
    $part = substr($references[12], 7, 22);
    assertSame(array($references[12]), array_column($list(array('search' => strtoupper($part)))['recordings'], 'file_reference'), 'Search matches part of the reference, case-insensitive.');
    assertSame(array($references[7], $references[3]), array_column($list(array('references' => $references[3] . ',' . $references[7]))['recordings'], 'file_reference'));
    assertSame(0, $list(array('question_id' => '32', 'references' => $references[3]))['total'], 'Filters combine.');

    foreach (array(array('per_page' => '15'), array('per_page' => '25'), array('per_page' => '50x'), array('per_page' => '1000'), array('page' => '0'), array('page' => '-1')) as $query) {
        assertThrows(fn () => $list($query), HttpException::class, 'INVALID_PAGING');
    }
    assertThrows(fn () => $list(array('search' => str_repeat('a', 101))), HttpException::class, 'INVALID_SEARCH');
    assertThrows(fn () => $list(array('search' => "a\nb")), HttpException::class, 'INVALID_SEARCH');
    assertThrows(fn () => $list(array('references' => '../x')), HttpException::class, 'INVALID_REFERENCE_FILTER');

    // The ZIP still covers every recording of the question, not one page.
    $zip = readZip(responseBody($api->handle(archiveRequest('325', array('question_id' => '31'), $secret))));
    assertSame(16, count($zip), '15 recordings plus recordings.csv.');

    // A selection: the references in the body; foreign or unknown ones are ignored.
    $selection = fn (string $references) => readZip(responseBody($api->handle(archiveRequest('325', array('references' => $references), $secret))));
    $zip = $selection($references[3] . ',' . $references[7] . ',rec_unknown_reference_x');
    assertSame(3, count($zip), 'Two selected recordings plus recordings.csv.');
    assertThrows(fn () => $selection('../x'), HttpException::class, 'INVALID_SELECTION');
    assertThrows(
        fn () => $api->handle(adminRequest('GET', '/api/v1/admin/surveys/325/recordings.zip', adminGrant(array('sid' => '325', 'act' => 'download'), $secret))),
        HttpException::class,
        'NOT_FOUND'
    );

    // A deleted recording disappears from the list.
    $api->handle(adminRequest('POST', '/api/v1/admin/surveys/325/recordings/' . $references[3] . '/delete', adminGrant(array('sid' => '325', 'act' => 'delete', 'ref' => $references[3]), $secret)));
    assertSame(29, $list(array())['total'], 'Deleted recordings are not listed.');
});

test('delivered capture settings are sanitized, stored, listed and exported', function () use ($temporaryRoot, $secret): void {
    $clean = UploadValidator::sanitizeCapture((string) json_encode(array(
        'preset' => 'high', 'width' => 1280.4, 'height' => '720', 'frameRate' => 29.97002, 'sampleRate' => 48000, 'channelCount' => 1,
        'echoCancellation' => false, 'noiseSuppression' => false, 'autoGainControl' => false,
        'deviceId' => 'secret-device', 'label' => 'Webcam of Jane', 'width2' => 5,
    )));
    assertSame(array('preset' => 'high', 'sampleRate' => 48000, 'channelCount' => 1, 'width' => 1280, 'height' => 720, 'frameRate' => 29.97,
        'echoCancellation' => false, 'noiseSuppression' => false, 'autoGainControl' => false), $clean);
    assertSame(array(), UploadValidator::sanitizeCapture('not json'));
    assertSame(array(), UploadValidator::sanitizeCapture((string) json_encode(array('preset' => 'ultra', 'width' => -1, 'frameRate' => 1000, 'echoCancellation' => 'yes'))));
    assertSame(array(), UploadValidator::sanitizeCapture(str_repeat('x', 3000)));

    $recording = storeRecording($temporaryRoot, '326', '41', 'VIDEO1', 'v');
    $recording['capture'] = $clean;
    $recording['quality_preset'] = 'high';
    (new RecordingStorage(new Config()))->saveMetadata($recording);
    $api = new AdminApi(new Config());
    $item = $api->handle(adminRequest('GET', '/api/v1/admin/surveys/326/recordings', adminGrant(array('sid' => '326'), $secret)))->getJson()['recordings'][0];
    assertSame($clean, $item['capture']);
    $zip = readZip(responseBody($api->handle(archiveRequest('326', array(), $secret))));
    $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($zip['recordings.csv'])));
    $row = array_combine($rows[0], $rows[1]);
    assertSame(array('high', '1280', '720', '29.97', '48000', '1', 'off', 'off', 'off'), array(
        $row['quality_preset'], $row['capture_width'], $row['capture_height'], $row['capture_frame_rate'], $row['capture_sample_rate'],
        $row['capture_channels'], $row['capture_echo_cancellation'], $row['capture_noise_suppression'], $row['capture_auto_gain_control'],
    ));

    // /health publishes the effective limits: the derived limit or PHP's, whichever is smaller.
    // An hour of Video High needs far more than any PHP limit, so PHP's limit wins there.
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', '3600');
    $phpLimit = min(array_filter(array_map(function ($setting) {
        $value = trim((string) ini_get($setting));
        $factor = array('K' => 1024, 'M' => 1048576, 'G' => 1073741824)[strtoupper(substr($value, -1))] ?? 1;
        return (int) $value * $factor;
    }, array('upload_max_filesize', 'post_max_size'))) ?: array(PHP_INT_MAX));
    $videoHighHour = (new \MediaRecordingUpload\Service\RecordingLimits())->mediaMaxBytes('video');
    assertSame(min($videoHighHour, $phpLimit), (new \MediaRecordingUpload\Service\UploadSizeLimits())->effectiveMaxBytes('video'));
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', null);
    assertSame(min((new \MediaRecordingUpload\Service\RecordingLimits())->mediaMaxBytes('audio'), $phpLimit), (new \MediaRecordingUpload\Service\UploadSizeLimits())->effectiveMaxBytes('audio'));
});
