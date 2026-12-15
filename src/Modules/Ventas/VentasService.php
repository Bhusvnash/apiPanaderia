<?php

declare(strict_types=1);

namespace App\Modules\Ventas;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\Dinero;
use App\Core\HttpError;
use App\Core\Paginacion;
use App\Core\Request;
use App\Core\Validador;
use App\Modules\Cajas\CajasService;
use App\Modules\Productos\ProductosService;
use App\Modules\Encargos\EncargosService;
use App\Modules\Stock\StockService;

final class VentasService
{
    private const ESTADOS = ['pendiente', 'pagada', 'anulada'];
    private const METODOS_PAGO = ['efectivo', 'bre_b', 'nequi', 'daviplata'];

    // =========================================================================
    // Endpoints RF-05.1 a RF-05.4
    // =========================================================================

    /**
     * RF-05.1 · Crea una venta de mostrador (mesa 0 pagada, mesas 1..5 pendiente).
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function crear(array $datos, int $usuarioId): array
    {
        $this->rechazarCamposNoPermitidos($datos, ['mesa', 'items', 'pagos']);

        if (!array_key_exists('mesa', $datos)) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                'mesa' => 'Este campo es obligatorio.',
            ]);
        }
        if (!is_int($datos['mesa'])) {
            throw new HttpError(422, 'MESA_INVALIDA', 'La mesa debe ser un número entero entre 0 y 5.');
        }
        $mesa = $datos['mesa'];
        if ($mesa < 0 || $mesa > 5) {
            throw new HttpError(422, 'MESA_INVALIDA', 'La mesa debe estar entre 0 y 5.');
        }

        if ($mesa >= 1 && array_key_exists('pagos', $datos)) {
            throw new HttpError(
                422,
                'PAGOS_NO_PERMITIDOS',
                'Las ventas en mesa nacen pendientes y no admiten pagos en la creación.'
            );
        }

        if (!array_key_exists('items', $datos) || !is_array($datos['items']) || $datos['items'] === []) {
            throw new HttpError(422, 'CANTIDAD_INVALIDA', 'La venta debe incluir al menos un producto.');
        }

        $itemsEntrada = $this->validarEstructuraItems($datos['items']);

        $pagosEntrada = [];
        if ($mesa === 0 && array_key_exists('pagos', $datos)) {
            if (!is_array($datos['pagos'])) {
                throw new HttpError(422, 'PAGO_INVALIDO', 'El campo pagos debe ser una lista.');
            }
            if ($datos['pagos'] !== []) {
                $pagosEntrada = $this->normalizarPagos($datos['pagos']);
            }
        }

        $ids = array_map(static fn(array $item): int => $item['producto_id'], $itemsEntrada);
        sort($ids);

        $ventaId = Db::transaccion(function () use (
            $mesa,
            $itemsEntrada,
            $pagosEntrada,
            $ids,
            $usuarioId
        ): int {
            $caja = $this->cajas()->cajaAbiertaOFallar(true);
            $productos = $this->productos()->obtenerVarios($ids);

            $lineas = [];
            $itemsStock = [];
            $total = '0.00';

            foreach ($itemsEntrada as $item) {
                $productoId = $item['producto_id'];
                if (!isset($productos[$productoId])) {
                    throw new HttpError(404, 'NO_ENCONTRADO', "Producto {$productoId} no encontrado.");
                }

                $producto = $productos[$productoId];
                $this->validarProductoParaVenta($producto, $mesa);
                $cantidadStr = $this->validarCantidadParaUnidad($item['cantidad'], (string) $producto['unidad']);

                $precioUnitario = Dinero::normalizar((string) $producto['precio']);
                $subtotal = Dinero::multiplicar($cantidadStr, $precioUnitario);
                $total = Dinero::sumar($total, $subtotal);

                $lineas[] = [
                    'producto_id' => $productoId,
                    'cantidad' => $cantidadStr,
                    'precio_unitario' => $precioUnitario,
                    'subtotal' => $subtotal,
                ];

                if (($producto['tipo_control'] ?? '') === 'stock') {
                    $itemsStock[] = [
                        'producto_id' => $productoId,
                        'cantidad' => (int) explode('.', $cantidadStr)[0],
                    ];
                }
            }

            if ($mesa === 0) {
                if (Dinero::comparar($total, '0.00') === 0) {
                    if ($pagosEntrada !== []) {
                        throw new HttpError(422, 'PAGOS_NO_PERMITIDOS', 'Una venta con total cero no admite pagos.');
                    }
                } else {
                    if ($pagosEntrada === []) {
                        throw new HttpError(422, 'PAGO_INCOMPLETO', 'Las ventas para llevar requieren pagos que cubran el total.');
                    }
                    $this->validarSumaPagos($pagosEntrada, $total);
                }
            }

            $repo = $this->repo();
            $pagada = $mesa === 0;
            $ventaId = $repo->insertarVenta(
                $mesa,
                $pagada ? 'pagada' : 'pendiente',
                $total,
                null,
                (int) $caja['id'],
                $usuarioId,
                $pagada
            );

            foreach ($lineas as $linea) {
                $repo->insertarDetalle(
                    $ventaId,
                    $linea['producto_id'],
                    $linea['cantidad'],
                    $linea['precio_unitario'],
                    $linea['subtotal']
                );
            }

            if ($itemsStock !== []) {
                $this->stock()->descontarPorVenta($ventaId, $itemsStock, $usuarioId);
            }

            if ($pagada) {
                foreach ($pagosEntrada as $pago) {
                    $repo->insertarPago(
                        $ventaId,
                        $pago['metodo'],
                        $pago['monto'],
                        $pago['recibido'],
                        $pago['vuelto'],
                        $pago['referencia'],
                        $usuarioId
                    );
                }
            }

            return $ventaId;
        });

        return $this->obtener($ventaId);
    }

    /**
     * RF-05.4 · Registra los pagos de una venta pendiente y la marca como pagada.
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function registrarPagos(int $ventaId, array $datos, int $usuarioId): array
    {
        $this->rechazarCamposNoPermitidos($datos, ['pagos']);

        $pagosEntrada = [];
        if (array_key_exists('pagos', $datos)) {
            if (!is_array($datos['pagos'])) {
                throw new HttpError(422, 'PAGO_INVALIDO', 'El campo pagos debe ser una lista.');
            }
            if ($datos['pagos'] !== []) {
                $pagosEntrada = $this->normalizarPagos($datos['pagos']);
            }
        }

        Db::transaccion(function () use ($ventaId, $pagosEntrada, $usuarioId): void {
            $this->cajas()->cajaAbiertaOFallar(true);

            $repo = $this->repo();
            $venta = $repo->buscarPorId($ventaId, true);
            if ($venta === null) {
                throw new HttpError(404, 'NO_ENCONTRADO', 'Venta no encontrada.');
            }

            if ($venta['estado'] !== 'pendiente') {
                throw new HttpError(409, 'VENTA_NO_PENDIENTE', 'Solo se pueden pagar ventas en estado pendiente.');
            }

            $total = Dinero::normalizar((string) $venta['total']);
            if (Dinero::comparar($total, '0.00') === 0) {
                if ($pagosEntrada !== []) {
                    throw new HttpError(422, 'PAGOS_NO_PERMITIDOS', 'Una venta con total cero no admite pagos.');
                }
            } else {
                if ($pagosEntrada === []) {
                    throw new HttpError(422, 'PAGO_INCOMPLETO', 'Debe enviar al menos un pago.');
                }
                $this->validarSumaPagos($pagosEntrada, $total);
            }

            foreach ($pagosEntrada as $pago) {
                $repo->insertarPago(
                    $ventaId,
                    $pago['metodo'],
                    $pago['monto'],
                    $pago['recibido'],
                    $pago['vuelto'],
                    $pago['referencia'],
                    $usuarioId
                );
            }

            $repo->marcarPagada($ventaId);
        });

        return $this->obtener($ventaId);
    }

    /**
     * RF-05.2 · Lista ventas paginadas con filtros.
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

        $items = array_map(fn(array $fila): array => $this->formatearCabecera($fila), $filas);

        return Paginacion::envolver($items, $total, $pag);
    }

    /**
     * RF-05.3 · Consulta una venta completa por ID.
     *
     * @return array<string, mixed>
     */
    public function obtener(int $id): array
    {
        $repo = $this->repo();
        $venta = $repo->buscarPorId($id);
        if ($venta === null) {
            throw new HttpError(404, 'NO_ENCONTRADO', 'Venta no encontrada.');
        }

        $detalles = $repo->obtenerDetalles($id);
        $pagos = $repo->obtenerPagos($id);

        return $this->formatearCompleta($venta, $detalles, $pagos);
    }

