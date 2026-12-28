<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Assert;

/**
 * Read a zip back the way a spreadsheet application will: walk the central
 * directory, then the local headers, and hand out the stored bytes.
 *
 * PHP's zip extension is not present in the sandbox, and a writer that cannot be
 * read back is not a writer — so the tests carry their own reader.
 *
 * @return array<string,string>
 */
function entries(string $zip): array
{
    $end = strrpos($zip, "PK\x05\x06");
    Assert::true($end !== false, 'no end-of-central-directory record');

    $counts = unpack('vdisk/vcddisk/ventries/vtotal/Vsize/Voffset', substr($zip, (int) $end + 4, 18));
    $count = (int) ($counts['total'] ?? 0);
    $offset = (int) ($counts['offset'] ?? 0);

    $entries = [];
    for ($index = 0; $index < $count; $index++) {
        $header = unpack(
            'Vsignature/vmade/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextra/vcomment/vdisk/vinternal/Vexternal/VlocalOffset',
            substr($zip, $offset, 46)
        );
        Assert::same(0x02014b50, $header['signature'], 'bad central directory signature');

        $name = substr($zip, $offset + 46, (int) $header['nameLength']);
        $localOffset = (int) $header['localOffset'];

        $local = unpack('Vsignature', substr($zip, $localOffset, 4));
        Assert::same(0x04034b50, $local['signature'], 'bad local header signature for ' . $name);
        $localHeader = unpack(
            'vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextra',
            substr($zip, $localOffset + 4, 26)
        );

        $dataStart = $localOffset + 30 + (int) $localHeader['nameLength'] + (int) $localHeader['extra'];
        $data = substr($zip, $dataStart, (int) $header['size']);

        // Compare the raw four bytes: crc32() is signed on 32-bit PHP, so an
        // integer comparison would fail for every high-bit CRC.
        Assert::same(
            bin2hex(substr($zip, $offset + 16, 4)),
            bin2hex(pack('V', crc32($data))),
            'CRC mismatch for ' . $name
        );

        $entries[$name] = $data;
        $offset += 46 + (int) $header['nameLength'] + (int) $header['extra'] + (int) $header['comment'];
    }

    return $entries;
}
