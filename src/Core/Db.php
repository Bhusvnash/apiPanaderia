<?php

declare(strict_types=1);

namespace App\Core;

final class Db
{
    private static ?\PDO $pdo = null;

    public static function conectar(): \PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $host = (string) Env::get('DB_HOST', '127.0.0.1');
        $port = (string) Env::get('DB_PORT', '3306');
        $dbname = (string) Env::get('DB_NAME', 'panaderia');
        $user = (string) Env::get('DB_USER', 'root');
        $pass = (string) Env::get('DB_PASS', '');

        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";

        $pdo = new \PDO($dsn, $user, $pass, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_PERSISTENT => false,
        ]);

        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec("SET time_zone = '-05:00'");

        self::$pdo = $pdo;

        return self::$pdo;
    }

    public static function transaccion(callable $fn): mixed
    {
        $pdo = self::conectar();
        $pdo->beginTransaction();

        try {
            $resultado = $fn($pdo);
            $pdo->commit();

            return $resultado;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    public static function enTransaccion(): bool
    {
        if (self::$pdo === null) {
            return false;
        }

        return self::$pdo->inTransaction();
    }

    public static function establecerPdo(?\PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function desconectar(): void
    {
        self::$pdo = null;
    }
}
