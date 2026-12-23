<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Admin\AdminApi;
use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\Service\AtomicJsonStore;
use MediaRecordingUpload\Service\CleanupService;
use MediaRecordingUpload\Service\RecordingStorage;
use MediaRecordingUpload\Service\UploadValidator;

/*
 * No request and no cleanup touches a recording it has no right to: other
 * questions, other surveys, damaged state, recordings still within the
 * retention period.
 * Registered with test(); tests/run.php runs them.
 */

/** Upload $bytes that replace $previous, as question $questionId of survey 341. */
$replace = function (string $root, string $previous, string $questionId, string $authorization, string $subject): array {
    static $counter = 0;
    $counter++;
    $path = $root . DIRECTORY_SEPARATOR . 'replacement-' . $counter . '.webm';
    webmFixture($path);

    return (new RecordingStorage(new Config()))->storeUpload(array(
        'grant_id' => 'grant_replace_' . $counter, 'grant_expires_at' => time() + 600,
        'survey_id' => '341', 'question_id' => $questionId, 'question_code' => 'AUDIO1',
        'media_type' => 'audio', 'subject' => $subject, 'duration_ms' => 1000, 'mime_type' => 'audio/webm',
        'actual_file_size' => filesize($path), 'tmp_name' => $path, 'file_sha256' => hash_file('sha256', $path),
        'replace_existing' => true, 'previous_file_reference' => $previous,
        'previous_reference_authorization' => $authorization, 'idempotency_key' => 'replacement-' . $counter,
    ));
};

test('a take replaces only a current recording of the same question', function () use ($temporaryRoot, $replace): void {
    $storage = new RecordingStorage(new Config());
    $first = storeRecording($temporaryRoot, '341', '11', 'AUDIO1', 'take one');
    $second = storeRecording($temporaryRoot, '341', '11', 'AUDIO1', 'take two', $first['file_reference']);
    $refused = array(
        'another question' => array($second['file_reference'], '12', 'grant'),
        'a take that was replaced before' => array($first['file_reference'], '11', 'subject'),
        'an unknown recording' => array(str_replace('rec_s1_', 'rec_s1_x', substr($second['file_reference'], 0, -1)), '11', 'grant'),
    );
    foreach ($refused as $case => list($previous, $questionId, $authorization)) {
        assertThrows(fn () => $replace($temporaryRoot, $previous, $questionId, $authorization, responseSubject()), HttpException::class, 'REPLACEMENT_CONFLICT');
        assertSame('active', $storage->loadMetadata($second['file_reference'])['status'], $case);
    }
});

test('respondents delete only their own recording, and nothing without a valid reference', function () use ($temporaryRoot): void {
    $storage = new RecordingStorage(new Config());
    $own = storeRecording($temporaryRoot, '342', '11', 'AUDIO1', 'own');
    $grant = array('survey_id' => '342', 'question_id' => '11', 'subject' => responseSubject(), 'previous_file_reference' => '');
    foreach (array(array('survey_id' => '343'), array('question_id' => '12'), array('subject' => responseSubject('o'))) as $foreign) {
        assertThrows(fn () => $storage->deleteAuthorized($own['file_reference'], $foreign + $grant), HttpException::class, 'DELETE_FORBIDDEN');
    }
    foreach (array('../metadata/' . $own['file_reference'], '', 'rec_s1_unknown') as $reference) {
        assertThrows(fn () => $storage->deleteAuthorized($reference, $grant), HttpException::class, 'DELETE_FORBIDDEN');
    }
    assertTrue(is_file((string) $storage->resolveMediaPath($own)));
});

test('discarding replaced takes never leaves the question, even with damaged state', function () use ($temporaryRoot): void {
    $storage = new RecordingStorage(new Config());
    $foreign = array();
    foreach (array('other question' => array('344', '12'), 'other survey' => array('345', '11')) as $case => list($surveyId, $questionId)) {
        $foreign[$case] = storeRecording($temporaryRoot, $surveyId, $questionId, 'AUDIO1', $case);
        $foreign[$case]['status'] = 'superseded';
        $storage->saveMetadata($foreign[$case]);
    }
    foreach ($foreign as $case => $recording) {
        $final = storeRecording($temporaryRoot, '344', '11', 'AUDIO1', 'final');
        $final['replaces_file_reference'] = $recording['file_reference'];
        $storage->saveMetadata($final);
        assertSame(array(), $storage->discardReplaced('344', $final['file_reference'], '1')['deleted'], $case);
        assertTrue(is_file((string) $storage->resolveMediaPath($recording)), $case);
    }
});

