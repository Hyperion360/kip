<?php

declare(strict_types=1);

namespace Kip;

/**
 * Declared form rules. A controller names the fields it accepts and their
 * rules; check() returns the outcome. On failure, re-render the form with
 * errors() and old() and status 422. On success, save values(): only the
 * declared fields, trimmed, empty optionals as null, int fields as int,
 * number fields as float, bool fields as true or false.
 * Undeclared input never reaches values(), so a client cannot add columns.
 *
 * Rules: required, present, int, number, bool, email, min:N, max:N, in:a,b,c.
 * min and max count characters for text and compare the value for int and
 * number fields. A bool field takes no other rule but required, which means
 * it must be true, and present, which means the key must be sent with either
 * value; present is valid on a bool field only. One error per field: the
 * first check that fails. No rule touches the database.
 */
final class Validator
{
    private const FLAGS = ['required', 'present', 'int', 'number', 'bool', 'email'];
    private const TRUE_WORDS = ['1', 'on', 'true', 'yes'];
    private const FALSE_WORDS = ['', '0', 'off', 'false', 'no'];
    private const SIZES = ['min', 'max'];

    /**
     * @param array<string, string>                  $errors
     * @param array<string, string|int|float|bool|null> $values
     * @param array<string, string>                  $old
     */
    private function __construct(
        private readonly array $errors,
        private readonly array $values,
        private readonly array $old,
    ) {}

    /**
     * @param array<array-key, mixed>      $input  usually $request->post, or $request->json() ?? []
     * @param array<string, list<string>>  $rules  field => rules
     * @param array<string, string>        $labels field => label for messages; default humanizes the name
     */
    public static function check(array $input, array $rules, array $labels = []): self
    {
        $errors = [];
        $values = [];
        $old = [];
        foreach ($rules as $key => $fieldRules) {
            $field = (string) $key; // a numeric name such as '1' arrives as an int key
            $parsed = self::parse($field, $fieldRules);
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $raw = $input[$field] ?? null;
            if (isset($parsed['bool'])) {
                if (isset($parsed['present']) && $raw === null) {
                    // an API that must say true or false, never leave it out
                    $old[$field] = '';
                    $errors[$field] = "{$label} is required.";
                    continue;
                }
                [$old[$field], $outcome] = self::checkBool($label, $raw, isset($parsed['required']));
                is_bool($outcome) ? $values[$field] = $outcome : $errors[$field] = $outcome;
                continue;
            }
            if (isset($parsed['number']) && (is_float($raw) || is_int($raw))) {
                // a JSON number: no text to trim or parse, so check the value directly
                $old[$field] = is_float($raw) ? (string) json_encode($raw) : (string) $raw;
                $error = is_float($raw) && !is_finite($raw) ? "{$label} must be a number." : self::sizeError($label, (float) $raw, $parsed, 'number');
                $error === null ? $values[$field] = (float) $raw : $errors[$field] = $error;
                continue;
            }
            // Without a bool or number rule, only text and whole numbers are real
            // input: a JSON bool or float would cast to "1", "" or "1000" and slip
            // past the rules.
            if ($raw !== null && !is_string($raw) && !is_int($raw)) {
                $old[$field] = '';
                $errors[$field] = is_array($raw)
                    ? "{$label} must be a single value."
                    : match (true) {
                        isset($parsed['int']) => "{$label} must be a whole number.",
                        isset($parsed['number']) => "{$label} must be a number.",
                        default => "{$label} must be text.",
                    };
                continue;
            }
            $text = $raw === null ? '' : trim((string) $raw);
            if (preg_match('//u', $text) !== 1) {
                $old[$field] = '';
                $errors[$field] = "{$label} must be valid text.";
                continue;
            }
            $old[$field] = $text;
            if ($text === '') {
                if (isset($parsed['required'])) {
                    $errors[$field] = "{$label} is required.";
                } else {
                    $values[$field] = null;
                }
                continue;
            }
            $error = self::firstError($label, $text, $parsed);
            if ($error !== null) {
                $errors[$field] = $error;
                continue;
            }
            $values[$field] = isset($parsed['int']) ? (int) $text : (isset($parsed['number']) ? (float) $text : $text);
        }
        return new self($errors, $values, $old);
    }

    public function passed(): bool
    {
        return $this->errors === [];
    }

    /** @return array<string, string> field => message, only for fields that failed */
    public function errors(): array
    {
        return $this->errors;
    }

    public function error(string $field): ?string
    {
        return $this->errors[$field] ?? null;
    }

    /** @return array<string, string> field => trimmed submitted text, for re-filling the form; escape it in the view */
    public function old(): array
    {
        return $this->old;
    }

    /** @return array<string, string|int|float|bool|null> only the declared fields */
    public function values(): array
    {
        if (!$this->passed()) {
            throw new \LogicException('Validator::values() called after validation failed; check passed() first and re-render the form with errors().');
        }
        return $this->values;
    }

