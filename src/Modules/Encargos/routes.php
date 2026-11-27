<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Encargos\EncargosController;

/** @var Router $router */
$router->registrar('POST', '/encargos', static function (Request $request): mixed {
    /** @var EncargosController $ctrl */
    $ctrl = Contenedor::get(EncargosController::class);
    return $ctrl->registrar($request);
}, ['administrador', 'empleado']);

$router->registrar('GET', '/encargos', static function (Request $request): mixed {
    /** @var EncargosController $ctrl */
    $ctrl = Contenedor::get(EncargosController::class);
    return $ctrl->listar($request);
}, ['administrador', 'empleado', 'panadero']);

$router->registrar('GET', '/encargos/{id}', static function (Request $request): mixed {
    /** @var EncargosController $ctrl */
    $ctrl = Contenedor::get(EncargosController::class);
    return $ctrl->obtener($request);
}, ['administrador', 'empleado', 'panadero']);

// El panadero puede llegar al controlador (para marcar 'listo'); la lógica interna
// lanza 403 si intenta transiciones no permitidas para su rol (RN-27).
$router->registrar('PATCH', '/encargos/{id}/estado', static function (Request $request): mixed {
    /** @var EncargosController $ctrl */
    $ctrl = Contenedor::get(EncargosController::class);
    return $ctrl->cambiarEstado($request);
}, ['administrador', 'empleado', 'panadero']);

$router->registrar('POST', '/encargos/{id}/reclamar', static function (Request $request): mixed {
    /** @var EncargosController $ctrl */
    $ctrl = Contenedor::get(EncargosController::class);
    return $ctrl->reclamar($request);
}, ['administrador', 'empleado']);
