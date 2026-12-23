<?php // tests/Admin/AdminContrastTokensTest.php
declare(strict_types=1);
namespace Kip\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contrast floor for the admin stylesheet's color tokens, light and dark.
 * Text pairs hold WCAG AA (4.5:1); control edges, the checkbox accent, and
 * focus indicators hold the non-text floor (3:1). Reads the shipped layout
 * file, so a token edit that drops below the floor fails here, not in a
 * browser a release later.
 */
final class AdminContrastTokensTest extends TestCase
{
    private const SURFACES = ['panel', 'bg', 'side', 'head'];

    private static string $css = '';

    public static function setUpBeforeClass(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/views/layout.php');
        self::assertSame(1, preg_match('#<style>(.*?)</style>#s', $src, $m));
        self::$css = $m[1];
    }

    /** @return array<string, string> token name (no dashes) => hex */
    private static function block(string $selectorRegex): array
    {
        self::assertSame(1, preg_match('#' . $selectorRegex . '\{([^}]*)\}#', self::$css, $m), "no block for $selectorRegex");
        preg_match_all('#--kip-([a-z-]+):(\#[0-9a-fA-F]{3,6})(?![0-9a-fA-F])#', $m[1], $all, PREG_SET_ORDER);
        $out = [];
        foreach ($all as [, $name, $hex]) {
            $hex = strtolower($hex);
            if (strlen($hex) === 4) $hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
            $out[$name] = $hex;
        }
        return $out;
    }

    /** @return array<string, array<string, string>> */
    private static function themes(): array
    {
        $light = self::block(':root');
        $dark = self::block(':root\[data-theme="dark"\]');
        return ['light' => $light, 'dark' => $dark + $light];
    }