    /**
     * @param  list<string>          $fieldRules
     * @return array<string, string> rule => parameter ('' for flags)
     */
    private static function parse(string $field, array $fieldRules): array
    {
        $parsed = [];
        foreach ($fieldRules as $rule) {
            [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);
            $ok = match (true) {
                in_array($name, self::FLAGS, true) => $param === null,
                in_array($name, self::SIZES, true) => $param !== null && preg_match('/^\d{1,18}$/D', $param) === 1,
                $name === 'in' => $param !== null && $param !== '',
                default => false,
            };
            if (!$ok) {
                throw new \InvalidArgumentException("Rule '{$rule}' on field '{$field}' is not valid; Kip\\Validator knows required, present, int, number, bool, email, min:N, max:N, and in:a,b,c.");
            }
            if (isset($parsed[$name])) {
                throw new \InvalidArgumentException("Rule '{$name}' appears twice on field '{$field}'.");
            }
            if ($name === 'in') {
                foreach (explode(',', $param) as $item) {
                    if ($item === '' || $item !== trim($item)) {
                        throw new \InvalidArgumentException("Rule '{$rule}' on field '{$field}' has an empty item or an item with leading or trailing spaces; write in:a,b,c.");
                    }
                }
            }
            $parsed[$name] = $param ?? '';
        }
        foreach (['bool' => ['int', 'number', 'email', 'min', 'max', 'in'], 'number' => ['int', 'email', 'in']] as $type => $excluded) {
            foreach ($excluded as $other) {
                if (isset($parsed[$type], $parsed[$other])) {
                    throw new \InvalidArgumentException("Field '{$field}' cannot combine '{$type}' with '{$other}'.");
                }
            }
        }
        if (isset($parsed['present']) && !isset($parsed['bool'])) {
            throw new \InvalidArgumentException("Rule 'present' on field '{$field}' needs 'bool'; on other fields 'required' already means the value must be sent.");
        }
        if (isset($parsed['min'], $parsed['max']) && (int) $parsed['min'] > (int) $parsed['max']) {
            throw new \InvalidArgumentException("Field '{$field}' has min:{$parsed['min']} greater than max:{$parsed['max']}.");
        }
        return $parsed;
    }

    /**
     * A bool field: absent, null, and empty read false (an unchecked checkbox
     * sends nothing); required means the value must be true.
     *
     * @return array{0: string, 1: bool|string} the old() text, then the value or an error
     */
    private static function checkBool(string $label, mixed $raw, bool $required): array
    {
        $word = is_bool($raw) ? ($raw ? '1' : '0') : (is_string($raw) || is_int($raw) ? strtolower(trim((string) $raw)) : null);
        $value = match (true) {
            $raw === null => false,
            $word === null => null,
            in_array($word, self::TRUE_WORDS, true) => true,
            in_array($word, self::FALSE_WORDS, true) => false,
            default => null,
        };
        if ($value === null) {
            return ['', is_array($raw) ? "{$label} must be a single value." : "{$label} must be true or false."];
        }
        if ($required && !$value) {
            return ['', "{$label} must be accepted."];
        }
        return [$value ? '1' : '', $value];
    }

    /** @param array<string, string> $rules */
    private static function firstError(string $label, string $text, array $rules): ?string
    {
        $isInt = isset($rules['int']);
        if ($isInt && filter_var($text, FILTER_VALIDATE_INT) === false) {
            return "{$label} must be a whole number.";
        }
        if (isset($rules['number'])) {
            // digits with an optional decimal part: no exponent, no comma, no bare dot
            if (preg_match('/^[+-]?\d+(\.\d+)?$/D', $text) !== 1 || !is_finite((float) $text)) {
                return "{$label} must be a number.";
            }
            return self::sizeError($label, (float) $text, $rules, 'number');
        }
        if (isset($rules['email']) && filter_var($text, FILTER_VALIDATE_EMAIL) === false) {
            return "{$label} must be an email address.";
        }
        if ($isInt) {
            return self::sizeError($label, (int) $text, $rules, 'int') ?? self::inError($label, (string) (int) $text, $rules); // "+5" matches in:5
        }
        $chars = preg_match_all('/./su', $text);
        if ($chars === false) {
            return "{$label} must be valid text."; // PCRE gave up (backtrack or JIT limit); refuse rather than count 0
        }
        return self::sizeError($label, $chars, $rules, 'text') ?? self::inError($label, $text, $rules);
    }

    /**
     * min and max: characters for text, the value for int and number fields.
     *
     * @param array<string, string> $rules
     */
    private static function sizeError(string $label, int|float $size, array $rules, string $kind): ?string
    {
        foreach (['min' => 'at least', 'max' => 'at most'] as $rule => $words) {
            if (!isset($rules[$rule])) continue;
            $limit = (int) $rules[$rule];
            if ($rule === 'min' ? $size < $limit : $size > $limit) {
                $count = $kind === 'text' ? $limit . ($limit === 1 ? ' character' : ' characters') : (string) $limit;
                return "{$label} must be {$words} {$count}.";
            }
        }
        return null;
    }

    /** @param array<string, string> $rules */
    private static function inError(string $label, string $candidate, array $rules): ?string
    {
        if (!isset($rules['in'])) return null;
        $allowed = explode(',', $rules['in']);
        return in_array($candidate, $allowed, true) ? null : "{$label} must be one of: " . implode(', ', $allowed) . '.';
    }
}
