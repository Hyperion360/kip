<?php // src/Secret.php

declare(strict_types=1);
namespace Kip;

/**
 * A sensitive string that refuses every implicit way out. Dumps show
 * [redacted], stack traces show Object(Kip\Secret), string interpolation is
 * an Error, and JSON encoding or serialization throws. The plaintext leaves
 * only through reveal(), so every place that uses it is greppable.
 *
 * The value lives in a static WeakMap keyed by the instance, not in a
 * property: var_export(), (array) casts, and get_object_vars() ignore
 * __debugInfo(), and with no instance property they have nothing to print.
 * The entry disappears when the object does. Cloning is refused so a copy
 * never exists without its entry.
 *
 * A guard against accidents, not against code that is trying: reflection
 * can still read the static map.
 */
final class Secret implements \JsonSerializable
{
    /** @var \WeakMap<Secret, string>|null */
    private static ?\WeakMap $values = null;

    public function __construct(#[\SensitiveParameter] string $value)
    {
        self::$values ??= new \WeakMap();
        self::$values[$this] = $value;
    }

    /** The plaintext. Call it only where the value is genuinely needed: a hash check, an outgoing request header. */
    public function reveal(): string
    {
        return self::$values[$this] ?? '';
    }

    private function __clone()
    {
    }

    /** @return array{value: string} */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    public function jsonSerialize(): never
    {
        throw new \LogicException('Kip\Secret refuses JSON encoding; call reveal() where the plaintext is genuinely needed.');
    }

    /** @return array<never> */
    public function __serialize(): array
    {
        throw new \LogicException('Kip\Secret refuses serialization; store a hash or re-read the value from its source.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Kip\Secret cannot be unserialized; construct one from its source instead.');
    }
}
