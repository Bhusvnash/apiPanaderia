<?php

declare(strict_types=1);

use App\Core\Contenedor;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Auth\AuthController;

/** @var Router $router */
$router->registrar('POST', '/auth/login', static function (Request $request): mixed {
    /** @var AuthController $controller */
    $controller = Contenedor::get(AuthController::class);
    return $controller->login($request);
}, null);

$router->registrar('GET', '/auth/me', static function (Request $request): mixed {
    /** @var AuthController $controller */
    $controller = Contenedor::get(AuthController::class);
    return $controller->me($request);
}, '*');
