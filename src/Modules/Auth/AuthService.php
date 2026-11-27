<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Contenedor;
use App\Core\HttpError;
use App\Core\Jwt;
use App\Core\Validador;

final class AuthService
{
    /**
     * @param array<string, mixed> $entrada
     * @return array{
     *     token: string,
     *     tipo: string,
     *     expira_en: string,
     *     usuario: array{id: int, nombre_usuario: string, rol: string}
     * }
     */
    public function login(array $entrada): array
    {
        $datos = Validador::validar($entrada, [
            'nombre_usuario' => 'requerido|string|min:1|max:50',
            'password' => 'requerido|string|sin_trim|min:1|max:255',
        ]);

        /** @var AuthRepository $repo */
        $repo = Contenedor::get(AuthRepository::class);
        $usuario = $repo->buscarPorNombreUsuario($datos['nombre_usuario']);

        // RN-01 / RNF-14: usuario inexistente, inactivo o contraseña errónea devuelven exactamente el mismo error.
        if (
            $usuario === null
            || (int) $usuario['activo'] !== 1
            || !password_verify($datos['password'], (string) $usuario['password_hash'])
        ) {
            throw new HttpError(401, 'CREDENCIALES_INVALIDAS', 'Credenciales inválidas.');
        }

        $id = (int) $usuario['id'];
        $rol = (string) $usuario['rol'];
        $emitido = Jwt::emitir($id, $rol);

        return [
            'token' => $emitido['token'],
            'tipo' => 'Bearer',
            'expira_en' => $emitido['expira_en'],
            'usuario' => [
                'id' => $id,
                'nombre_usuario' => (string) $usuario['nombre_usuario'],
                'rol' => $rol,
            ],
        ];
    }
}
