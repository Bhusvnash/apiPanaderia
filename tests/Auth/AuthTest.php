<?php

declare(strict_types=1);

namespace Tests\Auth;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\Env;
use App\Core\Request;
use App\Core\Respuesta;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

final class AuthTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        Env::cargar(dirname(__DIR__, 2) . '/.env');
        $_ENV['APP_ENV'] = 'testing';
        Contenedor::limpiar();
        Db::desconectar();

        $this->router = new Router();
        $this->router->cargarModulos();
        $this->router->registrar('GET', '/solo-admin', static fn () => Respuesta::ok(['acceso' => 'admin']), ['administrador']);
    }

    protected function tearDown(): void
    {
        $pdo = Db::conectar();
        $pdo->prepare('DELETE FROM usuarios WHERE nombre_usuario = :u')->execute(['u' => 'inactivo_test']);
        $pdo->prepare('UPDATE usuarios SET activo = 1 WHERE id IN (1, 2, 3)')->execute();

        Contenedor::limpiar();
        Db::desconectar();
        unset($_ENV['APP_ENV']);
    }

    /**
     * @dataProvider proveedorUsuariosPrueba
     */
    public function test_RF01_1_login_exitoso_para_los_tres_roles(string $usuario, string $password, string $rolEsperado): void
    {
        $cuerpo = json_encode(['nombre_usuario' => $usuario, 'password' => $password], JSON_THROW_ON_ERROR);
        $res = $this->router->despachar(new Request('POST', '/api/auth/login', [], [], $cuerpo));

        $this->assertSame(200, $res['status']);
        $this->assertTrue($res['body']['ok']);
        $data = $res['body']['data'];
        $this->assertNotEmpty($data['token']);
        $this->assertSame('Bearer', $data['tipo']);
        $this->assertNotEmpty($data['expira_en']);
        $this->assertSame($usuario, $data['usuario']['nombre_usuario']);
        $this->assertSame($rolEsperado, $data['usuario']['rol']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function proveedorUsuariosPrueba(): array
    {
        return [
            'administrador' => ['admin', 'Admin2026*', 'administrador'],
            'empleado' => ['empleado', 'Empleado2026*', 'empleado'],
            'panadero' => ['panadero', 'Panadero2026*', 'panadero'],
        ];
    }

    public function test_RN01_RNF14_inexistente_password_erronea_e_inactivo_devuelven_mismo_cuerpo(): void
    {
        $pdo = Db::conectar();
        $hash = password_hash('ClaveValida2026*', PASSWORD_BCRYPT);
        $stmt = $pdo->prepare(
            "INSERT INTO usuarios (nombre_usuario, password_hash, rol, activo) VALUES ('inactivo_test', :h, 'empleado', 0)"
        );
        $stmt->execute(['h' => $hash]);

        $resInexistente = $this->router->despachar(new Request(
            'POST',
            '/api/auth/login',
            [],
            [],
            json_encode(['nombre_usuario' => 'no_existe_xyz', 'password' => 'Cualquiera123*'], JSON_THROW_ON_ERROR)
        ));

        $resPassMala = $this->router->despachar(new Request(
            'POST',
            '/api/auth/login',
            [],
            [],
            json_encode(['nombre_usuario' => 'admin', 'password' => 'Incorrecta999*'], JSON_THROW_ON_ERROR)
        ));

        $resInactivo = $this->router->despachar(new Request(
            'POST',
            '/api/auth/login',
            [],
            [],
            json_encode(['nombre_usuario' => 'inactivo_test', 'password' => 'ClaveValida2026*'], JSON_THROW_ON_ERROR)
        ));

        $this->assertSame(401, $resInexistente['status']);
        $this->assertSame(401, $resPassMala['status']);
        $this->assertSame(401, $resInactivo['status']);

        $jsonInexistente = json_encode($resInexistente['body'], JSON_THROW_ON_ERROR);
        $jsonPassMala = json_encode($resPassMala['body'], JSON_THROW_ON_ERROR);
        $jsonInactivo = json_encode($resInactivo['body'], JSON_THROW_ON_ERROR);

        $this->assertSame($jsonInexistente, $jsonPassMala);
        $this->assertSame($jsonInexistente, $jsonInactivo);
        $this->assertSame('CREDENCIALES_INVALIDAS', $resInexistente['body']['error']['codigo']);
    }

    public function test_RN03_RNF10_usuario_desactivado_tras_emitir_token_recibe_401(): void
    {
        $login = $this->router->despachar(new Request(
            'POST',
            '/api/auth/login',
            [],
            [],
            json_encode(['nombre_usuario' => 'empleado', 'password' => 'Empleado2026*'], JSON_THROW_ON_ERROR)
        ));
        $token = $login['body']['data']['token'];

        $meOk = $this->router->despachar(new Request('GET', '/api/auth/me', [], ['Authorization' => 'Bearer ' . $token]));
        $this->assertSame(200, $meOk['status']);
        $this->assertSame('empleado', $meOk['body']['data']['nombre_usuario']);

        Db::conectar()->prepare('UPDATE usuarios SET activo = 0 WHERE id = 2')->execute();

        $meInactivo = $this->router->despachar(new Request('GET', '/api/auth/me', [], ['Authorization' => 'Bearer ' . $token]));
        $this->assertSame(401, $meInactivo['status']);
        $this->assertSame('USUARIO_INACTIVO', $meInactivo['body']['error']['codigo']);
    }

    public function test_RN04_sin_cabecera_da_401_y_rol_insuficiente_da_403(): void
    {
        $sinCabecera = $this->router->despachar(new Request('GET', '/api/auth/me'));
        $this->assertSame(401, $sinCabecera['status']);
        $this->assertSame('TOKEN_INVALIDO', $sinCabecera['body']['error']['codigo']);

        $login = $this->router->despachar(new Request(
            'POST',
            '/api/auth/login',
            [],
            [],
            json_encode(['nombre_usuario' => 'panadero', 'password' => 'Panadero2026*'], JSON_THROW_ON_ERROR)
        ));
        $token = $login['body']['data']['token'];

        $sinPermiso = $this->router->despachar(new Request('GET', '/solo-admin', [], ['Authorization' => 'Bearer ' . $token]));
        $this->assertSame(403, $sinPermiso['status']);
        $this->assertSame('SIN_PERMISO', $sinPermiso['body']['error']['codigo']);
    }
}
