<?php

declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\Dinero;
use App\Core\HttpError;
use App\Core\Paginacion;
use App\Core\Request;
use App\Core\Validador;
use App\Modules\Productos\ProductosService;

final class StockService
{
    private const TIPOS_INGRESO = ['proveedor', 'tanda'];
    private const TIPOS_MOVIMIENTO = ['venta', 'ingreso', 'ajuste', 'anulacion', 'reinicio'];

    // =========================================================================
    // Contrato público para otros módulos (sección 4)
    // =========================================================================

    /**
     * Descuenta stock de los productos vendidos dentro de la transacción de venta.
     *
     * @param array<int, array{producto_id: int, cantidad: int|string}> $items
     */
    public function descontarPorVenta(int $ventaId, array $items, int $usuarioId): void
    {
        if (!Db::enTransaccion()) {
            throw new \RuntimeException('descontarPorVenta debe ejecutarse dentro de una transacción.');
        }

        if ($items === []) {
            return;
        }

        $ordenados = $items;
        usort(
            $ordenados,
            static fn(array $a, array $b): int => (int) $a['producto_id'] <=> (int) $b['producto_id']
        );

        $ids = array_values(array_unique(array_map(
            static fn(array $item): int => (int) $item['producto_id'],
            $ordenados
        )));
        $productos = $this->productos()->obtenerVarios($ids);
        $repo = $this->repo();

        foreach ($ordenados as $item) {
            $productoId = (int) $item['producto_id'];
            if (!isset($productos[$productoId])) {
                throw new HttpError(404, 'NO_ENCONTRADO', 'Producto no encontrado.');
            }

            $producto = $productos[$productoId];
            if (($producto['tipo_control'] ?? '') !== 'stock') {
                continue;
            }

            $cantidad = (int) $item['cantidad'];
            if ($cantidad <= 0) {
                throw new HttpError(422, 'CANTIDAD_INVALIDA', 'La cantidad debe ser mayor que cero.');
            }

            if (!$repo->descontarStockCondicionado($productoId, $cantidad)) {
                throw new HttpError(
                    409,
                    'STOCK_INSUFICIENTE',
                    "Stock insuficiente para {$producto['nombre']}.",
                    ['producto_id' => $productoId]
                );
            }

            $repo->insertarMovimiento($productoId, 'venta', -$cantidad, $ventaId, null, $usuarioId, null);
        }
    }

    /**
     * Devuelve stock al anular una venta dentro de la transacción de anulación (RN-19).
     *
     * @param array<int, array{producto_id: int, cantidad: int|string}> $items
     */
    public function devolverPorAnulacion(int $ventaId, array $items, int $usuarioId, bool $ventaDeHoy): void
    {
        if (!Db::enTransaccion()) {
            throw new \RuntimeException('devolverPorAnulacion debe ejecutarse dentro de una transacción.');
        }

        if ($items === []) {
            return;
        }

        $ordenados = $items;
        usort(
            $ordenados,
            static fn(array $a, array $b): int => (int) $a['producto_id'] <=> (int) $b['producto_id']
        );

        $ids = array_values(array_unique(array_map(
            static fn(array $item): int => (int) $item['producto_id'],
            $ordenados
        )));
        $productos = $this->productos()->obtenerVarios($ids);
        $repo = $this->repo();

        foreach ($ordenados as $item) {
            $productoId = (int) $item['producto_id'];
            if (!isset($productos[$productoId])) {
                continue;
            }

            $producto = $productos[$productoId];
            if (($producto['tipo_control'] ?? '') !== 'stock') {
                continue;
            }

            // RN-19: los preparados de días anteriores no se devuelven porque ya fueron reiniciados.
            if (!empty($producto['es_preparado']) && !$ventaDeHoy) {
                continue;
            }

            $cantidad = (int) $item['cantidad'];
            if ($cantidad <= 0) {
                continue;
            }

            $repo->sumarStock($productoId, $cantidad);
            $repo->insertarMovimiento($productoId, 'anulacion', $cantidad, $ventaId, null, $usuarioId, null);
        }
    }

    /**
     * Reinicia a cero el stock de los productos preparados dentro de la apertura de caja (RN-10).
     *
     * @return array<int, array{producto_id: int, nombre: string, cantidad_descartada: int}>
     */
    public function reiniciarPreparados(int $usuarioId): array
    {
        if (!Db::enTransaccion()) {
            throw new \RuntimeException('reiniciarPreparados debe ejecutarse dentro de una transacción.');
        }

        $repo = $this->repo();
        $preparados = $repo->obtenerPreparadosConStockParaReinicio();
        $reiniciados = [];

        foreach ($preparados as $fila) {
            $productoId = (int) $fila['id'];
            $stock = (int) $fila['stock'];

            $repo->reiniciarStockACero($productoId);
            $repo->insertarMovimiento($productoId, 'reinicio', -$stock, null, null, $usuarioId, null);

            $reiniciados[] = [
                'producto_id' => $productoId,
                'nombre' => (string) $fila['nombre'],
                'cantidad_descartada' => $stock,
            ];
        }

        return $reiniciados;
    }

