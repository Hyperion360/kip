<?php // tests/Cli/QueueWorkRetryTest.php
namespace Kip\Tests\Cli;

use PHPUnit\Framework\TestCase;

/** queue:work on a job queued with retries: the failed attempt is reported as a retry, never as done. */
final class QueueWorkRetryTest extends TestCase
{
    use CliAppHarness;

    protected function setUp(): void
    {
        $this->buildCliApp(withMigrations: true);
        [$out, $code] = $this->cli(['migrate']);
        $this->assertSame(0, $code, $out);
        mkdir($this->cliApp . '/app/src/Jobs', 0777, true);
        file_put_contents($this->cliApp . '/app/src/Jobs/BoomJob.php', <<<'PHP'
        <?php
        namespace App\Jobs;
        final class BoomJob
        {
            public function handle(array $payload): void
            {
                throw new \RuntimeException('boom on purpose');
            }
        }
        PHP);
    }

    protected function tearDown(): void
    {
        $this->tearDownCliApp();
    }

    private function enqueueWithRetries(int $maxAttempts): int
    {
        $script = sprintf(
            'require %s; $db = new Kip\Database(%s); echo (new Kip\Jobs($db))->enqueue("App\\\\Jobs\\\\BoomJob", [], maxAttempts: %d);',
            var_export($this->cliApp . '/vendor/autoload.php', true),
            var_export('sqlite:' . $this->cliApp . '/app/data.sqlite', true),
            $maxAttempts
        );
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $lines, $code);
        $this->assertSame(0, $code, implode("\n", $lines));
        return (int) implode('', $lines);
    }

    public function test_a_retried_attempt_is_reported_as_a_retry_not_done(): void
    {
        $id = $this->enqueueWithRetries(3);
        [$out, $code] = $this->cli(['queue:work', '--once']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString(sprintf('kip: job #%d (App\Jobs\BoomJob) failed, attempt 1 of 3, retrying at ', $id), $out);
        $this->assertStringNotContainsString(': done', $out);
    }

    public function test_the_final_attempt_prints_the_plain_failed_line_and_exits_1(): void
    {
        $id = $this->enqueueWithRetries(2);
        [$out, $code] = $this->cli(['queue:work', '--once']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('failed, attempt 1 of 2, retrying at ', $out);

        // Let the clock pass: make the rescheduled row due, then run the last attempt.
        $pdo = new \PDO('sqlite:' . $this->cliApp . '/app/data.sqlite');
        $pdo->prepare('UPDATE jobs SET run_at = ? WHERE id = ?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 1), $id]);
        [$out, $code] = $this->cli(['queue:work', '--once']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString(sprintf('kip: job #%d (App\Jobs\BoomJob) failed: ', $id), $out);
        $this->assertStringNotContainsString('retrying', $out);
    }
}
