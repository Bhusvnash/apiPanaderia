<?php

declare(strict_types=1);

namespace App\Modules\Usuarios;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\HttpError;
use App\Core\Paginacion;
use App\Core\Request;
use App\Core\Validador;

final class UsuariosService
{
    private const ROLES = ['administrador', 'empleado', 'panadero'];

    /**
     * @return array{items: array<int, array{id: int, nombre_usuario: string, rol: string, activo: bool}>, pagina: int, por_pagina: int, total: int}
     */
    public function listar(Request $request): array
    {
        $filtros = $this->filtros($request);
        $paginacion = Paginacion::desde($request);

        /** @var UsuariosRepository $repositorio */
        $repositorio = Contenedor::get(UsuariosRepository::class);
        $resultado = $repositorio->listar(
            $filtros['rol'],
            $filtros['activo'],
            $paginacion['por_pagina'],
            $paginacion['offset']
        );

        $items = [];
        foreach ($resultado['items'] as $fila) {
            $items[] = $this->presentar($fila);
        }

        return Paginacion::envolver($items, $resultado['total'], $paginacion);
    }

    /**
     * @param array<string, mixed> $entrada
     * @return array{id: int, nombre_usuario: string, rol: string, activo: bool}
     */
    public function crear(array $entrada): array
    {
        $datos = Validador::validar($entrada, [
            'nombre_usuario' => 'requerido|string|min:3|max:50|sin_espacios',
            'password' => 'requerido|string|sin_trim|min:8|max:255',
            'rol' => 'requerido|enum:administrador,empleado,panadero',
        ]);

        /** @var UsuariosRepository $repositorio */
        $repositorio = Contenedor::get(UsuariosRepository::class);

        return Db::transaccion(function () use ($repositorio, $datos): array {
            if ($repositorio->existeNombre($datos['nombre_usuario'])) {
                throw new HttpError(409, 'USUARIO_DUPLICADO', 'El nombre de usuario ya existe.');
            }

            $hash = $this->hashContrasena($datos['password']);

            try {
                $id = $repositorio->insertar($datos['nombre_usuario'], $hash, $datos['rol']);
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new HttpError(409, 'USUARIO_DUPLICADO', 'El nombre de usuario ya existe.');
                }
                throw $e;
            }

            $creado = $repositorio->buscarPorId($id);
            if ($creado === null) {
                throw new HttpError(500, 'ERROR_INTERNO', 'Error interno del servidor.');
            }

            return $this->presentar($creado);
        });
    }

    /**
     * @param array<string, mixed> $entrada
     * @return array{id: int, nombre_usuario: string, rol: string, activo: bool}
     */
    public function actualizar(int $id, array $entrada): array
    {
        $datos = Validador::validar($entrada, [
            'rol' => 'enum:administrador,empleado,panadero',
            'activo' => 'bool',
            'password' => 'string|sin_trim|min:8|max:255',
        ]);

        /** @var UsuariosRepository $repositorio */
        $repositorio = Contenedor::get(UsuariosRepository::class);

        return Db::transaccion(function () use ($repositorio, $id, $datos): array {
            $repositorio->bloquearAdministradoresActivos();

            $actual = $repositorio->buscarPorId($id);
            if ($actual === null) {
                throw new HttpError(404, 'NO_ENCONTRADO', 'El usuario no existe.');
            }

            $rolNuevo = array_key_exists('rol', $datos) ? (string) $datos['rol'] : $actual['rol'];
            $activoNuevo = array_key_exists('activo', $datos)
                ? ($datos['activo'] === true ? 1 : 0)
                : $actual['activo'];

            $eraAdministradorActivo = $actual['rol'] === 'administrador' && $actual['activo'] === 1;
            $sigueAdministradorActivo = $rolNuevo === 'administrador' && $activoNuevo === 1;

            if ($eraAdministradorActivo && !$sigueAdministradorActivo) {
                if ($repositorio->contarAdministradoresActivosExcepto($id) === 0) {
                    throw new HttpError(
                        409,
                        'ULTIMO_ADMINISTRADOR',
                        'Debe quedar al menos un administrador activo.'
                    );
                }
            }

            $hash = array_key_exists('password', $datos)
                ? $this->hashContrasena((string) $datos['password'])
                : null;

            $repositorio->actualizar(
                $id,
                array_key_exists('rol', $datos) ? $rolNuevo : null,
                array_key_exists('activo', $datos) ? $activoNuevo : null,
                $hash
            );

            $actualizado = $repositorio->buscarPorId($id);
            if ($actualizado === null) {
                throw new HttpError(500, 'ERROR_INTERNO', 'Error interno del servidor.');
            }

            return $this->presentar($actualizado);
        });
    }

    /**
     * @return array{rol: ?string, activo: ?int}
     */
    private function filtros(Request $request): array
    {
        $errores = [];
        $rol = null;
        $activo = null;

        $rolRecibido = $request->query('rol');
        if ($rolRecibido !== null && $rolRecibido !== '') {
            if (!is_string($rolRecibido) || !in_array($rolRecibido, self::ROLES, true)) {
                $errores['rol'] = 'Valor inválido. Permitidos: administrador, empleado, panadero.';
            } else {
                $rol = $rolRecibido;
            }
        }

        $activoRecibido = $request->query('activo');
        if ($activoRecibido !== null && $activoRecibido !== '') {
            if ($activoRecibido === 1 || $activoRecibido === '1' || $activoRecibido === true) {
                $activo = 1;
            } elseif ($activoRecibido === 0 || $activoRecibido === '0' || $activoRecibido === false) {
                $activo = 0;
            } else {
                $errores['activo'] = 'Debe ser 0 o 1.';
            }
        }

        if ($errores !== []) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', $errores);
        }

        return ['rol' => $rol, 'activo' => $activo];
    }

    private function hashContrasena(string $password): string
    {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        if ($hash === false) {
            throw new HttpError(500, 'ERROR_INTERNO', 'Error interno del servidor.');
        }

        return $hash;
    }

    /**
     * @param array{id: int, nombre_usuario: string, rol: string, activo: int} $fila
     * @return array{id: int, nombre_usuario: string, rol: string, activo: bool}
     */
    private function presentar(array $fila): array
    {
        return [
            'id' => $fila['id'],
            'nombre_usuario' => $fila['nombre_usuario'],
            'rol' => $fila['rol'],
            'activo' => $fila['activo'] === 1,
        ];
    }
}
