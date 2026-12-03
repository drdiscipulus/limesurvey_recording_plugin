<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Disk protection on the LimeSurvey side.
 *
 * The upload service reports its free space as ok, paused (below
 * MEDIA_RECORDING_MIN_FREE_GB) or full (below the hard reserve). While it is
 * paused or full, new participants of surveys with recording questions see a
 * "temporarily unavailable" page before the first question, so nobody starts
 * (and gets paid for) a study that cannot store their answer. Participants
 * who are already inside continue; their uploads succeed until the hard
 * reserve. The survey's own active state is never changed.
 */
class MediaRecordingQuestion_StorageGuard
{
    /**
     * Storage status from /health (cached for 30 seconds, see ServiceHealth),
     * or null when unknown. Unknown never blocks: a short outage of the health
     * check must not lock out participants; uploads then fail with their own
     * message.
     *
     * @return array{state:string, free_bytes:?int, pause_below_bytes:?int, reserve_bytes:?int}|null
     */
    public static function status(MediaRecordingQuestion_UploadConfiguration $configuration)
    {
        return MediaRecordingQuestion_ServiceHealth::storage(MediaRecordingQuestion_ServiceHealth::payload($configuration));
    }



    /** True while the service admits no new participants (paused or full). */
    public static function isPaused($status)
    {
        return is_array($status) && in_array($status['state'] ?? '', array('paused', 'full'), true);
    }

    /**
     * Whether this survey request is a new participant who must not enter.
     *
     * $facts: storagePaused, surveyActive, preview, isPost, hasSessionStep,
     * hasResponseId, resuming (load of a saved response), tokenHasOpenResponse,
     * hasRecordingQuestion (all bool).
     */
    public static function blocksEntry(array $facts)
    {
        $fact = function ($name) use ($facts) {
            return !empty($facts[$name]);
        };
        if (!$fact('storagePaused') || !$fact('surveyActive') || $fact('preview') || $fact('isPost')) {
            return false;
        }
        if ($fact('hasSessionStep') || $fact('hasResponseId') || $fact('resuming') || $fact('tokenHasOpenResponse')) {
            return false; // already inside: may finish
        }

        return $fact('hasRecordingQuestion');
    }
}
