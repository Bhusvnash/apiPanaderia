<?php

declare(strict_types=1);

namespace App\Modules\Usuarios;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class UsuariosController
{
    public function index(Request $request): mixed
    {
        /** @var UsuariosService $servicio */
        $servicio = Contenedor::get(UsuariosService::class);

        return Respuesta::ok($servicio->listar($request));
    }

    public function store(Request $request): mixed
    {
        /** @var UsuariosService $servicio */
        $servicio = Contenedor::get(UsuariosService::class);

        return Respuesta::creado($servicio->crear($request->json()));
    }

    public function update(Request $request): mixed
    {
        /** @var UsuariosService $servicio */
        $servicio = Contenedor::get(UsuariosService::class);

        return Respuesta::ok($servicio->actualizar((int) $request->param('id'), $request->json()));
    }
}
