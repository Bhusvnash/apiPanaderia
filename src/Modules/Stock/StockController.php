<?php

declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class StockController
{
    /** POST /stock/ingresos */
    public function registrarIngreso(Request $request): mixed
    {
        /** @var StockService $servicio */
        $servicio = Contenedor::get(StockService::class);
        $usuario = $request->usuario();
        $ingreso = $servicio->registrarIngreso($request->json(), (int) $usuario['id']);

        return Respuesta::creado($ingreso);
    }

    /** GET /stock/ingresos */
    public function listarIngresos(Request $request): mixed
    {
        /** @var StockService $servicio */
        $servicio = Contenedor::get(StockService::class);

        return Respuesta::ok($servicio->listarIngresos($request));
    }

    /** POST /stock/ajustes */
    public function registrarAjuste(Request $request): mixed
    {
        /** @var StockService $servicio */
        $servicio = Contenedor::get(StockService::class);
        $usuario = $request->usuario();
        $movimiento = $servicio->registrarAjuste($request->json(), (int) $usuario['id']);

        return Respuesta::creado($movimiento);
    }

    /** GET /stock/movimientos */
    public function listarMovimientos(Request $request): mixed
    {
        /** @var StockService $servicio */
        $servicio = Contenedor::get(StockService::class);

        return Respuesta::ok($servicio->listarMovimientos($request));
    }
}
