<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * One storage incident = from the first paused/full observation until the
 * service reports ok again. Each incident mails the site administrator once
 * and the administrator of every affected survey once.
 */
class MediaRecordingQuestion_StorageIncident
{
    /** @var callable():mixed */
    private $load;

    /** @var callable(mixed):void */
    private $save;

    /** @var callable(string $to, string $subject, string $body):bool */
    private $send;

    public function __construct(callable $load, callable $save, callable $send)
    {
        $this->load = $load;
        $this->save = $save;
        $this->send = $send;
    }

    /**
     * Record what the service reported and send the mails this incident has
     * not sent yet.
     *
     * @param array|null $status storage status (null: unknown, changes nothing)
     * @param array $recipients key => address, e.g. array('site' => ..., 'survey:123' => ...)
     * @param callable(array $status):array{0:string,1:string} $compose subject and body
     *
     * @return string[] keys that were mailed now
     */
    public function observe($status, array $recipients, callable $compose)
    {
        if (!is_array($status) || !isset($status['state'])) {
            return array();
        }
        $incident = call_user_func($this->load);
        $incident = is_array($incident) ? $incident : null;
        if (!MediaRecordingQuestion_StorageGuard::isPaused($status)) {
            if ($incident !== null && $status['state'] === 'ok') {
                call_user_func($this->save, null);
            }

            return array();
        }
        if ($incident === null) {
            $incident = array('since' => time(), 'notified' => array());
        }
        $mailed = array();
        $sentTo = array();
        foreach ($recipients as $key => $address) {
            $address = trim((string) $address);
            if (in_array($key, $incident['notified'], true)) {
                $sentTo[] = strtolower($address);
                continue;
            }
            // One mail per address, even when the survey admin is the site admin.
            if ($address !== '' && !in_array(strtolower($address), $sentTo, true)) {
                list($subject, $body) = call_user_func($compose, $status);
                if (!call_user_func($this->send, $address, $subject, $body)) {
                    continue; // retried at the next observation
                }
                $sentTo[] = strtolower($address);
                $mailed[] = $key;
            }
            $incident['notified'][] = $key;
        }
        call_user_func($this->save, $incident);

        return $mailed;
    }
}
