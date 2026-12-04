<?php // tests/Fixtures/Jobs/FailingJob.php
namespace Kip\Tests\Fixtures\Jobs;

final class FailingJob
{
    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        throw new \RuntimeException('fails on purpose');
    }
}
