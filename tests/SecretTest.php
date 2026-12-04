<?php // tests/SecretTest.php
namespace Kip\Tests;

use Kip\Secret;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretTest extends TestCase
{
    private const PLAIN = 'hunter2-correct-horse';

    public function test_reveal_returns_the_plaintext(): void
    {
        $this->assertSame(self::PLAIN, (new Secret(self::PLAIN))->reveal());
    }

    /** @return array<string, array{0: \Closure(Secret): string}> */
    public static function dumpers(): array
    {
        return [
            'var_dump' => [static function (Secret $s): string { ob_start(); var_dump($s); return (string) ob_get_clean(); }],
            'print_r' => [static fn (Secret $s): string => print_r($s, true)],
            'var_export' => [static fn (Secret $s): string => var_export($s, true)],
            'array cast' => [static fn (Secret $s): string => print_r((array) $s, true)],
            'get_object_vars' => [static fn (Secret $s): string => print_r(get_object_vars($s), true)],
        ];
    }

    #[DataProvider('dumpers')]
    public function test_dumps_never_show_the_plaintext(\Closure $dump): void
    {
        $out = $dump(new Secret(self::PLAIN));
        $this->assertStringNotContainsString(self::PLAIN, $out);
    }

    public function test_print_r_says_redacted(): void
    {
        $this->assertStringContainsString('[redacted]', print_r(new Secret(self::PLAIN), true));
    }

    public function test_stack_trace_shows_only_the_class(): void
    {
        $thrower = static function (Secret $s): never { throw new \RuntimeException('boom'); };
        try {
            $thrower(new Secret(self::PLAIN));
        } catch (\RuntimeException $e) {
            $trace = $e->getTraceAsString();
            $this->assertStringNotContainsString(self::PLAIN, $trace);
            return;
        }
        $this->fail('expected the closure to throw');
    }

    public function test_string_conversion_is_an_error(): void
    {
        $this->expectException(\Error::class);
        $s = new Secret(self::PLAIN);
        $unused = "value: {$s}";
    }

    public function test_json_encoding_throws(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('reveal()');
        json_encode(['password' => new Secret(self::PLAIN)]);
    }

    public function test_serialization_throws(): void
    {
        $this->expectException(\LogicException::class);
        serialize(new Secret(self::PLAIN));
    }

    public function test_unserialize_cannot_forge_one(): void
    {
        $this->expectException(\LogicException::class);
        unserialize('O:10:"Kip\Secret":0:{}');
    }

    public function test_clone_is_refused(): void
    {
        $this->expectException(\Error::class);
        $s = new Secret(self::PLAIN);
        $unused = clone $s;
    }

    public function test_each_instance_keeps_its_own_value(): void
    {
        $a = new Secret('a');
        $b = new Secret('b');
        $this->assertSame(['a', 'b'], [$a->reveal(), $b->reveal()]);
    }

    public function test_empty_string_is_allowed(): void
    {
        $this->assertSame('', (new Secret(''))->reveal());
    }
}
