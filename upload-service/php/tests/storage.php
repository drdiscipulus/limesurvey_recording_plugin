<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Admin\AdminApi;
use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Service\AtomicJsonStore;
use MediaRecordingUpload\Service\CleanupService;
use MediaRecordingUpload\Service\GrantUseStore;
use MediaRecordingUpload\Service\IdempotencyStore;
use MediaRecordingUpload\Service\RecordingStorage;
use MediaRecordingUpload\Security\Base64Url;

/*
 * Storage, idempotency, grant use and the retention cleanup.
 * Registered with test(); tests/run.php runs them.
 */
test('storage creates signed references and retains prior media through the retention window', function () use ($temporaryRoot, $secret): void {
    $storage = new RecordingStorage(new Config());
    $firstPath = $temporaryRoot . DIRECTORY_SEPARATOR . 'first.webm';
    webmFixture($firstPath);
    $base = array(
        'grant_id' => 'grant_storage_1', 'grant_expires_at' => time() + 600,
        'survey_id' => '123', 'question_id' => '456', 'question_code' => 'AUDIO1',
        'media_type' => 'audio', 'subject' => responseSubject(),
        'duration_ms' => 1000, 'mime_type' => 'audio/webm',
        'actual_file_size' => filesize($firstPath), 'tmp_name' => $firstPath,
        'replace_existing' => false, 'previous_file_reference' => '', 'file_sha256' => hash_file('sha256', $firstPath),
        'previous_reference_authorization' => '',
        'idempotency_key' => 'attempt-one',
    );
    $first = $storage->storeUpload($base);
    assertTrue((bool) preg_match('/^rec_s1_[A-Za-z0-9_-]{22}_[A-Za-z0-9_-]{43}$/', $first['file_reference']));
    assertSame(substr($first['file_reference'], 7, 22) . '.webm', $first['file_name'], 'Stored under its reference, nothing personal.');
    assertTrue(!isset($first['survey_id']) && !isset($first['storage_key']));

    $referenceBase = substr($first['file_reference'], 0, 29);
    $signature = substr($first['file_reference'], 30);
    $expected = Base64Url::encode(hash_hmac('sha256', 'v1|' . $referenceBase . '|123|456|' . responseSubject(), $secret, true));
    assertSame($expected, $signature);

    $firstMetadata = $storage->loadMetadata($first['file_reference']);
    assertTrue(is_array($firstMetadata));
    assertTrue(!isset($firstMetadata['token']) && !isset($firstMetadata['absolute_file_path']));
    assertSame('123/456/' . $first['file_name'], $firstMetadata['media_path']);
    assertTrue(!isset($firstMetadata['identity']) && !isset($firstMetadata['respondent_id']));
    $firstMediaPath = $storage->resolveMediaPath($firstMetadata);
    assertTrue(is_string($firstMediaPath) && is_file($firstMediaPath));

    $secondPath = $temporaryRoot . DIRECTORY_SEPARATOR . 'second.webm';
    webmFixture($secondPath);
    $secondRequest = $base;
    $secondRequest['tmp_name'] = $secondPath;
    $secondRequest['file_sha256'] = hash_file('sha256', $secondPath);
    $secondRequest['previous_file_reference'] = $first['file_reference'];
    $secondRequest['replace_existing'] = true;
    $secondRequest['previous_reference_authorization'] = 'subject';
    $secondRequest['idempotency_key'] = 'attempt-two';
    $second = $storage->storeUpload($secondRequest);
    assertSame($first['file_reference'], $second['replaces_file_reference']);
    $supersededMetadata = $storage->loadMetadata($first['file_reference']);
    assertSame('superseded', $supersededMetadata['status']);
    assertSame($second['file_reference'], $supersededMetadata['replaced_by_file_reference']);
    assertTrue(is_file((string) $firstMediaPath));

    $resumedPath = $temporaryRoot . DIRECTORY_SEPARATOR . 'resumed.webm';
    webmFixture($resumedPath);
    $resumedRequest = $base;
    $resumedRequest['tmp_name'] = $resumedPath;
    $resumedRequest['actual_file_size'] = filesize($resumedPath);
    $resumedRequest['file_sha256'] = hash_file('sha256', $resumedPath);
    $resumedRequest['subject'] = responseSubject('r');
    $resumedRequest['previous_file_reference'] = $first['file_reference'];
    $resumedRequest['replace_existing'] = true;
    $resumedRequest['previous_reference_authorization'] = 'grant';
    $resumedRequest['idempotency_key'] = 'attempt-resumed';
    $resumed = $storage->storeUpload($resumedRequest);
    assertSame($first['file_reference'], $resumed['replaces_file_reference']);
    $metadata = $storage->loadMetadata($resumed['file_reference']);
    $path = $storage->resolveMediaPath($metadata);
    $wrong = $resumedRequest;
    $wrong['subject'] = responseSubject('x');
    $wrong['previous_file_reference'] = '';
    assertThrows(fn () => $storage->deleteAuthorized($resumed['file_reference'], $wrong), HttpException::class, 'DELETE_FORBIDDEN');
    assertTrue(is_file($path));
    $wrong = $resumedRequest;
    $wrong['question_id'] = '999';
    assertThrows(fn () => $storage->deleteAuthorized($resumed['file_reference'], $wrong), HttpException::class, 'DELETE_FORBIDDEN');
    assertThrows(fn () => $storage->deleteAuthorized($first['file_reference'], $base), HttpException::class, 'DELETE_CONFLICT');
    $deleted = $storage->deleteAuthorized($resumed['file_reference'], $resumedRequest);
    assertSame(true, $deleted['deleted']);
    assertTrue(!is_file($path));
    assertSame('deleted', $storage->loadMetadata($resumed['file_reference'])['status']);
    assertSame($deleted, $storage->deleteAuthorized($resumed['file_reference'], $resumedRequest));
    assertTrue(is_file($firstMediaPath), 'Deleting one recording must not delete unrelated or superseded files.');

});

