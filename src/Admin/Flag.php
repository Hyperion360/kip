<?php // src/Admin/Flag.php

declare(strict_types=1);
namespace Kip\Admin;

/**
 * Reads a 0/1 flag column, such as users.is_admin, the one way the admin
 * panel reads it: a flag is on only when the database returned exactly 1.
 * That is the integer 1, the string '1' a driver may return in its place,
 * or true from a PostgreSQL BOOLEAN column. Anything else is off, so a
 * value no checkbox could have saved ('1x', 1.9, 'true', NULL) never
 * grants. Never cast first: (int) '1x' and (int) 1.9 are both 1. The gate,
 * the edit form's checkbox, and the browse and data pages' Yes/No chips all
 * read flags through here, so every screen shows what the gate decides.
 */
final class Flag
{
    public static function on(mixed $value): bool
    {
        return $value === 1 || $value === '1' || $value === true;
    }
}
