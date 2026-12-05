<?php // src/Jobs.php

declare(strict_types=1);
namespace Kip;

/**
 * Durable background jobs, table-backed. `enqueue()` writes one row into the
 * app's `jobs` table through the caller's own Kip\Database: inside a caller's
 * transaction the row lives and dies with it (a rolled-back request rolls its
 * jobs back too), outside one it commits immediately. A worker (`bin/kip
 * queue:work`) claims the oldest pending row, executes it, and records the
 * outcome in the row. `App::defer()` remains the in-request tool; jobs are
 * the durable one. A job can be delayed, and a job that is safe to run twice can
 * opt into retries with backoff; both need the jobs migration that adds run_at,
 * attempts, and max_attempts. On an app without it, the first claim per Jobs
 * instance sends one probe that fails (onQuery listeners see it); every other
 * statement is unchanged.
 *
 * The job contract, duck-typed and closure-free so a row is plain data:
 * a job is any class with a public non-static `handle(array $payload): void`
 * method and a constructor the runner can call with no arguments. The runner
 * builds a fresh instance per run and passes the JSON-decoded payload array.
 * The shape is checked with reflection at enqueue() time (so a typo fails in
 * the request, not on a worker) and again at run() time (a class can change
 * between the two); a drifted row fails visibly, it is never silently skipped.
 */
final class Jobs
{
    /** Lost claim races before the worker gives up loudly: far past any sane two-worker contention. */
    private const CLAIM_ATTEMPTS = 25;

    /** First retry waits this long; each later one doubles it, up to RETRY_CAP_SECONDS. */
    private const RETRY_BASE_SECONDS = 30;
    private const RETRY_CAP_SECONDS = 3600;
    private const UTC = 'Y-m-d\TH:i:s\Z';

    /** null until probed: does this app's jobs table have run_at, attempts, max_attempts? */
    private ?bool $scheduling = null;

    public function __construct(private Database $db) {}

