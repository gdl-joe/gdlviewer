<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Picture references (UI_PICT, UI_PAGE, PICTURE, PICTURE2 …): an index addresses a picture embedded
 * in the library part that runs the script — inside a macro that is the macro, not the main object.
 * Such references become "@<macro>/<index>" (resolved by ObjectStore::image).
 */
final class PictureRef
{
    public static function qualify(mixed $ref, string $script): mixed
    {
        $index = is_float($ref) || is_int($ref) ? (string) (int) $ref : (is_string($ref) && ctype_digit($ref) ? $ref : null);
        if ($index !== null && preg_match('/^Makro (.+): [a-z0-9]+$/', $script, $m) === 1) {
            return '@' . $m[1] . '/' . $index;
        }

        return $ref;
    }
}
