<?php

declare(strict_types=1);

namespace App\Storage;

use RuntimeException;

/**
 * Schedules and plans on disk, one JSON document each (ADR-0010).
 *
 * Why files and not MariaDB *yet*: an upload and a plan are immutable documents
 * — write once, read whole, list newest-first — which is exactly what a file per
 * record does well, needs no schema migration on a customer's cPanel box, and
 * can be tested here (the sandbox has no MySQL driver, so PDO code would ship
 * unexecuted). The database stays the home of accounts and settings; when
 * multi-user arrives a `PdoStore` implements the same methods and nothing in the
 * API changes.
 *
 * Layout under the storage root:
 *
 *   schedules/{id}/meta.json      upload record
 *   schedules/{id}/source.{ext}   the bytes as uploaded, never modified
 *   plans/{id}.json               one optimisation run (params + verified summary)
 *
 * Guarantees: ids are validated before they touch a path (no traversal), every
 * write is atomic (tmp file + rename), and a document that cannot be decoded is
 * treated as absent rather than trusted.
 */
final class FileStore
{
    public const UPLOADS = 'schedules';
    public const PLANS = 'plans';
    public const ALLOWED_EXTENSIONS = ['xlsx', 'xlsm', 'csv', 'txt'];

    public function __construct(private readonly string $root)
    {
    }

    public function root(): string
    {
        return $this->root;
    }

