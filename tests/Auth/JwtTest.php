<?php

declare(strict_types=1);

namespace Tests\Auth;

use App\Core\Env;
use App\Core\HttpError;
use App\Core\Jwt;
use Firebase\JWT\JWT as FirebaseJwt;
use PHPUnit\Framework\TestCase;

final class JwtTest extends TestCase
{
    private string $secreto = 'secreto_de_pruebas_phpunit_32_caracteres_minimos';

    protected function setUp(): void
    {
        $_ENV['JWT_SECRET'] = $this->secreto;
        $_ENV['JWT_TTL_HORAS'] = '8';
    }

    protected function tearDown(): void
    {
        unset($_ENV['JWT_SECRET'], $_ENV['JWT_TTL_HORAS']);
        Env::limpiar();
    }

    public function test_RN02_emite_y_verifica_token_hs256_valido(): void
    {
        $emitido = Jwt::emitir(1, 'administrador');

        $this->assertNotEmpty($emitido['token']);
        $this->assertNotEmpty($emitido['expira_en']);

        $claims = Jwt::verificar($emitido['token']);
        $this->assertSame(1, (int) $claims['sub']);
        $this->assertSame('administrador', $claims['rol']);
        $this->assertArrayHasKey('iat', $claims);
        $this->assertArrayHasKey('exp', $claims);
    }

    public function test_RNF10_rechaza_firma_alterada(): void
    {
        $emitido = Jwt::emitir(1, 'administrador');
        $partes = explode('.', $emitido['token']);
        $firmaAlterada = substr($partes[2], 0, -2) . ($partes[2][-1] === 'a' ? 'bb' : 'aa');
        $tokenAlterado = $partes[0] . '.' . $partes[1] . '.' . $firmaAlterada;

        $this->expectException(HttpError::class);
        $this->expectExceptionCode(401);
        Jwt::verificar($tokenAlterado);
    }

    public function test_RNF10_rechaza_alg_none_y_otro_algoritmo(): void
    {
        $headerNone = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode([
            'sub' => 1,
            'rol' => 'administrador',
            'iat' => time(),
            'exp' => time() + 3600,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $tokenNone = $headerNone . '.' . $payload . '.';

        try {
            Jwt::verificar($tokenNone);
            $this->fail('Se esperaba rechazo de alg: none.');
        } catch (HttpError $e) {
            $this->assertSame(401, $e->status());
            $this->assertSame('TOKEN_INVALIDO', $e->codigo());
        }

        $tokenHs384 = FirebaseJwt::encode(
            ['sub' => 1, 'rol' => 'administrador', 'iat' => time(), 'exp' => time() + 3600],
            $this->secreto,
            'HS384'
        );

        try {
            Jwt::verificar($tokenHs384);
            $this->fail('Se esperaba rechazo de HS384.');
        } catch (HttpError $e) {
            $this->assertSame(401, $e->status());
            $this->assertSame('TOKEN_INVALIDO', $e->codigo());
        }
    }

    public function test_RNF10_rechaza_token_vencido(): void
    {
        $tokenVencido = FirebaseJwt::encode(
            ['sub' => 1, 'rol' => 'administrador', 'iat' => time() - 7200, 'exp' => time() - 60],
            $this->secreto,
            'HS256'
        );

        try {
            Jwt::verificar($tokenVencido);
            $this->fail('Se esperaba rechazo de token vencido.');
        } catch (HttpError $e) {
            $this->assertSame(401, $e->status());
            $this->assertSame('TOKEN_VENCIDO', $e->codigo());
        }
    }
}