    // =========================================================================
    // RF-05.5 · Anular venta
    // =========================================================================

    /**
     * Anula una venta (solo administrador).
     * Devuelve stock de los items con tipo_control = 'stock' si es venta de hoy (RN-19).
     * Si la venta tiene encargo_id, notifica al EncargosService (si está disponible).
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function anular(int $ventaId, array $datos, int $usuarioId): array
    {
        $this->rechazarCamposNoPermitidos($datos, ['motivo']);

        $motivo = $datos['motivo'] ?? null;
        if (!is_string($motivo) || trim($motivo) === '') {
            throw new HttpError(422, 'MOTIVO_OBLIGATORIO', 'El motivo de anulación es obligatorio.');
        }
        $motivo = trim($motivo);
        if (mb_strlen($motivo, 'UTF-8') > 200) {
            throw new HttpError(422, 'MOTIVO_OBLIGATORIO', 'El motivo no puede superar 200 caracteres.');
        }

        $venta = Db::transaccion(function () use ($ventaId, $motivo, $usuarioId): array {
            $repo = $this->repo();
            $ventaPrevia = $repo->buscarPorId($ventaId, false);
            if ($ventaPrevia === null) {
                throw new HttpError(404, 'NO_ENCONTRADO', 'Venta no encontrada.');
            }

            if ($ventaPrevia['encargo_id'] !== null) {
                $this->bloquearEncargo((int) $ventaPrevia['encargo_id']);
            }

            $venta = $repo->buscarPorId($ventaId, true);
            if ($venta === null) {
                throw new HttpError(404, 'NO_ENCONTRADO', 'Venta no encontrada.');
            }

            if ($venta['estado'] === 'anulada') {
                throw new HttpError(409, 'VENTA_YA_ANULADA', 'La venta ya se encuentra anulada.');
            }

            // Determinar si la venta es de hoy (hora Colombia) para RN-19.
            $fechaVenta = substr((string) $venta['creado_en'], 0, 10);
            $fechaHoy = (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d');
            $ventaDeHoy = $fechaVenta === $fechaHoy;

            $repo->anularVenta($ventaId, $usuarioId, $motivo);

            $encargoId = $venta['encargo_id'] !== null ? (int) $venta['encargo_id'] : null;

            // RN-19: una venta de encargo nunca devuelve stock porque nunca lo descontó.
            if ($encargoId === null) {
                $itemsConStock = $repo->obtenerItemsConStock($ventaId);
                if ($itemsConStock !== []) {
                    $this->stock()->devolverPorAnulacion($ventaId, $itemsConStock, $usuarioId, $ventaDeHoy);
                }
            }

            // Notificar al módulo de Encargos si corresponde (RN-37).
            if ($encargoId !== null) {
                $this->liberarEncargo($encargoId);
            }

            return $repo->buscarPorId($ventaId);
        });

        return $this->formatearCompleta(
            $venta,
            $this->repo()->obtenerDetalles($ventaId),
            $this->repo()->obtenerPagos($ventaId)
        );
    }

    // =========================================================================
    // Contrato público para otros módulos (TAREAS.md sección 4)
    // =========================================================================

    /**
     * Resumen de ventas y pagos para el arqueo de caja (RN-11).
     *
     * @return array{
     *   efectivo_cobrado: string,
     *   por_metodo: array<int, array{metodo: string, total: string}>,
     *   ventas_pagadas: int,
     *   ventas_anuladas: int,
     *   pendientes: array<int, array{id: int, mesa: int, total: string}>
     * }
     */
    public function resumenParaArqueo(int $cajaId): array
    {
        $repo = $this->repo();
        $conteos = $repo->contarEstadosPorCaja($cajaId);
        $totalesMetodo = $repo->totalesPorMetodoEnCaja($cajaId);
        $pendientesRaw = $repo->pendientesPorCaja($cajaId);

        $efectivoCobrado = '0.00';
        $porMetodo = [];
        foreach ($totalesMetodo as $fila) {
            $totalMetodo = Dinero::normalizar((string) $fila['total']);
            $metodo = (string) $fila['metodo'];
            if ($metodo === 'efectivo') {
                $efectivoCobrado = $totalMetodo;
            }
            $porMetodo[] = [
                'metodo' => $metodo,
                'total' => $totalMetodo,
            ];
        }

        $pendientes = array_map(static fn(array $p): array => [
            'id' => (int) $p['id'],
            'mesa' => (int) $p['mesa'],
            'total' => Dinero::normalizar((string) $p['total']),
        ], $pendientesRaw);

        return [
            'efectivo_cobrado' => $efectivoCobrado,
            'por_metodo' => $porMetodo,
            'ventas_pagadas' => $conteos['ventas_pagadas'],
            'ventas_anuladas' => $conteos['ventas_anuladas'],
            'pendientes' => $pendientes,
        ];
    }

