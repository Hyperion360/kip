<?php

declare(strict_types=1);

namespace Kip\Tests;

use Kip\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    private const RULES = [
        'title' => ['required', 'max:10'],
        'email' => ['email'],
        'age'   => ['int', 'min:13', 'max:120'],
        'role'  => ['in:reader,editor'],
    ];

    public function test_valid_input_passes_with_clean_values(): void
    {
        $form = Validator::check(['title' => '  Hello ', 'email' => 'a@b.co', 'age' => '34', 'role' => 'editor'], self::RULES);
        $this->assertTrue($form->passed());
        $this->assertSame([], $form->errors());
        $this->assertSame(['title' => 'Hello', 'email' => 'a@b.co', 'age' => 34, 'role' => 'editor'], $form->values());
    }

    public function test_empty_optional_fields_become_null_and_skip_their_rules(): void
    {
        $form = Validator::check(['title' => 'Hi', 'email' => '', 'age' => '  '], self::RULES);
        $this->assertTrue($form->passed());
        $this->assertSame(['title' => 'Hi', 'email' => null, 'age' => null, 'role' => null], $form->values());
    }

    public function test_undeclared_fields_never_reach_values(): void // threat model: mass assignment
    {
        $form = Validator::check(['title' => 'Hi', 'is_admin' => '1'], self::RULES);
        $this->assertArrayNotHasKey('is_admin', $form->values());
    }

    public function test_values_refuse_when_validation_failed(): void // threat model: saving unchecked input
    {
        $form = Validator::check([], self::RULES);
        $this->expectException(\LogicException::class);
        $form->values();
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function failures(): array
    {
        return [
            'missing required' => [[], 'title', 'Title is required.'],
            'blank required' => [['title' => '   '], 'title', 'Title is required.'],
            'too long' => [['title' => str_repeat('x', 11)], 'title', 'Title must be at most 10 characters.'],
            'bad email' => [['title' => 'x', 'email' => 'nope'], 'email', 'Email must be an email address.'],
            'not an int' => [['title' => 'x', 'age' => '3.5'], 'age', 'Age must be a whole number.'],
            'int too small' => [['title' => 'x', 'age' => '12'], 'age', 'Age must be at least 13.'],
            'int too big' => [['title' => 'x', 'age' => '121'], 'age', 'Age must be at most 120.'],
            'leading zero' => [['title' => 'x', 'age' => '007'], 'age', 'Age must be a whole number.'],
            'exponent' => [['title' => 'x', 'age' => '1e3'], 'age', 'Age must be a whole number.'],
            'past PHP_INT_MAX' => [['title' => 'x', 'age' => '9223372036854775808'], 'age', 'Age must be a whole number.'],
            'not in list' => [['title' => 'x', 'role' => 'admin'], 'role', 'Role must be one of: reader, editor.'],
        ];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('failures')]
    public function test_each_rule_reports_one_plain_english_error(array $input, string $field, string $message): void
    {
        $form = Validator::check($input, self::RULES);
        $this->assertFalse($form->passed());
        $this->assertSame($message, $form->error($field));
    }

    public function test_multibyte_text_counts_characters_not_bytes(): void
    {
        $form = Validator::check(['title' => str_repeat('é', 10)], self::RULES);
        $this->assertTrue($form->passed());
    }

    public function test_int_bounds_are_inclusive(): void
    {
        $this->assertTrue(Validator::check(['title' => 'x', 'age' => '13'], self::RULES)->passed());
        $this->assertTrue(Validator::check(['title' => 'x', 'age' => '120'], self::RULES)->passed());
    }

    public function test_zero_satisfies_required(): void
    {
        $form = Validator::check(['n' => '0'], ['n' => ['required', 'int', 'in:0,1']]);
        $this->assertSame(['n' => 0], $form->values());
    }

    public function test_array_on_an_optional_field_is_rejected_too(): void
    {
        $form = Validator::check(['title' => 'x', 'role' => ['editor']], self::RULES);
        $this->assertSame('Role must be a single value.', $form->error('role'));
    }

    public function test_array_value_is_rejected(): void // threat model: array smuggling
    {
        $form = Validator::check(['title' => ['x']], self::RULES);
        $this->assertSame('Title must be a single value.', $form->error('title'));
        $this->assertSame('', $form->old()['title']);
    }

    public function test_invalid_utf8_is_rejected(): void
    {
        $form = Validator::check(['title' => "\xC3\x28"], self::RULES);
        $this->assertSame('Title must be valid text.', $form->error('title'));
    }

    public function test_old_returns_trimmed_text_for_every_declared_field(): void
    {
        $form = Validator::check(['title' => ' <b>x</b> ', 'age' => 'abc'], self::RULES);
        $this->assertSame(['title' => '<b>x</b>', 'email' => '', 'age' => 'abc', 'role' => ''], $form->old());
    }

    public function test_labels_override_the_field_name(): void
    {
        $form = Validator::check([], ['email_address' => ['required']], ['email_address' => 'Your email']);
        $this->assertSame('Your email is required.', $form->error('email_address'));
    }

    public function test_default_label_humanizes_snake_case(): void
    {
        $form = Validator::check([], ['display_name' => ['required']]);
        $this->assertSame('Display name is required.', $form->error('display_name'));
    }

    /** @return array<string, array{0: list<string>}> */
    public static function badRules(): array
    {
        return [
            'unknown' => [['requird']],
            'min without number' => [['min']],
            'max with text' => [['max:ten']],
            'empty in' => [['in:']],
            'same rule twice' => [['max:5', 'max:6']],
            'number past PHP_INT_MAX' => [['max:99999999999999999999']],
        ];
    }

    /** @param list<string> $rules */
    #[DataProvider('badRules')]
    public function test_a_malformed_rule_is_a_developer_error(array $rules): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Validator::check([], ['x' => $rules]);
    }

    public function test_json_int_passes_an_int_field(): void
    {
        $form = Validator::check(['title' => 'x', 'age' => 40], self::RULES);
        $this->assertSame(40, $form->values()['age']);
    }

    public function test_json_bool_and_float_are_rejected_not_cast(): void // threat model: JSON scalars bypassing rules
    {
        $form = Validator::check(['age' => 5.0, 'title' => true, 'email' => 1e3], self::RULES);
        $this->assertSame('Age must be a single value.', $form->error('age'));
        $this->assertSame('Title must be a single value.', $form->error('title'));
        $this->assertSame('Email must be a single value.', $form->error('email'));
    }

    public function test_json_false_on_an_optional_field_is_an_error_not_null(): void
    {
        $form = Validator::check(['title' => 'x', 'email' => false], self::RULES);
        $this->assertFalse($form->passed());
        $this->assertSame('Email must be a single value.', $form->error('email'));
    }

    public function test_in_rejects_items_with_stray_whitespace_or_empty_items(): void
    {
        foreach (['in:a, b', 'in:a ,b', 'in:a,,b', 'in:a,'] as $rule) {
            try {
                Validator::check([], ['f' => [$rule]]);
                $this->fail("{$rule} should throw");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_min_greater_than_max_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Validator::check([], ['f' => ['min:5', 'max:3']]);
    }

    public function test_numeric_field_names_work(): void
    {
        $form = Validator::check(['1' => 'hi'], ['1' => ['required']]);
        $this->assertTrue($form->passed());
        $this->assertSame('hi', $form->values()['1']);
        $this->assertSame('1 is required.', Validator::check([], ['1' => ['required']])->error('1'));
    }

    public function test_in_on_an_int_field_compares_the_number(): void
    {
        $form = Validator::check(['n' => '+5'], ['n' => ['int', 'in:5,6']]);
        $this->assertTrue($form->passed());
        $this->assertSame(5, $form->values()['n']);
        $this->assertSame('N must be one of: 5, 6.', Validator::check(['n' => '7'], ['n' => ['int', 'in:5,6']])->error('n'));
    }

    public function test_errors_lists_only_the_failed_fields_and_error_is_null_for_a_passing_one(): void
    {
        $form = Validator::check(['title' => 'x', 'email' => 'nope'], self::RULES);
        $this->assertSame(['email' => 'Email must be an email address.'], $form->errors());
        $this->assertNull($form->error('title'));
    }

    public function test_text_min_counts_characters(): void
    {
        $rules = ['code' => ['min:3']];
        $this->assertSame('Code must be at least 3 characters.', Validator::check(['code' => 'ab'], $rules)->error('code'));
        $this->assertTrue(Validator::check(['code' => 'abc'], $rules)->passed());
    }

    public function test_a_length_of_one_reads_as_singular(): void
    {
        $form = Validator::check(['code' => 'ab'], ['code' => ['max:1']]);
        $this->assertSame('Code must be at most 1 character.', $form->error('code'));
    }
}
