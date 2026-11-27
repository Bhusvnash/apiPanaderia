<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Respuesta;

final class AuthController
{
    public function login(Request $request): mixed
    {
        /** @var AuthService $servicio */
        $servicio = Contenedor::get(AuthService::class);
        $resultado = $servicio->login($request->json());

        return Respuesta::ok($resultado);
    }

    public function me(Request $request): mixed
    {
        return Respuesta::ok($request->usuario());
    }
}
