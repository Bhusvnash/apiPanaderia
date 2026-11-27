<?php

declare(strict_types=1);

namespace App\Modules\Cajas;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\Dinero;
use App\Core\Env;
use App\Core\HttpError;
use App\Core\Paginacion;
use App\Core\Request;
use App\Core\Validador;
use App\Modules\Stock\StockService;
use App\Modules\Ventas\VentasService;

final class CajasService
{
    private const ESTADOS = ['abierta', 'cerrada'];

    // =========================================================================
    // Contrato público para otros módulos (TAREAS.md sección 4)
    // =========================================================================

    /**
     * Devuelve la caja abierta actual o null si no hay ninguna.
     *
     * @return ?array<string, mixed>
     */
    public function cajaAbierta(): ?array
    {
        $fila = $this->repo()->buscarAbierta(false);

        return $fila === null ? null : $this->formatear($fila);
    }

    /**
     * Devuelve la caja abierta actual o lanza 409 CAJA_CERRADA (RN-07).
     *
     * @return array<string, mixed>
     */
    public function cajaAbiertaOFallar(bool $bloquear = false): array
    {
        $fila = $this->repo()->buscarAbierta($bloquear);
        if ($fila === null) {
            throw new HttpError(409, 'CAJA_CERRADA', 'No hay una caja abierta.');
        }

        return $this->formatear($fila);
    }

    // =========================================================================
    // Endpoints RF-04.1, RF-04.2, RF-04.4
    // =========================================================================

    /**
     * RF-04.1 · Consulta la caja abierta actual.
     *
     * @return array<string, mixed>
     */
    public function obtenerActual(): array
    {
        $caja = $this->cajaAbierta();
        if ($caja === null) {
            throw new HttpError(404, 'CAJA_NO_ABIERTA', 'No hay una caja abierta actualmente.');
        }

        $resumen = $this->ventas()->resumenParaArqueo((int) $caja['id']);
        $caja['efectivo_esperado'] = Dinero::sumar($caja['base_inicial'], $resumen['efectivo_cobrado']);

        return $caja;
    }

    /**
     * RF-04.2 · Abre una nueva caja en transacción con bloqueo (RN-08, RN-09, RN-10, RN-36).
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function abrir(array $datos, int $usuarioId): array
    {
        $validado = Validador::validar($datos, [
            'base_inicial' => ['tipo' => 'dinero', 'min' => '0'],
            'reiniciar_preparados' => ['tipo' => 'bool'],
        ]);

        $basePorDefecto = (string) Env::get('BASE_INICIAL_CAJA', '200000');
        $baseInicial = $validado['base_inicial'] ?? Dinero::normalizar($basePorDefecto);

        /** @var ?bool $reiniciarFlag */
        $reiniciarFlag = array_key_exists('reiniciar_preparados', $validado)
            ? (bool) $validado['reiniciar_preparados']
            : null;

