<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Database side of the orphan cleanup ("mediarecording orphans"): which
 * recording references a survey still needs. OrphanCleanup::select() then
 * compares them with the upload service's list.
 */
class MediaRecordingQuestion_OrphanReferences
{
    /**
     * @param Survey $survey
     *
     * @return array<int,string> question ID => answer column that exists in the response table
     */
    public static function answerColumns($survey)
    {
        // Read afresh: LimeSurvey may cache the columns of an earlier activation.
        $table = Yii::app()->db->schema->getTable($survey->responsesTableName, true);
        if ($table === null) {
            return array();
        }
        $columns = array();
        foreach (Question::model()->findAllByAttributes(array('sid' => (int) $survey->sid, 'parent_qid' => 0)) as $question) {
            $field = $question->getBasicFieldName();
            if (isset($table->columns[$field])) {
                $columns[(int) $question->qid] = $field;
            }
        }

        return $columns;
    }

    /**
     * References that stay: in submitted responses, in unfinished responses
     * saved with "Resume later", in unfinished responses with an access code
     * (participants can return with it), in unfinished responses changed
     * within the waiting time, and in archived response tables.
     *
     * @param Survey $survey
     * @param array<int,string> $columns answerColumns()
     * @param int $cutoff Unix time; unfinished responses changed after it stay
     *
     * @return array<string,bool> reference => true
     */
    public static function kept($survey, array $columns, $cutoff)
    {
        $db = Yii::app()->db;
        $responses = $survey->responsesTableName;
        $kept = array();
        $collect = function (array $rows) use (&$kept) {
            foreach ($rows as $row) {
                foreach ($row as $value) {
                    if (is_string($value) && MediaRecordingQuestion_RecordingsClient::isReference($value)) {
                        $kept[$value] = true;
                    }
                }
            }
        };

        // Submitted, with an access code, or recently changed.
        $table = $db->schema->getTable($responses);
        $keep = array('submitdate IS NOT NULL');
        $parameters = array();
        if (isset($table->columns['token'])) {
            $keep[] = "(token IS NOT NULL AND token <> '')";
        }
        if (isset($table->columns['datestamp'])) {
            $keep[] = 'datestamp >= :cutoff';
            $parameters[':cutoff'] = date('Y-m-d H:i:s', (int) $cutoff);
        }
        $collect($db->createCommand()->select(array_values($columns))->from($responses)
            ->where(implode(' OR ', $keep), $parameters)->queryAll());

        // Saved with "Resume later".
        $saved = $db->createCommand()->select('srid')->from('{{saved_control}}')
            ->where('sid = :sid', array(':sid' => (int) $survey->sid))->queryColumn();
        if ($saved !== array()) {
            $collect($db->createCommand()->select(array_values($columns))->from($responses)
                ->where(array('in', 'id', array_map('intval', $saved)))->queryAll());
        }

        // Responses of earlier activations: their question columns may differ, so read every column.
        foreach (MediaRecordingQuestion_ResponseArchives::tables($survey->sid) as $archive) {
            $collect($db->createCommand()->select('*')->from($archive)->queryAll());
        }

        return $kept;
    }
}
