<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;

/**
 * Free space of the recording storage in three states:
 *
 *   ok      more free than the pause threshold (MEDIA_RECORDING_MIN_FREE_GB)
 *   paused  below the pause threshold: the LimeSurvey plugin admits no new
 *           participants to surveys with recording questions; uploads of
 *           participants already inside still succeed
 *   full    below the hard reserve (MEDIA_RECORDING_MIN_FREE_BYTES): uploads
 *           are refused with 507 INSUFFICIENT_STORAGE
 *
 * The gap between the two thresholds is the room for participants who are
 * already inside when the pause starts.
 */
class StorageStatus
{
    public const OK = 'ok';
    public const PAUSED = 'paused';
    public const FULL = 'full';
    public const UNKNOWN = 'unknown';

    /** @var Config */
    private $config;

    /** @var callable(string):(float|int|false) */
    private $freeSpace;

    public function __construct(Config $config, ?callable $freeSpace = null)
    {
        $this->config = $config;
        $this->freeSpace = $freeSpace ?? static function (string $path) {
            return @disk_free_space($path);
        };
    }

    /**
     * @return array{state:string, free_bytes:?int, pause_below_bytes:int, reserve_bytes:int}
     */
    public function read(): array
    {
        $reserve = $this->config->getMinimumFreeBytes();
        $pause = max($this->config->getPauseFreeBytes(), $reserve);
        $free = call_user_func($this->freeSpace, $this->config->getStorageRoot());
        if (!is_float($free) && !is_int($free)) {
            return array('state' => self::UNKNOWN, 'free_bytes' => null, 'pause_below_bytes' => $pause, 'reserve_bytes' => $reserve);
        }
        $free = (int) $free;
        $state = self::OK;
        if ($reserve > 0 && $free < $reserve) {
            $state = self::FULL;
        } elseif ($pause > 0 && $free < $pause) {
            $state = self::PAUSED;
        }

        return array('state' => $state, 'free_bytes' => $free, 'pause_below_bytes' => $pause, 'reserve_bytes' => $reserve);
    }
}
