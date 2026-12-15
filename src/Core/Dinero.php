<?php

declare(strict_types=1);

namespace App\Core;

final class Dinero
{
    private const MAX_DIGITOS_ENTEROS = 12;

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
        $centA = self::aEnteroEscalado(self::normalizar($a), 2);
        $centB = self::aEnteroEscalado(self::normalizar($b), 2);

        return self::desdeCentavos($centA + $centB);
    }

    public static function restar(int|string|float $a, int|string|float $b): string
    {
        $centA = self::aEnteroEscalado(self::normalizar($a), 2);
        $centB = self::aEnteroEscalado(self::normalizar($b), 2);

        return self::desdeCentavos($centA - $centB);
    }

    public static function multiplicar(string $cantidad, string $precio): string
    {
        $cant = self::cantidad($cantidad, 3);
        $prec = self::normalizar($precio);

        $milesimas = self::aEnteroEscalado($cant, 3);
        $centavos = self::aEnteroEscalado($prec, 2);

        $neg = ($milesimas < 0) !== ($centavos < 0);
        $absM = abs($milesimas);
        $absC = abs($centavos);

        if ($absM > 0 && $absC > intdiv(PHP_INT_MAX - 50000, $absM)) {
            if (function_exists('bcmul')) {
                $producto = bcmul($cant, $prec, 6);
                $redondeado = self::comparar($producto, '0', 6) >= 0
                    ? bcadd($producto, '0.5', 0)
                    : bcsub($producto, '0.5', 0);

                return bcadd($redondeado, '0', 2);
            }
            throw new HttpError(422, 'VALIDACION', 'El importe excede el límite permitido.');
        }

        $absProd = $absM * $absC;
        $pesos = intdiv($absProd + 50000, 100000);

        return ($neg && $pesos > 0 ? '-' : '') . $pesos . '.00';
    }

    public static function comparar(int|string|float $a, int|string|float $b, int $escala = 2): int
    {
        $normA = self::normalizarConEscala($a, $escala, 'Valor numérico inválido.');
        $normB = self::normalizarConEscala($b, $escala, 'Valor numérico inválido.');

        $negA = str_starts_with($normA, '-');
        $negB = str_starts_with($normB, '-');

        if ($negA !== $negB) {
            return $negA ? -1 : 1;
        }

        $sinSignoA = $negA ? substr($normA, 1) : $normA;
        $sinSignoB = $negB ? substr($normB, 1) : $normB;

        [$entA, $decA] = array_pad(explode('.', $sinSignoA, 2), 2, '');
        [$entB, $decB] = array_pad(explode('.', $sinSignoB, 2), 2, '');

        $cmp = strlen($entA) <=> strlen($entB);
        if ($cmp === 0) {
            $cmp = strcmp($entA, $entB);
            if ($cmp === 0) {
                $cmp = strcmp($decA, $decB);
            }
        }

        return $negA ? -$cmp : $cmp;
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

        if ($texto === '' || preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $texto, $coincidencias) !== 1) {
            throw new HttpError(422, 'VALIDACION', $mensajeError);
        }

        $neg = $coincidencias[1];
        $ent = ltrim($coincidencias[2], '0');
        if ($ent === '') {
            $ent = '0';
        }
        $dec = $coincidencias[3] ?? '';

        if (strlen($ent) > self::MAX_DIGITOS_ENTEROS || strlen($dec) > $maxDec) {
            throw new HttpError(422, 'VALIDACION', $mensajeError);
        }

        $decPadded = $maxDec > 0 ? str_pad($dec, $maxDec, '0', STR_PAD_RIGHT) : '';
        $esCero = $ent === '0' && ($decPadded === '' || trim($decPadded, '0') === '');
        $signo = ($neg === '-' && !$esCero) ? '-' : '';

        return $maxDec > 0 ? "{$signo}{$ent}.{$decPadded}" : "{$signo}{$ent}";
    }

    private static function aEnteroEscalado(string $normalizado, int $escala): int
    {
        $neg = str_starts_with($normalizado, '-');
        $sinSigno = $neg ? substr($normalizado, 1) : $normalizado;
        [$ent, $dec] = array_pad(explode('.', $sinSigno, 2), 2, '');
        $decPadded = $escala > 0 ? str_pad($dec, $escala, '0', STR_PAD_RIGHT) : '';
        $valor = (int) ($ent . $decPadded);

        return $neg ? -$valor : $valor;
    }

    private static function desdeCentavos(int $centavos): string
    {
        $neg = $centavos < 0;
        $abs = abs($centavos);
        $ent = intdiv($abs, 100);
        $dec = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);

        return ($neg && $abs > 0 ? '-' : '') . $ent . '.' . $dec;
    }
}
