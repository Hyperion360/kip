<?php // tests/Fixtures/Jobs/NoopJob.php
namespace Kip\Tests\Fixtures\Jobs;

final class NoopJob
{
    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void {}
}
