<?php

// SPDX-License-Identifier: GPL-3.0-only

/** Logs operation identifiers only: exception messages can contain participant data. */
class MediaRecordingQuestion_Diagnostic
{
    public static function warning($operation, Throwable $error, array $ids = array())
    {
        if (!class_exists('Yii') || !is_callable(array('Yii', 'log'))) {
            return;
        }
        $safe = array_map('intval', array_intersect_key($ids, array_flip(array('surveyId', 'questionId'))));
        Yii::log(
            $operation . ' failed (' . get_class($error) . ') ' . json_encode($safe),
            'warning',
            'plugin.MediaRecordingQuestion'
        );
    }
}
