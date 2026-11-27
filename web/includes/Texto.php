<?php
declare(strict_types=1);

final class Texto
{
    public static function longitud(string $valor): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($valor, 'UTF-8');
        }
        if (function_exists('iconv_strlen')) {
            $longitud = iconv_strlen($valor, 'UTF-8');
            if ($longitud !== false) {
                return $longitud;
            }
        }
        $longitud = preg_match_all('/./us', $valor, $coincidencias);
        return $longitud === false ? strlen($valor) : $longitud;
    }
}
