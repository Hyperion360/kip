<?php // skeleton/app/migrations/003_add_users_is_admin.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The CHECK makes the database refuse any is_admin but integer 0 or 1, so a
        // stray write cannot store a value such as '1x' or 1.9 (chapter 12).
        $db->query("ALTER TABLE users ADD COLUMN is_admin INTEGER NOT NULL DEFAULT 0"
            . " CHECK (typeof(is_admin) = 'integer' AND is_admin IN (0, 1))");
    }
    public function down(Kip\Database $db): void
    {
        if (version_compare($db->one('SELECT sqlite_version() AS v')['v'] ?? '0', '3.35', '<')) {
            throw new RuntimeException('DROP COLUMN needs SQLite >= 3.35, restore users.is_admin manually on this host');
        }
        $db->query('ALTER TABLE users DROP COLUMN is_admin');
    }
};
