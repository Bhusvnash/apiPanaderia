<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Usuarios\UsuariosController;

/** @var Router $router */
$router->registrar('GET', '/usuarios', static function (Request $request): mixed {
    /** @var UsuariosController $controller */
    $controller = Contenedor::get(UsuariosController::class);

    return $controller->index($request);
}, ['administrador']);

$router->registrar('POST', '/usuarios', static function (Request $request): mixed {
    /** @var UsuariosController $controller */
    $controller = Contenedor::get(UsuariosController::class);

    return $controller->store($request);
}, ['administrador']);

$router->registrar('PUT', '/usuarios/{id}', static function (Request $request): mixed {
    /** @var UsuariosController $controller */
    $controller = Contenedor::get(UsuariosController::class);

    return $controller->update($request);
}, ['administrador']);
