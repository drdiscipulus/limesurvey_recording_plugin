<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Orphaned recordings: uploaded, but no submitted response refers to them,
 * for example because the participant left the survey (returned the study on
 * Prolific, closed the tab) or a response was deleted in LimeSurvey. They
 * fill the disk and are data nobody will analyse, so `mediarecording orphans`
 * removes them after MEDIA_RECORDING_ORPHAN_HOURS (default 48).
 *
 * Replaced takes (status superseded) that no response names go the same
 * way; normally they are already deleted when the response is submitted.
 *
 * A recording is kept when
 *   - a submitted response holds its reference,
 *   - an unfinished response that was saved with "Resume later", has an
 *     access code (token: the participant can return), or was changed within
 *     the waiting time holds it,
 *   - an archived response table of the survey (old_survey_*) holds it,
 *   - it is younger than the age limit (participants still inside), or
 *   - its question is unknown in this survey (nothing to compare with).
 */
class MediaRecordingQuestion_OrphanCleanup
{
    public const ENV_HOURS = 'MEDIA_RECORDING_ORPHAN_HOURS';
    public const DEFAULT_HOURS = 48;

    /**
     * Age limit in hours (MEDIA_RECORDING_ORPHAN_HOURS or the plugin setting
     * orphanHours); 0 switches the cleanup off.
     */
    public static function configuredHours()
    {
        return MediaRecordingQuestion_Environment::integer(self::ENV_HOURS, self::DEFAULT_HOURS, 0, 24 * 365);
    }

    /**
     * Recordings of one page of the service's admin list that are orphans.
     *
     * @param array $recordings admin list entries (file_reference, question_id, created_at, status)
     * @param array<string,bool> $kept references that must stay (keys)
     * @param int[] $questionIds questions of the survey whose answers were read
     * @param int $cutoff recordings uploaded before this Unix time may go
     *
     * @return array the orphaned entries
     */
    public static function select(array $recordings, array $kept, array $questionIds, $cutoff)
    {
        $orphans = array();
        foreach ($recordings as $recording) {
            $reference = (string) ($recording['file_reference'] ?? '');
            $uploaded = strtotime((string) ($recording['created_at'] ?? ''));
            if (!MediaRecordingQuestion_RecordingsClient::isReference($reference)
                || !in_array($recording['status'] ?? 'active', array('active', 'superseded'), true)
                || isset($kept[$reference])
                || !in_array((int) ($recording['question_id'] ?? 0), $questionIds, true)
                || $uploaded === false
                || $uploaded >= (int) $cutoff) {
                continue;
            }
            $orphans[] = $recording;
        }

        return $orphans;
    }
}
