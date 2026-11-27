<?php

declare(strict_types=1);

namespace App\Core;

final class Contenedor
{
    /** @var array<class-string, object> */
    private static array $instancias = [];

    /**
     * @template T of object
     * @param class-string<T> $clase
     * @return T
     */
    public static function get(string $clase): object
    {
        if (!isset(self::$instancias[$clase])) {
            self::$instancias[$clase] = new $clase();
        }

        /** @var T */
        return self::$instancias[$clase];
    }

    /**
     * @template T of object
     * @param class-string<T> $clase
     * @param T $instancia
     */
    public static function set(string $clase, object $instancia): void
    {
        self::$instancias[$clase] = $instancia;
    }

    /**
     * Indica si una clase tiene una instancia registrada (no instancia una nueva).
     *
     * @param class-string|string $clase
     */
    public static function tiene(string $clase): bool
    {
        return isset(self::$instancias[$clase]);
    }

    public static function limpiar(): void
    {
        self::$instancias = [];
    }
}
