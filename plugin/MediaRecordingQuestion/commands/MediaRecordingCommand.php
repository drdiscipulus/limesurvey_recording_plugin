<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Console command of the MediaRecordingQuestion plugin. LimeSurvey loads it
 * when YII_CONSOLE_COMMANDS points to this directory.
 *
 * orphans: list (and with --apply delete) recordings that no submitted
 * response refers to and that are older than --hours (default
 * MEDIA_RECORDING_ORPHAN_HOURS, 48); see services/OrphanCleanup.php and
 * services/OrphanReferences.php. Meant for a daily cron job:
 *
 *   YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands \
 *     php application/commands/console.php mediarecording orphans --apply
 */
class MediaRecordingCommand extends CConsoleCommand
{
    public function actionOrphans($sid = 0, $hours = -1, $apply = false)
    {
        $this->loadPluginClasses();
        $apply = self::flag($apply);
        $hours = (int) $hours >= 0 ? (int) $hours : MediaRecordingQuestion_OrphanCleanup::configuredHours();
        if ($hours === 0) {
            echo "Orphan cleanup is switched off (MEDIA_RECORDING_ORPHAN_HOURS=0).\n";

            return 0;
        }
        $configuration = new MediaRecordingQuestion_UploadConfiguration();
        $client = $configuration->adminClient(0);
        $cutoff = time() - $hours * 3600;
        $surveys = (int) $sid > 0 ? array(Survey::model()->findByPk((int) $sid)) : Survey::model()->findAll();
        $total = array('orphans' => 0, 'bytes' => 0, 'deleted' => 0, 'failed' => 0);
        foreach ($surveys as $survey) {
            if ($survey === null || $survey->active !== 'Y') {
                if ((int) $sid > 0) {
                    echo "Survey {$sid} is not active; skipped (its responses cannot be checked).\n";
                }
                continue;
            }
            $columns = MediaRecordingQuestion_OrphanReferences::answerColumns($survey);
            if ($columns === array()) {
                continue;
            }
            $kept = MediaRecordingQuestion_OrphanReferences::kept($survey, $columns, $cutoff);
            $page = 1;
            $orphans = array();
            do {
                try {
                    $list = $client->listRecordings((int) $survey->sid, array('page' => $page, 'per_page' => 100, 'include_superseded' => true));
                } catch (MediaRecordingQuestion_RecordingsException $exception) {
                    echo "Survey {$survey->sid}: the upload service refused the list (" . $exception->getErrorCode() . "); skipped.\n";
                    $total['failed']++;
                    continue 2;
                }
                $orphans = array_merge($orphans, MediaRecordingQuestion_OrphanCleanup::select(
                    isset($list['recordings']) ? (array) $list['recordings'] : array(),
                    $kept,
                    array_keys($columns),
                    $cutoff
                ));
                $page++;
            } while ($page <= (int) ($list['pages'] ?? 1));
            foreach ($orphans as $orphan) {
                $total['orphans']++;
                $total['bytes'] += (int) ($orphan['file_size'] ?? 0);
                $line = sprintf('Survey %d question %d %s uploaded %s, %d bytes', $survey->sid, $orphan['question_id'], $orphan['file_reference'], $orphan['created_at'], $orphan['file_size'] ?? 0);
                if (!$apply) {
                    echo $line . " (would delete)\n";
                    continue;
                }
                try {
                    $client->deleteRecording((int) $survey->sid, $orphan['file_reference']);
                    $total['deleted']++;
                    echo $line . " deleted\n";
                } catch (MediaRecordingQuestion_RecordingsException $exception) {
                    $total['failed']++;
                    echo $line . ' NOT deleted (' . $exception->getErrorCode() . ")\n";
                }
            }
        }
        printf(
            "%d orphaned recordings older than %d hours (%s)%s.\n",
            $total['orphans'],
            $hours,
            MediaRecordingQuestion_ByteFormat::size($total['bytes']),
            $apply ? sprintf(', %d deleted, %d failed', $total['deleted'], $total['failed']) : '; run with --apply to delete them'
        );

        return $total['failed'] > 0 ? 1 : 0;
    }

    /** A console flag such as --apply or --dryRun: Yii passes true, or the text after "=". */
    private static function flag($value)
    {
        return in_array($value, array(true, 1, '1', 'true', 'yes'), true);
    }

    /**
     * Console commands do not run the plugin's init(), so the classes are
     * loaded here. Configuration comes from the environment of the console
     * process, as in web requests.
     */
    private function loadPluginClasses()
    {
        foreach (array(
            'helpers/Environment.php',
            'helpers/Signing.php',
            'helpers/ByteFormat.php',
            'services/SignedFileReference.php',
            'services/UploadConfiguration.php',
            'services/AdminGrant.php',
            'services/RecordingsException.php',
            'services/CurlTransport.php',
            'services/RecordingsClient.php',
            'services/OrphanCleanup.php',
            'services/ResponseArchives.php',
            'services/OrphanReferences.php',
        ) as $file) {
            require_once dirname(__DIR__) . '/' . $file;
        }
    }
}