test('a saved answer whose recording was deleted does not block a new upload', function () use ($temporaryRoot): void {
    $storage = new RecordingStorage(new Config());
    $deleted = storeRecording($temporaryRoot, '346', '11', 'AUDIO1', 'gone');
    $grant = array(
        'grant_id' => 'grant_deleted_1', 'expires_at' => time() + 600, 'survey_id' => '346', 'question_id' => '11', 'question_code' => 'AUDIO1',
        'media_type' => 'audio', 'subject' => responseSubject(), 'previous_file_reference' => $deleted['file_reference'],
    );
    $validate = function (array $grant) use ($temporaryRoot): array {
        $path = $temporaryRoot . DIRECTORY_SEPARATOR . 'after-deletion.webm';
        webmFixture($path);

        return (new UploadValidator(new Config()))->validateUploadRequest(Request::fromArrays(
            'POST',
            '/',
            array('duration_ms' => '100'),
            array('file' => array('name' => 'recording.webm', 'type' => 'audio/webm', 'tmp_name' => $path, 'error' => 0)),
            array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'after_deletion')
        ), $grant);
    };
    assertThrows(fn () => $validate($grant), HttpException::class, 'REPLACEMENT_CONFLICT'); // still there: the page must name it
    $storage->deleteAuthorized($deleted['file_reference'], $grant);
    $validated = $validate($grant);
    assertSame(array(false, ''), array($validated['replace_existing'], $validated['previous_file_reference']));
    foreach (array('survey_id' => '347', 'question_id' => '12') as $claim => $value) {
        assertThrows(fn () => $validate(array($claim => $value) + $grant), HttpException::class, 'REPLACEMENT_CONFLICT');
    }
});

test('the retention cleanup keeps every recording within its period, whatever else it finds', function () use ($temporaryRoot): void {
    $config = new Config();
    $storage = new RecordingStorage($config);
    $state = new AtomicJsonStore();
    $young = storeRecording($temporaryRoot, '348', '11', 'AUDIO1', 'young');
    $young['created_at'] = gmdate('c', time() - 86400 + 600);
    $storage->saveMetadata($young);
    // The files' own dates do not count: a restored backup may have set them.
    touch((string) $storage->resolveMediaPath($young), time() - 10 * 86400);
    $old = storeRecording($temporaryRoot, '348', '11', 'AUDIO1', 'old');
    $old['created_at'] = gmdate('c', time() - 86400 - 600);
    $storage->saveMetadata($old);
    // Damaged and foreign files in the state directory must not stop the run.
    foreach (array('000-damaged' => '{"file_ref', 'zzz-empty' => '{}') as $name => $content) {
        file_put_contents($config->getMetadataRoot() . "/$name.json", $content);
        touch($config->getMetadataRoot() . "/$name.json", time() - 10 * 86400);
    }
    $state->write($config->getGrantUseRoot() . '/current.json', array('expires_at' => time() - 1, 'committed_uploads' => 1));

    $stats = (new CleanupService($config, $state, $storage))->run(false);
    assertSame(array(2, 0), array($stats['invalid_state'], $stats['errors']));
    assertTrue(is_file((string) $storage->resolveMediaPath($young)), 'Within the period.');
    assertTrue($storage->loadMetadata($old['file_reference']) === null, 'Past the period.');
    assertTrue(is_file($config->getGrantUseRoot() . '/current.json'), 'A grant counts until its clock tolerance is over.');
    unlink($config->getGrantUseRoot() . '/current.json');
});

test('admin grants need every claim in its exact form', function () use ($secret): void {
    $api = new AdminApi(new Config());
    foreach (array('uid' => array('', 'admin', '1 OR 1'), 'jti' => array('', 'short', str_repeat('!', 20)), 'sid' => array('', '0x7b')) as $claim => $values) {
        foreach ($values as $value) {
            $token = adminGrant(array($claim => $value), $secret);
            assertThrows(fn () => $api->handle(adminRequest('GET', '/api/v1/admin/surveys/123/recordings', $token)), HttpException::class, 'ADMIN_UNAUTHORIZED');
        }
    }
});
