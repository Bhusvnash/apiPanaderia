<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Reportes\ReportesController;

/** @var Router $router */
$router->registrar('GET', '/reportes/ventas', static function (Request $request): mixed {
    /** @var ReportesController $ctrl */
    $ctrl = Contenedor::get(ReportesController::class);
    return $ctrl->ventas($request);
}, ['administrador']);

$router->registrar('GET', '/reportes/producto-mas-vendido', static function (Request $request): mixed {
    /** @var ReportesController $ctrl */
    $ctrl = Contenedor::get(ReportesController::class);
    return $ctrl->productoMasVendido($request);
}, ['administrador']);

$router->registrar('GET', '/reportes/stock-bajo', static function (): mixed {
    /** @var ReportesController $ctrl */
    $ctrl = Contenedor::get(ReportesController::class);
    return $ctrl->stockBajo();
}, ['administrador']);
