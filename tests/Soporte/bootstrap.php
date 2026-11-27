<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

spl_autoload_register(static function (string $clase): void {
    $prefijo = 'Tests\\';
    if (!str_starts_with($clase, $prefijo)) {
        return;
    }

    $relativo = substr($clase, strlen($prefijo));
    $archivo = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relativo) . '.php';
    if (is_file($archivo)) {
        require_once $archivo;
    }
});

use App\Core\Env;

$raiz = dirname(__DIR__, 2);
$envTesting = $raiz . '/.env.testing';
if (is_file($envTesting)) {
    Env::cargar($envTesting);
} else {
    Env::cargar($raiz . '/.env.testing.example');
}

$_ENV['APP_ENV'] = 'testing';
date_default_timezone_set('America/Bogota');

\Tests\Soporte\TestCase::asegurarBaseInicial($raiz);