    /**
     * Crea la venta pagada al reclamar un encargo (RN-29, RN-30).
     * Debe ejecutarse dentro de la transacción de EncargosService.
     *
     * @param array<string, mixed> $encargo
     * @param array<int, array<string, mixed>> $pagos
     * @param array<string, mixed> $caja
     * @return array<string, mixed>
     */
    public function crearVentaDeEncargo(
        array $encargo,
        string $saldo,
        array $pagos,
        array $caja,
        int $usuarioId
    ): array {
        if (!Db::enTransaccion()) {
            throw new \RuntimeException('crearVentaDeEncargo debe ejecutarse dentro de una transacción.');
        }

        $saldoNorm = Dinero::normalizar($saldo);
        if (Dinero::comparar($saldoNorm, '0.00') < 0) {
            throw new HttpError(422, 'ABONO_INVALIDO', 'El saldo del encargo no puede ser negativo.');
        }

        $pagosEntrada = [];
        if (Dinero::comparar($saldoNorm, '0.00') === 0) {
            if ($pagos !== []) {
                throw new HttpError(422, 'PAGOS_NO_PERMITIDOS', 'Un encargo con saldo cero no admite pagos.');
            }
        } else {
            if ($pagos === []) {
                throw new HttpError(422, 'PAGO_INCOMPLETO', 'Debe enviar pagos que cubran el saldo del encargo.');
            }
            $pagosEntrada = $this->normalizarPagos($pagos);
            $this->validarSumaPagos($pagosEntrada, $saldoNorm);
        }

        $repo = $this->repo();
        $ventaId = $repo->insertarVenta(
            0,
            'pagada',
            $saldoNorm,
            (int) $encargo['id'],
            (int) $caja['id'],
            $usuarioId,
            true
        );

        $repo->insertarDetalle(
            $ventaId,
            (int) $encargo['producto_id'],
            '1.000',
            $saldoNorm,
            $saldoNorm
        );

        foreach ($pagosEntrada as $pago) {
            $repo->insertarPago(
                $ventaId,
                $pago['metodo'],
                $pago['monto'],
                $pago['recibido'],
                $pago['vuelto'],
                $pago['referencia'],
                $usuarioId
            );
        }

        return $this->obtener($ventaId);
    }

