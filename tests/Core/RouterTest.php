<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\HttpError;
use App\Core\Request;
use App\Core\Respuesta;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    protected function setUp(): void
    {
        $_ENV['APP_ENV'] = 'testing';
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_ENV']);
    }

    public function test_devuelve_404_cuando_ruta_no_existe_o_id_no_es_entero_positivo(): void
    {
        $router = new Router();
        $router->registrar('GET', '/productos/{id}', static fn (Request $r) => Respuesta::ok(['id' => $r->param('id')]));

        $res404 = $router->despachar(new Request('GET', '/inexistente'));
        $this->assertSame(404, $res404['status']);
        $this->assertSame('RUTA_NO_ENCONTRADA', $res404['body']['error']['codigo']);

        $resIdCero = $router->despachar(new Request('GET', '/productos/0'));
        $this->assertSame(404, $resIdCero['status']);
        $this->assertSame('RUTA_NO_ENCONTRADA', $resIdCero['body']['error']['codigo']);

        $resIdTexto = $router->despachar(new Request('GET', '/productos/abc'));
        $this->assertSame(404, $resIdTexto['status']);
        $this->assertSame('RUTA_NO_ENCONTRADA', $resIdTexto['body']['error']['codigo']);
    }

    public function test_devuelve_405_cuando_metodo_no_esta_permitido(): void
    {
        $router = new Router();
        $router->registrar('GET', '/productos', static fn () => Respuesta::ok([]));

        $res = $router->despachar(new Request('POST', '/productos'));
        $this->assertSame(405, $res['status']);
        $this->assertSame('METODO_NO_PERMITIDO', $res['body']['error']['codigo']);
    }

    public function test_extrae_parametros_y_despacha_en_proceso(): void
    {
        $router = new Router();
        $router->registrar('GET', '/productos/{id}', static function (Request $req) {
            return Respuesta::ok(['id' => $req->param('id')]);
        });

        $res = $router->despachar(new Request('GET', '/productos/42'));
        $this->assertSame(200, $res['status']);
        $this->assertSame(['ok' => true, 'data' => ['id' => 42]], $res['body']);
    }

    public function test_controla_acceso_publico_autenticado_y_por_rol(): void
    {
        $verificador = static function (Request $req, string|array $acceso): void {
            $token = $req->cabecera('Authorization');
            if ($token === null) {
                throw new HttpError(401, 'TOKEN_INVALIDO', 'Token requerido.');
            }
            $rol = $token === 'Bearer admin' ? 'administrador' : 'empleado';
            $req->establecerUsuario(['id' => 1, 'nombre_usuario' => $rol, 'rol' => $rol]);

            if (is_array($acceso) && !in_array($rol, $acceso, true)) {
                throw new HttpError(403, 'SIN_PERMISO', 'No tiene permiso.');
            }
        };

        $router = new Router($verificador);
        $router->registrar('GET', '/publica', static fn () => Respuesta::ok(['libre' => true]), null);
        $router->registrar('GET', '/me', static fn (Request $r) => Respuesta::ok($r->usuario()), '*');
        $router->registrar('GET', '/reportes', static fn () => Respuesta::ok(['ok' => true]), ['administrador']);

        $resPub = $router->despachar(new Request('GET', '/publica'));
        $this->assertSame(200, $resPub['status']);

        $resSinToken = $router->despachar(new Request('GET', '/me'));
        $this->assertSame(401, $resSinToken['status']);

        $resAuth = $router->despachar(new Request('GET', '/me', [], ['Authorization' => 'Bearer emp']));
        $this->assertSame(200, $resAuth['status']);
        $this->assertSame('empleado', $resAuth['body']['data']['rol']);

        $res403 = $router->despachar(new Request('GET', '/reportes', [], ['Authorization' => 'Bearer emp']));
        $this->assertSame(403, $res403['status']);
        $this->assertSame('SIN_PERMISO', $res403['body']['error']['codigo']);

        $resAdmin = $router->despachar(new Request('GET', '/reportes', [], ['Authorization' => 'Bearer admin']));
        $this->assertSame(200, $resAdmin['status']);
    }

    public function test_carga_automatica_de_rutas_de_modulos(): void
    {
        $baseTemp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'api_panaderia_router_' . uniqid('', true);
        $modDir = $baseTemp . DIRECTORY_SEPARATOR . 'Demo';
        mkdir($modDir, 0777, true);

        file_put_contents(
            $modDir . DIRECTORY_SEPARATOR . 'routes.php',
            "<?php\n\$router->registrar('GET', '/demo', static fn () => \\App\\Core\\Respuesta::ok(['mod' => 'demo']));\n"
        );

        try {
            $router = new Router();
            $router->cargarModulos($baseTemp);

            $resSinPrefijo = $router->despachar(new Request('GET', '/demo'));
            $this->assertSame(404, $resSinPrefijo['status']);

            $res = $router->despachar(new Request('GET', '/api/demo'));
            $this->assertSame(200, $res['status']);
            $this->assertSame(['mod' => 'demo'], $res['body']['data']);
        } finally {
            @unlink($modDir . DIRECTORY_SEPARATOR . 'routes.php');
            @rmdir($modDir);
            @rmdir($baseTemp);
        }
    }
}
