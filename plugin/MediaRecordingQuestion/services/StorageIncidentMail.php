<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Mails about low recording storage, once per incident (see
 * MediaRecordingQuestion_StorageIncident): to the site administrator and to
 * the administrator of each affected survey, through LimeSurvey's own mail
 * settings (LimeMailer). The incident record lives in a plugin setting, so
 * it survives between requests.
 */
class MediaRecordingQuestion_StorageIncidentMail
{
    /** @var callable():mixed reads the stored incident */
    private $load;

    /** @var callable(mixed):void stores the incident */
    private $save;

    /** @var callable(string $text, string $escapeMode):string PluginBase::gT() */
    private $translate;

    public function __construct(callable $load, callable $save, callable $translate)
    {
        $this->load = $load;
        $this->save = $save;
        $this->translate = $translate;
    }

    /**
     * Mail the site administrator and the survey administrator once per
     * storage incident (paused or full until ok again), through LimeSurvey's
     * mail settings.
     */
    public function observe($status, $surveyId)
    {
        if (!is_array($status)) {
            return;
        }
        $survey = Survey::model()->findByPk((int) $surveyId);
        $recipients = array('site' => (string) Yii::app()->getConfig('siteadminemail'));
        $surveyTitle = '';
        if ($survey !== null) {
            $options = isset($survey->oOptions) && is_object($survey->oOptions) ? $survey->oOptions : $survey;
            $recipients['survey:' . (int) $surveyId] = (string) $options->adminemail;
            $surveyTitle = isset($survey->defaultlanguage) ? (string) $survey->defaultlanguage->surveyls_title : '';
        }
        $incident = new MediaRecordingQuestion_StorageIncident($this->load, $this->save, function ($to, $subject, $body) {
            return $this->send($to, $subject, $body);
        });
        $incident->observe($status, $recipients, function (array $status) use ($surveyId, $surveyTitle) {
            $lines = array(
                sprintf(
                    $this->text('The recording storage of the upload service has %1$s free (pause below %2$s, hard reserve %3$s).'),
                    MediaRecordingQuestion_ByteFormat::gigabytes($status['free_bytes']),
                    MediaRecordingQuestion_ByteFormat::gigabytes($status['pause_below_bytes']),
                    MediaRecordingQuestion_ByteFormat::gigabytes($status['reserve_bytes'])
                ),
                $this->text('New participants of surveys with recording questions see "temporarily unavailable" until there is enough space again. Participants who already started can finish.'),
            );
            if ($status['state'] === 'full') {
                $lines[] = $this->text('The hard reserve is reached: uploads are refused now, also for participants who already started.');
            }
            $lines[] = sprintf($this->text('Noticed in survey %1$d (%2$s).'), (int) $surveyId, $surveyTitle);
            $lines[] = $this->text('Free space on the recordings volume or enlarge it, for example by deleting recordings that are no longer needed on the Recordings page or by shortening the retention period. Participants are admitted again automatically within a minute. This mail is sent once per incident.');

            return array(
                sprintf($this->text('[%s] Recording storage low: new participants paused'), (string) Yii::app()->getConfig('sitename')),
                implode("\n\n", $lines),
            );
        });
    }

    private function send($to, $subject, $body)
    {
        if (!class_exists('LimeMailer')) {
            return false;
        }
        try {
            $mailer = LimeMailer::getInstance(LimeMailer::ResetComplete);
            $mailer->emailType = 'mediarecording_storage';
            // Without a site admin address LimeSurvey would send an empty From; use the recipient then.
            $from = trim((string) Yii::app()->getConfig('siteadminemail'));
            $mailer->setFrom($from !== '' ? $from : $to, (string) Yii::app()->getConfig('siteadminname'));
            $mailer->setTo($to);
            $mailer->Subject = $subject;
            $mailer->Body = $body;
            if ($mailer->sendMessage()) {
                return true;
            }
            Yii::log('storage incident mail not sent', 'warning', 'plugin.MediaRecordingQuestion');
        } catch (Exception $exception) {
            MediaRecordingQuestion_Diagnostic::warning('storage incident mail', $exception);
        }

        return false;
    }

    /** Translated plain text (mail bodies, flash messages). */
    private function text($text)
    {
        return (string) call_user_func($this->translate, $text, 'unescaped');
    }
}
