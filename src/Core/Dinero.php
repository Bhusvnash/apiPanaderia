<?php

declare(strict_types=1);

namespace App\Core;

final class Dinero
{
    public static function normalizar(int|string|float $valor): string
    {
        return self::normalizarConEscala($valor, 2, 'Valor monetario inválido.');
    }

    public static function cantidad(int|string|float $valor, int $maxDec = 3): string
    {
        return self::normalizarConEscala($valor, $maxDec, 'Cantidad decimal inválida.');
    }

    public static function sumar(int|string|float $a, int|string|float $b): string
    {
        return bcadd(self::normalizar($a), self::normalizar($b), 2);
    }

    public static function restar(int|string|float $a, int|string|float $b): string
    {
        return bcsub(self::normalizar($a), self::normalizar($b), 2);
    }

    public static function multiplicar(string $cantidad, string $precio): string
    {
        $cant = self::cantidad($cantidad, 3);
        $prec = self::normalizar($precio);
        $producto = bcmul($cant, $prec, 6);

        $redondeado = bccomp($producto, '0', 6) >= 0
            ? bcadd($producto, '0.5', 0)
            : bcsub($producto, '0.5', 0);

        return bcadd($redondeado, '0', 2);
    }

    public static function comparar(int|string|float $a, int|string|float $b): int
    {
        return bccomp(self::normalizar($a), self::normalizar($b), 2);
    }

    private static function normalizarConEscala(int|string|float $valor, int $maxDec, string $mensajeError): string
    {
        if (is_int($valor)) {
            $texto = (string) $valor;
        } elseif (is_float($valor)) {
            if (!is_finite($valor)) {
                throw new HttpError(422, 'VALIDACION', $mensajeError);
            }
            $texto = rtrim(rtrim(sprintf('%.10F', $valor), '0'), '.');
            if ($texto === '-0') {
                $texto = '0';
            }
        } else {
            $texto = trim($valor);
        }

        if ($texto === '' || preg_match('/^-?\d+(?:\.(\d+))?$/', $texto, $coincidencias) !== 1) {
            throw new HttpError(422, 'VALIDACION', $mensajeError);
        }

        $decimales = $coincidencias[1] ?? '';
        if (strlen($decimales) > $maxDec) {
            throw new HttpError(422, 'VALIDACION', $mensajeError);
        }

        return bcadd($texto, '0', $maxDec);
    }
}