    // =========================================================================
    // Validaciones internas
    // =========================================================================

    /**
     * @param array<string, mixed> $datos
     * @param array<int, string> $permitidos
     */
    private function rechazarCamposNoPermitidos(array $datos, array $permitidos): void
    {
        $desconocidos = array_diff(array_keys($datos), $permitidos);
        if ($desconocidos !== []) {
            $detalles = [];
            foreach ($desconocidos as $campo) {
                $detalles[(string) $campo] = 'Campo no permitido.';
            }
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', $detalles);
        }
    }

    /**
     * @param array<int|string, mixed> $items
     * @return array<int, array{producto_id: int, cantidad: mixed}>
     */
    private function validarEstructuraItems(array $items): array
    {
        $resultado = [];
        $vistos = [];

        foreach ($items as $indice => $item) {
            if (!is_array($item)) {
                throw new HttpError(422, 'VALIDACION', 'Cada línea debe ser un objeto.', [
                    "items.{$indice}" => 'Formato inválido.',
                ]);
            }

            $validado = Validador::validar($item, [
                'producto_id' => ['tipo' => 'int', 'requerido' => true, 'min' => 1],
                'cantidad' => ['tipo' => 'cantidad', 'requerido' => true, 'mayor_que_cero' => true],
            ]);

            $productoId = (int) $validado['producto_id'];
            if (isset($vistos[$productoId])) {
                throw new HttpError(
                    422,
                    'CANTIDAD_INVALIDA',
                    'No se permiten productos repetidos en la misma venta.'
                );
            }
            $vistos[$productoId] = true;

            $resultado[] = [
                'producto_id' => $productoId,
                'cantidad' => $item['cantidad'],
            ];
        }

        return $resultado;
    }

