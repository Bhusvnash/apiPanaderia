<?php

declare(strict_types=1);

namespace Tests\Soporte;

use App\Core\Request;
use App\Core\Router;

final class Api
{
    /**
     * Ejecuta una petición HTTP en proceso a través del Router.
     *
     * @param array<string, mixed> $cuerpo
     * @param array<string, mixed> $query
     * @param array<string, string> $cabeceras
     * @return array{status: int, headers: array<string, string>, body: array<string, mixed>}
     */
    public static function llamar(
        string $metodo,
        string $ruta,
        array $cuerpo = [],
        ?string $token = null,
        array $query = [],
        array $cabeceras = []
    ): array {
        if ($token !== null) {
            $cabeceras['Authorization'] = 'Bearer ' . $token;
        }

        $cuerpoCrudo = $cuerpo === []
            ? ''
            : json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $rutaNormalizada = '/' . ltrim($ruta, '/');
        if ($rutaNormalizada !== '/api' && !str_starts_with($rutaNormalizada, '/api/')) {
            $rutaNormalizada = '/api' . $rutaNormalizada;
        }

        $request = new Request($metodo, $rutaNormalizada, $query, $cabeceras, $cuerpoCrudo);
        $router = new Router();
        $router->cargarModulos();

        /** @var array{status: int, headers: array<string, string>, body: array<string, mixed>} */
        return $router->despachar($request);
    }

    public static function tokenPara(string $rol = 'admin'): string
    {
        $credenciales = match (strtolower($rol)) {
            'admin', 'administrador' => ['nombre_usuario' => 'admin', 'password' => 'Admin2026*'],
            'empleado' => ['nombre_usuario' => 'empleado', 'password' => 'Empleado2026*'],
            'panadero' => ['nombre_usuario' => 'panadero', 'password' => 'Panadero2026*'],
            default => throw new \InvalidArgumentException("Rol de prueba desconocido: {$rol}"),
        };

        $res = self::llamar('POST', '/auth/login', $credenciales);
        if (($res['status'] ?? 0) !== 200 || empty($res['body']['data']['token'])) {
            throw new \RuntimeException('No se pudo obtener token para el rol: ' . $rol);
        }

        return (string) $res['body']['data']['token'];
    }
}
