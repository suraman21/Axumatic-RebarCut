<?php

declare(strict_types=1);

namespace App\Spreadsheet;

/**
 * A zip writer in ~100 lines, because an .xlsx is a zip of XML and PHP's
 * `ZipArchive` is an optional extension that is not guaranteed on shared hosting
 * (and is absent from the sandbox this code is tested in).
 *
 * Only the "stored" method is used: the workbook is a few hundred kilobytes of
 * very compressible XML, and storing keeps the writer dependency-free and exact.
 * Everything here is core PHP — `pack()`, `crc32()`, `strlen()`.
 */
final class Zip
{
    /** Fixed DOS timestamp (2026-01-01 00:00) — a workbook is not a build artifact. */
    private const DOS_TIME = 0x0000;
    private const DOS_DATE = 0x2821;

    /**
     * @param array<string,string> $entries file name => contents, in write order
     */
    public static function store(array $entries): string
    {
        $local = '';
        $central = '';
        $offset = 0;

        foreach ($entries as $name => $contents) {
            $crc = crc32($contents);
            $size = strlen($contents);
            $nameLength = strlen($name);

            $header = pack(
                'VvvvvvVVVvv',
                0x04034b50,     // local file header signature
                20,             // version needed to extract (2.0)
                0x0800,         // general purpose flag: UTF-8 names
                0,              // compression method: stored
                self::DOS_TIME,
                self::DOS_DATE,
                $crc,
                $size,
                $size,
                $nameLength,
                0,              // extra field length
            );

            $local .= $header . $name . $contents;

            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,     // central directory header signature
                20,             // version made by
                20,             // version needed
                0x0800,
                0,
                self::DOS_TIME,
                self::DOS_DATE,
                $crc,
                $size,
                $size,
                $nameLength,
                0,              // extra
                0,              // comment
                0,              // disk number
                0,              // internal attributes
                0,              // external attributes
                $offset,
            ) . $name;

            $offset += strlen($header) + $nameLength + $size;
        }

        $end = pack(
            'VvvvvVVv',
            0x06054b50,
            0,                  // this disk
            0,                  // disk with the central directory
            count($entries),
            count($entries),
            strlen($central),
            $offset,
            0,                  // comment length
        );

        return $local . $central . $end;
    }
}
