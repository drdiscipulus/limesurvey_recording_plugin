<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * The retention period of the upload service, shown to survey authors in
 * the question editors and on the Recordings page, so nobody is surprised
 * when recordings are deleted. Read from /health (cached, see
 * ServiceHealth); null when the service cannot be reached.
 */
class MediaRecordingQuestion_Retention
{
    /** @return int|null days; 0 means the service deletes nothing automatically */
    public static function days(MediaRecordingQuestion_UploadConfiguration $configuration)
    {
        return MediaRecordingQuestion_ServiceHealth::retentionDays(MediaRecordingQuestion_ServiceHealth::payload($configuration));
    }



    /**
     * Caption of "Record the answer" with the period: LimeSurvey's new editor
     * shows captions but no help texts, so the period must be in the caption.
     */
    public static function caption($days, callable $translate)
    {
        if ($days === null) {
            return (string) call_user_func($translate, 'Record the answer (retention period unknown)');
        }
        if ((int) $days === 0) {
            return (string) call_user_func($translate, 'Record the answer');
        }

        return sprintf((string) call_user_func($translate, 'Record the answer (deleted after %d days)'), (int) $days);
    }

    /** Sentence for authors; never a guessed number. */
    public static function notice($days, callable $translate)
    {
        if ($days === null) {
            return (string) call_user_func($translate, 'How long recordings are kept could not be read from the upload service. Ask the administrator before you collect data, and download what you need in time.');
        }
        if ((int) $days === 0) {
            return (string) call_user_func($translate, 'The upload service is configured to keep recordings without automatic deletion.');
        }

        return sprintf(
            (string) call_user_func($translate, 'Recordings are deleted automatically %d days after upload. Download what you need in time on the survey\'s Recordings page; deleted recordings cannot be restored.'),
            (int) $days
        );
    }
}
