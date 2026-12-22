<?php // tests/Admin/IsAdminCheckTest.php
namespace Kip\Tests\Admin;

use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The database is the second lock on the admin gate: the apps' is_admin
 * migration carries a CHECK that refuses every value but integer 0 or 1,
 * and chapter 12's upgrade migration adds the same CHECK to an older app.
 */
final class IsAdminCheckTest extends TestCase
{
    private const MIGRATIONS = [
        'skeleton' => '/skeleton/app/migrations/003_add_users_is_admin.php',
        'blog' => '/examples/blog/app/migrations/011_add_users_is_admin.php',
    ];

    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            array_map('unlink', glob($this->tmp . '/*') ?: []);
            rmdir($this->tmp);
        }
    }

    private static function usersWith(string $app): Database
    {
        $db = new Database('sqlite::memory:');
        $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT)');
        (require dirname(__DIR__, 2) . self::MIGRATIONS[$app])->up($db);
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
        $db = self::usersWith($app);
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
        $db = self::usersWith($app);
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
        $db = self::usersWith($app);
        (require dirname(__DIR__, 2) . self::MIGRATIONS[$app])->down($db);
        $columns = array_column($db->all('PRAGMA table_info(users)'), 'name');
        $this->assertNotContains('is_admin', $columns);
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
        $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT)');
        (require dirname(__DIR__, 2) . self::MIGRATIONS['skeleton'])->up($db);
        $db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('admin@x.com', 'h', 1), ('user@x.com', 'h', 0)");
        $client = (new TestClient($app))->actingAs(1);

        $ticked = $client->postWithToken('/admin/update/users/2', ['email' => 'user@x.com', 'password_hash' => '', 'is_admin' => '1']);
        $this->assertSame(302, $ticked->status);
        $this->assertSame(1, $db->one('SELECT is_admin FROM users WHERE id = 2')['is_admin']);

        $unticked = $client->postWithToken('/admin/update/users/2', ['email' => 'user@x.com', 'password_hash' => '']);
        $this->assertSame(302, $unticked->status);
        $this->assertSame(0, $db->one('SELECT is_admin FROM users WHERE id = 2')['is_admin']);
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
