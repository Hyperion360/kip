<?php // tests/Fixtures/Jobs/FailsOnceJob.php
namespace Kip\Tests\Fixtures\Jobs;

/** Throws on its first run (no marker file yet), succeeds on the second. */
final class FailsOnceJob
{
    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        $marker = (string) $payload['marker'];
        if (!is_file($marker)) {
            touch($marker);
            throw new \RuntimeException('first run fails');
        }
        unlink($marker);
    }
}