    /**
     * Queue a job. The INSERT joins the caller's transaction when one is open
     * (same connection only) and autocommits otherwise; workers see the row
     * only once the OUTER commit lands. Payload is stored as JSON, so it must
     * survive json_encode(); treat it as plaintext database content, never put
     * a bearer secret (a raw reset token, say) in it.
     *
     * $delaySeconds holds the job until that many seconds from now.
     * $maxAttempts above 1 retries a job that throws, waiting 30 seconds,
     * then 60, doubling up to an hour; only opt in for a job that is safe to
     * run twice. Both need the jobs migration that adds run_at, attempts, and
     * max_attempts; without it they throw instead of being ignored.
     *
     * @param array<string, mixed> $payload
     * @return int the new job row id
     */
    public function enqueue(string $jobClass, array $payload, int $delaySeconds = 0, int $maxAttempts = 1): int
    {
        self::assertJobShape($jobClass);
        if ($delaySeconds < 0 || $maxAttempts < 1) {
            throw new \InvalidArgumentException("Jobs::enqueue() needs delaySeconds >= 0 and maxAttempts >= 1, got {$delaySeconds} and {$maxAttempts}");
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($delaySeconds === 0 && $maxAttempts === 1) {
            // Today's exact statement: an app that never delays or retries
            // sends the same SQL as before, on either schema.
            $this->db->query(
                'INSERT INTO jobs (job_class, payload, status, created_at) VALUES (?, ?, ?, ?)',
                [$jobClass, $json, 'pending', date('c')]
            );
            return (int) $this->db->lastInsertId();
        }
        if (!$this->scheduling()) {
            throw new \LogicException(
                'Jobs::enqueue() with a delay or retries needs the jobs.run_at, jobs.attempts, and jobs.max_attempts columns. '
                . 'Add a migration with the three ALTER TABLE lines shown in guide chapter 14 (Email), next to the enqueue example, and run php bin/kip migrate.'
            );
        }
        $this->db->query(
            'INSERT INTO jobs (job_class, payload, status, created_at, run_at, max_attempts) VALUES (?, ?, ?, ?, ?, ?)',
            [$jobClass, $json, 'pending', date('c'), $delaySeconds > 0 ? gmdate(self::UTC, time() + $delaySeconds) : null, $maxAttempts]
        );
        return (int) $this->db->lastInsertId();
    }

    /**
     * Claim the oldest pending row and flip it to running, atomically: the
     * UPDATE rechecks status='pending', so when two workers race, the loser's
     * UPDATE matches nothing, it re-reads, and the same row is never handed
     * out twice. Returns the claimed row (id, job_class, payload, plus attempts
     * and max_attempts on the new schema, attempts already counting this claim)
     * or null when nothing is pending.
     *
     * Throws when a framework transaction is open on this connection: a claim
     * inside one would revert to pending on its rollback and re-run a job
     * whose side effects already happened. The worker owns an autocommit
     * connection; jobs that need transactions open and close their own.
     *
     * @return array<string, mixed>|null
     */
    public function claim(): ?array
    {
        if ($this->db->transactionDepth() > 0) {
            throw new \RuntimeException(sprintf(
                'Jobs::claim() needs an autocommit connection, a transaction is open (depth %d). '
                . 'Run workers outside Database::begin()/commit(); a claim inside a transaction '
                . 'reverts to pending on its rollback and runs twice.',
                $this->db->transactionDepth()
            ));
        }
        $scheduling = $this->scheduling();
        for ($attempt = 0; $attempt < self::CLAIM_ATTEMPTS; $attempt++) {
            $candidate = $scheduling
                ? $this->nextDue()
                : $this->db->one('SELECT id, job_class, payload FROM jobs WHERE status = ? ORDER BY id LIMIT 1', ['pending']);
            if ($candidate === null) {
                return null;
            }
            // The scheduling UPDATE rechecks the due time and the attempts count
            // it read: between the read and here another worker may have failed
            // this row and pushed its run_at out, or claimed and rescheduled it
            // (status is pending again, attempts moved). Either way this claim
            // is stale and must lose, or the attempts it reports would be wrong.
            $claimed = $this->db->query(
                $scheduling
                    ? 'UPDATE jobs SET status = ?, ran_at = ?, attempts = attempts + 1 WHERE id = ? AND status = ? AND (run_at IS NULL OR run_at <= ?) AND attempts = ?'
                    : 'UPDATE jobs SET status = ?, ran_at = ? WHERE id = ? AND status = ?',
                $scheduling
                    ? ['running', date('c'), $candidate['id'], 'pending', gmdate(self::UTC), (int) $candidate['attempts']]
                    : ['running', date('c'), $candidate['id'], 'pending']
            )->rowCount();
            if ($claimed === 1) {
                if ($scheduling) {
                    $candidate['attempts'] = (int) $candidate['attempts'] + 1;
                }
                return $candidate;
            }
            usleep(5000); // lost the race: brief pause, then re-read the queue
        }
        throw new \RuntimeException(sprintf(
            'Jobs::claim() lost %d claim races in a row; another worker keeps winning every candidate. '
            . 'Retry this worker shortly or run fewer workers against one SQLite file.',
            self::CLAIM_ATTEMPTS
        ));
    }

    /**
     * Claim and execute the oldest pending job. Returns the finished row
     * (status done or failed, with error set on failure), or null when the
     * queue was empty. A job's own failure (it threw, its class drifted, its
     * payload is corrupt, it leaked a transaction) is recorded in the row and
     * never throws. Queue-storage trouble (a refused claim, an acknowledgment
     * UPDATE that fails, a row that vanished mid-run) DOES throw: the
     * outcome is uncertain and must surface, never be recorded as failed
     * work the job already did.
     *
     * @return array<string, mixed>|null
     */
    public function runNext(): ?array
    {
        $job = $this->claim();
        if ($job === null) {
            return null;
        }
        $id = (int) $job['id'];
        $entryDepth = $this->db->transactionDepth(); // 0: claim() enforced autocommit
        $failure = null;
        try {
            $jobClass = (string) $job['job_class'];
            self::assertJobShape($jobClass); // drift since enqueue: class deleted, shape changed
            $payload = json_decode((string) $job['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new \RuntimeException('payload is not a JSON object (array), it decoded to ' . get_debug_type($payload));
            }
            $instance = new $jobClass();
            if ($instance->handle($payload) instanceof \Generator) {
                // Calling a generator returns before its body runs; recording
                // that as done would acknowledge work that never executed.
                throw new \RuntimeException('handle() returned a Generator; a job method must not yield');
            }
        } catch (\Throwable $e) {
            $failure = $e::class . ': ' . $e->getMessage();
        }
        // A handler that opened a transaction and abandoned it (return or
        // throw) must not leak it into the acknowledgment or the next claim;
        // unwind first, exactly like App::process() and runDeferred() do.
        if ($this->db->transactionDepth() > $entryDepth) {
            $this->db->rollBackToDepth($entryDepth);
            if ($failure === null) {
                // Its side effects on THIS database are gone with the unwind;
                // done would claim work that no longer exists.
                $failure = 'Kip\Jobs contract: handle() left a database transaction open; '
                    . 'its uncommitted work was rolled back and the job was not recorded as done';
            }
        }
        if ($failure !== null && isset($job['max_attempts']) && (int) $job['attempts'] < (int) $job['max_attempts']) {
            $this->reschedule($id, $failure, (int) $job['attempts']);
        } else {
            // Fence on the attempt this worker claimed: if the row was recovered
            // as stale and claimed again meanwhile, this outcome is not its own.
            $this->settle($id, $failure, isset($job['max_attempts']) ? (int) $job['attempts'] : null);
        }
        return $this->row($id);
    }

    /**
     * Record success for a claimed (running) row. The payload is logically
     * removed: a done row keeps what ran and when, not what it carried.
     */
    public function markDone(int $id): void
    {
        $this->settle($id, null, null);
    }

    /**
     * Record failure for a claimed (running) row, with the error kept in the
     * row. Terminal: a job queued with maxAttempts above 1 reaches here only
     * after its last attempt.
     */
    public function markFailed(int $id, string $error): void
    {
        $this->settle($id, $error, null);
    }

    /**
     * Write a running row's final outcome: done when $error is null, failed
     * otherwise. Only a row still running (and, when $attempts is given, still
     * on that attempt) is written, so a row recovered as stale, reset by hand,
     * or already finished is never overwritten by a late worker.
     */
    private function settle(int $id, ?string $error, ?int $attempts): void
    {
        [$sql, $params] = $error === null
            ? ['UPDATE jobs SET status = ?, payload = NULL, error = NULL WHERE id = ? AND status = ?', ['done', $id, 'running']]
            : ['UPDATE jobs SET status = ?, error = ? WHERE id = ? AND status = ?', ['failed', $error, $id, 'running']];
        if ($attempts !== null) {
            $sql .= ' AND attempts = ?';
            $params[] = $attempts;
        }
        if ($this->db->query($sql, $params)->rowCount() !== 1) {
            throw new \RuntimeException($error === null
                ? "job row {$id} vanished or is no longer running on this attempt; its success was not recorded"
                : "job row {$id} vanished or is no longer running on this attempt; the attempt failed with: {$error}");
        }
    }

    /**
     * Recover rows a dead worker left running (out of memory, kill -9, a
     * deploy). A row claimed more than $runningForSeconds ago that still has
     * attempts left goes back to pending, due now; every other one becomes
     * failed, so a job queued without retries never runs twice. Pick a
     * threshold well above the longest job: a worker still running past it
     * loses the row, and its late outcome is refused with an exception, which
     * ends a queue:work process: run the worker under a supervisor that
     * restarts it.
     * Nothing calls this on its own; run it from a schedule or by hand. One
     * transaction; needs an autocommit connection like claim().
     *
     * @return array{requeued: int, failed: int}
     */
    public function recoverStale(int $runningForSeconds): array
    {
        if ($runningForSeconds < 1) {
            throw new \InvalidArgumentException("recoverStale() needs a threshold of at least 1 second, got {$runningForSeconds}");
        }
        if ($this->db->transactionDepth() > 0) {
            throw new \RuntimeException('Jobs::recoverStale() needs an autocommit connection; it opens its own transaction.');
        }
        $scheduling = $this->scheduling();
        $cutoff = time() - $runningForSeconds;
        $counts = ['requeued' => 0, 'failed' => 0];
        $this->db->begin();
        try {
            $rows = $this->db->all(
                $scheduling
                    ? 'SELECT id, ran_at, attempts, max_attempts FROM jobs WHERE status = ?'
                    : 'SELECT id, ran_at FROM jobs WHERE status = ?',
                ['running']
            );
            foreach ($rows as $row) {
                // ran_at carries its own offset (date('c')), so parse it rather
                // than compare strings written under different time zones.
                $since = strtotime((string) $row['ran_at']);
                if ($since === false || $since > $cutoff) {
                    continue;
                }
                $error = "worker stopped mid-job: running since {$row['ran_at']}, recovered after {$runningForSeconds}s";
                if ($scheduling && (int) $row['attempts'] < (int) $row['max_attempts']) {
                    $counts['requeued'] += $this->requeue((int) $row['id'], $error, (int) $row['attempts'], time()); // 0 when a worker finished it after the read
                } else {
                    $counts['failed'] += $this->db->query('UPDATE jobs SET status = ?, error = ? WHERE id = ? AND status = ?', ['failed', $error, $row['id'], 'running'])->rowCount();
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $counts;
    }

    /** Back to pending at $runAt, fenced on the attempt this caller saw still running; returns the rows written (0 or 1). */
    private function requeue(int $id, string $error, int $attempts, int $runAt): int
    {
        return $this->db->query(
            'UPDATE jobs SET status = ?, error = ?, run_at = ? WHERE id = ? AND status = ? AND attempts = ?',
            ['pending', $error, gmdate(self::UTC, $runAt), $id, 'running', $attempts]
        )->rowCount();
    }

    /** Put this worker's failed attempt (still running, same attempt count) back in the queue: pending, error kept, payload kept, run_at pushed out by the backoff. */
    private function reschedule(int $id, string $error, int $attempts): void
    {
        $wait = min(self::RETRY_CAP_SECONDS, (int) (self::RETRY_BASE_SECONDS * 2 ** min($attempts - 1, 20)));
        if ($this->requeue($id, $error, $attempts, time() + $wait) !== 1) {
            // Gone, finished, or claimed again by another worker: reopening
            // it could run it twice. Keep the job's own failure in the message,
            // since the row could not store it.
            throw new \RuntimeException("job row {$id} vanished or left this attempt before its retry could be scheduled; the attempt failed with: {$error}");
        }
    }

    /**
     * Whether the app ran the migration that adds run_at, attempts, and
     * max_attempts. Probed once per instance with the same idiom as
     * Auth::kindSplit(); apps migrated before those columns existed keep
     * today's exact statements. If a third class needs this probe, extract it.
     */
    private function scheduling(): bool
    {
        if ($this->scheduling === null) {
            try { $this->db->one('SELECT run_at, attempts, max_attempts FROM jobs WHERE id = 0'); $this->scheduling = true; }
            catch (\PDOException $e) {
                // Only "the columns are missing" means legacy schema. A lock or
                // I/O error says nothing about the schema: rethrow and probe again.
                if (!self::isMissingColumn($e)) {
                    throw $e;
                }
                $this->scheduling = false;
            }
        }
        return $this->scheduling;
    }

    /** SQLite words it in the message; PostgreSQL (42703) and MySQL (42S22) set the SQLSTATE. */
    private static function isMissingColumn(\PDOException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        return $state === '42703' || $state === '42S22' || str_contains($e->getMessage(), 'no such column');
    }

    /**
     * Reflection-only contract check, shared by enqueue() (fail the request
     * on a typo) and runNext() (fail the row on drift). Never instantiates:
     * a constructor may have side effects, and enqueue() runs in requests.
     */
    private static function assertJobShape(string $jobClass): void
    {
        $contract = "a job is an autoloadable class with a public handle(array \$payload): void method "
            . 'and a constructor callable with no arguments';
        if (!class_exists($jobClass)) {
            throw new \InvalidArgumentException("job class {$jobClass} does not exist; {$contract}");
        }
        $ref = new \ReflectionClass($jobClass);
        if (!$ref->isInstantiable()) {
            throw new \InvalidArgumentException("job class {$jobClass} is not instantiable (abstract, an interface, or an enum); {$contract}");
        }
        $ctor = $ref->getConstructor();
        if ($ctor !== null && (!$ctor->isPublic() || $ctor->getNumberOfRequiredParameters() > 0)) {
            throw new \InvalidArgumentException("job class {$jobClass} needs a public constructor with no required arguments, the runner builds each job with new {$jobClass}()");
        }
        if (!$ref->hasMethod('handle')) {
            throw new \InvalidArgumentException("job class {$jobClass} has no handle() method; {$contract}");
        }
        $handle = $ref->getMethod('handle');
        if (!$handle->isPublic()) {
            throw new \InvalidArgumentException("job class {$jobClass}::handle() must be public; {$contract}");
        }
        if ($handle->isStatic()) {
            throw new \InvalidArgumentException("job class {$jobClass}::handle() must be an instance method, not static; the runner builds a fresh instance per run");
        }
        if ($handle->getNumberOfParameters() !== 1 || $handle->getNumberOfRequiredParameters() !== 1) {
            throw new \InvalidArgumentException("job class {$jobClass}::handle() must take exactly the payload parameter (one required array argument); {$contract}");
        }
        $return = $handle->getReturnType();
        if ($return instanceof \ReflectionNamedType
            && in_array($return->getName(), ['Generator', 'Traversable', 'Iterator', 'iterable'], true)) {
            throw new \InvalidArgumentException("job class {$jobClass}::handle() declares a generator/iterator return type; calling it would return before its body ran");
        }
    }

    /**
     * The next due pending row, read in one statement of two index seeks on
     * (status, run_at, id): the lowest-id row with no run_at, and the
     * earliest-due delayed row. A single "run_at IS NULL OR run_at <= ?" read
     * walks every not-yet-due row ahead of the first due one, so 50,000 future
     * jobs cost each claim about 4 ms; the two seeks cost microseconds at any
     * backlog. The lower id of the two candidates wins, so immediate jobs keep
     * their FIFO order; delayed jobs that are due run earliest-due first.
     *
     * @return array<string, mixed>|null
     */
    private function nextDue(): ?array
    {
        $rows = $this->db->all(
            'SELECT * FROM (SELECT id, job_class, payload, attempts, max_attempts FROM jobs WHERE status = ? AND run_at IS NULL ORDER BY id LIMIT 1) AS due_now'
            . ' UNION ALL SELECT * FROM (SELECT id, job_class, payload, attempts, max_attempts FROM jobs WHERE status = ? AND run_at <= ? ORDER BY run_at, id LIMIT 1) AS due_later',
            ['pending', 'pending', gmdate(self::UTC)]
        );
        if (count($rows) === 2 && (int) $rows[1]['id'] < (int) $rows[0]['id']) {
            return $rows[1];
        }
        return $rows[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $extra = $this->scheduling() ? ', run_at, attempts, max_attempts' : '';
        return $this->db->one("SELECT id, job_class, payload, status, error, created_at, ran_at{$extra} FROM jobs WHERE id = ?", [$id])
            ?? throw new \RuntimeException("job row {$id} vanished before its outcome could be read back");
    }
}
