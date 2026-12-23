<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Admin\AdminApi;
use MediaRecordingUpload\Config;
use MediaRecordingUpload\Service\AtomicJsonStore;

/*
 * A large study: list and ZIP of 5,000 recordings next to other surveys,
 * under the memory limit of the image (php.ini). Every other test works with
 * a handful of recordings and cannot notice a limit.
 * Registered with test(); tests/run.php runs them.
 */
test('a survey with 5,000 recordings is listed and archived completely', function () use ($temporaryRoot, $secret): void {
    $count = 5000;
    $template = storeRecording($temporaryRoot, '340', '41', 'VIDEO1', 'media');
    $state = new AtomicJsonStore();
    $root = (new Config())->getMetadataRoot();
    $expected = array($template['file_reference'] => true);
    $paths = array();
    for ($number = 1; $number < $count; $number++) {
        $reference = sprintf('rec_scale_%06d_%s', $number, str_repeat('x', 55)); // as long as a signed one
        $copy = array_merge($template, array(
            'file_reference' => $reference,
            'survey_id' => '340',
            'question_id' => (string) (41 + $number % 8),
            'question_code' => 'VIDEO' . (1 + $number % 8),
            'created_at' => gmdate('c', strtotime('2026-11-01T00:00:00Z') + intdiv($number, 8)), // eight per second
        ));
        $paths[] = $path = $root . DIRECTORY_SEPARATOR . $reference . '.json';
        file_put_contents($path, json_encode($copy));
        $expected[$reference] = true;
    }

    memory_reset_peak_usage();
    $api = new AdminApi(new Config());
    $listed = array();
    $page = 1;
    do {
        $list = $api->handle(adminRequest('GET', '/api/v1/admin/surveys/340/recordings', adminGrant(array('sid' => '340'), $secret), array('page' => (string) $page, 'per_page' => '500')))->getJson();
        foreach ($list['recordings'] as $recording) {
            assertTrue(!isset($listed[$recording['file_reference']]), 'No recording is listed twice.');
            $listed[$recording['file_reference']] = true;
        }
    } while ($page++ < $list['pages']);
    assertSame($count, $list['total']);
    assertSame(array(), array_diff_key($expected, $listed), 'No recording is missing.');

    $responseIds = array();
    foreach (array_keys($expected) as $index => $reference) {
        $responseIds[] = $reference . ':' . ($index + 1);
    }
    $response = $api->handle(archiveRequest('340', array('response_ids' => implode(',', $responseIds)), $secret));
    $output = tmpfile();
    $response->writeBody($output);
    assertSame($response->getHeaders()['Content-Length'], (string) fstat($output)['size']);
    assertSame('128M', parse_ini_file(dirname(__DIR__) . '/php.ini')['memory_limit']);
    assertTrue(memory_get_peak_usage() < 96 * 1024 * 1024, 'Leaves room below the memory limit: ' . memory_get_peak_usage());
    rewind($output);
    $files = readZip(stream_get_contents($output));
    assertSame($count + 1, count($files), 'Every recording and the CSV index.');
    assertTrue(isset($files[$count . '_VIDEO' . (1 + ($count - 1) % 8) . '.webm']), 'Named by response ID up to the last one.');
    array_map('unlink', $paths);
});
