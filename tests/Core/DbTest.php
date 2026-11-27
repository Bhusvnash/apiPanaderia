<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\Db;
use PHPUnit\Framework\TestCase;

final class DbTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('CREATE TABLE prueba (id INTEGER PRIMARY KEY, nombre TEXT)');
        Db::establecerPdo($this->pdo);
    }

    protected function tearDown(): void
    {
        Db::desconectar();
    }

    public function test_en_transaccion_es_fiel_y_confirma_en_exito(): void
    {
        $this->assertFalse(Db::enTransaccion());

        $estadoDentro = null;
        $resultado = Db::transaccion(function (\PDO $pdo) use (&$estadoDentro): int {
            $estadoDentro = Db::enTransaccion();
            $pdo->exec("INSERT INTO prueba (nombre) VALUES ('pan')");

            return 42;
        });

        $this->assertTrue($estadoDentro);
        $this->assertFalse(Db::enTransaccion());
        $this->assertSame(42, $resultado);

        $filas = $this->pdo->query('SELECT COUNT(*) AS c FROM prueba')->fetch();
        $this->assertSame(1, (int) $filas['c']);
    }

    public function test_transaccion_hace_rollback_y_relanza_ante_excepcion(): void
    {
        $excepcionCapturada = false;

        try {
            Db::transaccion(function (\PDO $pdo): void {
                $pdo->exec("INSERT INTO prueba (nombre) VALUES ('croissant')");
                throw new \RuntimeException('Fallo simulado');
            });
        } catch (\RuntimeException $e) {
            $excepcionCapturada = true;
            $this->assertSame('Fallo simulado', $e->getMessage());
        }

        $this->assertTrue($excepcionCapturada);
        $this->assertFalse(Db::enTransaccion());

        $filas = $this->pdo->query('SELECT COUNT(*) AS c FROM prueba')->fetch();
        $this->assertSame(0, (int) $filas['c']);
    }
}
