<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\Db;
use App\Core\Env;
use PHPUnit\Framework\TestCase;

final class DbTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $raiz = dirname(__DIR__, 2);
        $envTesting = $raiz . '/.env.testing';
        Env::cargar(is_file($envTesting) ? $envTesting : $raiz . '/.env.testing.example');

        Db::desconectar();
        $this->pdo = Db::conectar();
        $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS prueba_tx');
        $this->pdo->exec(
            'CREATE TEMPORARY TABLE prueba_tx (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                nombre VARCHAR(50) NOT NULL
            ) ENGINE=InnoDB'
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS prueba_tx');
        }
        Db::desconectar();
    }

    public function test_en_transaccion_es_fiel_y_confirma_en_exito(): void
    {
        $this->assertFalse(Db::enTransaccion());

        $estadoDentro = null;
        $resultado = Db::transaccion(function (\PDO $pdo) use (&$estadoDentro): int {
            $estadoDentro = Db::enTransaccion();
            $pdo->exec("INSERT INTO prueba_tx (nombre) VALUES ('pan')");

            return 42;
        });

        $this->assertTrue($estadoDentro);
        $this->assertFalse(Db::enTransaccion());
        $this->assertSame(42, $resultado);

        $filas = $this->pdo->query('SELECT COUNT(*) AS c FROM prueba_tx')->fetch();
        $this->assertSame(1, (int) $filas['c']);
    }

    public function test_transaccion_hace_rollback_y_relanza_ante_excepcion(): void
    {
        $excepcionCapturada = false;

        try {
            Db::transaccion(function (\PDO $pdo): void {
                $pdo->exec("INSERT INTO prueba_tx (nombre) VALUES ('croissant')");
                throw new \RuntimeException('Fallo simulado');
            });
        } catch (\RuntimeException $e) {
            $excepcionCapturada = true;
            $this->assertSame('Fallo simulado', $e->getMessage());
        }

        $this->assertTrue($excepcionCapturada);
        $this->assertFalse(Db::enTransaccion());

        $filas = $this->pdo->query('SELECT COUNT(*) AS c FROM prueba_tx')->fetch();
        $this->assertSame(0, (int) $filas['c']);
    }
}
