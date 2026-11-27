<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Stock\StockController;

/** @var Router $router */
$router->registrar('POST', '/stock/ingresos', static function (Request $request): mixed {
    /** @var StockController $ctrl */
    $ctrl = Contenedor::get(StockController::class);
    return $ctrl->registrarIngreso($request);
}, '*');

$router->registrar('GET', '/stock/ingresos', static function (Request $request): mixed {
    /** @var StockController $ctrl */
    $ctrl = Contenedor::get(StockController::class);
    return $ctrl->listarIngresos($request);
}, '*');

$router->registrar('POST', '/stock/ajustes', static function (Request $request): mixed {
    /** @var StockController $ctrl */
    $ctrl = Contenedor::get(StockController::class);
    return $ctrl->registrarAjuste($request);
}, '*');

$router->registrar('GET', '/stock/movimientos', static function (Request $request): mixed {
    /** @var StockController $ctrl */
    $ctrl = Contenedor::get(StockController::class);
    return $ctrl->listarMovimientos($request);
}, '*');
