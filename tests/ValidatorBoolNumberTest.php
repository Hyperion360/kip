<?php

declare(strict_types=1);

namespace Kip\Tests;

use Kip\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The opt-in bool and number rules: a JSON true/false or decimal is accepted
 * only on a field that declares it, and form strings parse strictly. Fields
 * without these rules keep rejecting JSON bools and floats (ValidatorTest).
 */
final class ValidatorBoolNumberTest extends TestCase
{
    /** @return array<string, array{mixed, bool}> */
    public static function boolInputs(): array
    {
        return [
            'json true' => [true, true],
            'json false' => [false, false],
            'checkbox on' => ['on', true],
            'string 1' => ['1', true],
            'string 0' => ['0', false],
            'int 1' => [1, true],
            'int 0' => [0, false],
            'true word, any case' => ['TRUE', true],
            'false word' => ['false', false],
            'yes' => ['yes', true],
            'no' => ['no', false],
            'off' => ['off', false],
            'padded' => ['  on ', true],
            'empty string' => ['', false],
            'null' => [null, false],
        ];
    }

    #[DataProvider('boolInputs')]
    public function test_bool_field_reads_true_or_false(mixed $raw, bool $expected): void
    {
        $form = Validator::check(['notify' => $raw], ['notify' => ['bool']]);
        $this->assertTrue($form->passed());
        $this->assertSame($expected, $form->values()['notify']);
    }

    public function test_an_unchecked_checkbox_is_absent_and_reads_false(): void
    {
        $form = Validator::check([], ['notify' => ['bool']]);
        $this->assertSame(['notify' => false], $form->values());
        $this->assertSame(['notify' => ''], $form->old());
    }

    public function test_old_is_1_for_a_true_bool_so_the_form_can_recheck_the_box(): void
    {
        $form = Validator::check(['notify' => true, 'age' => 'x'], ['notify' => ['bool'], 'age' => ['int']]);
        $this->assertFalse($form->passed());
        $this->assertSame('1', $form->old()['notify']);
    }

    /** @return array<string, array{mixed}> */
    public static function notBools(): array
    {
        return [
            'word' => ['maybe'], 'two' => ['2'], 'int 2' => [2], 'float' => [1.0], 'list' => [['1']],
        ];
    }

    #[DataProvider('notBools')]
    public function test_bool_field_refuses_anything_else(mixed $raw): void
    {
        $form = Validator::check(['notify' => $raw], ['notify' => ['bool']]);
        $this->assertFalse($form->passed());
        $this->assertSame(is_array($raw) ? 'Notify must be a single value.' : 'Notify must be true or false.', $form->error('notify'));
    }

    public function test_required_bool_must_be_true(): void
    {
        $rules = ['terms' => ['required', 'bool']];
        $this->assertSame('Terms must be accepted.', Validator::check([], $rules)->error('terms'));
        $this->assertSame('Terms must be accepted.', Validator::check(['terms' => false], $rules)->error('terms'));
        $this->assertSame(['terms' => true], Validator::check(['terms' => 'on'], $rules)->values());
    }

    /** @return array<string, array{mixed, float}> */
    public static function numbers(): array
    {
        return [
            'json float' => [9.99, 9.99],
            'json int' => [40, 40.0],
            'form decimal' => ['9.99', 9.99],
            'form whole' => ['12', 12.0],
            'signed' => ['-0.5', -0.5],
            'plus sign' => ['+3.25', 3.25],
            'padded' => [' 1.5 ', 1.5],
            'large json float' => [1e25, 1e25],
        ];
    }

    #[DataProvider('numbers')]
    public function test_number_field_arrives_as_a_float(mixed $raw, float $expected): void
    {
        $form = Validator::check(['price' => $raw], ['price' => ['number']]);
        $this->assertTrue($form->passed(), (string) $form->error('price'));
        $this->assertSame($expected, $form->values()['price']);
    }

    /** @return array<string, array{mixed}> */
    public static function notNumbers(): array
    {
        return [
            'word' => ['abc'], 'comma decimal' => ['1,5'], 'exponent string' => ['1e3'], 'bare dot' => ['.'],
            'trailing dot' => ['5.'], 'leading dot' => ['.5'], 'json bool' => [true], 'two dots' => ['1.2.3'],
            'hex' => ['0x10'], 'too many digits' => [str_repeat('9', 400)],
        ];
    }

