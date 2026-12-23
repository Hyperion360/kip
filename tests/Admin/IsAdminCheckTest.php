<?php // tests/Admin/IsAdminCheckTest.php
namespace Kip\Tests\Admin;

use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The database is the second lock on the admin gate: each app ships a
 * migration that rebuilds is_admin with a CHECK refusing every value but
 * integer 0 or 1, and chapter 12 prints that same migration for an older app.
 */
final class IsAdminCheckTest extends TestCase
{
    /** Each app's column migration, then the migration that adds the CHECK. */
    private const MIGRATIONS = [
        'skeleton' => ['/skeleton/app/migrations/003_add_users_is_admin.php', '/skeleton/app/migrations/011_check_users_is_admin.sql'],
        'blog' => ['/examples/blog/app/migrations/011_add_users_is_admin.php', '/examples/blog/app/migrations/012_check_users_is_admin.sql'],
    ];

    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            array_map('unlink', glob($this->tmp . '/*') ?: []);
            rmdir($this->tmp);
        }
    }

    private ?Migrator $migrator = null;

    /** A users table, then the app's two shipped is_admin migrations, run by the migrator. */
    private function usersWith(string $app, ?Database $db = null): Database
    {
        $db ??= new Database('sqlite::memory:');
        $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT)');
        $this->tmp = sys_get_temp_dir() . '/kip-is-admin-check-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        foreach (self::MIGRATIONS[$app] as $path) {
            copy(dirname(__DIR__, 2) . $path, $this->tmp . '/' . basename($path));
        }
        $this->migrator = new Migrator($db, $this->tmp);
        $this->migrator->migrate();
        return $db;
    }

    /** @return array<string, array{string, mixed}> */
    public static function refusedValues(): array
    {
        $cases = [];
        foreach (array_keys(self::MIGRATIONS) as $app) {
            foreach (['1x' => '1x', 'true' => 'true', '1.9' => 1.9, '2' => 2, '-1' => -1, 'empty' => '', 'false' => false] as $label => $value) {
                $cases["$app $label"] = [$app, $value];
            }
        }
        return $cases;
    }

    /** PDO binds false as '', so it is refused too: bind 0 for a non-admin (chapter 12). */
    #[DataProvider('refusedValues')]
    public function test_the_migration_refuses_any_is_admin_but_0_or_1(string $app, mixed $value): void
    {
        $db = $this->usersWith($app);
        $db->query("INSERT INTO users (email, password_hash) VALUES ('a@x.com', 'h')");
        foreach (['INSERT INTO users (email, password_hash, is_admin) VALUES (\'b@x.com\', \'h\', ?)', 'UPDATE users SET is_admin = ? WHERE id = 1'] as $sql) {
            try {
                $db->query($sql, [$value]);
                $this->fail("stored is_admin " . var_export($value, true) . " via: $sql");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('CHECK constraint failed', $e->getMessage());
            }
        }
        $this->assertSame(0, (int) $db->one('SELECT is_admin FROM users WHERE id = 1')['is_admin']);
    }

    /** @return array<string, array{string, mixed, int}> */
    public static function acceptedValues(): array
    {
        $cases = [];
        foreach (array_keys(self::MIGRATIONS) as $app) {
            foreach (['int 1' => [1, 1], 'int 0' => [0, 0], "'1'" => ['1', 1], "'0'" => ['0', 0], 'true' => [true, 1]] as $label => [$value, $stored]) {
                $cases["$app $label"] = [$app, $value, $stored];
            }
        }
        return $cases;
    }

    /** What the CLI, the admin form, and a PostgreSQL-style boolean bind all store. */
    #[DataProvider('acceptedValues')]
    public function test_the_migration_accepts_0_and_1_however_they_are_bound(string $app, mixed $value, int $stored): void
    {
        $db = $this->usersWith($app);
        $db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('a@x.com', 'h', ?)", [$value]);
        $this->assertSame($stored, $db->one('SELECT is_admin FROM users')['is_admin']);
    }

    /** @return array<string, array{string}> */
    public static function apps(): array
    {
        return ['skeleton' => ['skeleton'], 'blog' => ['blog']];
    }

    #[DataProvider('apps')]
    public function test_the_migration_still_rolls_back(string $app): void
    {
        $db = new Database('sqlite::memory:');
        $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT)');
        $this->tmp = sys_get_temp_dir() . '/kip-is-admin-check-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        [$column, $check] = self::MIGRATIONS[$app];
        copy(dirname(__DIR__, 2) . $column, $this->tmp . '/' . basename($column));
        $migrator = new Migrator($db, $this->tmp);
        $migrator->migrate();
        copy(dirname(__DIR__, 2) . $check, $this->tmp . '/' . basename($check));
        $migrator->migrate();
        $db->query("INSERT INTO users (email, is_admin) VALUES ('admin@x.com', 1), ('user@x.com', 0)");

        $migrator->rollback();
        $this->assertSame(['admin@x.com' => 1, 'user@x.com' => 0], array_column($db->all('SELECT email, is_admin FROM users ORDER BY email'), 'is_admin', 'email'), 'undoing the CHECK keeps every flag');
        $db->query("UPDATE users SET is_admin = 2 WHERE email = 'user@x.com'");
        $this->assertSame(2, $db->all("SELECT is_admin FROM users WHERE email = 'user@x.com'")[0]['is_admin'], 'the restored column has no CHECK');

        $migrator->rollback();
        $this->assertNotContains('is_admin', array_column($db->all('PRAGMA table_info(users)'), 'name'));
    }

    /** The ticked and unticked checkbox write 1 and 0, so the admin form never trips the CHECK. */
    public function test_the_admin_form_saves_is_admin_through_the_check(): void
    {
        $app = new App([
            'env' => 'dev',
            'db' => ['dsn' => 'sqlite::memory:'],
            'admin' => ['enabled' => true],
            'controller_namespace' => 'Kip\\Tests\\Fixtures\\Controllers\\',
            'views' => dirname(__DIR__) . '/Fixtures/views',
        ]);
        $db = $app->container->make(Database::class);
        $this->usersWith('skeleton', $db);
        $db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('admin@x.com', 'h', 1), ('user@x.com', 'h', 0)");
        $client = (new TestClient($app))->actingAs(1);

        $ticked = $client->postWithToken('/admin/update/users/2', ['email' => 'user@x.com', 'password_hash' => '', 'is_admin' => '1']);
        $this->assertSame(302, $ticked->status);
        $this->assertSame(1, $db->one('SELECT is_admin FROM users WHERE id = 2')['is_admin']);

        $unticked = $client->postWithToken('/admin/update/users/2', ['email' => 'user@x.com', 'password_hash' => '']);
        $this->assertSame(302, $unticked->status);
        $this->assertSame(0, $db->one('SELECT is_admin FROM users WHERE id = 2')['is_admin']);
    }

    /** The guide prints the same migration both apps ship, so an older app copies the tested file. */
    public function test_the_guide_prints_the_migration_the_apps_ship(): void
    {
        $guide = (string) file_get_contents($this->upgradeMigrationDir() . '/012_check_users_is_admin.sql');
        foreach (self::MIGRATIONS as $paths) {
            $this->assertSame($guide, file_get_contents(dirname(__DIR__, 2) . $paths[1]));
        }
    }

    /** Chapter 12's upgrade migration, read from the guide so the published copy is the tested one. */
    private function upgradeMigrationDir(): string
    {
        $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/guide/12-admin-panel.md');
        $section = strstr($guide, '## Adding the is_admin check to an existing app');
        $this->assertNotFalse($section, 'chapter 12 lost its upgrade section');
        $this->assertSame(1, preg_match('/```sql\n(.*?)```/s', $section, $m), 'the upgrade section lost its SQL block');
        $this->tmp = sys_get_temp_dir() . '/kip-is-admin-check-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        file_put_contents($this->tmp . '/012_check_users_is_admin.sql', $m[1]);
        return $this->tmp;
    }

    /**
     * An older app's unchecked column, holding what the gate admits (int 1, and
     * text '1' in an untyped column) beside what it denies.
     * @return array<string, array{string, string, int}>
     */
    public static function olderAppValues(): array
    {
        return [
            'int 1 stays admin' => ['INTEGER NOT NULL DEFAULT 0', '1', 1],
            'int 0 stays 0' => ['INTEGER NOT NULL DEFAULT 0', '0', 0],
            "'1x' becomes 0" => ['INTEGER NOT NULL DEFAULT 0', "'1x'", 0],
            '1.9 becomes 0' => ['INTEGER NOT NULL DEFAULT 0', '1.9', 0],
            '2 becomes 0' => ['INTEGER NOT NULL DEFAULT 0', '2', 0],
            "untyped '1' stays admin" => ['', "'1'", 1],
            'untyped 1.0 becomes 0' => ['', '1.0', 0],
            "untyped 'true' becomes 0" => ['', "'true'", 0],
        ];
    }

    #[DataProvider('olderAppValues')]
    public function test_the_upgrade_migration_keeps_exactly_the_admitted_users(string $declaration, string $literal, int $after): void
    {
        $db = new Database('sqlite::memory:');
        $db->query("CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT, is_admin $declaration)");
        $db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('a@x.com', 'h', $literal)");
        $migrator = new Migrator($db, $this->upgradeMigrationDir());

        $migrator->migrate();
        $this->assertSame($after, $db->one('SELECT is_admin FROM users')['is_admin']);
        try {
            $db->query("UPDATE users SET is_admin = '1x'");
            $this->fail('the upgraded column stored 1x');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('CHECK constraint failed', $e->getMessage());
        }

        $migrator->rollback();
        $this->assertSame($after, $db->one('SELECT is_admin FROM users')['is_admin']);
        $db->query("UPDATE users SET is_admin = '1x'"); // the rollback restored an unchecked column
        $this->assertSame('1x', $db->one('SELECT is_admin FROM users')['is_admin']);
    }
}