        try {
            $resultado = Db::transaccion(function () use ($baseInicial, $reiniciarFlag, $usuarioId): array {
                $repo = $this->repo();
                // Lectura simple; la garantía real contra aperturas simultáneas es uq_cajas_una_abierta.
                if ($repo->buscarAbierta(false) !== null) {
                    throw new HttpError(409, 'CAJA_YA_ABIERTA', 'Ya existe una caja abierta.');
                }

                $debeReiniciar = $reiniciarFlag ?? ($repo->contarAbiertasHoy() === 0);

                $cajaId = $repo->insertarApertura($baseInicial, $usuarioId);
                $preparadosReiniciados = $debeReiniciar
                    ? $this->stock()->reiniciarPreparados($usuarioId)
                    : [];

                return [
                    'caja_id' => $cajaId,
                    'preparados_reiniciados' => $preparadosReiniciados,
                ];
            });
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new HttpError(409, 'CAJA_YA_ABIERTA', 'Ya existe una caja abierta.');
            }
            throw $e;
        }

        $caja = $this->repo()->buscarPorId((int) $resultado['caja_id']);
        if ($caja === null) {
            throw new \RuntimeException('No se encontró la caja recién abierta.');
        }

        $respuesta = $this->formatear($caja);
        $respuesta['preparados_reiniciados'] = $resultado['preparados_reiniciados'];

        return $respuesta;
    }

    /**
     * RF-04.3 · Cierra la caja abierta actual y realiza el arqueo (RN-11).
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function cerrar(array $datos, int $usuarioId): array
    {
        $validado = Validador::validar($datos, [
            'efectivo_contado' => ['tipo' => 'dinero', 'requerido' => true, 'min' => '0'],
        ]);

        $efectivoContado = Dinero::normalizar((string) $validado['efectivo_contado']);

        $cierre = Db::transaccion(function () use ($efectivoContado, $usuarioId): array {
            $repo = $this->repo();
            $caja = $repo->buscarAbierta(true);
            if ($caja === null) {
                throw new HttpError(404, 'CAJA_NO_ABIERTA', 'No hay una caja abierta actualmente.');
            }

            $cajaId = (int) $caja['id'];
            $resumen = $this->ventas()->resumenParaArqueo($cajaId);

            if (!empty($resumen['pendientes'])) {
                throw new HttpError(
                    409,
                    'VENTAS_PENDIENTES',
                    'No se puede cerrar la caja con ventas pendientes.',
                    ['pendientes' => $resumen['pendientes']]
                );
            }

            $baseInicial = Dinero::normalizar((string) $caja['base_inicial']);
            $efectivoEsperado = Dinero::sumar($baseInicial, $resumen['efectivo_cobrado']);
            $diferencia = Dinero::restar($efectivoContado, $efectivoEsperado);

            $repo->cerrarCaja($cajaId, $usuarioId, $efectivoEsperado, $efectivoContado, $diferencia);

            return [
                'caja_id' => $cajaId,
                'resumen' => $resumen,
            ];
        });

        $cajaCerrada = $this->repo()->buscarPorId((int) $cierre['caja_id']);
        if ($cajaCerrada === null) {
            throw new \RuntimeException('No se encontró la caja recién cerrada.');
        }

        $respuesta = $this->formatear($cajaCerrada);
        $respuesta['por_metodo'] = $cierre['resumen']['por_metodo'];
        $respuesta['ventas_pagadas'] = $cierre['resumen']['ventas_pagadas'];
        $respuesta['ventas_anuladas'] = $cierre['resumen']['ventas_anuladas'];

        return $respuesta;
    }

    /**
     * RF-04.4 · Lista cajas paginadas con filtros.
     *
     * @return array<string, mixed>
     */
    public function listar(Request $request): array
    {
        $filtros = $this->extraerFiltros($request);
        $pag = Paginacion::desde($request);
        $repo = $this->repo();

        $filas = $repo->listar($filtros, $pag);
        $total = $repo->contar($filtros);

        $items = array_map(fn(array $fila): array => $this->formatear($fila), $filas);

        return Paginacion::envolver($items, $total, $pag);
    }

    // =========================================================================
    // Helpers internos
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    private function extraerFiltros(Request $request): array
    {
        $filtros = [];
        $errores = [];

        $estado = $request->query('estado');
        if ($estado !== null && $estado !== '') {
            if (!is_string($estado) || !in_array($estado, self::ESTADOS, true)) {
                $errores['estado'] = 'Estado inválido. Permitidos: ' . implode(', ', self::ESTADOS) . '.';
            } else {
                $filtros['estado'] = $estado;
            }
        }

        foreach (['desde', 'hasta'] as $campoFecha) {
            $valor = $request->query($campoFecha);
            if ($valor !== null && $valor !== '') {
                if (!is_string($valor) || !self::esFechaValida($valor)) {
                    $errores[$campoFecha] = 'Debe tener formato AAAA-MM-DD válido.';
                } else {
                    $filtros[$campoFecha] = $valor;
                }
            }
        }

        if ($errores !== []) {
            throw new HttpError(422, 'VALIDACION', 'Filtros de consulta inválidos.', $errores);
        }

        return $filtros;
    }

    private static function esFechaValida(string $fecha): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1) {
            return false;
        }

        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
        return $dt !== false && $dt->format('Y-m-d') === $fecha;
    }

    /**
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    private function formatear(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'estado' => (string) $fila['estado'],
            'base_inicial' => Dinero::normalizar((string) $fila['base_inicial']),
            'usuario_apertura_id' => (int) $fila['usuario_apertura_id'],
            'usuario_apertura_nombre' => (string) $fila['usuario_apertura_nombre'],
            'abierta_en' => (string) $fila['abierta_en'],
            'usuario_cierre_id' => $fila['usuario_cierre_id'] !== null ? (int) $fila['usuario_cierre_id'] : null,
            'usuario_cierre_nombre' => $fila['usuario_cierre_nombre'] !== null ? (string) $fila['usuario_cierre_nombre'] : null,
            'cerrada_en' => $fila['cerrada_en'] !== null ? (string) $fila['cerrada_en'] : null,
            'efectivo_esperado' => $fila['efectivo_esperado'] !== null ? Dinero::normalizar((string) $fila['efectivo_esperado']) : null,
            'efectivo_contado' => $fila['efectivo_contado'] !== null ? Dinero::normalizar((string) $fila['efectivo_contado']) : null,
            'diferencia' => $fila['diferencia'] !== null ? Dinero::normalizar((string) $fila['diferencia']) : null,
        ];
    }

    private function repo(): CajasRepository
    {
        /** @var CajasRepository */
        return Contenedor::get(CajasRepository::class);
    }

    private function stock(): StockService
    {
        /** @var StockService */
        return Contenedor::get(StockService::class);
    }

    private function ventas(): VentasService
    {
        /** @var VentasService */
        return Contenedor::get(VentasService::class);
    }
}