    #[DataProvider('notNumbers')]
    public function test_number_field_refuses_non_numbers(mixed $raw): void
    {
        $form = Validator::check(['price' => $raw], ['price' => ['number']]);
        $this->assertFalse($form->passed());
        $this->assertSame('Price must be a number.', $form->error('price'));
    }

    public function test_number_min_and_max_compare_the_value(): void
    {
        $rules = ['price' => ['number', 'min:1', 'max:100']];
        $this->assertSame('Price must be at least 1.', Validator::check(['price' => 0.5], $rules)->error('price'));
        $this->assertSame('Price must be at most 100.', Validator::check(['price' => '100.01'], $rules)->error('price'));
        $this->assertTrue(Validator::check(['price' => '100'], $rules)->passed());
    }

    public function test_empty_optional_number_is_null_and_required_number_is_required(): void
    {
        $this->assertSame(['price' => null], Validator::check(['price' => ''], ['price' => ['number']])->values());
        $this->assertSame('Price is required.', Validator::check([], ['price' => ['required', 'number']])->error('price'));
    }

    public function test_number_old_keeps_what_was_typed(): void
    {
        $form = Validator::check(['price' => '1,5'], ['price' => ['number']]);
        $this->assertSame('1,5', $form->old()['price']);
        $this->assertSame('9.99', Validator::check(['price' => 9.99, 'x' => 'y'], ['price' => ['number'], 'x' => ['int']])->old()['price']);
    }

    /** @return array<string, array{list<string>}> */
    public static function conflictingRules(): array
    {
        return [
            'bool with int' => [['bool', 'int']],
            'bool with min' => [['bool', 'min:1']],
            'bool with in' => [['bool', 'in:a,b']],
            'bool with email' => [['bool', 'email']],
            'number with int' => [['number', 'int']],
            'number with email' => [['number', 'email']],
            'number with in' => [['number', 'in:1,2']],
            'present without bool' => [['present']],
            'present with int' => [['present', 'int']],
        ];
    }

    /** @param list<string> $rules */
    #[DataProvider('conflictingRules')]
    public function test_rules_that_cannot_combine_throw(array $rules): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Validator::check([], ['f' => $rules]);
    }

    public function test_fields_without_the_new_rules_still_reject_json_bools_and_floats(): void
    {
        $form = Validator::check(['a' => true, 'b' => 9.99], ['a' => [], 'b' => ['int']]);
        $this->assertSame('A must be text.', $form->error('a'));
        $this->assertSame('B must be a whole number.', $form->error('b'));
    }

    public function test_present_bool_must_be_sent_but_either_value_passes(): void
    {
        $rules = ['notify' => ['present', 'bool']];
        $this->assertSame(['notify' => false], Validator::check(['notify' => false], $rules)->values());
        $this->assertSame(['notify' => true], Validator::check(['notify' => true], $rules)->values());
        $this->assertSame(['notify' => false], Validator::check(['notify' => '0'], $rules)->values(), 'a hidden 0 input before the checkbox counts as sent');
        $this->assertSame('Notify is required.', Validator::check([], $rules)->error('notify'));
        $this->assertSame('Notify is required.', Validator::check(['notify' => null], $rules)->error('notify'), 'JSON null is not a value');
    }

    public function test_present_still_refuses_a_non_bool(): void
    {
        $this->assertSame('Notify must be true or false.', Validator::check(['notify' => 'maybe'], ['notify' => ['present', 'bool']])->error('notify'));
    }

    public function test_an_unchecked_checkbox_without_present_still_reads_false(): void
    {
        // the form case the flag must not break: no key at all
        $this->assertSame(['notify' => false], Validator::check([], ['notify' => ['bool']])->values());
    }

    public function test_present_and_required_together_mean_sent_and_true(): void
    {
        $rules = ['terms' => ['present', 'required', 'bool']];
        $this->assertSame('Terms is required.', Validator::check([], $rules)->error('terms'));
        $this->assertSame('Terms must be accepted.', Validator::check(['terms' => false], $rules)->error('terms'));
    }
}
