<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Productos\ProductosController;

/** @var Router $router */
$router->registrar('GET', '/productos', static function (Request $request): mixed {
    /** @var ProductosController $ctrl */
    $ctrl = Contenedor::get(ProductosController::class);
    return $ctrl->index($request);
}, '*');

$router->registrar('GET', '/productos/{id}', static function (Request $request): mixed {
    /** @var ProductosController $ctrl */
    $ctrl = Contenedor::get(ProductosController::class);
    return $ctrl->show($request);
}, '*');

$router->registrar('POST', '/productos', static function (Request $request): mixed {
    /** @var ProductosController $ctrl */
    $ctrl = Contenedor::get(ProductosController::class);
    return $ctrl->store($request);
}, ['administrador', 'panadero']);

$router->registrar('PUT', '/productos/{id}', static function (Request $request): mixed {
    /** @var ProductosController $ctrl */
    $ctrl = Contenedor::get(ProductosController::class);
    return $ctrl->update($request);
}, ['administrador', 'panadero']);

$router->registrar('PATCH', '/productos/{id}/disponible', static function (Request $request): mixed {
    /** @var ProductosController $ctrl */
    $ctrl = Contenedor::get(ProductosController::class);
    return $ctrl->patchDisponible($request);
}, '*');
