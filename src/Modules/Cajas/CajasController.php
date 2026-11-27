<?php

declare(strict_types=1);

namespace App\Modules\Cajas;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class CajasController
{
    /** GET /cajas/actual */
    public function actual(): mixed
    {
        /** @var CajasService $servicio */
        $servicio = Contenedor::get(CajasService::class);

        return Respuesta::ok($servicio->obtenerActual());
    }

    /** POST /cajas/abrir */
    public function abrir(Request $request): mixed
    {
        /** @var CajasService $servicio */
        $servicio = Contenedor::get(CajasService::class);
        $usuario = $request->usuario();
        $caja = $servicio->abrir($request->json(), (int) $usuario['id']);

        return Respuesta::creado($caja);
    }

    /** POST /cajas/cerrar */
    public function cerrar(Request $request): mixed
    {
        /** @var CajasService $servicio */
        $servicio = Contenedor::get(CajasService::class);
        $usuario = $request->usuario();
        $caja = $servicio->cerrar($request->json(), (int) $usuario['id']);

        return Respuesta::ok($caja);
    }

    /** GET /cajas */
    public function listar(Request $request): mixed
    {
        /** @var CajasService $servicio */
        $servicio = Contenedor::get(CajasService::class);

        return Respuesta::ok($servicio->listar($request));
    }
}
