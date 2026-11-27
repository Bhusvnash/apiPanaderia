<?php

declare(strict_types=1);

namespace Tests\Usuarios;

use Tests\Soporte\Api;
use Tests\Soporte\TestCase;

final class UsuariosTest extends TestCase
{
    public function test_RF013_listado_paginado_sin_password_hash(): void
    {
        $token = Api::tokenPara('admin');

        $pagina1 = Api::llamar('GET', '/usuarios', [], $token, ['pagina' => '1', 'por_pagina' => '2']);
        $this->assertSame(200, $pagina1['status']);
        $this->assertTrue($pagina1['body']['ok']);

        $data = $pagina1['body']['data'];
        $this->assertSame(['items', 'pagina', 'por_pagina', 'total'], array_keys($data));
        $this->assertSame(1, $data['pagina']);
        $this->assertSame(2, $data['por_pagina']);
        $this->assertSame(3, $data['total']);
        $this->assertCount(2, $data['items']);
        $this->assertMismaFormaPublica($data['items'][0]);
        $this->assertMismaFormaPublica($data['items'][1]);
        $this->assertLessThan($data['items'][1]['id'], $data['items'][0]['id']);

        $pagina2 = Api::llamar('GET', '/usuarios', [], $token, ['pagina' => '2', 'por_pagina' => '2']);
        $this->assertSame(200, $pagina2['status']);
        $this->assertCount(1, $pagina2['body']['data']['items']);
        $this->assertSame(3, $pagina2['body']['data']['total']);
        $this->assertNotContains(
            $pagina2['body']['data']['items'][0]['id'],
            array_column($data['items'], 'id')
        );

        $defecto = Api::llamar('GET', '/usuarios', [], $token);
        $this->assertSame(20, $defecto['body']['data']['por_pagina']);
        $this->assertSame(1, $defecto['body']['data']['pagina']);
        $this->assertCount(3, $defecto['body']['data']['items']);
        $this->assertStringNotContainsString('password_hash', (string) json_encode($defecto['body']));
    }

    public function test_RF013_filtro_por_rol_y_activo(): void
    {
        $token = Api::tokenPara('admin');
        $idEmpleado = $this->idPorNombre($token, 'empleado');

        $soloEmpleados = Api::llamar('GET', '/usuarios', [], $token, ['rol' => 'empleado']);
        $this->assertSame(200, $soloEmpleados['status']);
        $this->assertSame(1, $soloEmpleados['body']['data']['total']);
        $this->assertSame('empleado', $soloEmpleados['body']['data']['items'][0]['rol']);
        $this->assertTrue($soloEmpleados['body']['data']['items'][0]['activo']);

        $desactivado = Api::llamar('PUT', '/usuarios/' . $idEmpleado, ['activo' => false], $token);
        $this->assertSame(200, $desactivado['status']);
        $this->assertFalse($desactivado['body']['data']['activo']);

        $inactivos = Api::llamar('GET', '/usuarios', [], $token, ['activo' => '0']);
        $this->assertSame(200, $inactivos['status']);
        $this->assertSame(1, $inactivos['body']['data']['total']);
        $this->assertSame($idEmpleado, $inactivos['body']['data']['items'][0]['id']);
        $this->assertFalse($inactivos['body']['data']['items'][0]['activo']);

        $empleadosActivos = Api::llamar('GET', '/usuarios', [], $token, [
            'rol' => 'empleado',
            'activo' => '1',
        ]);
        $this->assertSame(200, $empleadosActivos['status']);
        $this->assertSame(0, $empleadosActivos['body']['data']['total']);
        $this->assertSame([], $empleadosActivos['body']['data']['items']);

        $empleadosInactivos = Api::llamar('GET', '/usuarios', [], $token, [
            'rol' => 'empleado',
            'activo' => '0',
            'pagina' => '1',
            'por_pagina' => '1',
        ]);
        $this->assertSame(1, $empleadosInactivos['body']['data']['total']);
        $this->assertCount(1, $empleadosInactivos['body']['data']['items']);
        $this->assertSame('empleado', $empleadosInactivos['body']['data']['items'][0]['nombre_usuario']);

        $activos = Api::llamar('GET', '/usuarios', [], $token, ['activo' => '1']);
        $this->assertSame(2, $activos['body']['data']['total']);
        foreach ($activos['body']['data']['items'] as $item) {
            $this->assertTrue($item['activo']);
            $this->assertNotSame($idEmpleado, $item['id']);
        }

        $rolInvalido = Api::llamar('GET', '/usuarios', [], $token, ['rol' => "administrador' OR 1=1 --"]);
        $this->assertSame(422, $rolInvalido['status']);
        $this->assertSame('VALIDACION', $rolInvalido['body']['error']['codigo']);
        $this->assertArrayHasKey('rol', $rolInvalido['body']['error']['detalles']);

        $activoInvalido = Api::llamar('GET', '/usuarios', [], $token, ['activo' => '2']);
        $this->assertSame(422, $activoInvalido['status']);
        $this->assertSame('VALIDACION', $activoInvalido['body']['error']['codigo']);
        $this->assertArrayHasKey('activo', $activoInvalido['body']['error']['detalles']);

        $aliasDeRol = Api::llamar('GET', '/usuarios', [], $token, ['rol' => 'admin']);
        $this->assertSame(422, $aliasDeRol['status']);
        $this->assertSame('VALIDACION', $aliasDeRol['body']['error']['codigo']);
    }

