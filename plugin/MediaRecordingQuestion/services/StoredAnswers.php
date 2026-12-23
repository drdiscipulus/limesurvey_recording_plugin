<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Recording references as LimeSurvey stores them in response tables: plain,
 * or encrypted when the author switched on "Encrypted" for the question.
 * Everything that compares saved answers with recordings goes through here;
 * a comparison with the raw column would take every recording of an encrypted
 * question for one that nobody submitted.
 */
class MediaRecordingQuestion_StoredAnswers
{
    /** Shortest possible encrypted reference; shorter values are ordinary answers. */
    private const MINIMUM_ENCRYPTED_LENGTH = 40;

    /** @var object|null LimeSurvey's encryption component: encrypt(string), decrypt(string) */
    private $encryption;

    /** @param object|null $encryption */
    public function __construct($encryption = null)
    {
        $this->encryption = $encryption;
    }

    public static function forLimeSurvey()
    {
        return new self(Yii::app()->getComponent('sodium'));
    }

    /**
     * The recording reference a stored value holds, or null when it holds
     * something else.
     *
     * @param mixed $value value of a response column
     * @param bool $encrypted the column's question is known to be encrypted
     *
     * @return string|null
     *
     * @throws UnexpectedValueException when the value of an encrypted question
     *   cannot be decrypted (LimeSurvey's keys changed): then nobody can tell
     */
    public function reference($value, $encrypted = false)
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (MediaRecordingQuestion_RecordingsClient::isReference($value)) {
            return $value;
        }
        if ($this->encryption === null || !self::looksEncrypted($value)) {
            return null;
        }
        try {
            $plain = (string) $this->encryption->decrypt($value);
        } catch (Throwable $error) {
            if (!$encrypted) {
                return null; // An ordinary answer that only looks like base64, for example a long ID.
            }
            throw new UnexpectedValueException('An encrypted answer cannot be decrypted.', 0, $error);
        }

        return MediaRecordingQuestion_RecordingsClient::isReference($plain) ? $plain : null;
    }

    /**
     * The values to search a column for: every reference as it is and
     * encrypted. LimeSurvey encrypts equal answers to equal values, its own
     * search for encrypted answers relies on that.
     *
     * @param string[] $references
     *
     * @return array<string,string> stored value => reference
     */
    public function searchValues(array $references)
    {
        $values = array_combine($references, $references);
        if ($this->encryption !== null) {
            foreach ($references as $reference) {
                $values[(string) $this->encryption->encrypt($reference)] = $reference;
            }
        }

        return $values;
    }

    /** LimeSurvey stores encrypted answers as base64. */
    private static function looksEncrypted($value)
    {
        return strlen($value) >= self::MINIMUM_ENCRYPTED_LENGTH
            && strlen($value) % 4 === 0
            && preg_match('~\A[A-Za-z0-9+/]+={0,2}\z~', $value) === 1;
    }
}
