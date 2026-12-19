<?php // src/Admin/Schema.php

declare(strict_types=1);
namespace Kip\Admin;
use Kip\Database;
use Kip\Migrations\Migrator;

/**
 * SQLite schema introspection for the admin panel. This class is the ONLY
 * gate through which a URL-supplied table name may reach SQL: has() checks
 * membership in sqlite_master, and every other method calls has() first.
 * Column names come exclusively from PRAGMA table_info, never from input.
 */
final class Schema
{
    /** @var list<string>|null D6: one catalog query per request, not per call */
    private ?array $tables = null;
    /** @var array<string, list<array<array-key, mixed>>> per-table PRAGMA results (same memoization intent) */
    private array $columnsCache = [];
    /** @var array<string, int> per-table COUNT results (same memoization intent as columnsCache) */
    private array $countCache = [];
    /** @var array<string, array<string, string>> per-table referencing column => parent table (same memoization intent) */
    private array $foreignKeyCache = [];

    public function __construct(private Database $db) {}

    /**
     * Suffixes of the tables SQLite creates and writes for a virtual table
     * (FTS3/4, FTS5, R*Tree). A row typed into one corrupts the index.
     */
    private const SHADOW_SUFFIXES = ['content', 'data', 'idx', 'docsize', 'config', 'segments', 'segdir', 'stat', 'node', 'rowid', 'parent'];

    /** @return string[] user tables; the framework ledger, sqlite internals, virtual tables and their shadow tables excluded */
    public function tables(): array
    {
        // sqlite_master rather than pragma_table_list, which needs SQLite 3.37 (Kip supports 3.35)
        $suffixes = "VALUES ('" . implode("'), ('", self::SHADOW_SUFFIXES) . "')"; // constants, never input
        $shadow = "SELECT v.name || '_' || s.column1 FROM sqlite_master v, ({$suffixes}) s
                   WHERE v.type = 'table' AND v.sql LIKE 'CREATE VIRTUAL TABLE%'";
        return $this->tables ??= array_column($this->db->all(
            "SELECT name FROM sqlite_master WHERE type = 'table'
             AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' AND name NOT IN ('" . Migrator::LEDGER_TABLE . "')
             AND sql NOT LIKE 'CREATE VIRTUAL TABLE%' AND name NOT IN ({$shadow}) ORDER BY name"
        ), 'name');
    }

    public function has(string $table): bool
    {
        return in_array($table, $this->tables(), true);
    }

    // Eng-review D6: tables() and columns() are memoized per instance (Schema lives
    // one request; staleness is bounded to that request, so no invalidation is needed).

    /** @return array<int,array{cid:int|string,name:string,type:string,notnull:int|string,dflt_value:?string,pk:int|string}> */
    public function columns(string $table): array
    {
        $this->assertKnown($table);
        return $this->columnsCache[$table] ??= $this->db->all("PRAGMA table_info(\"{$table}\")");
    }

    /** @return list<string> the table's columns that reference another table */
    public function foreignKeyColumns(string $table): array
    {
        return array_map(strval(...), array_keys($this->foreignKeys($table))); // a numeric column name would come back as an int key
    }

    /** @return array<string,string> each referencing column => the table it points at (the first, when a column sits in several keys) */
    public function foreignKeys(string $table): array
    {
        $this->assertKnown($table);
        if (!isset($this->foreignKeyCache[$table])) {
            $parents = [];
            foreach ($this->db->all("PRAGMA foreign_key_list(\"{$table}\")") as $fk) {
                $parents[(string) $fk['from']] ??= (string) $fk['table'];
            }
            $this->foreignKeyCache[$table] = $parents;
        }
        return $this->foreignKeyCache[$table];
    }

    public function count(string $table): int
    {
        $this->assertKnown($table);
        return $this->countCache[$table] ??= (int) $this->db->one("SELECT COUNT(*) c FROM \"{$table}\"")['c'];
    }

    private function assertKnown(string $table): void
    {
        if (!$this->has($table)) {
            throw new \InvalidArgumentException("Unknown table: {$table}");
        }
    }
}