    public function test_RF014_RNF06_crear_usuario_guarda_hash_bcrypt_y_no_lo_devuelve(): void
    {
        $token = Api::tokenPara('admin');
        $password = 'ClaveSegura1';
        $res = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => 'cajero_turno',
            'password' => $password,
            'rol' => 'empleado',
        ], $token);

        $this->assertSame(201, $res['status']);
        $this->assertTrue($res['body']['ok']);
        $usuario = $res['body']['data'];
        $this->assertMismaFormaPublica($usuario);
        $this->assertSame('cajero_turno', $usuario['nombre_usuario']);
        $this->assertSame('empleado', $usuario['rol']);
        $this->assertTrue($usuario['activo']);
        $this->assertStringNotContainsString($password, (string) json_encode($res['body']));
        $this->assertStringNotContainsString('password_hash', (string) json_encode($res['body']));

        $hash = $this->hashEnBase((int) $usuario['id']);
        $this->assertNotSame($password, $hash);
        $this->assertTrue(password_verify($password, $hash));
        $this->assertSame('bcrypt', password_get_info($hash)['algoName']);

        $login = Api::llamar('POST', '/auth/login', [
            'nombre_usuario' => 'cajero_turno',
            'password' => $password,
        ]);
        $this->assertSame(200, $login['status']);
        $this->assertSame('empleado', $login['body']['data']['usuario']['rol']);

        $fila = (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
        $this->assertSame(4, $fila);
    }

    public function test_RN05_crear_duplicado_da_409_USUARIO_DUPLICADO(): void
    {
        $token = Api::tokenPara('admin');
        $antes = (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();

        $exacto = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => 'admin',
            'password' => 'OtraClave123',
            'rol' => 'empleado',
        ], $token);
        $this->assertSame(409, $exacto['status']);
        $this->assertFalse($exacto['body']['ok']);
        $this->assertSame('USUARIO_DUPLICADO', $exacto['body']['error']['codigo']);

        $mayusculas = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => 'ADMIN',
            'password' => 'OtraClave123',
            'rol' => 'panadero',
        ], $token);
        $this->assertSame(409, $mayusculas['status']);
        $this->assertSame('USUARIO_DUPLICADO', $mayusculas['body']['error']['codigo']);

        $primero = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => 'repetido_01',
            'password' => 'OtraClave123',
            'rol' => 'panadero',
        ], $token);
        $this->assertSame(201, $primero['status']);

        $segundo = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => 'repetido_01',
            'password' => 'OtraClave999',
            'rol' => 'empleado',
        ], $token);
        $this->assertSame(409, $segundo['status']);
        $this->assertSame('USUARIO_DUPLICADO', $segundo['body']['error']['codigo']);

        $despues = (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
        $this->assertSame($antes + 1, $despues);
    }

    public function test_RNF13_RN05_validacion_de_alta(): void
    {
        $token = Api::tokenPara('admin');
        $antes = (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();

        $casos = [
            'corto' => ['nombre_usuario' => 'ab', 'password' => 'ClaveSegura1', 'rol' => 'empleado'],
            'largo' => ['nombre_usuario' => str_repeat('a', 51), 'password' => 'ClaveSegura1', 'rol' => 'empleado'],
            'espacios' => ['nombre_usuario' => 'ana maria', 'password' => 'ClaveSegura1', 'rol' => 'empleado'],
            'tab' => ['nombre_usuario' => "ana\tmaria", 'password' => 'ClaveSegura1', 'rol' => 'empleado'],
            'password_corta' => ['nombre_usuario' => 'clave_corta', 'password' => '1234567', 'rol' => 'empleado'],
            'password_no_texto' => ['nombre_usuario' => 'clave_num', 'password' => 12345678, 'rol' => 'empleado'],
            'sin_password' => ['nombre_usuario' => 'sin_clave', 'rol' => 'empleado'],
            'sin_nombre' => ['password' => 'ClaveSegura1', 'rol' => 'empleado'],
            'rol_invalido' => ['nombre_usuario' => 'rol_malo', 'password' => 'ClaveSegura1', 'rol' => 'admin'],
            'campo_extra' => ['nombre_usuario' => 'con_extra', 'password' => 'ClaveSegura1', 'rol' => 'empleado', 'activo' => true],
        ];

        foreach ($casos as $nombre => $cuerpo) {
            $res = Api::llamar('POST', '/usuarios', $cuerpo, $token);
            $this->assertSame(422, $res['status'], $nombre);
            $this->assertSame('VALIDACION', $res['body']['error']['codigo'], $nombre);
            $this->assertIsArray($res['body']['error']['detalles'], $nombre);
        }

        $limite = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => str_repeat('b', 50),
            'password' => '12345678',
            'rol' => 'panadero',
        ], $token);
        $this->assertSame(201, $limite['status']);
        $this->assertSame(str_repeat('b', 50), $limite['body']['data']['nombre_usuario']);

        $minimo = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => '  abc  ',
            'password' => '12345678',
            'rol' => 'panadero',
        ], $token);
        $this->assertSame(201, $minimo['status']);
        $this->assertSame('abc', $minimo['body']['data']['nombre_usuario']);

        $conComilla = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => "a'b",
            'password' => 'ClaveSegura1',
            'rol' => 'empleado',
        ], $token);
        $this->assertSame(201, $conComilla['status']);
        $this->assertSame("a'b", $conComilla['body']['data']['nombre_usuario']);

        $despues = (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
        $this->assertSame($antes + 3, $despues);
    }

    public function test_RN05_nombre_usuario_en_put_da_422_y_no_cambia(): void
    {
        $token = Api::tokenPara('admin');
        $id = $this->idPorNombre($token, 'empleado');

        $res = Api::llamar('PUT', '/usuarios/' . $id, [
            'nombre_usuario' => 'empleado_nuevo',
            'rol' => 'panadero',
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
        $this->assertArrayHasKey('nombre_usuario', $res['body']['error']['detalles']);

        $fila = $this->pdo()->query('SELECT nombre_usuario, rol FROM usuarios WHERE id = ' . $id)->fetch();
        $this->assertIsArray($fila);
        $this->assertSame('empleado', $fila['nombre_usuario']);
        $this->assertSame('empleado', $fila['rol']);
    }

    public function test_RF015_actualizar_rol_password_y_rechazar_entrada_invalida(): void
    {
        $token = Api::tokenPara('admin');
        $id = $this->idPorNombre($token, 'panadero');
        $nueva = 'PanaderoNuevo1';

        $res = Api::llamar('PUT', '/usuarios/' . $id, [
            'rol' => 'empleado',
            'password' => $nueva,
        ], $token);

        $this->assertSame(200, $res['status']);
        $this->assertSame('panadero', $res['body']['data']['nombre_usuario']);
        $this->assertSame('empleado', $res['body']['data']['rol']);
        $this->assertTrue($res['body']['data']['activo']);
        $this->assertStringNotContainsString('password_hash', (string) json_encode($res['body']));
        $this->assertStringNotContainsString($nueva, (string) json_encode($res['body']));
        $this->assertTrue(password_verify($nueva, $this->hashEnBase($id)));
        $this->assertFalse(password_verify('Panadero2026*', $this->hashEnBase($id)));

        $loginViejo = Api::llamar('POST', '/auth/login', [
            'nombre_usuario' => 'panadero',
            'password' => 'Panadero2026*',
        ]);
        $this->assertSame(401, $loginViejo['status']);

        $loginNuevo = Api::llamar('POST', '/auth/login', [
            'nombre_usuario' => 'panadero',
            'password' => $nueva,
        ]);
        $this->assertSame(200, $loginNuevo['status']);
        $me = Api::llamar('GET', '/auth/me', [], $loginNuevo['body']['data']['token']);
        $this->assertSame(200, $me['status']);
        $this->assertSame('empleado', $me['body']['data']['rol']);

        $corta = Api::llamar('PUT', '/usuarios/' . $id, ['password' => '1234567'], $token);
        $this->assertSame(422, $corta['status']);
        $this->assertSame('VALIDACION', $corta['body']['error']['codigo']);
        $this->assertArrayHasKey('password', $corta['body']['error']['detalles']);
        $this->assertTrue(password_verify($nueva, $this->hashEnBase($id)));

        $rolMal = Api::llamar('PUT', '/usuarios/' . $id, ['rol' => 'admin'], $token);
        $this->assertSame(422, $rolMal['status']);
        $this->assertSame('VALIDACION', $rolMal['body']['error']['codigo']);

        $activoTexto = Api::llamar('PUT', '/usuarios/' . $id, ['activo' => 'false'], $token);
        $this->assertSame(422, $activoTexto['status']);
        $this->assertSame('VALIDACION', $activoTexto['body']['error']['codigo']);

        $vacio = Api::llamar('PUT', '/usuarios/' . $id, [], $token);
        $this->assertSame(200, $vacio['status']);
        $this->assertSame('empleado', $vacio['body']['data']['rol']);
        $this->assertTrue($vacio['body']['data']['activo']);
    }

    public function test_RN03_desactivar_usuario_hace_que_su_token_reciba_401(): void
    {
        $admin = Api::tokenPara('admin');
        $creado = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => 'temporal_01',
            'password' => 'Temporal123',
            'rol' => 'empleado',
        ], $admin);
        $this->assertSame(201, $creado['status']);
        $id = (int) $creado['body']['data']['id'];

        $login = Api::llamar('POST', '/auth/login', [
            'nombre_usuario' => 'temporal_01',
            'password' => 'Temporal123',
        ]);
        $tokenUsuario = $login['body']['data']['token'];
        $meAntes = Api::llamar('GET', '/auth/me', [], $tokenUsuario);
        $this->assertSame(200, $meAntes['status']);

        $baja = Api::llamar('PUT', '/usuarios/' . $id, ['activo' => false], $admin);
        $this->assertSame(200, $baja['status']);
        $this->assertFalse($baja['body']['data']['activo']);

        $meDespues = Api::llamar('GET', '/auth/me', [], $tokenUsuario);
        $this->assertSame(401, $meDespues['status']);
        $this->assertSame('USUARIO_INACTIVO', $meDespues['body']['error']['codigo']);

        $lista = Api::llamar('GET', '/usuarios', [], $tokenUsuario);
        $this->assertSame(401, $lista['status']);
        $this->assertSame('USUARIO_INACTIVO', $lista['body']['error']['codigo']);

        $sigue = $this->pdo()->prepare('SELECT activo FROM usuarios WHERE id = :id');
        $sigue->execute(['id' => $id]);
        $this->assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios WHERE nombre_usuario = \'temporal_01\'')->fetchColumn());
        $this->assertSame(0, (int) $sigue->fetchColumn());
    }

    public function test_RN06_desactivar_o_cambiar_rol_del_ultimo_administrador_da_409(): void
    {
        $token = Api::tokenPara('admin');
        $id = $this->idPorNombre($token, 'admin');

        $desactivar = Api::llamar('PUT', '/usuarios/' . $id, ['activo' => false], $token);
        $this->assertSame(409, $desactivar['status']);
        $this->assertSame('ULTIMO_ADMINISTRADOR', $desactivar['body']['error']['codigo']);

        $cambiarRol = Api::llamar('PUT', '/usuarios/' . $id, ['rol' => 'empleado'], $token);
        $this->assertSame(409, $cambiarRol['status']);
        $this->assertSame('ULTIMO_ADMINISTRADOR', $cambiarRol['body']['error']['codigo']);

        $ambos = Api::llamar('PUT', '/usuarios/' . $id, ['rol' => 'panadero', 'activo' => false], $token);
        $this->assertSame(409, $ambos['status']);
        $this->assertSame('ULTIMO_ADMINISTRADOR', $ambos['body']['error']['codigo']);

        $fila = $this->pdo()->query('SELECT rol, activo FROM usuarios WHERE nombre_usuario = \'admin\'')->fetch();
        $this->assertIsArray($fila);
        $this->assertSame('administrador', $fila['rol']);
        $this->assertSame(1, (int) $fila['activo']);

        $login = Api::llamar('POST', '/auth/login', [
            'nombre_usuario' => 'admin',
            'password' => 'Admin2026*',
        ]);
        $this->assertSame(200, $login['status']);

        $password = Api::llamar('PUT', '/usuarios/' . $id, ['password' => 'AdminNuevo1'], $token);
        $this->assertSame(200, $password['status']);
        $this->assertSame('administrador', $password['body']['data']['rol']);
        $this->assertTrue($password['body']['data']['activo']);
        $this->assertStringNotContainsString('password_hash', (string) json_encode($password['body']));
    }

    public function test_RN06_otro_administrador_activo_permite_el_cambio_y_protege_al_ultimo(): void
    {
        $token = Api::tokenPara('admin');
        $idAdmin = $this->idPorNombre($token, 'admin');

        $segundo = Api::llamar('POST', '/usuarios', [
            'nombre_usuario' => 'admin_dos',
            'password' => 'AdminDos123',
            'rol' => 'administrador',
        ], $token);
        $this->assertSame(201, $segundo['status']);
        $idSegundo = (int) $segundo['body']['data']['id'];

        $bajaPrimero = Api::llamar('PUT', '/usuarios/' . $idAdmin, ['activo' => false], $token);
        $this->assertSame(200, $bajaPrimero['status']);
        $this->assertFalse($bajaPrimero['body']['data']['activo']);

        $me = Api::llamar('GET', '/auth/me', [], $token);
        $this->assertSame(401, $me['status']);
        $this->assertSame('USUARIO_INACTIVO', $me['body']['error']['codigo']);

        $loginSegundo = Api::llamar('POST', '/auth/login', [
            'nombre_usuario' => 'admin_dos',
            'password' => 'AdminDos123',
        ]);
        $this->assertSame(200, $loginSegundo['status']);
        $tokenSegundo = $loginSegundo['body']['data']['token'];

        $bajaUltimo = Api::llamar('PUT', '/usuarios/' . $idSegundo, ['activo' => false], $tokenSegundo);
        $this->assertSame(409, $bajaUltimo['status']);
        $this->assertSame('ULTIMO_ADMINISTRADOR', $bajaUltimo['body']['error']['codigo']);

        $rolUltimo = Api::llamar('PUT', '/usuarios/' . $idSegundo, ['rol' => 'panadero'], $tokenSegundo);
        $this->assertSame(409, $rolUltimo['status']);
        $this->assertSame('ULTIMO_ADMINISTRADOR', $rolUltimo['body']['error']['codigo']);

        $fila = $this->pdo()->prepare('SELECT rol, activo FROM usuarios WHERE id = :id');
        $fila->execute(['id' => $idSegundo]);
        $estado = $fila->fetch();
        $this->assertIsArray($estado);
        $this->assertSame('administrador', $estado['rol']);
        $this->assertSame(1, (int) $estado['activo']);

        $idEmpleado = $this->idPorNombre($tokenSegundo, 'empleado');
        $bajaEmpleado = Api::llamar('PUT', '/usuarios/' . $idEmpleado, ['rol' => 'panadero', 'activo' => false], $tokenSegundo);
        $this->assertSame(200, $bajaEmpleado['status']);
        $this->assertSame('panadero', $bajaEmpleado['body']['data']['rol']);
        $this->assertFalse($bajaEmpleado['body']['data']['activo']);
    }

    public function test_RNF09_sin_token_401_y_empleado_o_panadero_403_sin_escribir(): void
    {
        $antes = (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
        $cuerpo = [
            'nombre_usuario' => 'intruso_01',
            'password' => 'Intruso1234',
            'rol' => 'administrador',
        ];

        $sinTokenLista = Api::llamar('GET', '/usuarios');
        $this->assertSame(401, $sinTokenLista['status']);
        $this->assertSame('TOKEN_INVALIDO', $sinTokenLista['body']['error']['codigo']);

        $sinTokenAlta = Api::llamar('POST', '/usuarios', $cuerpo);
        $this->assertSame(401, $sinTokenAlta['status']);
        $this->assertSame('TOKEN_INVALIDO', $sinTokenAlta['body']['error']['codigo']);

        $sinTokenPut = Api::llamar('PUT', '/usuarios/1', ['activo' => false]);
        $this->assertSame(401, $sinTokenPut['status']);
        $this->assertSame('TOKEN_INVALIDO', $sinTokenPut['body']['error']['codigo']);

        foreach (['empleado', 'panadero'] as $rol) {
            $token = Api::tokenPara($rol);

            $lista = Api::llamar('GET', '/usuarios', [], $token);
            $this->assertSame(403, $lista['status'], $rol);
            $this->assertSame('SIN_PERMISO', $lista['body']['error']['codigo'], $rol);

            $alta = Api::llamar('POST', '/usuarios', $cuerpo, $token);
            $this->assertSame(403, $alta['status'], $rol);
            $this->assertSame('SIN_PERMISO', $alta['body']['error']['codigo'], $rol);

            $edicion = Api::llamar('PUT', '/usuarios/2', ['activo' => false], $token);
            $this->assertSame(403, $edicion['status'], $rol);
            $this->assertSame('SIN_PERMISO', $edicion['body']['error']['codigo'], $rol);
        }

        $despues = (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
        $this->assertSame($antes, $despues);
        $activo = (int) $this->pdo()->query('SELECT activo FROM usuarios WHERE id = 2')->fetchColumn();
        $this->assertSame(1, $activo);

        $admin = Api::llamar('GET', '/usuarios', [], Api::tokenPara('admin'));
        $this->assertSame(200, $admin['status']);
    }

    public function test_RF015_usuario_inexistente_da_404_y_no_hay_borrado(): void
    {
        $token = Api::tokenPara('admin');

        $ausente = Api::llamar('PUT', '/usuarios/99999', ['activo' => false], $token);
        $this->assertSame(404, $ausente['status']);
        $this->assertSame('NO_ENCONTRADO', $ausente['body']['error']['codigo']);

        $idCero = Api::llamar('PUT', '/usuarios/0', ['activo' => false], $token);
        $this->assertSame(404, $idCero['status']);
        $this->assertSame('RUTA_NO_ENCONTRADA', $idCero['body']['error']['codigo']);

        $borrado = Api::llamar('DELETE', '/usuarios/2', [], $token);
        $this->assertSame(405, $borrado['status']);
        $this->assertSame('METODO_NO_PERMITIDO', $borrado['body']['error']['codigo']);
        $this->assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM usuarios WHERE id = 2')->fetchColumn());
    }

    /**
     * @param array<string, mixed> $usuario
     */
    private function assertMismaFormaPublica(array $usuario): void
    {
        $this->assertSame(['id', 'nombre_usuario', 'rol', 'activo'], array_keys($usuario));
        $this->assertIsInt($usuario['id']);
        $this->assertIsString($usuario['nombre_usuario']);
        $this->assertContains($usuario['rol'], ['administrador', 'empleado', 'panadero']);
        $this->assertIsBool($usuario['activo']);
    }

    private function idPorNombre(string $token, string $nombre): int
    {
        $res = Api::llamar('GET', '/usuarios', [], $token, ['por_pagina' => '100']);
        $this->assertSame(200, $res['status']);

        foreach ($res['body']['data']['items'] as $item) {
            if ($item['nombre_usuario'] === $nombre) {
                return (int) $item['id'];
            }
        }

        $this->fail('No apareció el usuario ' . $nombre);
    }

    private function hashEnBase(int $id): string
    {
        $stmt = $this->pdo()->prepare('SELECT password_hash FROM usuarios WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $hash = $stmt->fetchColumn();
        $this->assertIsString($hash);

        return $hash;
    }
}
