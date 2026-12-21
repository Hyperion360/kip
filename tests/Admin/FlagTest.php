<?php // tests/Admin/FlagTest.php
namespace Kip\Tests\Admin;
use Kip\Admin\Flag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FlagTest extends TestCase
{
    /** @return array<string, array{mixed}> */
    public static function onValues(): array
    {
        return [
            'integer 1' => [1],
            'string 1 (some drivers return integers as strings)' => ['1'],
            'true (a PostgreSQL BOOLEAN column)' => [true],
        ];
    }

    /** @return array<string, array{mixed}> */
    public static function offValues(): array
    {
        return [
            'integer 0' => [0],
            'string 0' => ['0'],
            'integer 2' => [2],
            'text with a leading 1' => ['1x'],
            'a decimal that casts to 1' => [1.9],
            'the float 1.0' => [1.0],
            'the word true' => ['true'],
            'a padded 1' => [' 1'],
            'a signed 1' => ['+1'],
            'hex text' => ['0x1'],
            'empty string' => [''],
            'null' => [null],
            'false' => [false],
            'an array' => [[1]],
        ];
    }

    #[DataProvider('onValues')]
    public function test_exactly_one_is_on(mixed $value): void
    {
        $this->assertTrue(Flag::on($value));
    }

    #[DataProvider('offValues')]
    public function test_anything_else_is_off(mixed $value): void
    {
        $this->assertFalse(Flag::on($value));
    }
}
