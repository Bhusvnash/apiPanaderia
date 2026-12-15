<?php

declare(strict_types=1);

namespace App\Core;

final class Validador
{
    /**
     * Valida y sanea los datos de entrada según las reglas declaradas.
     * Rechaza cualquier campo no declarado en $reglas con 422 VALIDACION.
     *
     * @param array<string, mixed> $datos
     * @param array<string, string|array<string, mixed>> $reglas
     * @return array<string, mixed>
     */
    public static function validar(array $datos, array $reglas): array
    {
        $errores = [];
        $saneados = [];

        foreach ($datos as $campo => $_valor) {
            if (!array_key_exists($campo, $reglas)) {
                $errores[(string) $campo] = 'Campo no permitido.';
            }
        }

        foreach ($reglas as $campo => $definicion) {
            $regla = is_string($definicion) ? self::parsearReglaString($definicion) : $definicion;
            $existe = array_key_exists($campo, $datos);

            if (!$existe) {
                if (!empty($regla['requerido'])) {
                    $errores[$campo] = 'Este campo es obligatorio.';
                }
                continue;
            }

            $valor = $datos[$campo];

            if ($valor === null) {
                if (!empty($regla['nullable'])) {
                    $saneados[$campo] = null;
                } else {
                    $errores[$campo] = 'No puede ser nulo.';
                }
                continue;
            }

            $tipo = $regla['tipo'] ?? 'string';
            $resultado = self::validarCampo($valor, $tipo, $regla);

            if ($resultado['error'] !== null) {
                $errores[$campo] = $resultado['error'];
            } else {
                $saneados[$campo] = $resultado['valor'];
            }
        }

        if ($errores !== []) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', $errores);
        }

