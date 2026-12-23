<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Database side of the orphan cleanup ("mediarecording orphans"): which
 * recording references a survey still needs. OrphanCleanup::select() then
 * compares them with the upload service's list.
 */
class MediaRecordingQuestion_OrphanReferences
{
    /** Responses read at a time. */
    private const ROWS_PER_QUERY = 500;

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
     *
     * @throws UnexpectedValueException when an encrypted answer cannot be
     *   decrypted; nothing of the survey may be deleted then
     */
    public static function kept($survey, array $columns, $cutoff)
    {
        $db = Yii::app()->db;
        $responses = $survey->responsesTableName;
        $kept = array();
        $answers = MediaRecordingQuestion_StoredAnswers::forLimeSurvey();
        $encrypted = array();
        foreach (Question::model()->findAllByAttributes(array('sid' => (int) $survey->sid, 'parent_qid' => 0, 'encrypted' => 'Y')) as $question) {
            $encrypted[$question->getBasicFieldName()] = true;
        }
        $collect = function (array $row) use (&$kept, $answers, $encrypted) {
            foreach ($row as $column => $value) {
                $reference = $answers->reference($value, isset($encrypted[$column]));
                if ($reference !== null) {
                    $kept[$reference] = true;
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
        self::eachRow($responses, array_values($columns), $collect, implode(' OR ', $keep), $parameters);
        // Saved with "Resume later".
        $saved = $db->createCommand()->select('srid')->from('{{saved_control}}')
            ->where('sid = :sid', array(':sid' => (int) $survey->sid))->queryColumn();
        foreach (array_chunk(array_map('intval', $saved), self::ROWS_PER_QUERY) as $ids) {
            self::eachRow($responses, array_values($columns), $collect, 'id IN (' . implode(',', $ids) . ')');
        }
        // Responses of earlier activations: their question columns may differ, so read every column.
        foreach (MediaRecordingQuestion_ResponseArchives::tables($survey->sid) as $archive) {
            self::eachRow($archive, array_keys($db->schema->getTable($archive, true)->columns), $collect);
        }

        return $kept;
    }

    /**
     * Read a response table in portions, so a survey with many thousand
     * responses fits into PHP's memory limit.
     *
     * @param string $table
     * @param string[] $columns
     * @param callable(array):void $collect called with every row
     * @param string $condition SQL condition, '' for all rows
     */
    private static function eachRow($table, array $columns, callable $collect, $condition = '', array $parameters = array())
    {
        $lastId = 0;
        do {
            $rows = Yii::app()->db->createCommand()
                ->select(array_values(array_unique(array_merge(array('id'), $columns))))
                ->from($table)
                ->where('id > :lastId' . ($condition !== '' ? ' AND (' . $condition . ')' : ''), $parameters + array(':lastId' => $lastId))
                ->order('id')
                ->limit(self::ROWS_PER_QUERY)
                ->queryAll();
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                $collect($row);
            }
        } while (count($rows) === self::ROWS_PER_QUERY);
    }
}
