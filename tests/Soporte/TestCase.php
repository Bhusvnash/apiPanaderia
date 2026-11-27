<?php

declare(strict_types=1);

namespace Tests\Soporte;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\Env;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

abstract class TestCase extends PhpUnitTestCase
{
    private static bool $baseAsegurada = false;

    protected function setUp(): void
    {
        parent::setUp();

        $raiz = dirname(__DIR__, 2);
        $envTesting = $raiz . '/.env.testing';
        Env::cargar(is_file($envTesting) ? $envTesting : $raiz . '/.env.testing.example');

        $_ENV['APP_ENV'] = 'testing';
        Contenedor::limpiar();
        Db::desconectar();

        self::asegurarBaseDeDatos();
        $this->reiniciarEsquemaLimpio();
    }

    public static function asegurarBaseInicial(string $raiz): void
    {
        self::asegurarBaseDeDatos();
        $pdo = Db::conectar();
        $existe = $pdo->query("SHOW TABLES LIKE 'usuarios'")->fetchColumn();
        if ($existe === false) {
            self::ejecutarSqlEnPdo($pdo, $raiz . '/database/esquema_panaderia.sql');
        }
        Db::desconectar();
    }

    protected function tearDown(): void
    {
        Contenedor::limpiar();
        Db::desconectar();
        parent::tearDown();
    }

    protected function pdo(): \PDO
    {
        return Db::conectar();
    }

    protected function cargarDatosPrueba(): void
    {
        $ruta = dirname(__DIR__, 2) . '/database/datos_prueba.sql';
        $this->ejecutarArchivoSql($ruta);
    }

    private static function asegurarBaseDeDatos(): void
    {
        if (self::$baseAsegurada) {
            return;
        }

        $host = (string) Env::get('DB_HOST', '127.0.0.1');
        $port = (string) Env::get('DB_PORT', '3306');
        $dbname = (string) Env::get('DB_NAME', 'panaderia_test');
        $user = (string) Env::get('DB_USER', 'root');
        $pass = (string) Env::get('DB_PASS', '');

        $pdo = new \PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        self::$baseAsegurada = true;
    }

    private function reiniciarEsquemaLimpio(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec(
            'DROP TABLE IF EXISTS movimientos_stock, pagos, detalle_venta, ventas,
             pedidos_encargo, cajas, ingresos_stock, productos, usuarios'
        );
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $rutaEsquema = dirname(__DIR__, 2) . '/database/esquema_panaderia.sql';
        $this->ejecutarArchivoSql($rutaEsquema);
    }

    private function ejecutarArchivoSql(string $ruta): void
    {
        self::ejecutarSqlEnPdo($this->pdo(), $ruta);
    }

    private static function ejecutarSqlEnPdo(\PDO $pdo, string $ruta): void
    {
        $contenido = file_get_contents($ruta);
        if ($contenido === false) {
            throw new \RuntimeException("No se pudo leer el archivo SQL: {$ruta}");
        }

        $lineas = preg_split('/\R/', $contenido) ?: [];
        $limpias = [];
        foreach ($lineas as $linea) {
            $trim = ltrim($linea);
            if ($trim === '' || str_starts_with($trim, '--')) {
                continue;
            }
            $limpias[] = $linea;
        }

        $sentencias = explode(";\n", implode("\n", $limpias));

        foreach ($sentencias as $sql) {
            $sql = trim($sql, " \t\n\r\0\x0B;");
            if ($sql === '') {
                continue;
            }
            $pdo->exec($sql);
        }
    }
}
