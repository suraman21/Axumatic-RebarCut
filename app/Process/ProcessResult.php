<?php

declare(strict_types=1);

namespace App\Process;

/**
 * Outcome of one child process. Deliberately dumb: the runner produces it, the
 * caller decides what it means.
 */
final class ProcessResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout = '',
        public readonly string $stderr = '',
        public readonly bool $timedOut = false,
        public readonly float $durationMs = 0.0,
        /** True when the runner hit its output cap, so stdout is incomplete. */
        public readonly bool $stdoutTruncated = false,
        public readonly bool $stderrTruncated = false,
    ) {
    }

    public function ok(): bool
    {
        return !$this->timedOut && $this->exitCode === 0;
    }

    /**
     * A capped stream means the child produced more than we kept. We never
     * parse a truncated stream as JSON: a half-read result must fail loudly.
     */
    public function stdoutComplete(): bool
    {
        return !$this->stdoutTruncated;
    }

    /** Decode stdout as JSON, or null when it is not a JSON object/array. */
    public function json(): ?array
    {
        if ($this->stdoutTruncated) {
            return null;
        }
        $trimmed = trim($this->stdout);
        if ($trimmed === '') {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** Last N bytes of stderr, for logs and error details (never for users). */
    public function stderrExcerpt(int $bytes = 2000): string
    {
        $stderr = trim($this->stderr);
        if (strlen($stderr) <= $bytes) {
            return $stderr;
        }
        return '...' . substr($stderr, -$bytes);
    }

    /** Short human description for a health payload or log line. */
    public function describe(): string
    {
        if ($this->timedOut) {
            return sprintf('timed out after %.1f s', $this->durationMs / 1000);
        }
        if ($this->exitCode !== 0) {
            $excerpt = $this->stderrExcerpt(300);
            return sprintf('exit %d%s', $this->exitCode, $excerpt === '' ? '' : ': ' . $excerpt);
        }
        return sprintf('exit 0 in %.0f ms', $this->durationMs);
    }
}
