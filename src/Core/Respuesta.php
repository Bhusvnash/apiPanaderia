<?php

declare(strict_types=1);

namespace App\Core;

final class Respuesta
{
    public static function ok(mixed $data = null, int $status = 200): mixed
    {
        return self::enviar($status, [
            'ok' => true,
            'data' => $data,
        ]);
    }

    public static function creado(mixed $data = null): mixed
    {
        return self::ok($data, 201);
    }

    /**
     * @param array<string, mixed> $detalles
     */
    public static function error(int $status, string $codigo, string $mensaje, array $detalles = []): mixed
    {
        return self::enviar($status, [
            'ok' => false,
            'error' => [
                'codigo' => $codigo,
                'mensaje' => $mensaje,
                'detalles' => $detalles === [] ? new \stdClass() : $detalles,
            ],
        ], $detalles);
    }

    /**
     * @param array<string, mixed> $cuerpoJson
     * @param array<string, mixed> $detallesOriginales
     */
    private static function enviar(int $status, array $cuerpoJson, array $detallesOriginales = []): mixed
    {
        if (Env::get('APP_ENV') === 'testing') {
            if (isset($cuerpoJson['error']) && is_array($cuerpoJson['error'])) {
                $cuerpoJson['error']['detalles'] = $detallesOriginales;
            }

            return [
                'status' => $status,
                'headers' => [
                    'Content-Type' => 'application/json; charset=utf-8',
                ],
                'body' => $cuerpoJson,
            ];
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($cuerpoJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }
}
