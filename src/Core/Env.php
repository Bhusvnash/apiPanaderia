<?php

declare(strict_types=1);

namespace App\Core;

final class Env
{
    /** @var array<int, string> */
    private static array $clavesCargadas = [];

    public static function cargar(string $ruta): void
    {
        if (!is_file($ruta)) {
            return;
        }

        $lineas = @file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lineas === false) {
            return;
        }

        foreach ($lineas as $linea) {
            $linea = trim($linea);
            if ($linea === '' || str_starts_with($linea, '#')) {
                continue;
            }

            $pos = strpos($linea, '=');
            if ($pos === false) {
                continue;
            }

            $clave = trim(substr($linea, 0, $pos));
            if ($clave === '') {
                continue;
            }

            $valor = trim(substr($linea, $pos + 1));
            $valor = self::quitarComillas($valor);

            if (array_key_exists($clave, $_ENV) || array_key_exists($clave, $_SERVER) || getenv($clave) !== false) {
                continue;
            }

            $_ENV[$clave] = $valor;
            putenv($clave . '=' . $valor);
            self::$clavesCargadas[] = $clave;
        }
    }

    public static function get(string $clave, mixed $defecto = null): mixed
    {
        if (array_key_exists($clave, $_ENV)) {
            return $_ENV[$clave];
        }

        if (array_key_exists($clave, $_SERVER)) {
            return $_SERVER[$clave];
        }

        $valor = getenv($clave);
        if ($valor !== false) {
            return $valor;
        }

        return $defecto;
    }

    public static function requerir(string $clave): string
    {
        $valor = self::get($clave);
        if (!is_string($valor) || trim($valor) === '') {
            throw new \RuntimeException("Variable de entorno requerida no definida: {$clave}");
        }

        return $valor;
    }

    public static function limpiar(): void
    {
        foreach (self::$clavesCargadas as $clave) {
            unset($_ENV[$clave]);
            putenv($clave);
        }

        self::$clavesCargadas = [];
    }

    private static function quitarComillas(string $valor): string
    {
        $len = strlen($valor);
        if ($len >= 2) {
            $primero = $valor[0];
            $ultimo = $valor[$len - 1];
            if (($primero === '"' && $ultimo === '"') || ($primero === "'" && $ultimo === "'")) {
                return substr($valor, 1, -1);
            }
        }

        return $valor;
    }
}
