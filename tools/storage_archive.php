<?php

/** Create or restore a file-backed storage archive. See docs/AUTH-OPS.md. */

declare(strict_types=1);

require __DIR__.'/../bootstrap/autoload.php';

use App\Support\StorageArchive;

$command = $argv[1] ?? '';
$source = $argv[2] ?? '';
$archive = $argv[3] ?? '';

try {
    if ($command === 'create' && $source !== '' && $archive !== '') {
        $count = StorageArchive::create($source, $archive);
        echo json_encode(['ok' => true, 'operation' => 'create', 'files' => $count]), PHP_EOL;
        exit(0);
    }
    if ($command === 'restore' && $source !== '' && $archive !== '') {
        // For restore, argument 2 is the clean destination and argument 3 is
        // the archive, matching create's source/archive ordering.
        $count = StorageArchive::restore($archive, $source);
        echo json_encode(['ok' => true, 'operation' => 'restore', 'files' => $count]), PHP_EOL;
        exit(0);
    }
    fwrite(STDERR, "Usage: php tools/storage_archive.php create SOURCE ARCHIVE.tar\n"
        ."       php tools/storage_archive.php restore CLEAN_DESTINATION ARCHIVE.tar\n");
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, 'Storage archive error: '.$error->getMessage().PHP_EOL);
    exit(1);
}