    // =========================================================================
    // Endpoints RF-03.1 a RF-03.4
    // =========================================================================

    /**
     * RF-03.1 · Registra un ingreso de stock (proveedor o tanda).
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function registrarIngreso(array $datos, int $usuarioId): array
    {
        $validado = Validador::validar($datos, [
            'producto_id' => ['tipo' => 'int', 'requerido' => true, 'min' => 1],
            'tipo' => ['tipo' => 'enum', 'requerido' => true, 'valores' => self::TIPOS_INGRESO],
            'cantidad' => ['tipo' => 'int', 'requerido' => true, 'min' => 1],
            'costo_unitario' => ['tipo' => 'dinero', 'nullable' => true],
            'proveedor' => ['tipo' => 'string', 'nullable' => true, 'max' => 100],
            'fecha_vencimiento' => ['tipo' => 'string', 'nullable' => true],
        ]);

        $costoUnitario = $validado['costo_unitario'] ?? null;
        if ($costoUnitario !== null && Dinero::comparar($costoUnitario, 0) < 0) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                'costo_unitario' => 'El costo unitario no puede ser negativo.',
            ]);
        }

        $fechaVencimiento = $validado['fecha_vencimiento'] ?? null;
        if ($fechaVencimiento !== null) {
            if (!self::esFechaValida($fechaVencimiento)) {
                throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                    'fecha_vencimiento' => 'Debe tener formato AAAA-MM-DD válido.',
                ]);
            }
        }

        $proveedor = $validado['proveedor'] ?? null;
        if ($proveedor === '') {
            $proveedor = null;
        }

        $productoId = (int) $validado['producto_id'];
        $producto = $this->productos()->obtener($productoId);
        if (($producto['tipo_control'] ?? '') !== 'stock') {
            throw new HttpError(
                422,
                'PRODUCTO_SIN_STOCK',
                'El producto se controla por estado y no admite ingresos de stock.'
            );
        }

        $cantidad = (int) $validado['cantidad'];
        $tipo = (string) $validado['tipo'];
        $repo = $this->repo();

        $ingresoId = Db::transaccion(static function () use (
            $repo,
            $productoId,
            $tipo,
            $cantidad,
            $costoUnitario,
            $proveedor,
            $fechaVencimiento,
            $usuarioId
        ): int {
            $id = $repo->insertarIngreso(
                $productoId,
                $tipo,
                $cantidad,
                $costoUnitario,
                $proveedor,
                $fechaVencimiento,
                $usuarioId
            );
            $repo->sumarStock($productoId, $cantidad);
            $repo->insertarMovimiento($productoId, 'ingreso', $cantidad, null, $id, $usuarioId, null);

            return $id;
        });

        $fila = $repo->buscarIngresoPorId($ingresoId);
        if ($fila === null) {
            throw new \RuntimeException('No se encontró el ingreso recién registrado.');
        }

        return $this->formatearIngreso($fila);
    }

    /**
     * RF-03.2 · Lista ingresos paginados del más reciente al más antiguo.
     *
     * @return array<string, mixed>
     */
    public function listarIngresos(Request $request): array
    {
        $filtros = $this->extraerFiltros($request, self::TIPOS_INGRESO);
        $pag = Paginacion::desde($request);
        $repo = $this->repo();

        $items = $repo->listarIngresos($filtros, $pag);
        $total = $repo->contarIngresos($filtros);

        $formateados = array_map(fn(array $f): array => $this->formatearIngreso($f), $items);

        return Paginacion::envolver($formateados, $total, $pag);
    }

