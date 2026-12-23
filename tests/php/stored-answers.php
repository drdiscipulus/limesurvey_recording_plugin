<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * StoredAnswers: recording references in plain and in encrypted response
 * columns. The fake encryption works like LimeSurvey's: base64, equal input
 * gives equal output, an exception for anything it did not encrypt.
 * Included by run.php.
 */
$encryption = new class () {
    public function encrypt($value)
    {
        return base64_encode('nonce-and-mac-of-24-byte' . strrev($value));
    }

    public function decrypt($value)
    {
        $decoded = (string) base64_decode($value, true);
        if (strpos($decoded, 'nonce-and-mac-of-24-byte') !== 0) {
            throw new RuntimeException('Wrong decryption key!');
        }

        return strrev(substr($decoded, 24));
    }
};
$stored = new MediaRecordingQuestion_StoredAnswers($encryption);
$reference = 'rec_s1_' . str_repeat('A', 22) . '_' . str_repeat('b', 43);

assertSameValue($reference, $stored->reference($reference), 'A plain reference.');
assertSameValue($reference, $stored->reference($encryption->encrypt($reference)), 'An encrypted reference.');
assertSameValue(null, $stored->reference($encryption->encrypt('My name is Ada, and this is a typed answer.'), true), 'An encrypted text answer.');
foreach (array(null, '', 'word', 'TECHFAIL:NO_SOUND', 12, str_repeat('ab12', 16)) as $other) {
    assertSameValue(null, $stored->reference($other), 'No reference: ' . var_export($other, true));
}

$unreadable = false;
try {
    $stored->reference(base64_encode('encrypted with the keys of another installation'), true);
} catch (UnexpectedValueException $exception) {
    $unreadable = true;
}
assertSameValue(true, $unreadable, 'An encrypted question that cannot be read is reported, never taken for "no recording".');

assertSameValue(
    array($reference => $reference, $encryption->encrypt($reference) => $reference),
    $stored->searchValues(array($reference)),
    'Columns are searched for both forms.'
);
assertSameValue(array($reference => $reference), (new MediaRecordingQuestion_StoredAnswers(null))->searchValues(array($reference)), 'Without encryption only the plain form.');
