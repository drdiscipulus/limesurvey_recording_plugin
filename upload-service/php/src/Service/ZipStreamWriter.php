<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

/**
 * Writes a ZIP archive straight to an output stream. Entries are stored
 * without compression (recordings are already compressed). Sizes and CRC-32
 * are known before an entry is written, so no data descriptors are needed;
 * ZIP64 records are added only when a size, offset or entry count needs them.
 * Memory use is independent of archive and file sizes.
 */
class ZipStreamWriter
{
    private const UTF8_NAMES = 0x0800;
    private const MAX32 = 0xFFFFFFFF;
    private const MAX16 = 0xFFFF;

    /** @var resource */
    private $output;
    private int $offset = 0;
    /** @var array<int,array<string,mixed>> */
    private array $entries = array();
    private int $zip64Threshold;

    /**
     * @param resource $output
     * @param int $zip64Threshold values at or above it use ZIP64 fields (tests lower it)
     */
    public function __construct($output, int $zip64Threshold = self::MAX32)
    {
        $this->output = $output;
        $this->zip64Threshold = min($zip64Threshold, self::MAX32);
    }

    /**
     * Exact size of the archive these entries give, so the download can
     * announce it. Without it a browser takes an interrupted download for a
     * complete one.
     *
     * @param array<string,int> $sizes entry name => content size, in writing order
     */
    public static function size(array $sizes, int $zip64Threshold = self::MAX32): int
    {
        $sink = fopen('php://memory', 'w+b');
        $zip = new self($sink, $zip64Threshold);
        foreach ($sizes as $name => $size) {
            // Headers only; the content is counted, not written.
            $zip->writeLocalHeader((string) $name, 0, $size, 0);
            $zip->offset += $size;
            ftruncate($sink, 0);
            rewind($sink);
        }
        $zip->finish();
        fclose($sink);

        return $zip->offset;
    }

    /** Add a file from disk; it is read twice (CRC, then content) and never buffered. */
    public function addFile(string $name, string $path, int $modifiedAt): void
    {
        $size = filesize($path);
        $crcHex = hash_file('crc32b', $path);
        $input = fopen($path, 'rb');
        if ($size === false || $crcHex === false || $input === false) {
            throw new \RuntimeException('Unable to read a recording for the archive.');
        }
        try {
            $this->writeLocalHeader($name, (int) hexdec($crcHex), $size, $modifiedAt);
            $copied = stream_copy_to_stream($input, $this->output);
        } finally {
            fclose($input);
        }
        if ($copied !== $size) {
            throw new \RuntimeException('A recording changed while the archive was written.');
        }
        $this->offset += $size;
    }

    public function addString(string $name, string $data, int $modifiedAt): void
    {
        $this->writeLocalHeader($name, crc32($data), strlen($data), $modifiedAt);
        $this->write($data);
    }

    public function finish(): void
    {
        $directoryOffset = $this->offset;
        foreach ($this->entries as $entry) {
            $this->writeCentralHeader($entry);
        }
        $directorySize = $this->offset - $directoryOffset;
        $count = count($this->entries);

        $needsZip64 = $count >= self::MAX16 || $directoryOffset >= $this->zip64Threshold || $directorySize >= $this->zip64Threshold;
        if ($needsZip64) {
            $zip64RecordOffset = $this->offset;
            $this->write(pack('VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $count, $count, $directorySize, $directoryOffset));
            $this->write(pack('VVPV', 0x07064b50, 0, $zip64RecordOffset, 1));
        }
        $this->write(pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $needsZip64 ? self::MAX16 : $count,
            $needsZip64 ? self::MAX16 : $count,
            $needsZip64 ? self::MAX32 : $directorySize,
            $needsZip64 ? self::MAX32 : $directoryOffset,
            0
        ));
        fflush($this->output);
    }

    private function writeLocalHeader(string $name, int $crc, int $size, int $modifiedAt): void
    {
        if ($name === '' || strlen($name) > 0xFFFF || strpos($name, '..') !== false || $name[0] === '/' || strpos($name, '\\') !== false) {
            throw new \InvalidArgumentException('Invalid archive entry name.');
        }
        [$time, $date] = $this->dosTime($modifiedAt);
        $large = $size >= $this->zip64Threshold;
        $extra = $large ? pack('vvPP', 0x0001, 16, $size, $size) : '';
        $this->entries[] = array(
            'name' => $name, 'crc' => $crc, 'size' => $size, 'offset' => $this->offset, 'time' => $time, 'date' => $date,
        );
        $this->write(pack(
            'VvvvvvVVVvv',
            0x04034b50,
            $large ? 45 : 20,
            self::UTF8_NAMES,
            0,
            $time,
            $date,
            $crc,
            $large ? self::MAX32 : $size,
            $large ? self::MAX32 : $size,
            strlen($name),
            strlen($extra)
        ) . $name . $extra);
    }

    /** @param array<string,mixed> $entry */
    private function writeCentralHeader(array $entry): void
    {
        $largeSize = $entry['size'] >= $this->zip64Threshold;
        $largeOffset = $entry['offset'] >= $this->zip64Threshold;
        // ZIP64 extra fields appear in this fixed order, only for the fields that overflowed.
        $fields = ($largeSize ? pack('PP', $entry['size'], $entry['size']) : '') . ($largeOffset ? pack('P', $entry['offset']) : '');
        $extra = $fields !== '' ? pack('vv', 0x0001, strlen($fields)) . $fields : '';
        $this->write(pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            45,
            $extra !== '' ? 45 : 20,
            self::UTF8_NAMES,
            0,
            $entry['time'],
            $entry['date'],
            $entry['crc'],
            $largeSize ? self::MAX32 : $entry['size'],
            $largeSize ? self::MAX32 : $entry['size'],
            strlen($entry['name']),
            strlen($extra),
            0,
            0,
            0,
            0,
            $largeOffset ? self::MAX32 : $entry['offset']
        ) . $entry['name'] . $extra);
    }

    /** @return array{0:int,1:int} */
    private function dosTime(int $timestamp): array
    {
        $parts = getdate(max($timestamp, 315532800)); // DOS dates start in 1980
        return array(
            ($parts['hours'] << 11) | ($parts['minutes'] << 5) | intdiv($parts['seconds'], 2),
            (($parts['year'] - 1980) << 9) | ($parts['mon'] << 5) | $parts['mday'],
        );
    }

    private function write(string $bytes): void
    {
        $remaining = $bytes;
        while ($remaining !== '') {
            $written = fwrite($this->output, $remaining);
            if ($written === false || $written === 0) {
                throw new \RuntimeException('Unable to write the archive.');
            }
            $remaining = substr($remaining, $written);
        }
        $this->offset += strlen($bytes);
    }
}