    /**
     * RF-03.3 · Registra un ajuste manual de stock (positivo o negativo) con nota obligatoria.
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function registrarAjuste(array $datos, int $usuarioId): array
    {
        $validado = Validador::validar($datos, [
            'producto_id' => ['tipo' => 'int', 'requerido' => true, 'min' => 1],
            'cantidad' => ['tipo' => 'int', 'requerido' => true],
            'nota' => ['tipo' => 'string', 'requerido' => true, 'min' => 1, 'max' => 200],
        ]);

        $cantidad = (int) $validado['cantidad'];
        if ($cantidad === 0) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                'cantidad' => 'La cantidad del ajuste debe ser distinta de cero.',
            ]);
        }

        $productoId = (int) $validado['producto_id'];
        $producto = $this->productos()->obtener($productoId);
        if (($producto['tipo_control'] ?? '') !== 'stock') {
            throw new HttpError(
                422,
                'PRODUCTO_SIN_STOCK',
                'El producto se controla por estado y no admite ajustes de stock.'
            );
        }

        $nota = (string) $validado['nota'];
        $repo = $this->repo();

        $movimientoId = Db::transaccion(static function () use (
            $repo,
            $productoId,
            $cantidad,
            $usuarioId,
            $nota
        ): int {
            if ($cantidad > 0) {
                $repo->sumarStock($productoId, $cantidad);
            } else {
                $descuento = abs($cantidad);
                if (!$repo->descontarStockCondicionado($productoId, $descuento)) {
                    throw new HttpError(
                        409,
                        'STOCK_NEGATIVO',
                        'El ajuste dejaría el stock del producto en negativo.'
                    );
                }
            }

            return $repo->insertarMovimiento($productoId, 'ajuste', $cantidad, null, null, $usuarioId, $nota);
        });

        $fila = $repo->buscarMovimientoPorId($movimientoId);
        if ($fila === null) {
            throw new \RuntimeException('No se encontró el movimiento de ajuste recién registrado.');
        }

        return $this->formatearMovimiento($fila);
    }

    /**
     * RF-03.4 · Lista movimientos de stock paginados del más reciente al más antiguo.
     *
     * @return array<string, mixed>
     */
    public function listarMovimientos(Request $request): array
    {
        $filtros = $this->extraerFiltros($request, self::TIPOS_MOVIMIENTO);
        $pag = Paginacion::desde($request);
        $repo = $this->repo();

        $items = $repo->listarMovimientos($filtros, $pag);
        $total = $repo->contarMovimientos($filtros);

        $formateados = array_map(fn(array $f): array => $this->formatearMovimiento($f), $items);

        return Paginacion::envolver($formateados, $total, $pag);
    }

    // =========================================================================
    // Helpers internos
    // =========================================================================

    /**
     * @param array<int, string> $tiposPermitidos
     * @return array<string, mixed>
     */
    private function extraerFiltros(Request $request, array $tiposPermitidos): array
    {
        $filtros = [];
        $errores = [];

        $productoId = $request->query('producto_id');
        if ($productoId !== null && $productoId !== '') {
            $str = is_int($productoId) || is_string($productoId) ? (string) $productoId : '';
            if (preg_match('/^[1-9]\d*$/', $str) !== 1) {
                $errores['producto_id'] = 'Debe ser un entero positivo.';
            } else {
                $filtros['producto_id'] = (int) $str;
            }
        }

        $tipo = $request->query('tipo');
        if ($tipo !== null && $tipo !== '') {
            if (!is_string($tipo) || !in_array($tipo, $tiposPermitidos, true)) {
                $errores['tipo'] = 'Tipo inválido. Permitidos: ' . implode(', ', $tiposPermitidos) . '.';
            } else {
                $filtros['tipo'] = $tipo;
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
    private function formatearIngreso(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'producto_id' => (int) $fila['producto_id'],
            'producto_nombre' => (string) $fila['producto_nombre'],
            'tipo' => (string) $fila['tipo'],
            'cantidad' => (int) $fila['cantidad'],
            'costo_unitario' => $fila['costo_unitario'] !== null
                ? Dinero::normalizar((string) $fila['costo_unitario'])
                : null,
            'proveedor' => $fila['proveedor'] !== null ? (string) $fila['proveedor'] : null,
            'fecha_vencimiento' => $fila['fecha_vencimiento'] !== null
                ? (string) $fila['fecha_vencimiento']
                : null,
            'usuario_id' => (int) $fila['usuario_id'],
            'usuario_nombre' => (string) $fila['usuario_nombre'],
            'creado_en' => (string) $fila['creado_en'],
        ];
    }

    /**
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    private function formatearMovimiento(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'producto_id' => (int) $fila['producto_id'],
            'producto_nombre' => (string) $fila['producto_nombre'],
            'tipo' => (string) $fila['tipo'],
            'cantidad' => (int) $fila['cantidad'],
            'venta_id' => $fila['venta_id'] !== null ? (int) $fila['venta_id'] : null,
            'ingreso_id' => $fila['ingreso_id'] !== null ? (int) $fila['ingreso_id'] : null,
            'usuario_id' => (int) $fila['usuario_id'],
            'usuario_nombre' => (string) $fila['usuario_nombre'],
            'nota' => $fila['nota'] !== null ? (string) $fila['nota'] : null,
            'creado_en' => (string) $fila['creado_en'],
        ];
    }

    private function repo(): StockRepository
    {
        /** @var StockRepository */
        return Contenedor::get(StockRepository::class);
    }

    private function productos(): ProductosService
    {
        /** @var ProductosService */
        return Contenedor::get(ProductosService::class);
    }
}
