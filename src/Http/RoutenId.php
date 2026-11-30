<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Http;

/**
 * Wandelt die ID aus einer Route in `int`. Eine ID, die nicht in `int` passt, gibt es nicht: 404.
 * Die Prüfung steht nicht an der Route, weil ein Host mit `Route::fallback` dort 405 statt 404 liefert (#2534).
 */
final class RoutenId
{
    public static function alsInt(string $id): int
    {
        // FILTER_VALIDATE_INT lehnt führende Nullen ab, die Routen erlauben sie
        $ohneNullen = ltrim($id, '0');
        $wert = filter_var($ohneNullen === '' ? '0' : $ohneNullen, FILTER_VALIDATE_INT);
        abort_if($wert === false, 404);

        return $wert;
    }
}
