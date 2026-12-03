<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Response subject, upload grants and signed file references: what the
 * plugin puts into a grant and which references it accepts back.
 * Included by run.php.
 */

assertTrue(MediaRecordingQuestion_SignedUploadGrant::isSecretUsable($secret), 'A 32-byte signing secret must be accepted.');
assertTrue(!MediaRecordingQuestion_SignedUploadGrant::isSecretUsable('too-short'), 'A short signing secret must be rejected.');

$subject = MediaRecordingQuestion_ResponseSubject::resolve($secret, $surveyId, '42');
assertTrue(MediaRecordingQuestion_ResponseSubject::isValid($subject), 'The response subject is an opaque SHA-256 value.');
assertSameValue($subject, MediaRecordingQuestion_ResponseSubject::resolve($secret, $surveyId, '00042'), 'It is derived from the response ID.');
assertTrue($subject !== MediaRecordingQuestion_ResponseSubject::resolve($secret, $surveyId + 1, '42'), 'Subjects differ between surveys.');
$anonymous = MediaRecordingQuestion_ResponseSubject::resolve($secret, $surveyId, '');
assertTrue(MediaRecordingQuestion_ResponseSubject::isValid($anonymous) && $anonymous !== MediaRecordingQuestion_ResponseSubject::resolve($secret, $surveyId, ''), 'Before the response exists the subject is random.');
assertSameValue($anonymous, MediaRecordingQuestion_ResponseSubject::resolve($secret, $surveyId, '42', $anonymous), 'A stored subject stays for the whole session.');
assertSameValue('', MediaRecordingQuestion_ResponseSubject::resolve('too-short', $surveyId, '42'), 'Weak secrets give no subject.');

$previousReference = 'rec_01JQW7G5P0R8J3YB4M2N6K9T1A';
$grant = new MediaRecordingQuestion_SignedUploadGrant($secret, 7200);
$token = $grant->create(array(
    'surveyId' => $surveyId,
    'questionId' => $questionId,
    'questionCode' => 'audio_message',
    'variant' => MediaRecordingQuestion_QuestionVariant::AUDIO,
    'responseSubject' => $subject,
    'previousFileReference' => $previousReference,
));
$parts = explode('.', $token);
assertSameValue(3, count($parts), 'The upload grant must contain header, payload, and signature.');
$payload = json_decode(base64UrlDecode($parts[1]), true);
assertSameValue(2, $payload['ver'], 'The upload grant protocol version must be 2.');
assertSameValue('MediaRecordingQuestion', $payload['iss'], 'The grant issuer must be stable.');
assertSameValue((string) $surveyId, $payload['sid'], 'The survey claim must be present.');
assertSameValue((string) $questionId, $payload['qid'], 'The question claim must be present.');
assertSameValue($subject, $payload['sub'], 'The opaque response subject must be authoritative.');
foreach (array('identity', 'identity_source', 'rpid') as $claim) {
    assertTrue(!array_key_exists($claim, $payload), 'The grant carries no readable identity (' . $claim . ').');
}
assertSameValue($previousReference, $payload['previous_ref'], 'Only the trusted previous reference should enter the grant.');
assertTrue(isset($payload['iat'], $payload['exp']) && $payload['exp'] - $payload['iat'] === 7200, 'Grant timestamps must reflect the configured TTL.');
assertTrue((bool) preg_match('/\A[A-Za-z0-9_-]{22}\z/', $payload['jti']), 'Every grant must contain a random 128-bit identifier.');
assertTrue(!array_key_exists('tok', $payload), 'A LimeSurvey token must never enter the grant.');
assertTrue(!array_key_exists('rid', $payload), 'The raw response ID must not enter the grant.');
assertSameValue(
    MediaRecordingQuestion_Signing::hmacBase64Url($secret, $parts[0] . '.' . $parts[1]),
    $parts[2],
    'The grant signature must cover its header and payload.'
);
assertSameValue('', (new MediaRecordingQuestion_SignedUploadGrant('short', 7200))->create(array()), 'Weak secrets must fail closed.');

$signedV1 = signedReference(1, $secret, $surveyId, $questionId, $subject);
assertTrue(
    MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        $signedV1,
        $secret,
        $surveyId,
        $questionId,
        $subject
    ),
    'A correctly bound v1 signed reference must be accepted.'
);
assertTrue(
    !MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        $signedV1,
        $secret,
        $surveyId,
        $questionId + 1,
        $subject
    ),
    'A signed reference must not move to another question.'
);
assertTrue(
    !MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        $signedV1,
        $secret,
        $surveyId,
        $questionId,
        str_repeat('A', 43)
    ),
    'A signed reference must not move to another response subject.'
);

$signedV0 = signedReference(0, $secret, $surveyId, $questionId);
assertTrue(
    !MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        $signedV0,
        $secret,
        $surveyId,
        $questionId,
        $subject
    ),
    'A newly posted 1.1-era s0 reference is no longer accepted on its own.'
);
assertTrue(
    MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        $signedV0,
        $secret,
        $surveyId,
        $questionId,
        $subject,
        $signedV0
    ),
    'A saved s0 answer loaded by LimeSurvey remains valid.'
);
assertTrue(
    !MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        $previousReference,
        $secret,
        $surveyId,
        $questionId,
        $subject
    ),
    'A newly posted unsigned historical reference must be rejected.'
);
assertTrue(
    MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        $previousReference,
        $secret,
        $surveyId,
        $questionId,
        $subject,
        $previousReference
    ),
    'An exact historical answer already trusted by LimeSurvey must be preserved.'
);
assertTrue(
    !MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
        '../recording.webm',
        $secret,
        $surveyId,
        $questionId,
        $subject,
        '../recording.webm'
    ),
    'Even an existing value must resemble a recording reference.'
);
