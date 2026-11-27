<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Ventas\VentasController;

/** @var Router $router */
$router->registrar('POST', '/ventas', static function (Request $request): mixed {
    /** @var VentasController $ctrl */
    $ctrl = Contenedor::get(VentasController::class);
    return $ctrl->crear($request);
}, ['administrador', 'empleado']);

$router->registrar('GET', '/ventas', static function (Request $request): mixed {
    /** @var VentasController $ctrl */
    $ctrl = Contenedor::get(VentasController::class);
    return $ctrl->listar($request);
}, ['administrador', 'empleado']);

$router->registrar('GET', '/ventas/{id}', static function (Request $request): mixed {
    /** @var VentasController $ctrl */
    $ctrl = Contenedor::get(VentasController::class);
    return $ctrl->obtener($request);
}, ['administrador', 'empleado']);

$router->registrar('POST', '/ventas/{id}/pagos', static function (Request $request): mixed {
    /** @var VentasController $ctrl */
    $ctrl = Contenedor::get(VentasController::class);
    return $ctrl->registrarPagos($request);
}, ['administrador', 'empleado']);

$router->registrar('POST', '/ventas/{id}/anular', static function (Request $request): mixed {
    /** @var VentasController $ctrl */
    $ctrl = Contenedor::get(VentasController::class);
    return $ctrl->anular($request);
}, ['administrador']);
