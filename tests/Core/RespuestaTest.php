<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\Respuesta;
use PHPUnit\Framework\TestCase;

final class RespuestaTest extends TestCase
{
    protected function setUp(): void
    {
        $_ENV['APP_ENV'] = 'testing';
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_ENV']);
    }

    public function test_RNF34_formato_ok_y_creado(): void
    {
        $resOk = Respuesta::ok(['id' => 10]);
        $this->assertSame(200, $resOk['status']);
        $this->assertSame('application/json; charset=utf-8', $resOk['headers']['Content-Type']);
        $this->assertSame(['ok' => true, 'data' => ['id' => 10]], $resOk['body']);

        $resCreado = Respuesta::creado(['id' => 11]);
        $this->assertSame(201, $resCreado['status']);
        $this->assertSame(['ok' => true, 'data' => ['id' => 11]], $resCreado['body']);
    }

    public function test_RNF34_formato_error(): void
    {
        $res = Respuesta::error(422, 'VALIDACION', 'Datos inválidos.', ['nombre' => 'Es obligatorio.']);

        $this->assertSame(422, $res['status']);
        $this->assertSame('application/json; charset=utf-8', $res['headers']['Content-Type']);
        $this->assertSame([
            'ok' => false,
            'error' => [
                'codigo' => 'VALIDACION',
                'mensaje' => 'Datos inválidos.',
                'detalles' => ['nombre' => 'Es obligatorio.'],
            ],
        ], $res['body']);
    }
}
