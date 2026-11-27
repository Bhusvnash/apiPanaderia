<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Cajas\CajasController;

/** @var Router $router */
$router->registrar('GET', '/cajas/actual', static function (): mixed {
    /** @var CajasController $ctrl */
    $ctrl = Contenedor::get(CajasController::class);
    return $ctrl->actual();
}, ['administrador', 'empleado']);

$router->registrar('POST', '/cajas/abrir', static function (Request $request): mixed {
    /** @var CajasController $ctrl */
    $ctrl = Contenedor::get(CajasController::class);
    return $ctrl->abrir($request);
}, ['administrador', 'empleado']);

$router->registrar('POST', '/cajas/cerrar', static function (Request $request): mixed {
    /** @var CajasController $ctrl */
    $ctrl = Contenedor::get(CajasController::class);
    return $ctrl->cerrar($request);
}, ['administrador', 'empleado']);

$router->registrar('GET', '/cajas', static function (Request $request): mixed {
    /** @var CajasController $ctrl */
    $ctrl = Contenedor::get(CajasController::class);
    return $ctrl->listar($request);
}, ['administrador', 'empleado']);
