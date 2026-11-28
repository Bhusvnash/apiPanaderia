<?php

declare(strict_types=1);

namespace Tests\Transversal;

use App\Core\Db;
use App\Core\ErrorHandler;
use App\Core\Router;
use Tests\Soporte\Api;
use Tests\Soporte\TestCase;

final class SeguridadTransversalTest extends TestCase
{
    public function test_RNF08_inyeccion_sql_en_login_y_filtros_sin_efecto(): void
    {
        $payloadSqli = "' OR 1=1 --";

        $login = Api::llamar('POST', '/auth/login', [
            'nombre_usuario' => $payloadSqli,
            'password' => $payloadSqli,
        ]);
        $this->assertSame(401, $login['status']);
        $this->assertSame('CREDENCIALES_INVALIDAS', $login['body']['error']['codigo'] ?? null);

        $tokenAdmin = Api::tokenPara('admin');

        $consultas = [
            ['/productos', ['q' => $payloadSqli, 'categoria' => $payloadSqli]],
            ['/usuarios', ['rol' => $payloadSqli]],
            ['/ventas', ['estado' => $payloadSqli]],
            ['/stock/movimientos', ['desde' => $payloadSqli]],
            ['/cajas', ['estado' => $payloadSqli]],
            ['/encargos', ['estado' => $payloadSqli]],
        ];

        foreach ($consultas as [$ruta, $query]) {
            $res = Api::llamar('GET', $ruta, [], $tokenAdmin, $query);
            $this->assertNotSame(500, $res['status'], "Error 500 inesperado en {$ruta}");
            $this->assertContains($res['status'], [200, 422], "Estado inesperado en {$ruta}");
        }
    }

    public function test_RNF09_matriz_completa_rf01_roles_por_ruta(): void
    {
        $router = new Router();
        $router->cargarModulos();

        $ref = new \ReflectionClass($router);
        $prop = $ref->getProperty('rutas');
        $prop->setAccessible(true);

        /** @var array<int, array{metodo: string, ruta: string, acceso: null|string|array<int, string>}> $rutas */
        $rutas = $prop->getValue($router);
        $this->assertCount(31, $rutas);

        // Matriz esperada según docs/RF01-autenticacion-usuarios.md
        $matrizEsperada = [
            'POST /auth/login' => ['publico' => true, 'roles' => ['administrador', 'empleado', 'panadero']],
            'GET /auth/me' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],

            'GET /usuarios' => ['publico' => false, 'roles' => ['administrador']],
            'POST /usuarios' => ['publico' => false, 'roles' => ['administrador']],
            'PUT /usuarios/{id}' => ['publico' => false, 'roles' => ['administrador']],

            'GET /productos' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'GET /productos/{id}' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'POST /productos' => ['publico' => false, 'roles' => ['administrador', 'panadero']],
            'PUT /productos/{id}' => ['publico' => false, 'roles' => ['administrador', 'panadero']],
            'PATCH /productos/{id}/disponible' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],

