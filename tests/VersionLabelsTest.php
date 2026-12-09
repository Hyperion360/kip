<?php

declare(strict_types=1);

namespace Kip\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The dev-main branch alias and the apps' framework constraint must name the
 * MINOR of the latest release in CHANGELOG.md. Without this pin they sat on
 * 0.5 through the 0.6, 0.7 and 0.8 releases: the path install hid the drift,
 * but a consumer requiring ^0.8@dev could not resolve dev-main.
 */
final class VersionLabelsTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__);
    }

    private static function latestMinor(): string
    {
        $log = (string) file_get_contents(self::root() . '/CHANGELOG.md');
        self::assertSame(1, preg_match('/^## \[(\d+)\.(\d+)\.\d+\]/m', $log, $m), 'CHANGELOG.md has no released section');
        return "{$m[1]}.{$m[2]}";
    }

    /** @return array<string, mixed> */
    private static function manifest(string $path): array
    {
        $data = json_decode((string) file_get_contents(self::root() . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    public function testBranchAliasNamesTheLatestReleasedMinor(): void
    {
        $alias = self::manifest('composer.json')['extra']['branch-alias']['dev-main'] ?? null;
        self::assertSame(self::latestMinor() . '.x-dev', $alias);
    }

    public function testAppsRequireTheLatestReleasedMinor(): void
    {
        foreach (['skeleton/composer.json', 'examples/blog/composer.json'] as $path) {
            $constraint = self::manifest($path)['require']['kip/framework'] ?? null;
            self::assertSame('^' . self::latestMinor() . '@dev', $constraint, $path);
        }
    }
}
