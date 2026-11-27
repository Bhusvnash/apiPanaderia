<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\HttpError;
use App\Core\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function test_RNF27_rechaza_cuerpo_mayor_a_1_mb_con_413(): void
    {
        $cuerpo11Mb = str_repeat('a', (int) (1.1 * 1024 * 1024));
        $request = new Request('POST', '/productos', [], [], $cuerpo11Mb);

        try {
            $request->json();
            $this->fail('Se esperaba HttpError 413.');
        } catch (HttpError $e) {
            $this->assertSame(413, $e->status());
            $this->assertSame('CUERPO_DEMASIADO_GRANDE', $e->codigo());
        }
    }

    public function test_rechaza_json_invalido_con_400(): void
    {
        $request = new Request('POST', '/productos', [], [], '{"nombre": "pan",');

        try {
            $request->json();
            $this->fail('Se esperaba HttpError 400.');
        } catch (HttpError $e) {
            $this->assertSame(400, $e->status());
            $this->assertSame('JSON_INVALIDO', $e->codigo());
        }
    }

    public function test_rechaza_json_escalar_con_400(): void
    {
        $request = new Request('POST', '/productos', [], [], '"solo_texto"');

        try {
            $request->json();
            $this->fail('Se esperaba HttpError 400.');
        } catch (HttpError $e) {
            $this->assertSame(400, $e->status());
            $this->assertSame('JSON_INVALIDO', $e->codigo());
        }
    }

    public function test_cuerpo_vacio_devuelve_arreglo_vacio_y_json_valido_decodifica(): void
    {
        $vacio = new Request('POST', '/auth/logout');
        $this->assertSame([], $vacio->json());

        $valido = new Request('POST', '/auth/login', ['debug' => '1'], [], '{"nombre_usuario":"admin"}');
        $this->assertSame(['nombre_usuario' => 'admin'], $valido->json());
        $this->assertSame('1', $valido->query('debug'));
        $this->assertNull($valido->query('inexistente'));
    }

    public function test_lee_authorization_desde_server_y_redirect_http_authorization(): void
    {
        $cabeceras1 = Request::extraerCabeceras(['HTTP_AUTHORIZATION' => 'Bearer tok1']);
        $this->assertSame('Bearer tok1', $cabeceras1['authorization'] ?? null);

        $cabeceras2 = Request::extraerCabeceras(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer tok2']);
        $this->assertSame('Bearer tok2', $cabeceras2['authorization'] ?? null);

        $req = new Request('GET', '/auth/me', [], ['Authorization' => 'Bearer tok3']);
        $this->assertSame('Bearer tok3', $req->cabecera('authorization'));
        $this->assertSame('Bearer tok3', $req->cabecera('AUTHORIZATION'));
    }
}
