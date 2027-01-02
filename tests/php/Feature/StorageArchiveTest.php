<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\StorageArchive;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StorageArchiveTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/axumatic-archive-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->directory);
    }

    public function test_storage_round_trip_preserves_content_and_owner_only_modes(): void
    {
        $source = $this->directory.'/source';
        mkdir($source.'/nested', 0700, true);
        file_put_contents($source.'/nested/plan.json', "{\"bars\":2}\n");
        file_put_contents($source.'/oauth-private.key', 'test-only-key-material');
        $archive = $this->directory.'/backup.tar';

        $this->assertSame(2, StorageArchive::create($source, $archive));
        $this->assertSame(0600, fileperms($archive) & 0777);
        $destination = $this->directory.'/restored';
        $this->assertSame(2, StorageArchive::restore($archive, $destination));
        $this->assertSame("{\"bars\":2}\n", file_get_contents($destination.'/nested/plan.json'));
        $this->assertSame('test-only-key-material', file_get_contents($destination.'/oauth-private.key'));
        $this->assertSame(0600, fileperms($destination.'/nested/plan.json') & 0777);
        $this->assertSame(0600, fileperms($destination.'/oauth-private.key') & 0777);
    }

    public function test_restore_rejects_traversal_before_opening_the_archive(): void
    {
        $archive = $this->directory.'/traversal.tar';
        $header = str_repeat("\0", 512);
        $header = substr_replace($header, '../escape.txt', 0, strlen('../escape.txt'));
        $header = substr_replace($header, '00000000000', 124, 12);
        $header[156] = '0';
        file_put_contents($archive, $header.str_repeat("\0", 1024));

        try {
            StorageArchive::restore($archive, $this->directory.'/restored');
            $this->fail('A traversal archive was accepted.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('unsafe path', $error->getMessage());
        }
        $this->assertFileDoesNotExist($this->directory.'/escape.txt');
    }

    public function test_restore_refuses_a_non_empty_destination(): void
    {
        $source = $this->directory.'/source';
        mkdir($source);
        file_put_contents($source.'/plan.json', 'new');
        $archive = $this->directory.'/backup.tar';
        StorageArchive::create($source, $archive);
        $destination = $this->directory.'/restored';
        mkdir($destination);
        file_put_contents($destination.'/existing.txt', 'keep me');

        $this->expectException(RuntimeException::class);
        StorageArchive::restore($archive, $destination);
    }

    private function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->remove($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
