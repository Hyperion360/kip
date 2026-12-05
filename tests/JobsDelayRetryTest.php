<?php // tests/JobsDelayRetryTest.php
namespace Kip\Tests;

use Kip\Database;
use Kip\Jobs;
use Kip\Migrations\Migrator;
use PHPUnit\Framework\TestCase;

/** Delayed jobs and opt-in retries, on the schema the real skeleton migrations build. */
final class JobsDelayRetryTest extends TestCase
{
    private Database $db;
    private Jobs $jobs;

    protected function setUp(): void
    {
        $this->db = new Database('sqlite::memory:');
        (new Migrator($this->db, dirname(__DIR__) . '/skeleton/app/migrations'))->migrate();
        $this->jobs = new Jobs($this->db);
    }

    /** Move a row's run_at into the past, standing in for the clock passing. */
    private function makeDue(int $id): void
    {
        $this->db->query('UPDATE jobs SET run_at = ? WHERE id = ?', [gmdate('Y-m-d\TH:i:s\Z', time() - 1), $id]);
    }

    public function test_plain_enqueue_keeps_today_exact_insert(): void
    {
        $sql = [];
        $this->db->onQuery(function (string $s) use (&$sql): void { $sql[] = $s; });
        $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $this->assertSame(['INSERT INTO jobs (job_class, payload, status, created_at) VALUES (?, ?, ?, ?)'], $sql);
    }

