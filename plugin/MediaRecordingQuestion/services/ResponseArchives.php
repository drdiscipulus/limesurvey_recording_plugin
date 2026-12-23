<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Archived response tables of a survey. Each time a survey is deactivated,
 * LimeSurvey 7 renames its response table to
 * "<prefix>old_responses_<survey ID>_<YmdHis>"; tables archived under
 * LimeSurvey 6 ("old_survey_...") get the new name in the database update.
 *
 * Their responses still refer to recordings: the orphan cleanup must keep
 * those, and the Recordings page of a deactivated survey reads the response
 * IDs from here.
 */
class MediaRecordingQuestion_ResponseArchives
{
    /**
     * @param int $surveyId
     *
     * @return string[] archived response tables of the survey, newest first
     */
    public static function tables($surveyId)
    {
        $db = Yii::app()->db;

        return self::select($db->schema->getTableNames(), (string) $db->tablePrefix, $surveyId);
    }

    /**
     * The archives of one survey among all table names, newest first. The
     * whole name must match: survey 12 never gets the archives of survey 123.
     *
     * @param string[] $tableNames
     * @param string $prefix LimeSurvey's table prefix
     * @param int $surveyId
     *
     * @return string[]
     */
    public static function select(array $tableNames, $prefix, $surveyId)
    {
        $pattern = '/\A' . preg_quote($prefix . 'old_responses_' . (int) $surveyId, '/') . '_[0-9]+\z/';
        $archives = array_values(preg_grep($pattern, $tableNames));
        rsort($archives, SORT_NATURAL);

        return $archives;
    }
}
