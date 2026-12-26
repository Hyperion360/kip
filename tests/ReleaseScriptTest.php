<?php

declare(strict_types=1);

namespace Kip\Tests;

use PHPUnit\Framework\TestCase;

/**
 * bin/release: combines changelog.d fragments into a dated CHANGELOG section
 * and tags the release. The script computes its repo root from its own
 * location, so every test copies it into a fresh throwaway git repo. The
 * git-failure tests pin the ordering: each git step is checked before the
 * next runs, so a failed add can never cascade into an empty commit and an
 * orphan tag.
 */
final class ReleaseScriptTest extends TestCase
{
    private string $fixture;

    protected function setUp(): void
    {
        $this->fixture = sys_get_temp_dir() . '/kip-release-test-' . uniqid();
        mkdir($this->fixture . '/bin', 0777, true);
        mkdir($this->fixture . '/changelog.d', 0777, true);
        copy(__DIR__ . '/../bin/release', $this->fixture . '/bin/release');
        file_put_contents($this->fixture . '/changelog.d/.gitkeep', '');
        file_put_contents($this->fixture . '/CHANGELOG.md', "# Changelog\n\n## [Unreleased]\n");
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} init -q");
        exec("git -C {$fx} config user.email test@example.com");
        exec("git -C {$fx} config user.name Release Test");
        exec("git -C {$fx} add -A");
        exec("git -C {$fx} commit -qm init");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->fixture));
    }

    /** @return array{int,string} exit code and combined output */
    private function release(string $args): array
    {
        exec(PHP_BINARY . ' ' . escapeshellarg($this->fixture . '/bin/release') . ' ' . $args . ' 2>&1', $lines, $code);
        return [$code, implode("\n", $lines)];
    }

    private function frag(string $name, string $body): void
    {
        file_put_contents($this->fixture . '/changelog.d/' . $name, $body);
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} add " . escapeshellarg('changelog.d/' . $name));
        exec("git -C {$fx} commit -qm fragment");
    }

    /** Commits a CHANGELOG whose [Unreleased] carries real entries (the pre-fragment seed shape). */
    private function seedChangelog(string $unreleasedBody): void
    {
        file_put_contents(
            $this->fixture . '/CHANGELOG.md',
            "# Changelog\n\n## [Unreleased]\n" . $unreleasedBody . "\n## [0.4.0]\nlegacy prose entry\n"
        );
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} add CHANGELOG.md");
        exec("git -C {$fx} commit -qm changelog");
    }

    private function changelog(): string
    {
        return (string) file_get_contents($this->fixture . '/CHANGELOG.md');
    }

    public function testDryRunAssemblesKeepAChangelogSectionInTypeOrder(): void
    {
        $this->frag('z-feed.md', 'Fixed: feeds validate their language code');
        $this->frag('a-upload.md', 'Added: validated uploads');
        $this->frag('m-webhook.md', 'Security: webhook signatures are checked before parsing');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('=== v9.9.9 ===', $out);
        self::assertStringContainsString('### Security', $out);
        self::assertStringContainsString('### Added', $out);
        self::assertStringContainsString('### Fixed', $out);
        self::assertLessThan(strpos($out, '### Added'), strpos($out, '### Security'));
        self::assertLessThan(strpos($out, '### Fixed'), strpos($out, '### Added'));
        self::assertStringContainsString('- webhook signatures are checked before parsing', $out);
        self::assertStringContainsString('(fragments consumed: 3)', $out);
        self::assertStringContainsString('dry run: nothing written', $out);
        // A dry run writes nothing and deletes nothing.
        self::assertSame("# Changelog\n\n## [Unreleased]\n", $this->changelog());
        self::assertFileExists($this->fixture . '/changelog.d/a-upload.md');
    }

    public function testDryRunCreatesTheUnreleasedHeaderWhenTheFileHasNone(): void
    {
        file_put_contents($this->fixture . '/CHANGELOG.md', "# Changelog\n\n## 0.4.0\nlegacy prose entry\n");
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} add CHANGELOG.md");
        exec("git -C {$fx} commit -qm changelog");
        $this->frag('a-thing.md', 'Added: a thing');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('dry run: nothing written', $out);
        self::assertSame("# Changelog\n\n## 0.4.0\nlegacy prose entry\n", $this->changelog());
    }

    public function testRealRunStampsSectionCommitsTagsAndConsumesFragments(): void
    {
        $this->frag('a-thing.md', 'Added: a thing');
        $this->frag('f-thing.md', 'Fixed: another thing');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('tagged v9.9.9', $out);
        // the run ends with the whole checklist: a tag alone is not a release until the
        // push and the GitHub release page (marked Latest) are done too
        self::assertStringContainsString('1. git push origin main v9.9.9', $out);
        self::assertStringContainsString('gh release create v9.9.9 --verify-tag --title v9.9.9 --latest --notes-file -', $out);
        self::assertStringContainsString('3. gh release list', $out);
        $log = $this->changelog();
        self::assertStringContainsString("## [Unreleased]\n\n## [9.9.9] - ", $log);
        self::assertMatchesRegularExpression('/## \[9\.9\.9\] - \d{4}-\d{2}-\d{2}/', $log);
        self::assertStringContainsString('- a thing', $log);
        self::assertStringContainsString('- another thing', $log);
        // Fragments are consumed; the keepalive stays; the tree ends clean.
        self::assertFileDoesNotExist($this->fixture . '/changelog.d/a-thing.md');
        self::assertFileExists($this->fixture . '/changelog.d/.gitkeep');
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} status --porcelain", $dirty);
        self::assertSame([], $dirty);
        // The tag is annotated and sits on the release commit.
        exec("git -C {$fx} cat-file -t v9.9.9", $kind);
        self::assertSame('tag', $kind[0] ?? '');
        exec("git -C {$fx} log -1 --format=%s", $subject);
        self::assertSame('chore: release v9.9.9', $subject[0] ?? '');
    }

    public function testTheAnnotatedTagCarriesTheCompiledNotes(): void
    {
        $this->frag('a-x.md', 'Added: a distinctive fragment line');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        exec('git -C ' . escapeshellarg($this->fixture) . ' cat-file tag v9.9.9', $tagLines);
        $tag = implode("\n", $tagLines);
        self::assertStringContainsString('Release v9.9.9', $tag);
        // The type headings survive git's message cleanup (commentChar moved off '#').
        self::assertStringContainsString('### Added', $tag);
        self::assertStringContainsString('- a distinctive fragment line', $tag);
    }

    public function testASeededUnreleasedBodyIsMergedNotStranded(): void
    {
        $this->seedChangelog("\n### Fixed\n\n- seeded fix from the seed\n\n### Added\n\n- seeded addition\n");
        $this->frag('a-frag.md', 'Added: fragment entry');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        $log = $this->changelog();
        // Seed entries fold under their type headings beside the fragment entries,
        // never stranded as a second set of ### blocks beneath the new section.
        self::assertSame(1, substr_count($log, '### Added'));
        self::assertSame(1, substr_count($log, '### Fixed'));
        self::assertStringContainsString("### Added\n- fragment entry\n- seeded addition\n", $log);
        self::assertStringContainsString("### Fixed\n- seeded fix from the seed\n", $log);
        self::assertSame(1, substr_count($log, 'seeded fix from the seed'));
        self::assertStringContainsString("## [Unreleased]\n\n## [9.9.9] - ", $log);
        self::assertStringContainsString("## [0.4.0]\nlegacy prose entry", $log);
    }

    public function testTheSectionInsertsAtTheFirstUnreleasedOccurrenceOnly(): void
    {
        // Prose quoting the heading later in the file must not receive a second copy.
        file_put_contents(
            $this->fixture . '/CHANGELOG.md',
            "# Changelog\n\n## [Unreleased]\n\n### Added\n\n- seeded add\n\n## [0.4.0]\nOlder notes mention the ## [Unreleased] heading in prose.\n"
        );
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} add CHANGELOG.md");
        exec("git -C {$fx} commit -qm changelog");
        $this->frag('a-new.md', 'Added: new entry');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        $log = $this->changelog();
        self::assertSame(1, substr_count($log, '## [9.9.9] - '));
        self::assertSame(2, substr_count($log, '## [Unreleased]'));
        self::assertStringContainsString('Older notes mention the ## [Unreleased] heading in prose.', $log);
        self::assertSame(1, substr_count($log, '### Added'));
        self::assertStringContainsString("- new entry\n- seeded add\n", $log);
    }

    public function testEmptyFragmentsAreSkippedNotFatal(): void
    {
        $this->frag('empty.md', "  \n");
        $this->frag('a-real.md', 'Added: the real one');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('(fragments consumed: 1)', $out);
        self::assertStringContainsString('- the real one', $out);
    }

    public function testADirtyTreeIsRefused(): void
    {
        $this->frag('a-x.md', 'Added: x');
        file_put_contents($this->fixture . '/tracked.txt', 'uncommitted');
        exec('git -C ' . escapeshellarg($this->fixture) . ' add tracked.txt');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('working tree is dirty', $out);
    }

    public function testAnExistingTagIsRefused(): void
    {
        $this->frag('a-x.md', 'Added: x');
        exec('git -C ' . escapeshellarg($this->fixture) . ' tag -a v9.9.9 -m preexisting');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('tag v9.9.9 already exists', $out);
    }

    public function testNoFragmentsIsRefused(): void
    {
        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('no changelog.d/*.md fragments', $out);
    }

    public function testOnlyBlankFragmentsIsRefused(): void
    {
        // Blank files are skipped, so all-blank input must refuse like no
        // input at all instead of tagging a release with an empty section.
        // (Blank fragments beside a seeded [Unreleased] still release: the
        // seed supplies the entries, which is why the check sits after the
        // seed merge, not after the fragment loop.)
        $this->frag('a-blank.md', "  \n");

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('no entries; nothing to release', $out);
    }

    public function testTheTagMessageTruncationNeverSplitsAUtf8Character(): void
    {
        // The tag message caps at 2000 bytes. Layout math (each line must
        // hold): header "## [9.9.9] - YYYY-MM-DD\n" is 24 bytes, "\n### Added\n"
        // is 11, and each 69-byte entry line is joined by \n. Entry 29 starts
        // at byte 1995, so its e-acute at line offset 4 straddles the cut:
        // byte 1999 is the lead byte 0xC3 and byte 2000 the continuation
        // 0xA9. The truncation must never leave a dangling lead byte behind
        // in the permanent tag message.
        $prefix = 'Added: ' . str_repeat('a', 60);
        for ($i = 1; $i <= 28; $i++) $this->frag(sprintf('a-%02d.md', $i), $prefix);
        $this->frag('a-29.md', 'Added: aa' . "\u{00E9}" . str_repeat('a', 59));
        $this->assertSame(67, strlen($prefix)); // entry line is "- " + content = 69 bytes
        $this->assertSame(70, strlen('Added: aa' . "\u{00E9}" . str_repeat('a', 59))); // one line, no LF

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        exec('git -C ' . escapeshellarg($this->fixture) . ' cat-file tag v9.9.9', $tagLines);
        $tag = implode("\n", $tagLines);
        $this->assertSame(1, preg_match('//u', $tag), 'tag message must be valid UTF-8, got: ' . bin2hex(substr($tag, -20)));
    }

    public function testThePrintedPublishStepCarriesTheWholeSectionPastTheTagCap(): void
    {
        // The tag message stops at 2000 bytes, so the release page must not be fed from
        // it: the printed notes command reads the CHANGELOG section, which is never cut.
        for ($i = 1; $i <= 40; $i++) $this->frag(sprintf('a-%02d.md', $i), sprintf('Added: entry %02d ', $i) . str_repeat('x', 60));

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        self::assertSame(1, preg_match('/^  2\. (.+) \| gh release create v9\.9\.9 /m', $out, $m), $out);
        exec('cd ' . escapeshellarg($this->fixture) . ' && ' . $m[1], $notes, $rc);
        $notes = implode("\n", $notes);
        self::assertSame(0, $rc);
        self::assertGreaterThan(2000, strlen($notes));
        self::assertStringStartsWith('## [9.9.9] - ', $notes);
        self::assertStringContainsString('- entry 40 ', $notes);
        self::assertStringNotContainsString('## [Unreleased]', $notes);
    }

    public function testThePrintedPublishStepStopsBeforeTheOlderSection(): void
    {
        $this->seedChangelog('');
        $this->frag('a.md', 'Added: newest entry');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        self::assertSame(1, preg_match('/^  2\. (.+) \| gh release create v9\.9\.9 /m', $out, $m), $out);
        exec('cd ' . escapeshellarg($this->fixture) . ' && ' . $m[1], $notes, $rc);
        $notes = implode("\n", $notes);
        self::assertSame(0, $rc);
        self::assertStringContainsString('- newest entry', $notes);
        self::assertStringNotContainsString('## [0.4.0]', $notes);
        self::assertStringNotContainsString('legacy prose entry', $notes);
    }

    public function testAFragmentWithoutAKnownTypePrefixIsRefused(): void
    {
        $this->frag('bad.md', 'Broke: not a Keep a Changelog type');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('fragment bad.md must start with one of', $out);
    }

    public function testAFragmentWithASecondLineIsRefused(): void
    {
        $this->frag('multiline.md', "Added: the real line\n## [0.0.9] - 2026-10-04\nforged section");

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('fragment multiline.md must be exactly one line', $out);
    }

    public function testACarriageReturnSeparatedFragmentIsRefused(): void
    {
        // CommonMark breaks lines on a bare CR too: a lone \r is a forged
        // second line, not a space, so the one-line refusal must catch it.
        $this->frag('cr.md', "Added: the real line\rFixed: forged heading");

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('fragment cr.md must be exactly one line', $out);
    }

    public function testAFragmentCarryingDollarSignsIsInsertedVerbatim(): void
    {
        // In a preg_replace replacement string $1 and ${2} are backreferences
        // and silently vanish; the section text is literal content, not a
        // replacement, so both must survive into the written changelog. A
        // real run, not a dry run: the dry run echoes the raw section and
        // never sees the replacement result.
        $this->frag('f-dollars.md', 'Fixed: preserve $1 and ${2} in Redirects patterns');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('- preserve $1 and ${2} in Redirects patterns', $this->changelog());
    }

    public function testARealRunWithoutAnUnreleasedHeadingInsertsVerbatimAfterTheHeader(): void
    {
        // Branch 2 of the insertion (no [Unreleased] heading: insert under the
        // "# Changelog" header) only WRITES on a real run, so the verbatim
        // contract must be pinned there too, not just on the dry run.
        file_put_contents($this->fixture . '/CHANGELOG.md', "# Changelog\n\n## 0.4.0\nlegacy\n");
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} add CHANGELOG.md");
        exec("git -C {$fx} commit -qm changelog");
        $this->frag('f-d.md', 'Fixed: keep $1 and ${2} literal');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(0, $code, $out);
        $log = $this->changelog();
        self::assertStringContainsString("# Changelog\n\n## [Unreleased]\n\n## [9.9.9] - ", $log);
        self::assertStringContainsString('- keep $1 and ${2} literal', $log);
    }

    public function testASeededEntryUnderAnUnknownHeadingIsRefused(): void
    {
        $this->seedChangelog("\n### Notes\n\n- freeform prose line\n");
        $this->frag('a-x.md', 'Added: x');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('seeded Unreleased entry under ### Notes must start with one of', $out);
    }

    public function testAGitAddFailureAbortsBeforeCommitAndTag(): void
    {
        $this->frag('a-x.md', 'Added: x');
        // A stale index lock makes git add fail deterministically.
        file_put_contents($this->fixture . '/.git/index.lock', '');

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(1, $code);
        self::assertStringContainsString('git add failed', $out);
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} log -1 --format=%s", $subject);
        self::assertSame('fragment', $subject[0] ?? '');
        exec("git -C {$fx} tag -l v9.9.9", $tags);
        self::assertSame([], $tags);
    }

    public function testACommitFailureAbortsBeforeTheTag(): void
    {
        $this->frag('a-x.md', 'Added: x');
        file_put_contents($this->fixture . '/.git/hooks/pre-commit', "#!/bin/sh\nexit 1\n");
        chmod($this->fixture . '/.git/hooks/pre-commit', 0755);

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(1, $code);
        self::assertStringContainsString('git commit failed', $out);
        self::assertStringContainsString('git reset --hard HEAD', $out, 'the failure lane names the recovery: fragments were committed at HEAD, nothing is lost');
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} log -1 --format=%s", $subject);
        self::assertSame('fragment', $subject[0] ?? '');
        exec("git -C {$fx} tag -l v9.9.9", $tags);
        self::assertSame([], $tags);
    }

    public function testATagFailureExitsOneAndLeavesTheCommitWithoutATag(): void
    {
        $this->frag('a-x.md', 'Added: x');
        // A reference-transaction hook refusing refs/tags/* makes only the tag
        // step fail (branch updates pass), deterministically and without gpg.
        file_put_contents(
            $this->fixture . '/.git/hooks/reference-transaction',
            "#!/bin/sh\nif grep -q 'refs/tags/'; then exit 1; fi\nexit 0\n"
        );
        chmod($this->fixture . '/.git/hooks/reference-transaction', 0755);

        [$code, $out] = $this->release('9.9.9');

        self::assertSame(1, $code);
        self::assertStringContainsString('git tag failed', $out);
        self::assertStringContainsString('git tag -a v9.9.9', $out, 'the failure lane names the recovery: the release commit is HEAD');
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} tag -l v9.9.9", $tags);
        self::assertSame([], $tags, 'no orphan tag');
        exec("git -C {$fx} log -1 --format=%s", $subject);
        self::assertSame('chore: release v9.9.9', $subject[0] ?? '');
        // The release commit carries the changelog and the fragment deletions,
        // so the tree ends clean: recovery is a manual `git tag`, not a rebase.
        exec("git -C {$fx} status --porcelain", $dirty);
        self::assertSame([], $dirty);
    }

    public function testAChangelogWithNoPlaceableHeadingIsRefused(): void
    {
        // Neither a [Unreleased] heading nor a "# Changelog" header: the
        // section cannot be placed, and the script must say so instead of
        // guessing where the new section belongs.
        file_put_contents($this->fixture . '/CHANGELOG.md', "# Project History\n\n## 0.1.0\nfirst\n");
        $fx = escapeshellarg($this->fixture);
        exec("git -C {$fx} add CHANGELOG.md");
        exec("git -C {$fx} commit -qm changelog");
        $this->frag('a-x.md', 'Added: x');

        [$code, $out] = $this->release('9.9.9 --dry-run');

        self::assertSame(1, $code);
        self::assertStringContainsString('could not place the section under Unreleased', $out);
    }

    public function testAGitStatusFailureIsReported(): void
    {
        // The script computes its root from its own location, so a copy in a
        // directory outside any git repository makes the status step itself
        // fail; the run must stop there with the named reason.
        $bare = sys_get_temp_dir() . '/kip-release-bare-' . uniqid();
        mkdir($bare . '/bin', 0777, true);
        copy(__DIR__ . '/../bin/release', $bare . '/bin/release');
        try {
            exec(PHP_BINARY . ' ' . escapeshellarg($bare . '/bin/release') . ' 9.9.9 2>&1', $lines, $code);
            self::assertSame(1, $code);
            self::assertStringContainsString('git status failed', implode("\n", $lines));
        } finally {
            exec('rm -rf ' . escapeshellarg($bare));
        }
    }

    public function testTheVersionArgumentMustBeASemverTriple(): void
    {
        [$code] = $this->release('not-semver');
        self::assertSame(1, $code);
        [$code] = $this->release('1.2');
        self::assertSame(1, $code);
    }
}
