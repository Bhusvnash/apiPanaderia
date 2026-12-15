<?php

declare(strict_types=1);

namespace App\Core;

final class ErrorHandler
{
    public static function desdePdo(\PDOException $e, ?string $ruta = null, ?int $usuarioId = null): HttpError
    {
        $codigoDriver = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : (int) $e->getCode();

        return match ($codigoDriver) {
            1062 => new HttpError(409, 'DUPLICADO', 'El registro ya existe.'),
            1451, 1452 => new HttpError(409, 'REFERENCIA_INVALIDA', 'Referencia inválida o registro en uso.'),
            1213, 1205, 1020 => new HttpError(503, 'REINTENTAR', 'El sistema está ocupado, intente nuevamente.'),
            default => self::interno($e, $ruta, $usuarioId),
        };
    }

    public static function manejar(\Throwable $e, ?string $ruta = null, ?int $usuarioId = null): mixed
    {
        if ($e instanceof HttpError) {
            return Respuesta::error($e->status(), $e->codigo(), $e->getMessage(), $e->detalles());
        }

        if ($e instanceof \PDOException) {
            $httpError = self::desdePdo($e, $ruta, $usuarioId);
            return Respuesta::error(
                $httpError->status(),
                $httpError->codigo(),
                $httpError->getMessage(),
                $httpError->detalles()
            );
        }

        Logger::excepcion($e, $ruta, $usuarioId);

        return Respuesta::error(500, 'ERROR_INTERNO', 'Error interno del servidor.');
    }

    private static function interno(\PDOException $e, ?string $ruta, ?int $usuarioId): HttpError
    {
        Logger::excepcion($e, $ruta, $usuarioId);

        return new HttpError(500, 'ERROR_INTERNO', 'Error interno del servidor.');
    }
}
