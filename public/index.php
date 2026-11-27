<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Env;
use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Router;

Env::cargar(__DIR__ . '/../.env');
date_default_timezone_set('America/Bogota');

$corsOrigin = (string) Env::get('CORS_ORIGIN', '');
$originPeticion = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($corsOrigin !== '' && $corsOrigin !== '*') {
    $origenesPermitidos = array_map('trim', explode(',', $corsOrigin));
    if (is_string($originPeticion) && in_array($originPeticion, $origenesPermitidos, true)) {
        header('Access-Control-Allow-Origin: ' . $originPeticion);
        header('Vary: Origin');
        header('Access-Control-Allow-Credentials: true');
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$request = null;

try {
    $request = Request::desdeGlobals();
    $router = new Router();
    $router->cargarModulos();
    $router->despachar($request);
} catch (\Throwable $e) {
    $usuario = $request?->usuario();
    $usuarioId = is_array($usuario) && isset($usuario['id']) ? (int) $usuario['id'] : null;
    ErrorHandler::manejar($e, $request?->ruta(), $usuarioId);
}