        return $saneados;
    }

    /**
     * Valida que una cadena tenga formato exacto AAAA-MM-DD y exista en el calendario.
     */
    public static function esFechaValida(string $fecha): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1) {
            return false;
        }

        $dt = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $fecha,
            new \DateTimeZone('America/Bogota')
        );

        return $dt !== false && $dt->format('Y-m-d') === $fecha;
    }

    /**
     * @param array<string, mixed> $regla
     * @return array{error: ?string, valor: mixed}
     */
    private static function validarCampo(mixed $valor, string $tipo, array $regla): array
    {
        return match ($tipo) {
            'int', 'entero' => self::validarEntero($valor, $regla),
            'bool', 'booleano' => self::validarBooleano($valor),
            'string', 'texto' => self::validarString($valor, $regla),
            'decimal', 'dinero', 'cantidad' => self::validarDecimal($valor, $tipo, $regla),
            'enum' => self::validarEnum($valor, $regla),
            'array', 'lista' => self::validarArray($valor, $regla),
            default => ['error' => "Tipo de validación no soportado: {$tipo}.", 'valor' => null],
        };
    }

    /**
     * @param array<string, mixed> $regla
     * @return array{error: ?string, valor: mixed}
     */
    private static function validarEntero(mixed $valor, array $regla): array
    {
        if (!is_int($valor)) {
            return ['error' => 'Debe ser un número entero.', 'valor' => null];
        }

        if (isset($regla['min']) && $valor < (int) $regla['min']) {
            return ['error' => 'Debe ser mayor o igual a ' . $regla['min'] . '.', 'valor' => null];
        }

        if (isset($regla['max']) && $valor > (int) $regla['max']) {
            return ['error' => 'Debe ser menor o igual a ' . $regla['max'] . '.', 'valor' => null];
        }

        return ['error' => null, 'valor' => $valor];
    }

    /**
     * @return array{error: ?string, valor: mixed}
     */
    private static function validarBooleano(mixed $valor): array
    {
        if (!is_bool($valor)) {
            return ['error' => 'Debe ser booleano (true o false).', 'valor' => null];
        }

        return ['error' => null, 'valor' => $valor];
    }

    /**
     * @param array<string, mixed> $regla
     * @return array{error: ?string, valor: mixed}
     */
    private static function validarString(mixed $valor, array $regla): array
    {
        if (!is_string($valor)) {
            return ['error' => 'Debe ser una cadena de texto.', 'valor' => null];
        }

        $limpio = empty($regla['sin_trim']) ? trim($valor) : $valor;
        $longitud = mb_strlen($limpio, 'UTF-8');

        if (!empty($regla['requerido']) && $limpio === '') {
            return ['error' => 'No puede estar vacío.', 'valor' => null];
        }

        if (isset($regla['min']) && $longitud < (int) $regla['min']) {
            return ['error' => 'Debe tener al menos ' . $regla['min'] . ' caracteres.', 'valor' => null];
        }

        if (isset($regla['max']) && $longitud > (int) $regla['max']) {
            return ['error' => 'No puede superar ' . $regla['max'] . ' caracteres.', 'valor' => null];
        }

        if (!empty($regla['sin_espacios']) && preg_match('/\s/u', $limpio) === 1) {
            return ['error' => 'No puede contener espacios.', 'valor' => null];
        }

        if (isset($regla['regex']) && is_string($regla['regex'])) {
            if (preg_match($regla['regex'], $limpio) !== 1) {
                return ['error' => 'Formato inválido.', 'valor' => null];
            }
        }

        if (isset($regla['valores']) && is_array($regla['valores'])) {
            if (!in_array($limpio, $regla['valores'], true)) {
                return [
                    'error' => 'Valor inválido. Permitidos: ' . implode(', ', $regla['valores']) . '.',
                    'valor' => null,
                ];
            }
        }

        return ['error' => null, 'valor' => $limpio];
    }

    /**
     * @param array<string, mixed> $regla
     * @return array{error: ?string, valor: mixed}
     */
    private static function validarDecimal(mixed $valor, string $tipo, array $regla): array
    {
        if (is_bool($valor) || (!is_int($valor) && !is_float($valor) && !is_string($valor))) {
            return ['error' => 'Debe ser un valor numérico válido.', 'valor' => null];
        }

        $maxDec = isset($regla['decimales'])
            ? (int) $regla['decimales']
            : ($tipo === 'cantidad' ? 3 : 2);

        try {
            $normalizado = ($tipo === 'cantidad' || $maxDec !== 2)
                ? Dinero::cantidad($valor, $maxDec)
                : Dinero::normalizar($valor);
        } catch (HttpError | \InvalidArgumentException $e) {
            return ['error' => $e->getMessage(), 'valor' => null];
        }

        if (isset($regla['min']) && Dinero::comparar($normalizado, $regla['min'], $maxDec) < 0) {
            return ['error' => 'Debe ser mayor o igual a ' . $regla['min'] . '.', 'valor' => null];
        }

        if (!empty($regla['mayor_que_cero']) && Dinero::comparar($normalizado, '0', $maxDec) <= 0) {
            return ['error' => 'Debe ser mayor que cero.', 'valor' => null];
        }

        if (isset($regla['max']) && Dinero::comparar($normalizado, $regla['max'], $maxDec) > 0) {
            return ['error' => 'Debe ser menor o igual a ' . $regla['max'] . '.', 'valor' => null];
        }

        return ['error' => null, 'valor' => $normalizado];
    }

    /**
     * @param array<string, mixed> $regla
     * @return array{error: ?string, valor: mixed}
     */
    private static function validarEnum(mixed $valor, array $regla): array
    {
        $permitidos = $regla['valores'] ?? [];
        if (!is_array($permitidos) || !in_array($valor, $permitidos, true)) {
            return [
                'error' => 'Valor inválido. Permitidos: ' . implode(', ', array_map('strval', $permitidos)) . '.',
                'valor' => null,
            ];
        }

        return ['error' => null, 'valor' => $valor];
    }

    /**
     * @param array<string, mixed> $regla
     * @return array{error: ?string, valor: mixed}
     */
    private static function validarArray(mixed $valor, array $regla): array
    {
        if (!is_array($valor)) {
            return ['error' => 'Debe ser un arreglo.', 'valor' => null];
        }

        $total = count($valor);
        if (isset($regla['min']) && $total < (int) $regla['min']) {
            return ['error' => 'Debe contener al menos ' . $regla['min'] . ' elemento(s).', 'valor' => null];
        }

        if (isset($regla['max']) && $total > (int) $regla['max']) {
            return ['error' => 'No puede contener más de ' . $regla['max'] . ' elemento(s).', 'valor' => null];
        }

        return ['error' => null, 'valor' => $valor];
    }

    /**
     * @return array<string, mixed>
     */
    private static function parsearReglaString(string $definicion): array
    {
        $partes = explode('|', $definicion);
        $regla = [];

        foreach ($partes as $parte) {
            $parte = trim($parte);
            if ($parte === '') {
                continue;
            }

            if (str_contains($parte, ':')) {
                [$clave, $valor] = explode(':', $parte, 2);
                if ($clave === 'enum') {
                    $regla['tipo'] = 'enum';
                    $regla['valores'] = explode(',', $valor);
                } elseif (in_array($clave, ['min', 'max', 'decimales'], true)) {
                    $regla[$clave] = is_numeric($valor) ? $valor + 0 : $valor;
                } else {
                    $regla[$clave] = $valor;
                }
                continue;
            }

            if (in_array($parte, ['requerido', 'nullable', 'sin_espacios', 'sin_trim', 'mayor_que_cero'], true)) {
                $regla[$parte] = true;
            } elseif (in_array($parte, ['int', 'entero', 'bool', 'booleano', 'string', 'texto', 'decimal', 'dinero', 'cantidad', 'array', 'lista'], true)) {
                $regla['tipo'] = $parte;
            }
        }

        return $regla;
    }
}