    public function test_a_delayed_job_waits_until_its_time(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 3600);
        $this->assertNull($this->jobs->runNext());
        $this->makeDue($id);
        $this->assertSame('done', $this->jobs->runNext()['status']);
    }

    public function test_run_at_is_stored_in_utc(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
        $runAt = (string) $this->db->one('SELECT run_at FROM jobs WHERE id = ?', [$id])['run_at'];
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $runAt);
        $this->assertEqualsWithDelta(time() + 60, strtotime($runAt), 2);
    }

    public function test_a_delayed_job_does_not_block_a_due_one_behind_it(): void
    {
        $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 3600);
        $due = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $this->assertSame($due, (int) $this->jobs->runNext()['id']);
    }

    public function test_a_failing_job_with_retries_goes_back_to_pending_with_backoff(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, ['k' => 'v'], maxAttempts: 3);
        $row = $this->jobs->runNext();
        $this->assertSame('pending', $row['status']);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertStringContainsString('fails on purpose', (string) $row['error']);
        $this->assertSame('{"k":"v"}', $row['payload']); // kept for the next attempt
        $this->assertEqualsWithDelta(time() + 30, strtotime((string) $row['run_at']), 2);
        $this->assertNull($this->jobs->runNext()); // not due yet

        $this->makeDue($id);
        $row = $this->jobs->runNext();
        $this->assertSame(2, (int) $row['attempts']);
        $this->assertEqualsWithDelta(time() + 60, strtotime((string) $row['run_at']), 2); // doubled
    }

    public function test_a_retry_that_cannot_be_written_back_throws(): void
    {
        // The retry write matches no row: the worker must say so loudly
        // instead of reporting a retry that was never scheduled.
        $this->db->exec("CREATE TRIGGER retry_skip BEFORE UPDATE ON jobs WHEN NEW.status = 'pending' BEGIN SELECT RAISE(IGNORE); END");
        $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 2);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('retry could be scheduled');
        $this->jobs->runNext();
    }

    public function test_a_retry_never_overwrites_a_row_that_is_no_longer_running(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 2);
        // Something else finished the row while the job ran: the retry write must not reopen it.
        $this->db->exec("CREATE TRIGGER finish_first AFTER UPDATE OF status ON jobs WHEN NEW.status = 'running' BEGIN UPDATE jobs SET status = 'done' WHERE id = NEW.id; END");
        try {
            $this->jobs->runNext();
            $this->fail('expected the stale retry write to throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('retry could be scheduled', $e->getMessage());
        }
        $this->assertSame('done', $this->db->one('SELECT status FROM jobs WHERE id = ?', [$id])['status']);
    }

    public function test_a_stale_retry_never_requeues_another_workers_live_claim(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 3);
        // While this attempt runs, an operator resets the row and a second
        // worker claims it again: still running, but on a newer attempt.
        $this->db->exec("CREATE TRIGGER reclaimed AFTER UPDATE OF status ON jobs WHEN NEW.status = 'running' AND NEW.attempts = 1 BEGIN UPDATE jobs SET attempts = 2 WHERE id = NEW.id; END");
        try {
            $this->jobs->runNext();
            $this->fail('expected the stale retry write to throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('retry could be scheduled', $e->getMessage());
            $this->assertStringContainsString('fails on purpose', $e->getMessage(), 'the job\'s own failure must survive the miss');
        }
        $row = $this->db->one('SELECT status, attempts FROM jobs WHERE id = ?', [$id]);
        $this->assertSame(['running', 2], [$row['status'], (int) $row['attempts']]);
    }

    public function test_the_last_attempt_fails_terminally(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 2);
        $this->jobs->runNext();
        $this->makeDue($id);
        $row = $this->jobs->runNext();
        $this->assertSame('failed', $row['status']);
        $this->assertSame(2, (int) $row['attempts']);
        $this->assertNull($this->jobs->runNext());
    }

    public function test_backoff_caps_at_one_hour(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 20);
        $this->db->query('UPDATE jobs SET attempts = 12 WHERE id = ?', [$id]);
        $row = $this->jobs->runNext();
        $this->assertEqualsWithDelta(time() + 3600, strtotime((string) $row['run_at']), 2);
    }

    public function test_a_job_that_succeeds_on_retry_is_done_with_no_error(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailsOnceJob::class, ['marker' => sys_get_temp_dir() . '/kip-fails-once-' . bin2hex(random_bytes(4))], maxAttempts: 2);
        $this->assertSame('pending', $this->jobs->runNext()['status']);
        $this->makeDue($id);
        $row = $this->jobs->runNext();
        $this->assertSame('done', $row['status']);
        $this->assertNull($row['error']);
        $this->assertNull($row['payload']);
    }

    public function test_a_retryable_job_that_succeeds_first_time_is_done_and_not_requeued(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], maxAttempts: 3);
        $row = $this->jobs->runNext();
        $this->assertSame('done', $row['status']);
        $this->assertNull($row['error']);
        $this->assertNull($row['payload']);
        $this->assertSame(1, (int) $this->db->one('SELECT attempts FROM jobs WHERE id = ?', [$id])['attempts']);
        $this->assertNull($this->jobs->runNext());
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function badOptions(): array
    {
        return ['negative delay' => [-1, 1], 'zero attempts' => [0, 0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badOptions')]
    public function test_nonsense_options_are_rejected(int $delay, int $attempts): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: $delay, maxAttempts: $attempts);
    }

    public function test_a_row_due_exactly_now_is_claimed(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
        $this->db->query('UPDATE jobs SET run_at = ? WHERE id = ?', [gmdate('Y-m-d\TH:i:s\Z'), $id]);
        $this->assertNotNull($this->jobs->claim()); // run_at <= now, inclusive
    }

    public function test_a_due_job_behind_a_backlog_of_future_jobs_is_claimed(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 3600);
        }
        $due = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 3600);
        $this->makeDue($due);
        $this->assertSame($due, (int) $this->jobs->claim()['id']);
        $this->assertNull($this->jobs->claim()); // the 200 future rows stay put
    }

    public function test_the_lower_id_wins_between_an_immediate_and_a_due_delayed_job(): void
    {
        $delayed = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 3600);
        $immediate = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $later = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $this->makeDue($delayed);
        $this->assertSame([$delayed, $immediate, $later], [
            (int) $this->jobs->claim()['id'], (int) $this->jobs->claim()['id'], (int) $this->jobs->claim()['id'],
        ]);
    }

    public function test_mark_done_refuses_a_row_that_is_not_running(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        try {
            $this->jobs->markDone($id);
            $this->fail('markDone() wrote a pending row');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no longer running', $e->getMessage());
        }
        $this->assertSame('pending', $this->db->one('SELECT status FROM jobs WHERE id = ?', [$id])['status']);
    }

    public function test_mark_failed_refuses_a_finished_row(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $this->assertSame('done', $this->jobs->runNext()['status']);
        $this->expectException(\RuntimeException::class);
        $this->jobs->markFailed($id, 'late');
    }

    /** Stand in for a worker that died: claimed long ago, never settled. */
    private function stale(int $id, int $secondsAgo): void
    {
        $this->jobs->claim();
        $this->db->query('UPDATE jobs SET ran_at = ? WHERE id = ?', [date('c', time() - $secondsAgo), $id]);
    }

    public function test_recover_stale_fails_a_one_shot_job_and_never_reruns_it(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, []);
        $this->stale($id, 600);
        $this->assertSame(['requeued' => 0, 'failed' => 1], $this->jobs->recoverStale(300));
        $row = $this->db->one('SELECT status, error FROM jobs WHERE id = ?', [$id]);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('worker stopped mid-job', (string) $row['error']);
        $this->assertNull($this->jobs->claim());
    }

    public function test_recover_stale_requeues_a_job_with_attempts_left(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], maxAttempts: 3);
        $this->stale($id, 600);
        $this->assertSame(['requeued' => 1, 'failed' => 0], $this->jobs->recoverStale(300));
        $row = $this->jobs->runNext();
        $this->assertSame([$id, 'done', 2], [(int) $row['id'], $row['status'], (int) $row['attempts']]);
    }

    public function test_recover_stale_fails_a_retryable_job_that_used_every_attempt(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 2);
        $this->assertSame('pending', $this->jobs->runNext()['status']); // attempt 1 failed, retry queued
        $this->makeDue($id);
        $this->stale($id, 600); // attempt 2 claimed, then the worker died
        $this->assertSame(2, (int) $this->db->one('SELECT attempts FROM jobs WHERE id = ?', [$id])['attempts']);
        $this->assertSame(['requeued' => 0, 'failed' => 1], $this->jobs->recoverStale(300));
        $this->assertSame('failed', $this->db->one('SELECT status FROM jobs WHERE id = ?', [$id])['status']);
        $this->assertNull($this->jobs->claim());
    }

    public function test_recover_stale_leaves_a_recent_running_row_alone(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], maxAttempts: 3);
        $this->stale($id, 10);
        $this->assertSame(['requeued' => 0, 'failed' => 0], $this->jobs->recoverStale(300));
        $this->assertSame('running', $this->db->one('SELECT status FROM jobs WHERE id = ?', [$id])['status']);
    }

    public function test_recover_stale_rejects_a_zero_threshold(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->jobs->recoverStale(0);
    }

    public function test_delay_and_retries_combine(): void
    {
        $id = $this->jobs->enqueue(Fixtures\Jobs\FailingJob::class, [], delaySeconds: 60, maxAttempts: 2);
        $this->assertNull($this->jobs->runNext()); // delayed
        $this->makeDue($id);
        $this->assertSame('pending', $this->jobs->runNext()['status']); // first failure retries
        $this->makeDue($id);
        $this->assertSame('failed', $this->jobs->runNext()['status']);
    }

    public function test_two_workers_never_run_a_retried_row_twice(): void
    {
        $file = sys_get_temp_dir() . '/kip-jobs-retry-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $a = new Database('sqlite:' . $file);
            (new Migrator($a, dirname(__DIR__) . '/skeleton/app/migrations'))->migrate();
            $b = new Database('sqlite:' . $file);
            $id = (new Jobs($a))->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 2);
            $this->assertSame('pending', (new Jobs($a))->runNext()['status']);
            $a->query('UPDATE jobs SET run_at = ? WHERE id = ?', [gmdate('Y-m-d\TH:i:s\Z', time() - 1), $id]);
            // Sequential claims on two handles: the second finds the row already running.
            $first = (new Jobs($a))->claim();
            $second = (new Jobs($b))->claim();
            $this->assertNotNull($first);
            $this->assertNull($second);
            $this->assertSame(2, (int) ($a->one('SELECT attempts FROM jobs WHERE id = ?', [$id])['attempts'] ?? 0));
        } finally {
            foreach ([$file, "{$file}-wal", "{$file}-shm"] as $f) { if (is_file($f)) unlink($f); }
        }
    }

    public function test_a_claim_does_not_run_a_row_rescheduled_after_it_was_read(): void
    {
        $file = sys_get_temp_dir() . '/kip-jobs-aba-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $a = new Database('sqlite:' . $file);
            (new Migrator($a, dirname(__DIR__) . '/skeleton/app/migrations'))->migrate();
            $b = new Database('sqlite:' . $file);
            $id = (new Jobs($a))->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
            $this->makeDueOn($a, $id);
            // Worker B has read the due row; before its claim UPDATE runs, worker A
            // claims it, fails it, and reschedules it (pending again, run_at in the future).
            $fired = false;
            $b->onQuery(function (string $sql) use (&$fired, $a, $id): void {
                if (!$fired && str_starts_with($sql, 'UPDATE jobs SET status')) {
                    $fired = true;
                    $a->query('UPDATE jobs SET run_at = ? WHERE id = ?', [gmdate('Y-m-d\TH:i:s\Z', time() + 30), $id]);
                }
            });
            $this->assertNull((new Jobs($b))->claim());
            $this->assertTrue($fired);
            $this->assertSame(0, (int) $a->one('SELECT attempts FROM jobs WHERE id = ?', [$id])['attempts']);
        } finally {
            foreach ([$file, "{$file}-wal", "{$file}-shm"] as $f) { if (is_file($f)) unlink($f); }
        }
    }

    public function test_a_stalled_claim_cannot_take_a_row_another_worker_already_retried(): void
    {
        $file = sys_get_temp_dir() . '/kip-jobs-stale-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $a = new Database('sqlite:' . $file);
            (new Migrator($a, dirname(__DIR__) . '/skeleton/app/migrations'))->migrate();
            $b = new Database('sqlite:' . $file);
            $jobsA = new Jobs($a);
            $jobsB = new Jobs($b);
            $id = $jobsA->enqueue(Fixtures\Jobs\FailingJob::class, [], maxAttempts: 2);
            // Worker A has read the row at attempts=0. Before its claim UPDATE runs, worker B
            // claims it, fails it, and reschedules it (attempts=1); A then stalls past the backoff.
            $fired = false;
            $a->onQuery(function (string $sql) use (&$fired, $jobsB, $b, $id): void {
                if (!$fired && str_starts_with($sql, 'UPDATE jobs SET status')) {
                    $fired = true;
                    $this->assertSame('pending', $jobsB->runNext()['status']);
                    $this->makeDueOn($b, $id);
                }
            });
            $row = $jobsA->runNext();
            $this->assertTrue($fired);
            // A lost the stale claim, re-read attempts=1, claimed attempt 2 of 2, and failed terminally.
            $this->assertSame('failed', $row['status']);
            $this->assertSame(2, (int) $row['attempts']);
            $this->assertSame(2, (int) $a->one('SELECT attempts FROM jobs WHERE id = ?', [$id])['attempts']);
        } finally {
            foreach ([$file, "{$file}-wal", "{$file}-shm"] as $f) { if (is_file($f)) unlink($f); }
        }
    }

    public function test_a_transient_probe_error_is_not_cached_as_a_legacy_schema(): void
    {
        $jobs = new Jobs($this->db);
        $fail = true;
        $this->db->onQuery(function (string $sql) use (&$fail): void {
            if ($fail && str_contains($sql, 'max_attempts FROM jobs WHERE id = 0')) {
                throw new \PDOException('database is locked');
            }
        });
        try {
            $jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
            $this->fail('the transient error should surface');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
        $fail = false;
        // The next call probes again and finds the columns: scheduling is on, not legacy.
        $id = $jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
        $this->assertNotNull($this->db->one('SELECT run_at FROM jobs WHERE id = ?', [$id])['run_at']);
    }

    /** @return array<string, array{string}> */
    public static function missingColumnStates(): array
    {
        return ['PostgreSQL' => ['42703'], 'MySQL' => ['42S22']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('missingColumnStates')]
    public function test_a_missing_column_sqlstate_from_another_driver_means_legacy(string $state): void
    {
        $this->db->onQuery(static function (string $sql) use ($state): void {
            if (str_contains($sql, 'max_attempts FROM jobs WHERE id = 0')) {
                $e = new \PDOException('column "run_at" does not exist');
                $e->errorInfo = [$state, 7, 'column "run_at" does not exist'];
                throw $e;
            }
        });
        $this->expectException(\LogicException::class);
        (new Jobs($this->db))->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
    }

    public function test_a_recognised_legacy_schema_is_cached_so_the_probe_runs_once(): void
    {
        $probes = 0;
        $this->db->onQuery(static function (string $sql) use (&$probes): void {
            if (str_contains($sql, 'max_attempts FROM jobs WHERE id = 0')) {
                $probes++;
                throw new \PDOException('no such column: run_at');
            }
        });
        $jobs = new Jobs($this->db);
        for ($i = 0; $i < 2; $i++) {
            try {
                $jobs->enqueue(Fixtures\Jobs\NoopJob::class, [], delaySeconds: 60);
                $this->fail('a legacy schema should refuse a delay');
            } catch (\LogicException) {
            }
        }
        $this->assertSame(1, $probes);
    }

    public function test_run_next_does_not_settle_a_row_another_worker_reclaimed(): void
    {
        // The handler stands in for a slow worker: while it runs, the row is
        // recovered as stale and claimed again, so attempts moves past ours.
        ReclaimedMidRunJob::$db = $this->db;
        $id = $this->jobs->enqueue(ReclaimedMidRunJob::class, [], maxAttempts: 3);
        try {
            $this->jobs->runNext();
            $this->fail('runNext must refuse an outcome for an attempt it no longer owns');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no longer running on this attempt', $e->getMessage());
        }
        $row = $this->db->one('SELECT status, attempts FROM jobs WHERE id = ?', [$id]);
        $this->assertSame('running', $row['status']); // the newer claim still owns it
        $this->assertSame(2, (int) $row['attempts']);
    }

    private function makeDueOn(Database $db, int $id): void
    {
        $db->query('UPDATE jobs SET run_at = ? WHERE id = ?', [gmdate('Y-m-d\TH:i:s\Z', time() - 1), $id]);
    }
}

final class ReclaimedMidRunJob
{
    public static Database $db;

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        self::$db->query("UPDATE jobs SET attempts = attempts + 1 WHERE status = 'running'");
    }
}
