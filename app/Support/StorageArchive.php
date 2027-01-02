<?php

declare(strict_types=1);

namespace App\Support;

use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Small, dependency-free tar archive for the file-backed schedule storage.
 *
 * Backups include uploads, plans and OAuth key files, so both archive and
 * restored files are owner-only. The source must not contain symlinks. Restore
 * validates every path before creating the clean destination and never
 * overwrites an existing non-empty directory.
 */
final class StorageArchive
{
    public static function create(string $source, string $archive): int
    {
        $sourceReal = realpath($source);
        if ($sourceReal === false || !is_dir($sourceReal)) {
            throw new RuntimeException('The storage source directory does not exist.');
        }
        $parent = realpath(dirname($archive));
        if ($parent === false || !is_dir($parent)) {
            throw new RuntimeException('The archive parent directory does not exist.');
        }
        if (str_starts_with($parent.DIRECTORY_SEPARATOR, $sourceReal.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Keep the archive outside the storage source directory.');
        }
        if (file_exists($archive)) {
            throw new RuntimeException('Refusing to overwrite an existing archive.');
        }

        $tar = new PharData($archive);
        $count = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceReal, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('Storage archives cannot contain symlinks.');
            }
            if (!$file->isFile()) {
                continue;
            }
            $relative = self::relativePath(substr(
                $file->getPathname(),
                strlen($sourceReal) + 1,
            ));
            $tar->addFile($file->getPathname(), $relative);
            $count++;
        }
        @chmod($archive, 0600);

        return $count;
    }

    public static function restore(string $archive, string $destination): int
    {
        if (!is_file($archive) || !is_readable($archive)) {
            throw new RuntimeException('The storage archive is missing or unreadable.');
        }
        if (file_exists($destination) && !is_dir($destination)) {
            throw new RuntimeException('The restore destination is not a directory.');
        }
        if (is_dir($destination)) {
            $entries = scandir($destination) ?: [];
            if (count(array_diff($entries, ['.', '..'])) !== 0) {
                throw new RuntimeException('Restore requires a clean, empty destination.');
            }
        }

        $fileCount = self::assertSafeTarEntries($archive);
        if ($fileCount === 0) {
            throw new RuntimeException('The archive contains no restorable files.');
        }

        $tar = new PharData($archive);
        $files = [];
        $iterator = new RecursiveIteratorIterator($tar);
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('The archive contains a symlink and was rejected.');
            }
            if (!$file->isFile()) {
                continue;
            }
            $pathname = $file->getPathname();
            $prefix = 'phar://'.str_replace('\\', '/', $tar->getPath()).'/';
            $pathname = str_replace('\\', '/', $pathname);
            if (!str_starts_with($pathname, $prefix)) {
                throw new RuntimeException('The archive contains an unsafe path.');
            }
            $relative = self::relativePath(substr($pathname, strlen($prefix)));
            $files[] = [$file->getPathname(), $relative];
        }

        if (count($files) !== $fileCount) {
            throw new RuntimeException('The archive entries could not be verified completely.');
        }

        if (!is_dir($destination) && !mkdir($destination, 0700, true) && !is_dir($destination)) {
            throw new RuntimeException('The restore destination could not be created.');
        }
        foreach ($files as [$path, $relative]) {
            $target = $destination.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                throw new RuntimeException('A restore directory could not be created.');
            }
            if (!copy($path, $target)) {
                throw new RuntimeException('A stored file could not be restored.');
            }
            @chmod($target, 0600);
        }

        return count($files);
    }

    /**
     * Validate the raw tar headers because PharData silently ignores some
     * traversal entries. Only ordinary files and directories are accepted;
     * links and extended metadata formats are rejected rather than guessed at.
     */
    private static function assertSafeTarEntries(string $archive): int
    {
        $handle = fopen($archive, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The storage archive could not be opened.');
        }

        $count = 0;
        try {
            while (true) {
                $header = fread($handle, 512);
                if ($header === false || strlen($header) !== 512) {
                    throw new RuntimeException('The storage archive has a truncated tar header.');
                }
                if ($header === str_repeat("\0", 512)) {
                    break;
                }

                $name = self::tarString(substr($header, 0, 100));
                $prefix = self::tarString(substr($header, 345, 155));
                if ($prefix !== '') {
                    $name = $prefix.'/'.$name;
                }
                $type = ord($header[156]);
                $isDirectory = $type === 53; // '5'
                $isRegular = $type === 0 || $type === 48 || $type === 32; // NUL, '0', space
                if (!$isRegular && !$isDirectory) {
                    throw new RuntimeException('The archive contains a link or unsupported entry and was rejected.');
                }
                $relative = self::relativePath(rtrim($name, '/'));
                if ($isRegular) {
                    $count++;
                }

                $sizeText = trim(substr($header, 124, 12), " \0");
                if ($sizeText !== '' && preg_match('/^[0-7]+$/', $sizeText) !== 1) {
                    throw new RuntimeException('The archive contains an invalid entry size.');
                }
                $size = $sizeText === '' ? 0 : (int) octdec($sizeText);
                if ($size > PHP_INT_MAX - 511) {
                    throw new RuntimeException('The archive entry is too large.');
                }
                $padding = (512 - ($size % 512)) % 512;
                if (fseek($handle, $size + $padding, SEEK_CUR) !== 0) {
                    throw new RuntimeException('The archive entry could not be skipped safely.');
                }
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }

    private static function tarString(string $value): string
    {
        return rtrim($value, "\0");
    }

    private static function relativePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $segments = explode('/', $path);
        if ($path === '' || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || in_array('..', $segments, true) || in_array('.', $segments, true) || in_array('', $segments, true)) {
            throw new RuntimeException('The archive contains an unsafe path.');
        }

        return implode('/', $segments);
    }
}