test('idempotency and grant-use state are lock protected', function (): void {
    $idempotency = new IdempotencyStore(new Config());
    $calls = 0;
    $first = $idempotency->execute('unique_key_123', 'hash-one', function () use (&$calls): array {
        $calls++;
        return array('success' => true, 'file_reference' => 'rec_test');
    });
    $second = $idempotency->execute('unique_key_123', 'hash-one', function () use (&$calls): array {
        $calls++;
        return array();
    });
    assertSame($first, $second);
    assertSame(1, $calls);
    assertThrows(
        fn () => $idempotency->execute('unique_key_123', 'hash-two', fn (): array => array()),
        HttpException::class,
        'IDEMPOTENCY_CONFLICT'
    );

    $uses = new GrantUseStore(new Config());
    $rollback = $uses->reserve('limited-grant', time() + 100);
    $uses->reserve('limited-grant', time() + 100);
    assertThrows(fn () => $uses->reserve('limited-grant', time() + 100), HttpException::class, 'GRANT_UPLOAD_LIMIT');
    $rollback();
    $uses->reserve('limited-grant', time() + 100);
});

test('cleanup uses upload time, reconciles state, and supports dry-run', function () use ($temporaryRoot): void {
    $storage = new RecordingStorage(new Config());
    $state = new AtomicJsonStore();
    $metadataFiles = glob((new Config())->getMetadataRoot() . DIRECTORY_SEPARATOR . '*.json') ?: array();
    $activePath = null;
    $supersededMediaPath = null;
    foreach ($metadataFiles as $candidatePath) {
        $candidate = $state->read($candidatePath);
        if (($candidate['status'] ?? 'active') === 'active') {
            $activePath = $candidatePath;
        } elseif (($candidate['status'] ?? '') === 'superseded') {
            $supersededMediaPath = $storage->resolveMediaPath($candidate);
        }
    }
    assertTrue(is_string($activePath));
    $metadata = $state->read($activePath);
    assertTrue(is_array($metadata));
    $metadata['created_at'] = gmdate('c', time() - 172800);
    $storage->saveMetadata($metadata);
    $mediaPath = $storage->resolveMediaPath($metadata);

    $orphan = (new Config())->getStorageRoot() . DIRECTORY_SEPARATOR . 'orphan.webm';
    webmFixture($orphan);
    touch($orphan, time() - 172800);
    $state->write((new Config())->getIdempotencyRoot() . DIRECTORY_SEPARATOR . 'old.json', array(
        'created_at' => gmdate('c', time() - 172800), 'request_hash' => 'x', 'response' => array(),
    ));
    $state->write((new Config())->getGrantUseRoot() . DIRECTORY_SEPARATOR . 'old.json', array(
        'expires_at' => time() - 100, 'committed_uploads' => 1,
    ));
    @mkdir((new Config())->getLockRoot(), 0770, true);
    $oldLock = (new Config())->getLockRoot() . DIRECTORY_SEPARATOR . 'old.lock';
    file_put_contents($oldLock, '');
    touch($oldLock, time() - 172800);
    $killedWrite = (new Config())->getMetadataRoot() . DIRECTORY_SEPARATOR . AtomicJsonStore::TEMPORARY_PREFIX . 'killed';
    $runningWrite = (new Config())->getMetadataRoot() . DIRECTORY_SEPARATOR . AtomicJsonStore::TEMPORARY_PREFIX . 'running';
    touch($killedWrite, time() - 172800);
    touch($runningWrite);

    $cleanup = new CleanupService(new Config(), $state, $storage);
    $dry = $cleanup->run(true);
    assertTrue($dry['expired_recordings'] >= 1);
    assertSame(0, $dry['superseded_recordings']);
    assertSame(1, $dry['orphan_media']);
    assertSame(1, $dry['lock_files']);
    assertSame(1, $dry['temporary_files']);
    assertTrue(is_file((string) $mediaPath) && is_file($orphan));

    $applied = $cleanup->run(false);
    assertSame(0, $applied['errors']);
    assertTrue(!is_file((string) $mediaPath) && !is_file($orphan));
    assertTrue(!is_file($oldLock));
    assertTrue(!is_file($killedWrite) && is_file($runningWrite), 'Only abandoned state writes are removed.');
    unlink($runningWrite);
    assertTrue(is_string($supersededMediaPath) && is_file($supersededMediaPath));
});

