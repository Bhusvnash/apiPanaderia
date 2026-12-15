<?php

declare(strict_types=1);

namespace Tests\Transversal;

use App\Core\Env;
use Tests\Soporte\TestCase;

final class HttpHumoTest extends TestCase
{
    public function test_front_controller_http_cors_options_auth_y_login(): void
    {
        $raiz = dirname(__DIR__, 2);

        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            $this->fail("No se pudo reservar puerto local: {$errstr}");
        }
        $nombre = stream_socket_get_name($sock, false);
        fclose($sock);
        if (!is_string($nombre) || !str_contains($nombre, ':')) {
            $this->fail('No se pudo determinar el puerto libre.');
        }
        [, $puerto] = explode(':', $nombre, 2);

        $envProceso = $this->construirEnvProceso($raiz);
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$puerto}", '-t', $raiz . '/public'];
        $descriptores = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open($cmd, $descriptores, $pipes, $raiz, $envProceso);
        $this->assertIsResource($proc, 'No se pudo iniciar el servidor embebido PHP.');
        fclose($pipes[0]);

        try {
            $baseUrl = "http://127.0.0.1:{$puerto}";
            $this->esperarServidor('127.0.0.1', (int) $puerto);

            // 1. Preflight CORS OPTIONS /api/auth/login -> 204
            $resOptions = $this->peticionHttp(
                'OPTIONS',
                $baseUrl . '/api/auth/login',
                '',
                ['Origin: http://localhost:5173']
            );
            $this->assertSame(204, $resOptions['status']);
            $this->assertSame('http://localhost:5173', $resOptions['headers']['access-control-allow-origin'] ?? null);
            $this->assertSame('true', $resOptions['headers']['access-control-allow-credentials'] ?? null);

            // 2. GET /api/auth/me sin token -> 401 JSON
            $resMe = $this->peticionHttp('GET', $baseUrl . '/api/auth/me');
            $this->assertSame(401, $resMe['status']);
            $this->assertSame('application/json; charset=utf-8', $resMe['headers']['content-type'] ?? null);
            $bodyMe = json_decode($resMe['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertFalse($bodyMe['ok']);
            $this->assertSame('TOKEN_INVALIDO', $bodyMe['error']['codigo']);

            // 3. POST /api/auth/login válido -> 200 + token
            $resLogin = $this->peticionHttp(
                'POST',
                $baseUrl . '/api/auth/login',
                json_encode(['nombre_usuario' => 'admin', 'password' => 'Admin2026*'], JSON_THROW_ON_ERROR),
                ['Content-Type: application/json']
            );
            $this->assertSame(200, $resLogin['status']);
            $bodyLogin = json_decode($resLogin['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue($bodyLogin['ok']);
            $this->assertNotEmpty($bodyLogin['data']['token']);
        } finally {
            proc_terminate($proc);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
    }

    /**
     * @return array<string, string>
     */
    private function construirEnvProceso(string $raiz): array
    {
        $env = [];
        foreach (getenv() as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $env[$k] = $v;
            }
        }

        $claves = [
            'DB_HOST',
            'DB_PORT',
            'DB_NAME',
            'DB_USER',
            'DB_PASS',
            'JWT_SECRET',
            'JWT_TTL_HORAS',
            'BASE_INICIAL_CAJA',
        ];
        foreach ($claves as $clave) {
            $val = Env::get($clave);
            if ($val !== null) {
                $env[$clave] = (string) $val;
            }
        }

        // Si .env.testing no definió DB_PASS, fijar cadena vacía para que Env::cargar no lea .env local.
        if (!array_key_exists('DB_PASS', $env)) {
            $env['DB_PASS'] = '';
        }

        $env['APP_ENV'] = 'local';
        $env['CORS_ORIGIN'] = 'http://localhost:5173';

        if (!isset($env['JWT_SECRET']) || strlen($env['JWT_SECRET']) < 32) {
            $env['JWT_SECRET'] = 'secreto_de_pruebas_phpunit_32_caracteres_minimos';
        }
        if (!isset($env['DB_NAME']) || $env['DB_NAME'] === '') {
            $env['DB_NAME'] = 'panaderia_test';
        }

        return $env;
    }

    private function esperarServidor(string $host, int $puerto): void
    {
        $limite = microtime(true) + 3.0;
        while (microtime(true) < $limite) {
            $conn = @fsockopen($host, $puerto, $errno, $errstr, 0.1);
            if (is_resource($conn)) {
                fclose($conn);
                return;
            }
            usleep(50000);
        }

        $this->fail("El servidor embebido no respondió en {$host}:{$puerto}.");
    }

    /**
     * @param array<int, string> $cabecerasExtra
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function peticionHttp(string $metodo, string $url, string $cuerpo = '', array $cabecerasExtra = []): array
    {
        $contexto = stream_context_create([
            'http' => [
                'method' => $metodo,
                'header' => implode("\r\n", $cabecerasExtra),
                'content' => $cuerpo,
                'ignore_errors' => true,
                'timeout' => 5.0,
            ],
        ]);

        $body = file_get_contents($url, false, $contexto);
        if ($body === false) {
            $this->fail("Error al realizar petición {$metodo} {$url}");
        }

        $status = 0;
        $headers = [];
        $respuestaCabeceras = $http_response_header ?? [];
        foreach ($respuestaCabeceras as $indice => $linea) {
            if ($indice === 0 && preg_match('/^HTTP\/\S+\s+(\d{3})/', $linea, $m) === 1) {
                $status = (int) $m[1];
                continue;
            }
            $pos = strpos($linea, ':');
            if ($pos !== false) {
                $nombre = strtolower(trim(substr($linea, 0, $pos)));
                $valor = trim(substr($linea, $pos + 1));
                $headers[$nombre] = $valor;
            }
        }

        return [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
        ];
    }
}
