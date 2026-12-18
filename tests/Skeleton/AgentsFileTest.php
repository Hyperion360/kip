<?php

declare(strict_types=1);

namespace Kip\Tests\Skeleton;

use PHPUnit\Framework\TestCase;

/**
 * New apps start from skeleton/, so the agent contract they inherit lives
 * there. These tests pin that the file ships (tracked, not ignored) and that
 * it still carries the sections an agent needs on day one.
 */
final class AgentsFileTest extends TestCase
{
    private const FILE = __DIR__ . '/../../skeleton/AGENTS.md';

    public function test_skeleton_ships_an_agents_file(): void
    {
        $this->assertFileExists(self::FILE);
    }

    public function test_gitignore_does_not_hide_it(): void
    {
        $ignore = (string) file_get_contents(__DIR__ . '/../../.gitignore');
        $this->assertStringContainsString("\n!/skeleton/AGENTS.md\n", $ignore);
    }

    /** @return list<array{0: string}> */
    public static function requiredHeadings(): array
    {
        return [
            ['## Commands'],
            ['## Hard rules for this app'],
            ['## Where things go'],
            ['## Testing'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requiredHeadings')]
    public function test_it_carries_the_required_sections(string $heading): void
    {
        $this->assertStringContainsString($heading, (string) @file_get_contents(self::FILE));
    }

    public function test_it_states_the_one_query_budget(): void
    {
        $this->assertStringContainsString('one query', (string) @file_get_contents(self::FILE));
    }

    public function test_it_forbids_passing_a_check_by_weakening_it(): void
    {
        // An agent under pressure to finish raises a budget or skips a test
        // unless its contract forbids that in so many words.
        $this->assertStringContainsString(
            'Never make a failing check pass by weakening it',
            (string) @file_get_contents(self::FILE)
        );
    }

    public function test_it_contains_no_em_dash(): void
    {
        $this->assertStringNotContainsString("\u{2014}", (string) @file_get_contents(self::FILE));
    }
}
