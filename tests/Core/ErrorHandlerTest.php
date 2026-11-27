<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\Env;
use App\Core\ErrorHandler;
use App\Core\Logger;
use PHPUnit\Framework\TestCase;

final class ErrorHandlerTest extends TestCase
{
    private string $logDir;

    protected function setUp(): void
    {
        $_ENV['APP_ENV'] = 'testing';
        $this->logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'apipanaderia_err_logs_' . uniqid('', true);
        Logger::establecerDirectorio($this->logDir);
    }

    protected function tearDown(): void
    {
        Logger::establecerDirectorio(null);
        unset($_ENV['APP_ENV']);
        Env::limpiar();

        if (is_dir($this->logDir)) {
            $archivos = glob($this->logDir . DIRECTORY_SEPARATOR . '*') ?: [];
            foreach ($archivos as $archivo) {
                @unlink($archivo);
            }
            @rmdir($this->logDir);
        }
    }

    public function test_mapea_codigos_pdo_conocidos(): void
    {
        $duplicado = ErrorHandler::desdePdo($this->crearPdoException('23000', 1062, 'Duplicate entry'));
        $this->assertSame(409, $duplicado->status());
        $this->assertSame('DUPLICADO', $duplicado->codigo());

        $fkDelete = ErrorHandler::desdePdo($this->crearPdoException('23000', 1451, 'Cannot delete'));
        $this->assertSame(409, $fkDelete->status());
        $this->assertSame('REFERENCIA_INVALIDA', $fkDelete->codigo());

        $fkInsert = ErrorHandler::desdePdo($this->crearPdoException('23000', 1452, 'Cannot add'));
        $this->assertSame(409, $fkInsert->status());
        $this->assertSame('REFERENCIA_INVALIDA', $fkInsert->codigo());

        $deadlock = ErrorHandler::desdePdo($this->crearPdoException('40001', 1213, 'Deadlock found'));
        $this->assertSame(503, $deadlock->status());
        $this->assertSame('REINTENTAR', $deadlock->codigo());

        $lockWait = ErrorHandler::desdePdo($this->crearPdoException('HY000', 1205, 'Lock wait timeout'));
        $this->assertSame(503, $lockWait->status());
        $this->assertSame('REINTENTAR', $lockWait->codigo());
    }

    public function test_RNF12_error_500_no_filtra_sql_ni_rutas_y_registra_en_log(): void
    {
        $pdoEx = $this->crearPdoException(
            '42S22',
            1054,
            "SQLSTATE[42S22]: Unknown column 'secreto' in /var/www/src/Modules/Ventas/VentasRepository.php"
        );

        $respuesta = ErrorHandler::manejar($pdoEx, '/ventas', 7);

        $this->assertSame(500, $respuesta['status']);
        $this->assertFalse($respuesta['body']['ok']);
        $this->assertSame('ERROR_INTERNO', $respuesta['body']['error']['codigo']);

        $jsonRespuesta = json_encode($respuesta['body'], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SQLSTATE', $jsonRespuesta);
        $this->assertStringNotContainsString('Unknown column', $jsonRespuesta);
        $this->assertStringNotContainsString('/var/www', $jsonRespuesta);
        $this->assertStringNotContainsString('VentasRepository.php', $jsonRespuesta);

        $archivos = glob($this->logDir . DIRECTORY_SEPARATOR . 'app-*.log') ?: [];
        $this->assertCount(1, $archivos);
        $contenidoLog = (string) file_get_contents($archivos[0]);
        $this->assertStringContainsString('Unknown column', $contenidoLog);
        $this->assertStringContainsString('/ventas', $contenidoLog);
    }

    private function crearPdoException(string $sqlState, int $driverCode, string $mensaje): \PDOException
    {
        $e = new \PDOException($mensaje);
        $e->errorInfo = [$sqlState, $driverCode, $mensaje];

        return $e;
    }
}
