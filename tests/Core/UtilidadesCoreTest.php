<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\Contenedor;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Paginacion;
use App\Core\Request;
use PHPUnit\Framework\TestCase;

final class UtilidadesCoreTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'apipanaderia_utils_' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        Env::limpiar();
        Logger::establecerDirectorio(null);
        Contenedor::limpiar();

        if (is_dir($this->tempDir)) {
            $archivos = glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [];
            foreach ($archivos as $archivo) {
                @unlink($archivo);
            }
            @rmdir($this->tempDir);
        }
    }

    public function test_env_carga_y_respeta_existentes(): void
    {
        $_ENV['EXISTENTE_TEST'] = 'original';
        $archivoEnv = $this->tempDir . DIRECTORY_SEPARATOR . '.env';
        file_put_contents($archivoEnv, "# comentario\nEXISTENTE_TEST=nuevo\nNUEVA_VAR=\"hola mundo\"\n");

        Env::cargar($archivoEnv);

        $this->assertSame('original', Env::get('EXISTENTE_TEST'));
        $this->assertSame('hola mundo', Env::get('NUEVA_VAR'));
        $this->assertSame('defecto', Env::get('NO_EXISTE', 'defecto'));

        unset($_ENV['EXISTENTE_TEST']);
    }

    public function test_RNF32_logger_no_guarda_contrasenas_ni_tokens(): void
    {
        Logger::establecerDirectorio($this->tempDir);

        Logger::error('Fallo con Bearer eyJhbGciOiJIUzI1NiJ9.abc.def', [
            'usuario_id' => 5,
            'password' => 'SuperSecreta123',
            'token' => 'tok_123456',
            'anidado' => [
                'jwt_secret' => 'secreto_largo',
                'campo_ok' => 'visible',
            ],
        ]);

        $archivos = glob($this->tempDir . DIRECTORY_SEPARATOR . 'app-*.log') ?: [];
        $this->assertCount(1, $archivos);
        $contenido = (string) file_get_contents($archivos[0]);

        $this->assertStringNotContainsString('SuperSecreta123', $contenido);
        $this->assertStringNotContainsString('tok_123456', $contenido);
        $this->assertStringNotContainsString('secreto_largo', $contenido);
        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $contenido);
        $this->assertStringContainsString('[REDACTADO]', $contenido);
        $this->assertStringContainsString('visible', $contenido);
    }

    public function test_contenedor_retorna_singleton_perezoso(): void
    {
        $a = Contenedor::get(\stdClass::class);
        $b = Contenedor::get(\stdClass::class);

        $this->assertSame($a, $b);
    }

    public function test_RNF25_paginacion_defecto_y_maximo(): void
    {
        if (!class_exists(Request::class, false)) {
            eval('namespace App\Core; class Request { public function __construct(private array $q = []) {} public function query(string $k, mixed $defecto = null): mixed { return $this->q[$k] ?? $defecto; } }');
        }

        $reqDefecto = new Request([]);
        $pagDefecto = Paginacion::desde($reqDefecto);
        $this->assertSame(['pagina' => 1, 'por_pagina' => 20, 'offset' => 0], $pagDefecto);

        $reqMaximo = new Request(['pagina' => '3', 'por_pagina' => '500']);
        $pagMaximo = Paginacion::desde($reqMaximo);
        $this->assertSame(['pagina' => 3, 'por_pagina' => 100, 'offset' => 200], $pagMaximo);

        $envuelto = Paginacion::envolver([['id' => 1]], 134, $pagDefecto);
        $this->assertSame([
            'items' => [['id' => 1]],
            'pagina' => 1,
            'por_pagina' => 20,
            'total' => 134,
        ], $envuelto);

        $reqExtrema = new Request(['pagina' => '99999999999999999', 'por_pagina' => '100']);
        $pagExtrema = Paginacion::desde($reqExtrema);
        $this->assertIsInt($pagExtrema['offset']);
        $this->assertGreaterThan(0, $pagExtrema['offset']);
    }
}
