<?php

declare(strict_types=1);

namespace App\Modules\Reportes;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class ReportesController
{
    /** GET /reportes/ventas */
    public function ventas(Request $request): mixed
    {
        /** @var ReportesService $servicio */
        $servicio = Contenedor::get(ReportesService::class);

        return Respuesta::ok($servicio->ventas($request));
    }

    /** GET /reportes/producto-mas-vendido */
    public function productoMasVendido(Request $request): mixed
    {
        /** @var ReportesService $servicio */
        $servicio = Contenedor::get(ReportesService::class);

        return Respuesta::ok($servicio->productoMasVendido($request));
    }

    /** GET /reportes/stock-bajo */
    public function stockBajo(): mixed
    {
        /** @var ReportesService $servicio */
        $servicio = Contenedor::get(ReportesService::class);

        return Respuesta::ok($servicio->stockBajo());
    }
}