    /**
     * @param array<string, mixed> $producto
     */
    private function validarProductoParaVenta(array $producto, int $mesa): void
    {
        if (empty($producto['activo'])) {
            throw new HttpError(
                422,
                'PRODUCTO_INACTIVO',
                "El producto {$producto['nombre']} está inactivo."
            );
        }

        $modalidad = (string) ($producto['modalidad'] ?? '');
        $compatible = $mesa === 0
            ? in_array($modalidad, ['llevar', 'ambas'], true)
            : in_array($modalidad, ['mesa', 'ambas'], true);

        if (!$compatible) {
            throw new HttpError(
                422,
                'MODALIDAD_INCOMPATIBLE',
                "El producto {$producto['nombre']} no está habilitado para esta modalidad."
            );
        }

        if (($producto['tipo_control'] ?? '') === 'estado' && empty($producto['disponible'])) {
            throw new HttpError(
                409,
                'PRODUCTO_AGOTADO',
                "El producto {$producto['nombre']} se encuentra agotado."
            );
        }
    }

    private function validarCantidadParaUnidad(mixed $cantidadCruda, string $unidad): string
    {
        try {
            $cantidadNorm = Dinero::cantidad($cantidadCruda, 3);
        } catch (HttpError) {
            throw new HttpError(422, 'CANTIDAD_INVALIDA', 'Cantidad inválida.');
        }

        if (Dinero::comparar($cantidadNorm, '0.000', 3) <= 0) {
            throw new HttpError(422, 'CANTIDAD_INVALIDA', 'La cantidad debe ser mayor que cero.');
        }

        if ($unidad === 'und' && !str_ends_with($cantidadNorm, '.000')) {
            throw new HttpError(
                422,
                'CANTIDAD_INVALIDA',
                'Los productos por unidad (und) solo admiten cantidades enteras.'
            );
        }

        return $cantidadNorm;
    }

