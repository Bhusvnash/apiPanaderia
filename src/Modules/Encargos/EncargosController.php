<?php

declare(strict_types=1);

namespace App\Modules\Encargos;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class EncargosController
{
    /** POST /encargos */
    public function registrar(Request $request): mixed
    {
        /** @var EncargosService $servicio */
        $servicio = Contenedor::get(EncargosService::class);
        $usuario  = $request->usuario();
        $encargo  = $servicio->registrar($request->json(), (int) $usuario['id']);

        return Respuesta::creado($encargo);
    }

    /** GET /encargos */
    public function listar(Request $request): mixed
    {
        /** @var EncargosService $servicio */
        $servicio = Contenedor::get(EncargosService::class);

        return Respuesta::ok($servicio->listar($request));
    }

    /** GET /encargos/{id} */
    public function obtener(Request $request): mixed
    {
        /** @var EncargosService $servicio */
        $servicio = Contenedor::get(EncargosService::class);
        $id       = (int) $request->param('id');

        return Respuesta::ok($servicio->obtener($id));
    }

    /** PATCH /encargos/{id}/estado */
    public function cambiarEstado(Request $request): mixed
    {
        /** @var EncargosService $servicio */
        $servicio = Contenedor::get(EncargosService::class);
        $usuario  = $request->usuario();
        $id       = (int) $request->param('id');
        $encargo  = $servicio->cambiarEstado($id, $request->json(), (string) $usuario['rol']);

        return Respuesta::ok($encargo);
    }

    /** POST /encargos/{id}/reclamar */
    public function reclamar(Request $request): mixed
    {
        /** @var EncargosService $servicio */
        $servicio = Contenedor::get(EncargosService::class);
        $usuario  = $request->usuario();
        $id       = (int) $request->param('id');
        $venta    = $servicio->reclamar($id, $request->json(), (int) $usuario['id'], $usuario);

        return Respuesta::creado($venta);
    }
}
