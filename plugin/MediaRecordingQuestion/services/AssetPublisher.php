<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Copies the plugin's scripts and styles into LimeSurvey's public asset
 * directory, each version into a directory of its own named after the file
 * contents.
 *
 * Yii's asset manager is not enough here: it names the copy after the source
 * directory's modification time, which often stays the same when single
 * files are replaced, so respondents would keep running the old recorder
 * after an update. And it copies in place, so a page opened at that moment
 * could load half a script.
 */
class MediaRecordingQuestion_AssetPublisher
{
    public const DIRECTORY_PREFIX = 'media-recording-';

    /**
     * Publish $source below $publicDirectory unless this version is there.
     *
     * @param string $source directory with the files
     * @param string $publicDirectory LimeSurvey's asset directory
     *
     * @return string name of the directory created in $publicDirectory
     */
    public static function publish($source, $publicDirectory)
    {
        $files = self::files($source);
        $name = self::DIRECTORY_PREFIX . self::version($source, $files);
        $target = $publicDirectory . '/' . $name;
        if (is_dir($target)) {
            return $name;
        }

        // Complete under a temporary name first; the rename makes it visible at once.
        $partial = $target . '.' . bin2hex(random_bytes(6));
        $complete = self::copyFiles($source, $files, $partial) && @rename($partial, $target);
        if (!$complete) {
            self::remove($partial);
            // Another request may have published the same version meanwhile.
            if (!is_dir($target)) {
                throw new RuntimeException('Cannot publish the recorder assets to ' . $publicDirectory . '.');
            }
        }

        return $name;
    }

    /** @return bool whether every file was copied */
    private static function copyFiles($source, array $files, $target)
    {
        foreach ($files as $file) {
            $directory = dirname($target . '/' . $file);
            if (!is_dir($directory) && !@mkdir($directory, 0777, true)) {
                return false;
            }
            if (!@copy($source . '/' . $file, $target . '/' . $file)) {
                return false;
            }
        }

        return true;
    }

    /** @return string hash of all file names and contents */
    private static function version($source, array $files)
    {
        $hash = hash_init('sha256');
        foreach ($files as $file) {
            hash_update($hash, $file . "\0" . hash_file('sha256', $source . '/' . $file));
        }

        return substr(hash_final($hash), 0, 16);
    }

    /** @return string[] paths relative to $directory, sorted */
    private static function files($directory)
    {
        $files = array();
        $entries = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries) as $file) {
            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
        }
        sort($files);

        return $files;
    }

    private static function remove($directory)
    {
        if (!is_dir($directory)) {
            return;
        }
        $entries = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($directory);
    }
}