            'POST /stock/ingresos' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'GET /stock/ingresos' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'POST /stock/ajustes' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'GET /stock/movimientos' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],

            'GET /cajas/actual' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'POST /cajas/abrir' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'POST /cajas/cerrar' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'GET /cajas' => ['publico' => false, 'roles' => ['administrador', 'empleado']],

            'POST /ventas' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'GET /ventas' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'GET /ventas/{id}' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'POST /ventas/{id}/pagos' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'POST /ventas/{id}/anular' => ['publico' => false, 'roles' => ['administrador']],

            'POST /encargos' => ['publico' => false, 'roles' => ['administrador', 'empleado']],
            'GET /encargos' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'GET /encargos/{id}' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'PATCH /encargos/{id}/estado' => ['publico' => false, 'roles' => ['administrador', 'empleado', 'panadero']],
            'POST /encargos/{id}/reclamar' => ['publico' => false, 'roles' => ['administrador', 'empleado']],

            'GET /reportes/ventas' => ['publico' => false, 'roles' => ['administrador']],
            'GET /reportes/producto-mas-vendido' => ['publico' => false, 'roles' => ['administrador']],
            'GET /reportes/stock-bajo' => ['publico' => false, 'roles' => ['administrador']],
        ];

        $tokens = [
            'administrador' => Api::tokenPara('admin'),
            'empleado' => Api::tokenPara('empleado'),
            'panadero' => Api::tokenPara('panadero'),
        ];

        foreach ($rutas as $ruta) {
            $this->assertStringStartsWith('/api/', $ruta['ruta'], "La ruta {$ruta['ruta']} debe iniciar con /api/");
            $rutaSinPrefijo = substr($ruta['ruta'], 4);
            $clave = $ruta['metodo'] . ' ' . $rutaSinPrefijo;
            $this->assertArrayHasKey($clave, $matrizEsperada, "Ruta no contemplada en la matriz RF01: {$clave}");

            $pathReal = str_replace('{id}', '999999', $ruta['ruta']);
            $regla = $matrizEsperada[$clave];

            if (!$regla['publico']) {
                $sinToken = Api::llamar($ruta['metodo'], $pathReal, []);
                $this->assertSame(401, $sinToken['status'], "Sin token debe devolver 401 en {$clave}");
                $this->assertSame('TOKEN_INVALIDO', $sinToken['body']['error']['codigo'] ?? null);
            }

            foreach ($tokens as $rol => $token) {
                $res = Api::llamar($ruta['metodo'], $pathReal, [], $token);
                if (in_array($rol, $regla['roles'], true)) {
                    $this->assertNotSame(401, $res['status'], "Rol {$rol} no debería recibir 401 en {$clave}");
                    $this->assertNotSame(403, $res['status'], "Rol {$rol} debería tener acceso en {$clave}");
                } else {
                    $this->assertSame(403, $res['status'], "Rol {$rol} debe recibir 403 en {$clave}");
                    $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo'] ?? null);
                }
            }
        }
    }

    public function test_RNF12_error_interno_no_expone_detalles_sql_ni_trazas(): void
    {
        $pdoEx = new \PDOException('SQLSTATE[42S02]: Table panaderia.secreta does not exist in C:\\xampp\\htdocs\\Db.php');
        $resPdo = ErrorHandler::manejar($pdoEx, '/ventas', 1);

        $this->assertSame(500, $resPdo['status']);
        $this->assertFalse($resPdo['body']['ok']);
        $this->assertSame('ERROR_INTERNO', $resPdo['body']['error']['codigo']);
        $jsonPdo = json_encode($resPdo['body'], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SQLSTATE', $jsonPdo);
        $this->assertStringNotContainsString('Db.php', $jsonPdo);
        $this->assertStringNotContainsString('secreta', $jsonPdo);

        $runtimeEx = new \RuntimeException('Fallo crítico en /src/Modules/Ventas/VentasService.php línea 42');
        $resRun = ErrorHandler::manejar($runtimeEx, '/ventas', 1);

        $this->assertSame(500, $resRun['status']);
        $this->assertSame('ERROR_INTERNO', $resRun['body']['error']['codigo']);
        $jsonRun = json_encode($resRun['body'], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('VentasService.php', $jsonRun);
        $this->assertStringNotContainsString('Fallo crítico', $jsonRun);
    }

    public function test_RNF12_falla_de_conexion_devuelve_error_interno_sin_detalles(): void
    {
        $token = Api::tokenPara('admin');
        $host = (string) ($_ENV['DB_HOST'] ?? '127.0.0.1');
        $puerto = (string) ($_ENV['DB_PORT'] ?? '3306');

        try {
            Db::desconectar();
            $_ENV['DB_HOST'] = '127.0.0.1';
            $_ENV['DB_PORT'] = '1';
            putenv('DB_HOST=127.0.0.1');
            putenv('DB_PORT=1');

            $res = Api::llamar('GET', '/productos', [], $token);

            $this->assertSame(500, $res['status']);
            $this->assertFalse($res['body']['ok']);
            $this->assertSame('ERROR_INTERNO', $res['body']['error']['codigo'] ?? null);
            $json = json_encode($res['body'], JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('SQLSTATE', $json);
            $this->assertStringNotContainsString('127.0.0.1', $json);
            $this->assertStringNotContainsString('Db.php', $json);
            $this->assertStringNotContainsString('stack', strtolower($json));
        } finally {
            $_ENV['DB_HOST'] = $host;
            $_ENV['DB_PORT'] = $puerto;
            putenv('DB_HOST=' . $host);
            putenv('DB_PORT=' . $puerto);
            Db::desconectar();
        }
    }
}