    private static function lum(string $hex): float
    {
        $c = array_map(
            static fn (string $h): float => ($v = hexdec($h) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4,
            str_split(ltrim($hex, '#'), 2),
        );
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    private static function ratio(string $a, string $b): float
    {
        [$hi, $lo] = [max(self::lum($a), self::lum($b)), min(self::lum($a), self::lum($b))];
        return ($hi + 0.05) / ($lo + 0.05);
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: float}> */
    public static function pairs(): array
    {
        $rows = [];
        foreach (['light', 'dark'] as $mode) {
            // body copy and labels on every surface they sit on
            foreach (['text', 'body', 'faint', 'accent'] as $fg) {
                foreach (self::SURFACES as $bg) $rows[] = [$mode, $fg, $bg, 4.5];
            }
            $rows[] = [$mode, 'danger', 'panel', 4.5];
            $rows[] = [$mode, 'danger', 'bg', 4.5];
            // chips and badges carry their own fills
            $rows[] = [$mode, 'accent', 'accent-soft', 4.5];
            $rows[] = [$mode, 'danger', 'danger-soft', 4.5];
            $rows[] = [$mode, 'warn-text', 'warn-bg', 4.5];
            $rows[] = [$mode, 'chip-text', 'chip-bg', 4.5];
            $rows[] = [$mode, 'body', 'side', 4.5];
            // non-text: control and button edges, checkbox accent, focus indicator
            $rows[] = [$mode, 'input-line', 'head', 3.0]; // the edit form's checkbox sits on the head fill
            foreach (['panel', 'bg', 'side'] as $bg) {
                $rows[] = [$mode, 'input-line', $bg, 3.0];
                $rows[] = [$mode, 'btn-line', $bg, 3.0];
                $rows[] = [$mode, 'accent', $bg, 3.0];
            }
        }
        return $rows;
    }

    #[DataProvider('pairs')]
    public function test_token_pair_holds_its_floor(string $mode, string $fg, string $bg, float $floor): void
    {
        $t = self::themes()[$mode];
        $this->assertArrayHasKey($fg, $t);
        $this->assertArrayHasKey($bg, $t);
        $this->assertGreaterThanOrEqual($floor, self::ratio($t[$fg], $t[$bg]), "$mode: --kip-$fg on --kip-$bg");
    }

    public function test_white_button_labels_hold_aa_on_every_button_fill(): void
    {
        foreach (self::themes() as $mode => $t) {
            foreach (['btn', 'btn-hover', 'btn-active', 'danger-btn', 'danger-btn-hover', 'danger-btn-active'] as $fill) {
                $this->assertGreaterThanOrEqual(4.5, self::ratio('#ffffff', $t[$fill]), "$mode: white on --kip-$fill");
            }
        }
    }

    public function test_dark_tokens_are_identical_for_the_attribute_and_the_media_query(): void
    {
        $media = self::block('@media \(prefers-color-scheme:dark\)\{:root:not\(\[data-theme="light"\]\)');
        $attr = self::block(':root\[data-theme="dark"\]');
        $this->assertSame($attr, $media, 'forced dark and OS dark must not drift apart');
    }

    public function test_placeholder_checkbox_and_focus_use_the_tokens_that_pass(): void
    {
        $this->assertStringContainsString('::placeholder{color:var(--kip-faint);opacity:1}', self::$css);
        $this->assertStringContainsString('accent-color:var(--kip-accent)', self::$css);
        $this->assertStringNotContainsString('accent-color:var(--kip-btn)', self::$css);
        $this->assertStringNotContainsString('outline:none', self::$css, 'a focused control keeps a visible outline');
        $this->assertStringContainsString(':focus-visible{outline:2px solid var(--kip-accent)', self::$css);
    }

    public function test_phone_layout_cannot_widen_the_page(): void
    {
        // card grid tracks may shrink below their content, long values break, and a
        // row that is still too wide scrolls inside its own container
        $this->assertStringContainsString('.kip-cards{grid-template-columns:minmax(0,1fr)', self::$css);
        $this->assertStringContainsString('overflow-wrap:anywhere', self::$css);
        $this->assertMatchesRegularExpression('#(?<![\w-])h1\{[^}]*overflow-wrap:anywhere#', self::$css, 'a long table name in the heading breaks');
        $this->assertMatchesRegularExpression('#\.kip-tablewrap\{background:transparent;border:0;overflow-x:auto\}#', self::$css);
    }

    public function test_phone_targets_are_44px(): void
    {
        $this->assertMatchesRegularExpression('#@media \(max-width:799px\)\{[^@]*input\[type=text\][^}]*min-height:44px#', self::$css);
        $this->assertMatchesRegularExpression('#@media \(max-width:799px\)\{[^@]*\.kip-btn-solid[^}]*min-height:44px#', self::$css);
    }

    public function test_breadcrumb_targets_grow_and_the_trail_never_wraps(): void
    {
        // the links get a 44px tap area, but negative block margins keep it out of the
        // layout, so the links, separators, and current page stay on one centered line
        $this->assertStringContainsString('.kip-crumb{align-items:center;column-gap:10px;flex-wrap:nowrap}', self::$css);
        $this->assertStringContainsString('.kip-crumb a{display:block;line-height:44px;margin-block:-12px}', self::$css);
        // never wrap: a second line would overlap the tap areas, so a long name truncates instead
        $this->assertStringContainsString('.kip-crumb>a:not(:first-child),.kip-crumb>span:last-child{flex-shrink:1;min-width:0;overflow:hidden;text-overflow:ellipsis}', self::$css);
        $this->assertStringContainsString('.kip-crumb>a:not(:first-child)+span+span{flex-shrink:0}', self::$css);
    }

    public function test_brand_keeps_its_logo_and_tag_on_one_baseline(): void
    {
        $this->assertStringContainsString('.kip-brand{min-height:44px;flex-wrap:wrap;align-content:center}', self::$css);
        $this->assertStringNotContainsString('.kip-brand{min-height:44px;align-items:center}', self::$css);
    }

    public function test_short_card_names_still_make_a_44px_wide_target(): void
    {
        $this->assertStringContainsString('.kip-card-name{display:block;line-height:44px;min-width:44px}', self::$css);
    }

    public function test_the_no_chip_fill_is_as_visible_as_the_yes_chip_on_a_row(): void
    {
        foreach (self::themes() as $mode => $t) {
            foreach (['panel', 'head'] as $row) {
                $yes = self::ratio($t['accent-soft'], $t[$row]);
                $this->assertGreaterThanOrEqual(min($yes, 1.25), self::ratio($t['chip-bg'], $t[$row]), "$mode: --kip-chip-bg on --kip-$row");
            }
        }
    }

    public function test_a_disabled_pager_link_is_flat_not_a_button(): void
    {
        $this->assertSame(1, preg_match('#\.kip-pager-link\[aria-disabled="true"\]\{([^}]*)\}#', self::$css, $m));
        $this->assertStringContainsString('background:transparent', $m[1]);
        $this->assertStringContainsString('border-style:dashed', $m[1]);
        $this->assertStringContainsString('color:var(--kip-faintest)', $m[1]);
    }

    public function test_checkboxes_draw_a_themed_box_and_fall_back_to_native_in_forced_colors(): void
    {
        $this->assertSame(1, preg_match('#\.kip-check input,\.kip-filters-check input\{([^}]*)\}#', self::$css, $m));
        $this->assertStringContainsString('appearance:none', $m[1]);
        $this->assertStringContainsString('border:1px solid var(--kip-input-line)', $m[1]);
        $this->assertMatchesRegularExpression('#\.kip-check input:checked,\.kip-filters-check input:checked\{[^}]*background:var\(--kip-accent\) var\(--kip-tick\)#', self::$css);
        $this->assertMatchesRegularExpression('#@media \(forced-colors:active\)\{\.kip-check input,\.kip-filters-check input\{[^}]*appearance:auto#', self::$css);
        $this->assertSame(3, substr_count(self::$css, '--kip-tick:url('), 'light, forced dark, and OS dark each define the tick');
    }

    public function test_filter_controls_and_apply_share_one_height_at_every_width(): void
    {
        $this->assertMatchesRegularExpression('#\n\.kip-filters-form select,\.kip-filters-form input\[type=text\],\.kip-filters-form input\[type=number\]\{[^}]*min-height:44px#', self::$css);
        $this->assertMatchesRegularExpression('#\n\.kip-filters-actions button\{[^}]*min-height:44px#', self::$css);
    }

    public function test_a_command_in_help_text_never_breaks(): void
    {
        $this->assertStringContainsString('.kip-help code{white-space:nowrap}', self::$css);
    }

    public function test_tables_stay_tables_on_a_tablet_and_turn_into_cards_below_640px(): void
    {
        $this->assertMatchesRegularExpression('#@media \(max-width:639px\)\{\s*\.kip-tablewrap\{background:transparent#', self::$css);
        $this->assertDoesNotMatchRegularExpression('#@media \(max-width:799px\)\{\s*\.kip-tablewrap\{#', self::$css);
        $this->assertMatchesRegularExpression('#@supports selector\(\.kip-filters::details-content\)\{\s*@media \(min-width:600px\)#', self::$css);
        $this->assertMatchesRegularExpression('#@media \(max-width:799px\)\{[^@]*\.kip-edit,\.kip-delete\{[^}]*min-height:44px#', self::$css, 'row actions are touch-sized wherever the table shows on a touch layout');
        $this->assertMatchesRegularExpression('#@media \(max-width:799px\)\{[^@]*td\.kip-rowactions\{padding-top:3px;padding-bottom:3px\}#', self::$css, 'the taller actions keep the row height and line up with the row text');
    }

    public function test_the_table_frame_contains_its_hidden_labels_so_a_wide_table_scrolls_inside_it(): void
    {
        // the visually hidden "Actions" header is absolutely positioned; without a positioned
        // frame it lays out at the table's far edge and widens the whole page
        $this->assertMatchesRegularExpression('#\n\.kip-tablewrap\{[^}]*position:relative[^}]*overflow-x:auto#', self::$css);
    }
}
