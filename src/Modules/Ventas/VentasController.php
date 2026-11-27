<?php

declare(strict_types=1);

namespace App\Modules\Ventas;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class VentasController
{
    /** POST /ventas */
    public function crear(Request $request): mixed
    {
        /** @var VentasService $servicio */
        $servicio = Contenedor::get(VentasService::class);
        $usuario = $request->usuario();
        $venta = $servicio->crear($request->json(), (int) $usuario['id']);

        return Respuesta::creado($venta);
    }

    /** GET /ventas */
    public function listar(Request $request): mixed
    {
        /** @var VentasService $servicio */
        $servicio = Contenedor::get(VentasService::class);

        return Respuesta::ok($servicio->listar($request));
    }

    /** GET /ventas/{id} */
    public function obtener(Request $request): mixed
    {
        /** @var VentasService $servicio */
        $servicio = Contenedor::get(VentasService::class);
        $id = (int) $request->param('id');

        return Respuesta::ok($servicio->obtener($id));
    }

    /** POST /ventas/{id}/pagos */
    public function registrarPagos(Request $request): mixed
    {
        /** @var VentasService $servicio */
        $servicio = Contenedor::get(VentasService::class);
        $usuario = $request->usuario();
        $id = (int) $request->param('id');
        $venta = $servicio->registrarPagos($id, $request->json(), (int) $usuario['id']);

        return Respuesta::ok($venta);
    }

    /** POST /ventas/{id}/anular */
    public function anular(Request $request): mixed
    {
        /** @var VentasService $servicio */
        $servicio = Contenedor::get(VentasService::class);
        $usuario = $request->usuario();
        $id = (int) $request->param('id');
        $venta = $servicio->anular($id, $request->json(), (int) $usuario['id']);

        return Respuesta::ok($venta);
    }
}