    /**
     * @param array<int|string, mixed> $pagos
     * @return array<int, array{metodo: string, monto: string, recibido: ?string, vuelto: string, referencia: ?string}>
     */
    private function normalizarPagos(array $pagos): array
    {
        $resultado = [];

        foreach ($pagos as $indice => $pago) {
            if (!is_array($pago)) {
                throw new HttpError(422, 'PAGO_INVALIDO', "El pago en la posición {$indice} no es válido.");
            }

            $this->rechazarCamposNoPermitidos($pago, ['metodo', 'monto', 'recibido', 'referencia']);

            $metodo = $pago['metodo'] ?? null;
            if (!is_string($metodo) || !in_array($metodo, self::METODOS_PAGO, true)) {
                throw new HttpError(422, 'PAGO_INVALIDO', 'Método de pago inválido.');
            }

            if (!array_key_exists('monto', $pago)) {
                throw new HttpError(422, 'PAGO_INVALIDO', 'El monto del pago es obligatorio.');
            }

            try {
                $monto = Dinero::normalizar($pago['monto']);
            } catch (HttpError) {
                throw new HttpError(422, 'PAGO_INVALIDO', 'El monto del pago es inválido.');
            }

            if (Dinero::comparar($monto, '0.00') <= 0) {
                throw new HttpError(422, 'PAGO_INVALIDO', 'El monto del pago debe ser mayor que cero.');
            }

            $recibido = null;
            $vuelto = '0.00';

            if ($metodo === 'efectivo') {
                if (array_key_exists('recibido', $pago) && $pago['recibido'] !== null) {
                    try {
                        $recibido = Dinero::normalizar($pago['recibido']);
                    } catch (HttpError) {
                        throw new HttpError(422, 'PAGO_INVALIDO', 'El valor recibido en efectivo es inválido.');
                    }
                    if (Dinero::comparar($recibido, $monto) < 0) {
                        throw new HttpError(
                            422,
                            'PAGO_INVALIDO',
                            'El valor recibido en efectivo no puede ser menor que el monto.'
                        );
                    }
                    $vuelto = Dinero::restar($recibido, $monto);
                }
            } elseif (array_key_exists('recibido', $pago) && $pago['recibido'] !== null) {
                throw new HttpError(
                    422,
                    'PAGO_INVALIDO',
                    'Solo los pagos en efectivo admiten el campo recibido.'
                );
            }

            $referencia = null;
            if (array_key_exists('referencia', $pago) && $pago['referencia'] !== null) {
                if (!is_string($pago['referencia'])) {
                    throw new HttpError(422, 'PAGO_INVALIDO', 'La referencia debe ser texto.');
                }
                $refLimpia = trim($pago['referencia']);
                if (mb_strlen($refLimpia, 'UTF-8') > 50) {
                    throw new HttpError(422, 'PAGO_INVALIDO', 'La referencia no puede superar 50 caracteres.');
                }
                $referencia = $refLimpia === '' ? null : $refLimpia;
            }

            $resultado[] = [
                'metodo' => $metodo,
                'monto' => $monto,
                'recibido' => $recibido,
                'vuelto' => $vuelto,
                'referencia' => $referencia,
            ];
        }

        return $resultado;
    }

    /**
     * @param array<int, array{monto: string}> $pagos
     */
    private function validarSumaPagos(array $pagos, string $total): void
    {
        $suma = '0.00';
        foreach ($pagos as $pago) {
            $suma = Dinero::sumar($suma, $pago['monto']);
        }

        $cmp = Dinero::comparar($suma, $total);
        if ($cmp < 0) {
            throw new HttpError(
                422,
                'PAGO_INCOMPLETO',
                'La suma de los pagos no cubre el total de la venta.'
            );
        }
        if ($cmp > 0) {
            throw new HttpError(
                422,
                'PAGO_INVALIDO',
                'La suma de los pagos supera el total de la venta.'
            );
        }
    }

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

        $mesa = $request->query('mesa');
        if ($mesa !== null && $mesa !== '') {
            $mesaStr = is_int($mesa) || is_string($mesa) ? (string) $mesa : '';
            if (preg_match('/^[0-5]$/', $mesaStr) !== 1) {
                $errores['mesa'] = 'Debe ser un entero entre 0 y 5.';
            } else {
                $filtros['mesa'] = (int) $mesaStr;
            }
        }

        $cajaId = $request->query('caja_id');
        if ($cajaId !== null && $cajaId !== '') {
            $cajaStr = is_int($cajaId) || is_string($cajaId) ? (string) $cajaId : '';
            if (preg_match('/^[1-9]\d*$/', $cajaStr) !== 1) {
                $errores['caja_id'] = 'Debe ser un entero positivo.';
            } else {
                $filtros['caja_id'] = (int) $cajaStr;
            }
        }

