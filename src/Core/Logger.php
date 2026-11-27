<?php

declare(strict_types=1);

namespace App\Core;

final class Logger
{
    private const CLAVES_SENSIBLES = [
        'password',
        'contrasena',
        'contraseña',
        'password_hash',
        'pass',
        'token',
        'jwt',
        'secret',
        'authorization',
        'clave',
        'api_key',
        'refresh_token',
    ];

    private static ?string $directorio = null;

    public static function establecerDirectorio(?string $directorio): void
    {
        self::$directorio = $directorio;
    }

    /**
     * @param array<string, mixed> $contexto
     */
    public static function info(string $mensaje, array $contexto = []): void
    {
        self::escribir('INFO', $mensaje, $contexto);
    }

    /**
     * @param array<string, mixed> $contexto
     */
    public static function warning(string $mensaje, array $contexto = []): void
    {
        self::escribir('WARNING', $mensaje, $contexto);
    }

    /**
     * @param array<string, mixed> $contexto
     */
    public static function error(string $mensaje, array $contexto = []): void
    {
        self::escribir('ERROR', $mensaje, $contexto);
    }

    /**
     * @param array<string, mixed> $contexto
     */
    public static function excepcion(
        \Throwable $e,
        ?string $ruta = null,
        ?int $usuarioId = null,
        array $contexto = []
    ): void {
        $datos = array_merge($contexto, [
            'ruta' => $ruta,
            'usuario_id' => $usuarioId,
            'excepcion' => get_class($e),
            'mensaje' => $e->getMessage(),
            'archivo' => $e->getFile() . ':' . $e->getLine(),
        ]);

        self::escribir('ERROR', 'Excepción no controlada', $datos);
    }

    /**
     * @param array<string, mixed> $contexto
     */
    private static function escribir(string $nivel, string $mensaje, array $contexto): void
    {
        $dir = self::obtenerDirectorio();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tz = new \DateTimeZone('America/Bogota');
        $ahora = new \DateTimeImmutable('now', $tz);
        $archivo = $dir . DIRECTORY_SEPARATOR . 'app-' . $ahora->format('Y-m-d') . '.log';

        $mensajeLimpio = self::sanitizarTexto($mensaje);
        $contextoLimpio = self::sanitizarArray($contexto);

        $linea = sprintf(
            "[%s] %s: %s %s\n",
            $ahora->format('Y-m-d H:i:s'),
            $nivel,
            $mensajeLimpio,
            json_encode($contextoLimpio, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'
        );

        @file_put_contents($archivo, $linea, FILE_APPEND | LOCK_EX);
    }

    private static function obtenerDirectorio(): string
    {
        if (self::$directorio !== null) {
            return rtrim(self::$directorio, '/\\');
        }

        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
    }

    /**
     * @param array<mixed> $datos
     * @return array<mixed>
     */
    private static function sanitizarArray(array $datos): array
    {
        $resultado = [];
        foreach ($datos as $clave => $valor) {
            if (is_string($clave) && self::esClaveSensible($clave)) {
                $resultado[$clave] = '[REDACTADO]';
                continue;
            }

            if (is_array($valor)) {
                $resultado[$clave] = self::sanitizarArray($valor);
            } elseif (is_string($valor)) {
                $resultado[$clave] = self::sanitizarTexto($valor);
            } else {
                $resultado[$clave] = $valor;
            }
        }

        return $resultado;
    }

    private static function esClaveSensible(string $clave): bool
    {
        $normalizada = mb_strtolower($clave, 'UTF-8');
        foreach (self::CLAVES_SENSIBLES as $sensible) {
            if (str_contains($normalizada, $sensible)) {
                return true;
            }
        }

        return false;
    }

    private static function sanitizarTexto(string $texto): string
    {
        $texto = preg_replace('/Bearer\s+[A-Za-z0-9\-_\.]+/i', 'Bearer [REDACTADO]', $texto) ?? $texto;

        return $texto;
    }
}