    /** A 32-hex id — the only thing ever allowed into a path. */
    public static function isId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $id) === 1;
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function extensionOf(string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($extension, self::ALLOWED_EXTENSIONS, true) ? $extension : '';
    }

    /**
     * Adopt an uploaded file into the store.
     *
     * @param string $tmpPath where PHP put the upload (moved, not copied)
     * @param array<string,mixed> $extra fields merged into meta.json
     * @return array<string,mixed> the stored record
     */
    public function createUpload(string $tmpPath, string $filename, string $sha256, array $extra = []): array
    {
        $extension = self::extensionOf($filename);
        if ($extension === '') {
            throw new RuntimeException('unsupported extension for ' . $filename);
        }

        $id = self::newId();
        $directory = $this->uploadDir($id);
        $this->ensureDir($directory);

        $sourcePath = $directory . DIRECTORY_SEPARATOR . 'source.' . $extension;
        if (!@rename($tmpPath, $sourcePath) && !@copy($tmpPath, $sourcePath)) {
            throw new RuntimeException('the uploaded file could not be stored');
        }

        $record = array_merge($extra, [
            'id' => $id,
            'kind' => 'upload',
            'filename' => $filename,
            'extension' => $extension,
            'bytes' => (int) (@filesize($sourcePath) ?: 0),
            'sha256' => $sha256,
            'uploaded_at' => gmdate('Y-m-d\TH:i:s\Z'),
            // Millisecond key for ordering only: two uploads in the same second
            // still list newest-first (the ISO field stays for display).
            'uploaded_ms' => microtime(true),
        ]);

        $this->writeJson($directory . DIRECTORY_SEPARATOR . 'meta.json', $record);

        return $record;
    }

    /**
     * Merge fields into a stored upload record (e.g. the sheet it was read as
     * and its import summary), keeping `id`/`kind` unchangeable.
     *
     * @param array<string,mixed> $extra
     * @return array<string,mixed>|null
     */
    public function patchUpload(string $id, array $extra): ?array
    {
        $record = $this->findUpload($id);
        if ($record === null) {
            return null;
        }
        unset($extra['id'], $extra['kind']);
        $record = array_merge($record, $extra);
        $this->writeJson($this->uploadDir($id) . DIRECTORY_SEPARATOR . 'meta.json', $record);
        return $record;
    }

    /** @return array<string,mixed>|null */
    public function findUpload(string $id): ?array
    {
        if (!self::isId($id)) {
            return null;
        }
        $record = $this->readJson($this->uploadDir($id) . DIRECTORY_SEPARATOR . 'meta.json');
        if ($record === null || ($record['kind'] ?? '') !== 'upload') {
            return null;
        }
        return $record;
    }

    /** Absolute path of the stored schedule, or null when it is gone. */
    public function sourcePath(array $upload): ?string
    {
        $id = (string) ($upload['id'] ?? '');
        $extension = (string) ($upload['extension'] ?? '');
        if (!self::isId($id) || !in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return null;
        }
        $path = $this->uploadDir($id) . DIRECTORY_SEPARATOR . 'source.' . $extension;
        return is_file($path) ? $path : null;
    }

    /**
     * Newest first.
     *
     * @return list<array<string,mixed>>
     */
    public function listUploads(int $limit = 50): array
    {
        $records = [];
        foreach ($this->directories($this->uploadsRoot()) as $directory) {
            $record = $this->readJson($directory . DIRECTORY_SEPARATOR . 'meta.json');
            if ($record !== null && ($record['kind'] ?? '') === 'upload') {
                $records[] = $record;
            }
        }
        return array_slice(self::newestFirst($records), 0, $limit);
    }

    /**
     * @param array<string,mixed> $plan
     * @return array<string,mixed> the stored record
     */
    public function savePlan(array $plan): array
    {
        $id = self::newId();
        $record = array_merge($plan, [
            'id' => $id,
            'kind' => 'plan',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'created_ms' => microtime(true),
        ]);
        $this->writeJson($this->plansRoot() . DIRECTORY_SEPARATOR . $id . '.json', $record);
        return $record;
    }

    /** @return array<string,mixed>|null */
    public function findPlan(string $id): ?array
    {
        if (!self::isId($id)) {
            return null;
        }
        $record = $this->readJson($this->plansRoot() . DIRECTORY_SEPARATOR . $id . '.json');
        if ($record === null || ($record['kind'] ?? '') !== 'plan') {
            return null;
        }
        return $record;
    }

    /**
     * Replace an existing project's answer without giving it a new identity.
     * Creation fields belong to the first version; the update timestamp says
     * when the current cutting list was last changed.
     *
     * @param array<string,mixed> $plan
     * @return array<string,mixed> the stored record
     */
    public function updatePlan(string $id, array $plan): array
    {
        $existing = $this->findPlan($id);
        if ($existing === null) {
            throw new RuntimeException('cannot update an unknown plan');
        }

        $record = array_merge($existing, $plan, [
            'id' => $id,
            'kind' => 'plan',
            'created_at' => $existing['created_at'] ?? gmdate('Y-m-d\TH:i:s\Z'),
            'created_ms' => $existing['created_ms'] ?? microtime(true),
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'updated_ms' => microtime(true),
        ]);
        $this->writeJson($this->plansRoot() . DIRECTORY_SEPARATOR . $id . '.json', $record);
        return $record;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listPlans(?string $uploadId = null, int $limit = 50): array
    {
        $records = [];
        $files = glob($this->plansRoot() . DIRECTORY_SEPARATOR . '*.json') ?: [];
        foreach ($files as $file) {
            $record = $this->readJson($file);
            if ($record === null || ($record['kind'] ?? '') !== 'plan') {
                continue;
            }
            if ($uploadId !== null && ($record['upload_id'] ?? '') !== $uploadId) {
                continue;
            }
            $records[] = $record;
        }
        return array_slice(self::newestFirst($records), 0, $limit);
    }

    /**
     * A plan already produced by this exact request, if it is recent enough.
     *
     * Two clicks on "Optimise" (or a browser retry after a slow response) must
     * not solve the same schedule twice: the second call returns the stored plan
     * instead of starting the engine again.
     *
     * @return array<string,mixed>|null
     */
    public function findPlanByRequest(string $uploadId, string $requestKey, int $ttlSeconds = 600): ?array
    {
        if ($requestKey === '') {
            return null;
        }
        $now = microtime(true);
        foreach ($this->listPlans($uploadId, 200) as $record) {
            if ((string) ($record['request'] ?? '') !== $requestKey) {
                continue;
            }
            if ($now - (float) ($record['created_ms'] ?? 0) > $ttlSeconds) {
                return null;
            }
            return $record;
        }

        return null;
    }

    /**
     * Take the solve lock for one upload. Returns false when somebody else
     * already holds it, so the caller can answer 429 instead of running two
     * engines against the same CPU.
     *
     * The lock is a file created with O_EXCL, which is atomic on every
     * filesystem shared hosting uses. A lock older than `$ttlSeconds` is
     * considered abandoned (the PHP process died mid-solve) and is stolen,
     * because a lock nobody releases would wedge the upload forever.
     */
    public function acquireLock(string $key, int $ttlSeconds = 120): bool
    {
        $path = $this->lockPath($key);
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            $age = @filemtime($path);
            if ($age !== false && (time() - $age) > $ttlSeconds) {
                @unlink($path);
                $handle = @fopen($path, 'x');
            }
            if ($handle === false) {
                return false;
            }
        }

        fwrite($handle, (string) getmypid());
        fclose($handle);

        return true;
    }

    public function releaseLock(string $key): void
    {
        @unlink($this->lockPath($key));
    }

    private function lockPath(string $key): string
    {
        $root = $this->root . DIRECTORY_SEPARATOR . 'locks';
        if (!is_dir($root) && !@mkdir($root, 0o775, true) && !is_dir($root)) {
            throw new RuntimeException('The lock directory could not be created: ' . $root);
        }

        // Only a hash reaches the filesystem: the key may contain user input.
        return $root . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.lock';
    }

    /**
     * @param list<array<string,mixed>> $records
     * @return list<array<string,mixed>>
     */
    private static function newestFirst(array $records): array
    {
        usort($records, static function (array $a, array $b): int {
            $left = (float) ($a['updated_ms'] ?? $a['created_ms'] ?? $a['uploaded_ms'] ?? 0.0);
            $right = (float) ($b['updated_ms'] ?? $b['created_ms'] ?? $b['uploaded_ms'] ?? 0.0);
            if ($left !== $right) {
                return $right <=> $left;
            }
            // Same millisecond: fall back to the id so the order is never random.
            return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
        });
        return array_values($records);
    }

    /** @return list<string> */
    private function directories(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $entries = @scandir($root) ?: [];
        $paths = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $root . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    private function uploadsRoot(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . self::UPLOADS;
    }

    private function plansRoot(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . self::PLANS;
    }

    private function uploadDir(string $id): string
    {
        return $this->uploadsRoot() . DIRECTORY_SEPARATOR . $id;
    }

    private function ensureDir(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }
        if (!@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('cannot create ' . $directory);
        }
    }

    /** Write via a temporary file so a reader never sees half a document. */
    private function writeJson(string $path, array $data): void
    {
        $this->ensureDir(dirname($path));
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('cannot encode ' . basename($path));
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json . "\n") === false) {
            throw new RuntimeException('cannot write ' . basename($path));
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('cannot replace ' . basename($path));
        }
    }

    /** @return array<string,mixed>|null */
    private function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
