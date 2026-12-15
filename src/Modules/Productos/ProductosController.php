<?php

declare(strict_types=1);

namespace App\Modules\Productos;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class ProductosController
{
    /** GET /productos */
    public function index(Request $request): mixed
    {
        /** @var ProductosService $servicio */
        $servicio = Contenedor::get(ProductosService::class);

        return Respuesta::ok($servicio->listar($request));
    }

    /** GET /productos/{id} */
    public function show(Request $request): mixed
    {
        $id = (int) $request->param('id');

        /** @var ProductosService $servicio */
        $servicio = Contenedor::get(ProductosService::class);

        return Respuesta::ok($servicio->obtener($id));
    }

    /** POST /productos */
    public function store(Request $request): mixed
    {
        /** @var ProductosService $servicio */
        $servicio = Contenedor::get(ProductosService::class);
        $producto = $servicio->crear($request->json());

        return Respuesta::creado($producto);
    }

    /** PUT /productos/{id} */
    public function update(Request $request): mixed
    {
        $id = (int) $request->param('id');

        /** @var ProductosService $servicio */
        $servicio = Contenedor::get(ProductosService::class);
        $producto = $servicio->actualizar($id, $request->json());

        return Respuesta::ok($producto);
    }

    /** PATCH /productos/{id}/disponible */
    public function patchDisponible(Request $request): mixed
    {
        $id = (int) $request->param('id');

        // Validar cuerpo: solo acepta { disponible: bool }
        $datos = \App\Core\Validador::validar($request->json(), [
            'disponible' => ['tipo' => 'bool', 'requerido' => true],
        ]);

        /** @var ProductosService $servicio */
        $servicio = Contenedor::get(ProductosService::class);
        $producto = $servicio->cambiarDisponible($id, (bool) $datos['disponible']);

        return Respuesta::ok($producto);
    }
}
