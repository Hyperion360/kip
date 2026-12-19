<?php // tests/Scripts/CheckDocsTest.php
namespace Kip\Tests\Scripts;

use PHPUnit\Framework\TestCase;

/**
 * scripts/check-docs.php check 2 (src file-count claims) failure paths. The
 * plan verified these by hand (edit a doc, re-run, restore), so no committed
 * test pins them: a regex or ledger regression would surface only the next
 * time real docs drift. Each test builds a throwaway fixture repo (the real
 * script and skeleton/bin/kip copied verbatim, src/ with a known file count,
 * docs/ with claims) and runs the script as a subprocess, the same way
 * composer check-docs does.
 */
final class CheckDocsTest extends TestCase
{
    /** @var list<string> fixture roots awaiting cleanup */
    private array $fixtures = [];

    protected function tearDown(): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            $rm = static function (string $dir) use (&$rm): void {
                foreach (glob($dir . '/*') ?: [] as $f) {
                    if (is_dir($f) && !is_link($f)) $rm($f); else unlink($f);
                }
                rmdir($dir);
            };
            foreach ($this->fixtures as $dir) {
                if (is_dir($dir)) $rm($dir);
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<string, string> $docs rel path => content, written into the fixture
     * @return array{0: string, 1: int} [combined output, exit code]
     */
    private function runCheckDocs(int $srcFiles, array $docs): array
    {
        $repo = dirname(__DIR__, 2);
        $fixture = sys_get_temp_dir() . '/kip-checkdocs-' . bin2hex(random_bytes(4));
        $this->fixtures[] = $fixture;
        foreach (['scripts', 'src', 'docs/guide', 'skeleton/bin'] as $sub) {
            mkdir($fixture . '/' . $sub, 0777, true);
        }
        copy($repo . '/scripts/check-docs.php', $fixture . '/scripts/check-docs.php');
        copy($repo . '/skeleton/bin/kip', $fixture . '/skeleton/bin/kip'); // kipCommands() exits without it
        for ($i = 0; $i < $srcFiles; $i++) {
            file_put_contents($fixture . '/src/mod' . $i . '.php', "<?php // fixture\n");
        }
        foreach ($docs as $rel => $content) {
            $target = $fixture . '/' . $rel;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }
            file_put_contents($target, $content);
        }
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture . '/scripts/check-docs.php') . ' 2>&1', $lines, $code);
        return [implode("\n", $lines), $code];
    }

    /** The check 2 result line, label plus stat, from a full script run. */
    private function countClaimLine(string $output): string
    {
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, 'Src file count claim')) return $line;
        }
        $this->fail('no Src file count claim line in output: ' . $output);
    }

    /**
     * Docs every passing fixture needs: check 2's word-number claim, the
     * sentence its exception ledger pins, and a CLI chapter for check 4.
     */
    private const PASSING_BASE = [
        'docs/guide/README.md' => "Kip is two files.\n",
        'docs/guide/11-testing.md' => "Measured on the blog example (4 files, 145 lines).\n",
        'docs/guide/08-cli.md' => "# CLI\nNo invocations.\n",
    ];

    /** The check 5 result line, label plus stat, from a full script run. */
    private function citedTestsLine(string $output): string
    {
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, 'Cited tests exist')) return $line;
        }
        $this->fail('no Cited tests exist line in output: ' . $output);
    }

    public function test_a_citation_of_a_missing_test_file_fails_naming_the_doc_line(): void
    {
        // A page that says "enforced by tests/X.php::test_y" must not outlive
        // the file: deleting or renaming it fails the run at the citing line.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'docs/threat-model.md' => "# Threat model\n\nEnforced by `tests/GoneTest.php::test_gone`.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringStartsWith('FAIL', $this->citedTestsLine($out));
        $this->assertStringContainsString(
            'docs/threat-model.md:3 cites "tests/GoneTest.php::test_gone" but tests/GoneTest.php does not exist',
            $out
        );
    }

    public function test_a_citation_of_a_missing_method_fails_naming_the_method(): void
    {
        // The file survives but the method was renamed: still a dead citation.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'tests/KeptTest.php' => "<?php\nfinal class KeptTest\n{\n    public function test_kept(): void {}\n}\n",
            'docs/threat-model.md' => "# Threat model\n\nEnforced by `tests/KeptTest.php::test_renamed`.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringStartsWith('FAIL', $this->citedTestsLine($out));
        $this->assertStringContainsString(
            'docs/threat-model.md:3 cites "tests/KeptTest.php::test_renamed" but tests/KeptTest.php has no method test_renamed',
            $out
        );
    }

    public function test_a_method_that_only_shares_a_prefix_does_not_satisfy_a_citation(): void
    {
        // test_kept_longer exists, test_kept does not: a prefix match would
        // keep a dead citation green.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'tests/KeptTest.php' => "<?php\nfinal class KeptTest\n{\n    public function test_kept_longer(): void {}\n}\n",
            'docs/threat-model.md' => "# Threat model\n\nEnforced by `tests/KeptTest.php::test_kept`.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('tests/KeptTest.php has no method test_kept', $out);
    }

    public function test_a_path_under_another_tests_folder_is_not_a_root_citation(): void
    {
        // The check resolves against the repo's own tests/. A path such as
        // skeleton/tests/X.php::y names a different folder and is not counted,
        // so it can neither fail the run nor pass as a root citation.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'docs/threat-model.md' => "# Threat model\n\nSee `skeleton/tests/GoneTest.php::test_gone`.\n",
        ]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('0 test citation(s)', $this->citedTestsLine($out));
    }

    public function test_a_valid_nested_citation_passes_and_fenced_code_is_ignored(): void
    {
        // A citation into a test subfolder resolves; one inside a fenced code
        // block is an example, not a claim, and is skipped like checks 1 and 4 skip fences.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'tests/Sub/KeptTest.php' => "<?php\nfinal class KeptTest\n{\n    public function test_kept(): void {}\n}\n",
            'docs/threat-model.md' => "# Threat model\n\nEnforced by `tests/Sub/KeptTest.php::test_kept`.\n\n```\ntests/GoneTest.php::test_gone\n```\n",
        ]);
        $this->assertSame(0, $code, $out);
        $line = $this->citedTestsLine($out);
        $this->assertStringStartsWith('PASS', $line);
        $this->assertStringContainsString('1 test citation(s)', $line);
    }

    public function test_a_link_to_a_heading_that_does_not_exist_fails_naming_the_doc_line(): void
    {
        // A file-only check passes a link whose section heading was renamed:
        // the reader lands at the top of the chapter and nothing fails.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'docs/a.md' => "# A\n\nSee [b](b.md#gone) and [top](#a).\n",
            'docs/b.md' => "# B\n\n## Here\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('docs/a.md:3 broken anchor "b.md#gone": no heading in that file makes it', $out);
        $this->assertStringNotContainsString('broken anchor "#a"', $out);
    }

    public function test_anchors_follow_heading_slug_rules(): void
    {
        // Slugs as the repository host builds them: lowercase, punctuation and
        // code-span backticks dropped, spaces to hyphens, a repeated heading
        // suffixed -1. A same-page #anchor is checked against its own file.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'docs/b.md' => "# B\n\n## The `Kip\\Auth` class, step 1\n\n## Here\n\n## Here\n",
            'docs/a.md' => "# A\n\n[one](b.md#the-kipauth-class-step-1) [two](b.md#here-1) [three](#a)\n",
        ]);
        $this->assertSame(0, $code, $out);

        // A heading inside fenced code makes no anchor.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'docs/b.md' => "# B\n\n```\n## Fenced\n```\n",
            'docs/a.md' => "# A\n\n[four](b.md#fenced)\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('docs/a.md:3 broken anchor "b.md#fenced"', $out);
    }

    public function test_a_heading_with_closing_hashes_makes_the_slug_without_them(): void
    {
        // "## Here ##" is the same heading as "## Here" in the host's renderer.
        [$out, $code] = $this->runCheckDocs(2, self::PASSING_BASE + [
            'docs/b.md' => "# B\n\n## Here ##\n",
            'docs/a.md' => "# A\n\n[ok](b.md#here)\n",
        ]);
        $this->assertSame(0, $code, $out);
    }

    public function test_a_wrong_digit_claim_fails_and_a_missing_ledger_target_reads_as_stale(): void
    {
        // The versioning page's count claim was wrong at 19 files once and nothing
        // caught it; a mismatched digit must FAIL with file, claim, and actual.
        // And a fixture without the ledger's excused sentence (11-testing.md "4
        // files") must fail the ledger entry as stale, not silently keep excusing it.
        [$out, $code] = $this->runCheckDocs(2, [
            'docs/guide/README.md' => "Kip is two files.\n",
            'docs/guide/x.md' => "Kip ships 3 files.\n",
            'docs/guide/08-cli.md' => "# CLI\nNo invocations.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringStartsWith('FAIL', $this->countClaimLine($out));
        $this->assertStringContainsString('docs/guide/x.md claims "3 files" but src/ contains 2 PHP file(s)', $out);
        $this->assertStringContainsString(
            'exception for docs/guide/11-testing.md number 4 no longer matches any claim; expected the substring "(4 files, 145 lines)"',
            $out
        );
    }

    public function test_the_ledger_shields_a_non_claim_and_the_hyphen_form_is_matched(): void
    {
        // "4-file" (the hyphen singular, as in the versioning page's "35-file
        // core") is a claim shape the digit pass must match, and the ledger must
        // excuse it without failing the run. The shield applies because the
        // pinned substring occurs in the same file; everything else in the
        // fixture is consistent, so the script exits zero.
        [$out, $code] = $this->runCheckDocs(2, [
            'docs/guide/README.md' => "Kip is two files.\n",
            'docs/guide/11-testing.md' => "Measured on the blog example (4 files, 145 lines); consider a 4-file example.\n",
            'docs/guide/08-cli.md' => "# CLI\nNo invocations.\n",
        ]);
        $this->assertSame(0, $code, $out);
        $line = $this->countClaimLine($out);
        $this->assertStringStartsWith('PASS', $line);
        $this->assertStringContainsString('exception(s) applied: 1', $line);
    }

    public function test_an_unrelated_sentence_with_the_same_number_cannot_keep_the_ledger_alive(): void
    {
        // The ledger entry is keyed by (file, number) but pins the sentence it
        // excuses: a later, unrelated "4 files" sentence in the same file is a
        // plain claim again (mismatched here, src/ has 2) and the entry reads
        // as stale.
        [$out, $code] = $this->runCheckDocs(2, [
            'docs/guide/README.md' => "Kip is two files.\n",
            'docs/guide/11-testing.md' => "Some other tool reports on 4 files.\n",
            'docs/guide/08-cli.md' => "# CLI\nNo invocations.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringStartsWith('FAIL', $this->countClaimLine($out));
        $this->assertStringContainsString('docs/guide/11-testing.md claims "4 files" but src/ contains 2 PHP file(s)', $out);
        $this->assertStringContainsString(
            'exception for docs/guide/11-testing.md number 4 no longer matches any claim; expected the substring "(4 files, 145 lines)"',
            $out
        );
    }

    public function test_root_agent_files_are_part_of_the_scanned_doc_set(): void
    {
        // Pins the markdownSet() entries added with the AI docs surface: a
        // broken link inside root AGENTS.md or root llms.txt must be scanned
        // and must fail the run naming the file. Without this, dropping either
        // entry from the list (or a rename making is_file() false) narrows the
        // doc set silently while the gate stays green.
        [$out, $code] = $this->runCheckDocs(2, [
            'AGENTS.md' => "Contract: see [missing](docs/nope.md).\n",
            'llms.txt' => "# Kip\n\n- [Guide](docs/guide/README.md)\n",
            'docs/guide/README.md' => "Kip is two files.\n",
            'docs/guide/08-cli.md' => "# CLI\nNo invocations.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('AGENTS.md:1 broken link target "docs/nope.md"', $out);

        [$out, $code] = $this->runCheckDocs(2, [
            'AGENTS.md' => "Contract: see [guide](docs/guide/README.md).\n",
            'llms.txt' => "# Kip\n\n- [Missing](docs/also-nope.md)\n",
            'docs/guide/README.md' => "Kip is two files.\n",
            'docs/guide/08-cli.md' => "# CLI\nNo invocations.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('llms.txt:3 broken link target "docs/also-nope.md"', $out);

        [$out, $code] = $this->runCheckDocs(2, [
            'SECURITY.md' => "Report to [policy](docs/missing-policy.md).\n",
            'docs/guide/README.md' => "Kip is two files.\n",
            'docs/guide/08-cli.md' => "# CLI\nNo invocations.\n",
        ]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('SECURITY.md:1 broken link target "docs/missing-policy.md"', $out);
    }

    public function test_root_agent_files_are_present_in_the_real_repo(): void
    {
        // markdownSet() skips absent root files silently (the is_file() guard),
        // so if either committed agent file is deleted or renamed, the real
        // gate narrows without failing. Pin their presence in the actual repo.
        $repo = dirname(__DIR__, 2);
        foreach (['AGENTS.md', 'llms.txt', 'SECURITY.md'] as $file) {
            $this->assertFileExists($repo . '/' . $file, "{$file} missing: check-docs skips absent root files silently");
        }
    }

    public function test_the_root_agent_contract_forbids_passing_a_check_by_weakening_it(): void
    {
        // The skeleton test pins the app copy; this pins the repo's own.
        $this->assertStringContainsString(
            'Never make a failing check pass by weakening it',
            (string) @file_get_contents(dirname(__DIR__, 2) . '/AGENTS.md')
        );
    }

    public function test_the_root_agent_contract_routes_each_change_to_a_doc(): void
    {
        // Check 1 verifies the table's links; this pins that the table exists.
        $agents = (string) @file_get_contents(dirname(__DIR__, 2) . '/AGENTS.md');
        $this->assertStringContainsString('## Read first, by what you are changing', $agents);
        $this->assertStringContainsString('[threat model](docs/threat-model.md)', $agents);
    }

    public function test_the_threat_model_page_ships_and_cites_its_tests(): void
    {
        // Check 5 passes trivially on a doc set with no citations, so pin that
        // the real page exists and keeps its citations. The floor is the
        // page's citation count: dropping a row means lowering it in the same
        // commit, where a reviewer sees it.
        $page = (string) @file_get_contents(dirname(__DIR__, 2) . '/docs/threat-model.md');
        $this->assertNotSame('', $page, 'docs/threat-model.md is missing or empty');
        $this->assertGreaterThanOrEqual(
            25,
            preg_match_all('~`tests/[A-Za-z0-9_/]+\.php::[A-Za-z_][A-Za-z0-9_]*`~', $page),
            'docs/threat-model.md lost cited tests'
        );
    }
}