test('replaced takes are hidden from the list and deleted once the saved answer names the final take', function () use ($temporaryRoot, $secret): void {
    $first = storeRecording($temporaryRoot, '331', '11', 'AUDIO1', 'take one');
    $second = storeRecording($temporaryRoot, '331', '11', 'AUDIO1', 'take two', $first['file_reference']);
    $third = storeRecording($temporaryRoot, '331', '11', 'AUDIO1', 'take three', $second['file_reference']);
    $unrelated = storeRecording($temporaryRoot, '331', '11', 'AUDIO1', 'other');
    $api = new AdminApi(new Config());
    $list = fn (array $query = array()) => sortedKeys(array_column($api->handle(adminRequest('GET', '/api/v1/admin/surveys/331/recordings', adminGrant(array('sid' => '331'), $secret), $query))->getJson()['recordings'], 'status', 'file_reference'));
    assertSame(sortedKeys(array($unrelated['file_reference'] => 'active', $third['file_reference'] => 'active')), $list(), 'Replaced takes are not listed.');
    assertSame(4, count($list(array('include_superseded' => '1'))), 'The orphan cleanup can still ask for them.');

    $discard = fn (string $sid, string $reference, string $act = 'delete') => $api->handle(adminRequest('POST', "/api/v1/admin/surveys/$sid/recordings/$reference/discard-replaced", adminGrant(array('sid' => $sid, 'act' => $act, 'ref' => $reference), $secret)));
    assertThrows(fn () => $discard('331', $third['file_reference'], 'list'), HttpException::class, 'ADMIN_SCOPE_MISMATCH');
    assertThrows(fn () => $discard('332', $third['file_reference']), HttpException::class, 'RECORDING_NOT_FOUND');
    assertThrows(fn () => $discard('331', $first['file_reference']), HttpException::class, 'RECORDING_NOT_FOUND'); // a replaced take is never the final one
    $result = $discard('331', $third['file_reference'])->getJson();
    assertSame(array($second['file_reference'], $first['file_reference']), $result['deleted'], 'The whole chain of replaced takes goes.');
    $storage = new RecordingStorage(new Config());
    foreach (array($first, $second) as $take) {
        $metadata = $storage->loadMetadata($take['file_reference']);
        assertSame('deleted', $metadata['status']);
        assertSame($third['file_reference'], $metadata['deleted_because_replaced_by']);
        assertTrue(!is_file((string) $storage->resolveMediaPath($take)), 'The media file is gone.');
    }
    assertTrue(is_file((string) $storage->resolveMediaPath($third)) && is_file((string) $storage->resolveMediaPath($unrelated)), 'The final take and other recordings stay.');
    assertSame(array(), $discard('331', $third['file_reference'])->getJson()['deleted'], 'Repeating is harmless.');
});
