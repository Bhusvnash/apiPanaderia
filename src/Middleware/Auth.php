<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Contenedor;
use App\Core\HttpError;
use App\Core\Jwt;
use App\Core\Request;
use App\Modules\Auth\AuthRepository;

final class Auth
{
    /**
     * Valida el Bearer token, consulta el usuario vigente en base de datos (RN-03)
     * y lo asigna en Request::usuario().
     *
     * @return array{id: int, nombre_usuario: string, rol: string}
     */
    public static function requerirToken(Request $request): array
    {
        $cabecera = $request->cabecera('Authorization');
        if ($cabecera === null || preg_match('/^Bearer\s+(\S+)$/i', trim($cabecera), $coincidencia) !== 1) {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token de autenticación requerido.');
        }

        $claims = Jwt::verificar($coincidencia[1]);
        $usuarioId = (int) $claims['sub'];

        /** @var AuthRepository $repo */
        $repo = Contenedor::get(AuthRepository::class);
        $usuario = $repo->buscarPorId($usuarioId);

        if ($usuario === null || (int) $usuario['activo'] !== 1) {
            throw new HttpError(401, 'USUARIO_INACTIVO', 'Usuario inactivo o inexistente.');
        }

        $identidad = [
            'id' => (int) $usuario['id'],
            'nombre_usuario' => (string) $usuario['nombre_usuario'],
            'rol' => (string) $usuario['rol'],
        ];

        $request->establecerUsuario($identidad);

        return $identidad;
    }

    /**
     * Valida token y verifica que el rol leído de la base esté permitido (RN-04).
     *
     * @param array<int, string> $roles
     * @return array{id: int, nombre_usuario: string, rol: string}
     */
    public static function requerirRol(Request $request, array $roles): array
    {
        $usuario = self::requerirToken($request);

        if (!in_array($usuario['rol'], $roles, true)) {
            throw new HttpError(403, 'SIN_PERMISO', 'No tiene permiso para realizar esta acción.');
        }

        return $usuario;
    }
}
