<?php // app/migrations/008_create_jobs.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Durable background jobs (Kip\Jobs, guide ch. 8 and 14). AUTOINCREMENT
        // keeps ids monotonic across pruning, so "oldest pending" (ORDER BY id)
        // stays a true FIFO even after old rows are deleted. payload is
        // nullable on purpose: a done job's payload is cleared, and the NOT NULL
        // would turn every successful acknowledgment into a constraint failure.
        // run_at, attempts, and max_attempts carry delayed jobs and opt-in
        // retries. run_at is UTC ('2026-12-02T10:00:00Z') so string order is
        // time order; NULL means "run as soon as claimed". max_attempts
        // defaults to 1, the one-shot behavior. Apps created before these
        // columns existed keep working: Kip\Jobs detects them.
        $db->query("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_class TEXT NOT NULL,
            payload TEXT,
            status TEXT NOT NULL DEFAULT 'pending',
            error TEXT,
            created_at TEXT NOT NULL,
            ran_at TEXT,
            run_at TEXT,
            attempts INTEGER NOT NULL DEFAULT 0,
            max_attempts INTEGER NOT NULL DEFAULT 1
        )");
        // The claim seeks the lowest-id pending row with no run_at and the
        // earliest-due delayed row; both are index seeks on this triple.
        $db->query('CREATE INDEX idx_jobs_status_run_at_id ON jobs (status, run_at, id)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE jobs'); }
};
