<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * RecordingsClient::allRecordings() while participants upload and delete:
 * the service cuts its pages from a list that changes between two requests.
 * Included by run.php.
 */
$name = function ($number) {
    return sprintf('rec_list_%06d', $number);
};
/** A client whose service holds $references; $change(page) may alter them before a page is answered. */
$changingList = function (array $references, callable $change) use ($name) {
    $requests = 0;
    $transport = function ($method, $url) use (&$references, &$requests, $change, $name) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $requests++;
        $change($requests, $references);
        $newestFirst = array_reverse($references);
        $perPage = (int) $query['per_page'];

        return array('status' => 200, 'body' => json_encode(array(
            'total' => count($references),
            'pages' => max(1, (int) ceil(count($references) / $perPage)),
            'recordings' => array_map(function ($number) use ($name) {
                return array('file_reference' => $name($number));
            }, array_slice($newestFirst, ((int) $query['page'] - 1) * $perPage, $perPage)),
        )));
    };

    return new MediaRecordingQuestion_RecordingsClient('http://service.test', function () {
        return 'grant';
    }, $transport);
};
$listed = function ($client) {
    list($recordings, , $complete) = $client->allRecordings(42);
    $references = array_column($recordings, 'file_reference');
    sort($references);

    return array($references, $complete);
};

$still = $changingList(range(1, 1200), function () {
});
assertSameValue(array(array_map($name, range(1, 1200)), true), $listed($still), 'Every recording of three pages, once.');

$growing = $changingList(range(1, 1200), function ($request, array &$references) {
    if ($request === 2) {
        $references[] = 1201; // uploaded between page 1 and page 2
    }
});
// The new one is on page 1, which is already read; it shows on the next view.
assertSameValue(array(array_map($name, range(1, 1200)), true), $listed($growing), 'An upload meanwhile neither doubles nor hides a recording.');

$shrinking = $changingList(range(1, 1200), function ($request, array &$references) {
    if ($request === 2) {
        array_pop($references); // the newest was deleted: page 2 starts one later
    }
});
list($references) = $listed($shrinking);
assertSameValue(array(), array_values(array_diff(array_map($name, range(1, 1199)), $references)), 'A deletion meanwhile hides no other recording.');

$endless = $changingList(range(1, 60000), function () {
});
list($references, $complete) = $listed($endless);
assertSameValue(array(50000, false), array(count($references), $complete), 'The safety stop is reported.');