        foreach (['desde', 'hasta'] as $campoFecha) {
            $valor = $request->query($campoFecha);
            if ($valor !== null && $valor !== '') {
                if (!is_string($valor) || !Validador::esFechaValida($valor)) {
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

    /**
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    private function formatearCabecera(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'mesa' => (int) $fila['mesa'],
            'estado' => (string) $fila['estado'],
            'total' => Dinero::normalizar((string) $fila['total']),
            'encargo_id' => $fila['encargo_id'] !== null ? (int) $fila['encargo_id'] : null,
            'caja_id' => (int) $fila['caja_id'],
            'usuario_id' => (int) $fila['usuario_id'],
            'usuario_nombre' => (string) $fila['usuario_nombre'],
            'creado_en' => (string) $fila['creado_en'],
            'pagado_en' => $fila['pagado_en'] !== null ? (string) $fila['pagado_en'] : null,
            'anulada_por' => $fila['anulada_por'] !== null ? (int) $fila['anulada_por'] : null,
            'anulada_en' => $fila['anulada_en'] !== null ? (string) $fila['anulada_en'] : null,
            'motivo_anulacion' => $fila['motivo_anulacion'] !== null ? (string) $fila['motivo_anulacion'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $venta
     * @param array<int, array<string, mixed>> $detalles
     * @param array<int, array<string, mixed>> $pagos
     * @return array<string, mixed>
     */
    private function formatearCompleta(array $venta, array $detalles, array $pagos): array
    {
        $datos = $this->formatearCabecera($venta);

        $datos['items'] = array_map(static fn(array $d): array => [
            'id' => (int) $d['id'],
            'producto_id' => (int) $d['producto_id'],
            'producto_nombre' => (string) $d['producto_nombre'],
            'unidad' => (string) $d['unidad'],
            'cantidad' => Dinero::cantidad((string) $d['cantidad'], 3),
            'precio_unitario' => Dinero::normalizar((string) $d['precio_unitario']),
            'subtotal' => Dinero::normalizar((string) $d['subtotal']),
        ], $detalles);

        $vueltoTotal = '0.00';
        $datos['pagos'] = array_map(static function (array $p) use (&$vueltoTotal): array {
            $vuelto = Dinero::normalizar((string) $p['vuelto']);
            $vueltoTotal = Dinero::sumar($vueltoTotal, $vuelto);

            return [
                'id' => (int) $p['id'],
                'metodo' => (string) $p['metodo'],
                'monto' => Dinero::normalizar((string) $p['monto']),
                'recibido' => $p['recibido'] !== null ? Dinero::normalizar((string) $p['recibido']) : null,
                'vuelto' => $vuelto,
                'referencia' => $p['referencia'] !== null ? (string) $p['referencia'] : null,
                'usuario_id' => (int) $p['usuario_id'],
            ];
        }, $pagos);

        $datos['vuelto_total'] = $vueltoTotal;

        return $datos;
    }

    private function repo(): VentasRepository
    {
        /** @var VentasRepository */
        return Contenedor::get(VentasRepository::class);
    }

    private function productos(): ProductosService
    {
        /** @var ProductosService */
        return Contenedor::get(ProductosService::class);
    }

    private function stock(): StockService
    {
        /** @var StockService */
        return Contenedor::get(StockService::class);
    }

    private function cajas(): CajasService
    {
        /** @var CajasService */
        return Contenedor::get(CajasService::class);
    }

    private function bloquearEncargo(int $encargoId): void
    {
        $encargos = Contenedor::get(EncargosService::class);
        if (method_exists($encargos, 'bloquearParaAnulacion')) {
            $encargos->bloquearParaAnulacion($encargoId);
        }
    }

    /**
     * Llama a EncargosService::liberarPorAnulacion (RN-37).
     * Se ejecuta directo sin verificación de registro (T5.3).
     */
    private function liberarEncargo(int $encargoId): void
    {
        $encargos = Contenedor::get(EncargosService::class);
        $encargos->liberarPorAnulacion($encargoId);
    }
}
