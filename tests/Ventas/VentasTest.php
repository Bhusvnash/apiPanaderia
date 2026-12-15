<?php

declare(strict_types=1);

namespace Tests\Ventas;

use App\Core\Contenedor;
use App\Core\Db;
use App\Modules\Ventas\VentasRepository;
use App\Modules\Ventas\VentasService;
use Tests\Soporte\Api;
use Tests\Soporte\Fixtures;
use Tests\Soporte\TestCase;

/**
 * Suite de integración para T4.1 · Ventas y pagos (RF-05.1 a RF-05.4).
 */
final class VentasTest extends TestCase
{
    private function assertSumaMovimientosIgualStock(int $productoId): void
    {
        $pdo = $this->pdo();
        $stmtStock = $pdo->prepare('SELECT stock FROM productos WHERE id = :id');
        $stmtStock->execute(['id' => $productoId]);
        $stock = (int) $stmtStock->fetchColumn();

        $stmtMov = $pdo->prepare('SELECT COALESCE(SUM(cantidad), 0) FROM movimientos_stock WHERE producto_id = :id');
        $stmtMov->execute(['id' => $productoId]);
        $suma = (int) $stmtMov->fetchColumn();

        $this->assertSame($stock, $suma, 'RNF-23: productos.stock debe coincidir con suma de movimientos');
    }

    // =========================================================================
    // Autenticación y permisos (RN-04)
    // =========================================================================

    public function test_RN04_rutas_ventas_sin_token_dan_401(): void
    {
        $rutas = [
            ['POST', '/ventas'],
            ['GET', '/ventas'],
            ['GET', '/ventas/1'],
            ['POST', '/ventas/1/pagos'],
        ];

        foreach ($rutas as [$metodo, $ruta]) {
            $res = Api::llamar($metodo, $ruta);
            $this->assertSame(401, $res['status'], "{$metodo} {$ruta} debe exigir token");
        }
    }

    public function test_RN04_panadero_recibe_403_en_ventas_y_admin_y_empleado_pueden(): void
    {
        $tokenPanadero = Api::tokenPara('panadero');
        $rutas = [
            ['POST', '/ventas', ['mesa' => 1, 'items' => [['producto_id' => 1, 'cantidad' => 1]]]],
            ['GET', '/ventas', []],
            ['GET', '/ventas/1', []],
            ['POST', '/ventas/1/pagos', ['pagos' => [['metodo' => 'efectivo', 'monto' => 1000]]]],
        ];

        foreach ($rutas as [$metodo, $ruta, $cuerpo]) {
            $res = Api::llamar($metodo, $ruta, $cuerpo, $tokenPanadero);
            $this->assertSame(403, $res['status'], "Panadero debe recibir 403 en {$metodo} {$ruta}");
            $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
        }

        Fixtures::abrirCaja();
        $prodId = Fixtures::crearProducto([
            'nombre' => 'Pan Rollo T41',
            'precio' => '1000.00',
            'tipo_control' => 'stock',
            'stock' => 10,
        ]);

        foreach (['admin', 'empleado'] as $rol) {
            $token = Api::tokenPara($rol);
            $resCrear = Api::llamar('POST', '/ventas', [
                'mesa' => 1,
                'items' => [['producto_id' => $prodId, 'cantidad' => 1]],
            ], $token);
            $this->assertSame(201, $resCrear['status'], "Rol {$rol} debe poder crear venta");
        }
    }

    // =========================================================================
    // Caja cerrada (RN-07)
    // =========================================================================

    public function test_RN07_crear_venta_sin_caja_abierta_da_409(): void
    {
        $prodId = Fixtures::crearProducto(['nombre' => 'Pan T41 Caja', 'tipo_control' => 'stock', 'stock' => 10]);
        $token = Api::tokenPara('empleado');

        $res = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [['producto_id' => $prodId, 'cantidad' => 1]],
        ], $token);

        $this->assertSame(409, $res['status']);
        $this->assertSame('CAJA_CERRADA', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // Precio copiado y rechazo de precio/total del cliente (RN-14)
    // =========================================================================

    public function test_RN14_cliente_no_puede_enviar_precio_ni_total_y_cambio_catalogo_no_altera_venta(): void
    {
        Fixtures::abrirCaja();
        $prodId = Fixtures::crearProducto([
            'nombre' => 'Croissant',
            'precio' => '2500.00',
            'tipo_control' => 'stock',
            'stock' => 10,
        ]);
        $tokenEmpleado = Api::tokenPara('empleado');
        $tokenAdmin = Api::tokenPara('admin');

        // Enviar total en la raíz -> 422
        $resTotal = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'total' => 100,
            'items' => [['producto_id' => $prodId, 'cantidad' => 2]],
        ], $tokenEmpleado);
        $this->assertSame(422, $resTotal['status']);

        // Enviar precio en una línea -> 422
        $resPrecio = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [['producto_id' => $prodId, 'cantidad' => 2, 'precio' => 100]],
        ], $tokenEmpleado);
        $this->assertSame(422, $resPrecio['status']);

        // Crear venta legítima
        $resVenta = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [['producto_id' => $prodId, 'cantidad' => 2]],
        ], $tokenEmpleado);
        $this->assertSame(201, $resVenta['status']);
        $ventaId = (int) $resVenta['body']['data']['id'];
        $this->assertSame('5000.00', $resVenta['body']['data']['total']);

        // Cambiar precio del producto en el catálogo (prueba cruzada con T2.2)
        $resPut = Api::llamar('PUT', "/productos/{$prodId}", [
            'precio' => '4000.00',
        ], $tokenAdmin);
        $this->assertSame(200, $resPut['status']);

        // La venta existente mantiene precio_unitario 2500.00 y total 5000.00
        $resGet = Api::llamar('GET', "/ventas/{$ventaId}", [], $tokenEmpleado);
        $this->assertSame(200, $resGet['status']);
        $this->assertSame('5000.00', $resGet['body']['data']['total']);
        $this->assertSame('2500.00', $resGet['body']['data']['items'][0]['precio_unitario']);
    }

    // =========================================================================
    // Mesa, modalidad y nacimiento (RN-12)
    // =========================================================================

    public function test_RN12_modalidad_incompatible_y_mesa_invalida(): void
    {
        Fixtures::abrirCaja();
        $cafeLlevarId = Fixtures::crearProducto([
            'nombre' => 'Café para llevar T41',
            'precio' => '1800.00',
            'modalidad' => 'llevar',
            'tipo_control' => 'estado',
            'disponible' => 1,
        ]);
        $token = Api::tokenPara('empleado');

        $resModalidad = Api::llamar('POST', '/ventas', [
            'mesa' => 2,
            'items' => [['producto_id' => $cafeLlevarId, 'cantidad' => 1]],
        ], $token);
        $this->assertSame(422, $resModalidad['status']);
        $this->assertSame('MODALIDAD_INCOMPATIBLE', $resModalidad['body']['error']['codigo']);

        foreach ([-1, 6, '2'] as $mesaInvalida) {
            $resMesa = Api::llamar('POST', '/ventas', [
                'mesa' => $mesaInvalida,
                'items' => [['producto_id' => $cafeLlevarId, 'cantidad' => 1]],
            ], $token);
            $this->assertSame(422, $resMesa['status']);
            $this->assertSame('MESA_INVALIDA', $resMesa['body']['error']['codigo']);
        }
    }

    public function test_RN12_mesa_0_exige_pagos_y_mesas_1_a_5_rechazan_pagos_y_permiten_multiples_pendientes(): void
    {
        Fixtures::abrirCaja();
        $cafeId = Fixtures::crearProducto([
            'nombre' => 'Café',
            'precio' => '2000.00',
            'modalidad' => 'ambas',
            'tipo_control' => 'estado',
            'disponible' => 1,
        ]);
        $token = Api::tokenPara('empleado');

        // Mesa 0 sin pagos -> 422
        $resMesa0SinPagos = Api::llamar('POST', '/ventas', [
            'mesa' => 0,
            'items' => [['producto_id' => $cafeId, 'cantidad' => 1]],
        ], $token);
        $this->assertSame(422, $resMesa0SinPagos['status']);
        $this->assertSame('PAGO_INCOMPLETO', $resMesa0SinPagos['body']['error']['codigo']);

        // Mesa 0 con pago -> nace pagada
        $resMesa0Ok = Api::llamar('POST', '/ventas', [
            'mesa' => 0,
            'items' => [['producto_id' => $cafeId, 'cantidad' => 1]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 2000, 'recibido' => 5000]],
        ], $token);
        $this->assertSame(201, $resMesa0Ok['status']);
        $this->assertSame('pagada', $resMesa0Ok['body']['data']['estado']);
        $this->assertNotNull($resMesa0Ok['body']['data']['pagado_en']);
        $this->assertSame('3000.00', $resMesa0Ok['body']['data']['vuelto_total']);

        // Mesa 3 con pagos -> 422 PAGOS_NO_PERMITIDOS
        $resMesa3ConPagos = Api::llamar('POST', '/ventas', [
            'mesa' => 3,
            'items' => [['producto_id' => $cafeId, 'cantidad' => 1]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 2000]],
        ], $token);
        $this->assertSame(422, $resMesa3ConPagos['status']);
        $this->assertSame('PAGOS_NO_PERMITIDOS', $resMesa3ConPagos['body']['error']['codigo']);

        // Varias pendientes en la misma mesa 3
        $resP1 = Api::llamar('POST', '/ventas', [
            'mesa' => 3,
            'items' => [['producto_id' => $cafeId, 'cantidad' => 1]],
        ], $token);
        $resP2 = Api::llamar('POST', '/ventas', [
            'mesa' => 3,
            'items' => [['producto_id' => $cafeId, 'cantidad' => 2]],
        ], $token);
        $this->assertSame(201, $resP1['status']);
        $this->assertSame(201, $resP2['status']);
        $this->assertSame('pendiente', $resP1['body']['data']['estado']);
        $this->assertSame('pendiente', $resP2['body']['data']['estado']);
    }

    // =========================================================================
    // Stock, estado, inactivo y atomicidad (RN-13, RNF-17, RNF-23)
    // =========================================================================

    public function test_RN13_todo_o_nada_si_segunda_linea_no_tiene_stock_no_descuenta_primera(): void
    {
        Fixtures::abrirCaja();
        $panId = Fixtures::crearProducto([
            'nombre' => 'Pan TodoNada T41',
            'precio' => '500.00',
            'tipo_control' => 'stock',
            'stock' => 10,
        ]);
        $empanadaId = Fixtures::crearProducto([
            'nombre' => 'Empanada TodoNada T41',
            'precio' => '1500.00',
            'tipo_control' => 'stock',
            'stock' => 1,
        ]);
        $token = Api::tokenPara('empleado');

        $res = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [
                ['producto_id' => $panId, 'cantidad' => 4],
                ['producto_id' => $empanadaId, 'cantidad' => 3],
            ],
        ], $token);

        $this->assertSame(409, $res['status']);
        $this->assertSame('STOCK_INSUFICIENTE', $res['body']['error']['codigo']);

        $stockPan = (int) $this->pdo()->query("SELECT stock FROM productos WHERE id = {$panId}")->fetchColumn();
        $this->assertSame(10, $stockPan, 'La primera línea no debe quedar descontada');
        $movs = (int) $this->pdo()->query('SELECT COUNT(*) FROM movimientos_stock')->fetchColumn();
        $this->assertSame(0, $movs);
    }

    public function test_RNF17_fallo_en_ultimo_paso_revierte_venta_detalles_y_stock(): void
    {
        Fixtures::abrirCaja();
        $panId = Fixtures::crearProducto([
            'nombre' => 'Pan Rollo',
            'precio' => '500.00',
            'tipo_control' => 'stock',
            'stock' => 10,
        ]);

        Contenedor::set(VentasRepository::class, new class extends VentasRepository {
            public function insertarPago(
                int $ventaId,
                string $metodo,
                string $monto,
                ?string $recibido,
                string $vuelto,
                ?string $referencia,
                int $usuarioId
            ): int {
                throw new \RuntimeException('Fallo forzado en el último paso');
            }
        });

        $token = Api::tokenPara('empleado');
        $res = Api::llamar('POST', '/ventas', [
            'mesa' => 0,
            'items' => [['producto_id' => $panId, 'cantidad' => 4]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 2000]],
        ], $token);

        $this->assertSame(500, $res['status']);

        $pdo = $this->pdo();
        $this->assertSame(10, (int) $pdo->query("SELECT stock FROM productos WHERE id = {$panId}")->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM ventas')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM detalle_venta')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM movimientos_stock')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM pagos')->fetchColumn());
    }

    public function test_RN13_producto_agotado_e_inactivo(): void
    {
        Fixtures::abrirCaja();
        $agotadoId = Fixtures::crearProducto([
            'nombre' => 'Torta Agotada',
            'tipo_control' => 'estado',
            'disponible' => 0,
        ]);
        $inactivoId = Fixtures::crearProducto([
            'nombre' => 'Producto Viejo',
            'tipo_control' => 'estado',
            'disponible' => 1,
            'activo' => 0,
        ]);
        $token = Api::tokenPara('empleado');

        $resAgotado = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [['producto_id' => $agotadoId, 'cantidad' => 1]],
        ], $token);
        $this->assertSame(409, $resAgotado['status']);
        $this->assertSame('PRODUCTO_AGOTADO', $resAgotado['body']['error']['codigo']);

        $resInactivo = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [['producto_id' => $inactivoId, 'cantidad' => 1]],
        ], $token);
        $this->assertSame(422, $resInactivo['status']);
        $this->assertSame('PRODUCTO_INACTIVO', $resInactivo['body']['error']['codigo']);
    }

    // =========================================================================
    // Cantidades y precisión decimal (RN-15, RNF-20)
    // =========================================================================

    public function test_RN15_y_RNF20_cantidades_y_calculo_decimal_exacto(): void
    {
        Fixtures::abrirCaja();
        $panId = Fixtures::crearProducto([
            'nombre' => 'Pan Cantidad T41',
            'precio' => '500.00',
            'unidad' => 'und',
            'tipo_control' => 'stock',
            'stock' => 20,
        ]);
        $pastelKgId = Fixtures::crearProducto([
            'nombre' => 'Pastel por kilo T41',
            'precio' => '60000.00',
            'unidad' => 'kg',
            'tipo_control' => 'estado',
            'disponible' => 1,
        ]);
        $token = Api::tokenPara('empleado');

        // Cantidad decimal en producto 'und' -> 422 CANTIDAD_INVALIDA
        $resDecimalUnd = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [['producto_id' => $panId, 'cantidad' => 1.5]],
        ], $token);
        $this->assertSame(422, $resDecimalUnd['status']);
        $this->assertSame('CANTIDAD_INVALIDA', $resDecimalUnd['body']['error']['codigo']);

        // Producto repetido -> 422 CANTIDAD_INVALIDA
        $resRepetido = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [
                ['producto_id' => $panId, 'cantidad' => 1],
                ['producto_id' => $panId, 'cantidad' => 2],
            ],
        ], $token);
        $this->assertSame(422, $resRepetido['status']);
        $this->assertSame('CANTIDAD_INVALIDA', $resRepetido['body']['error']['codigo']);

        // 0.5 kg x 60000 = 30000.00 exacto (RNF-20)
        $resKg = Api::llamar('POST', '/ventas', [
            'mesa' => 0,
            'items' => [['producto_id' => $pastelKgId, 'cantidad' => '0.5']],
            'pagos' => [['metodo' => 'nequi', 'monto' => '30000.00']],
        ], $token);
        $this->assertSame(201, $resKg['status']);
        $this->assertSame('30000.00', $resKg['body']['data']['total']);
        $this->assertSame('0.500', $resKg['body']['data']['items'][0]['cantidad']);
    }

    // =========================================================================
    // Pagos sobre venta pendiente (RF-05.4, RN-16, RN-17)
    // =========================================================================

    public function test_RN16_y_RN17_pago_mixto_incompleto_vuelto_y_doble_pago(): void
    {
        Fixtures::abrirCaja();
        $pastelId = Fixtures::crearProducto([
            'nombre' => 'Porción torta',
            'precio' => '6000.00',
            'tipo_control' => 'estado',
            'disponible' => 1,
        ]);
        $token = Api::tokenPara('empleado');

        $resVenta = Api::llamar('POST', '/ventas', [
            'mesa' => 2,
            'items' => [['producto_id' => $pastelId, 'cantidad' => 2]],
        ], $token);
        $this->assertSame(201, $resVenta['status']);
        $ventaId = (int) $resVenta['body']['data']['id'];
        $this->assertSame('12000.00', $resVenta['body']['data']['total']);

        // Pago incompleto 5000 + 6000 -> 422 PAGO_INCOMPLETO y sigue pendiente
        $resIncompleto = Api::llamar('POST', "/ventas/{$ventaId}/pagos", [
            'pagos' => [
                ['metodo' => 'efectivo', 'monto' => 5000],
                ['metodo' => 'nequi', 'monto' => 6000],
            ],
        ], $token);
        $this->assertSame(422, $resIncompleto['status']);
        $this->assertSame('PAGO_INCOMPLETO', $resIncompleto['body']['error']['codigo']);

        // Pago mixto exacto 5000 + 7000 -> 200 pagada
        $resMixto = Api::llamar('POST', "/ventas/{$ventaId}/pagos", [
            'pagos' => [
                ['metodo' => 'efectivo', 'monto' => 5000],
                ['metodo' => 'nequi', 'monto' => 7000, 'referencia' => 'NEQ-123'],
            ],
        ], $token);
        $this->assertSame(200, $resMixto['status']);
        $this->assertSame('pagada', $resMixto['body']['data']['estado']);
        $this->assertNotNull($resMixto['body']['data']['pagado_en']);

        // Intentar pagar de nuevo -> 409 VENTA_NO_PENDIENTE
        $resDoble = Api::llamar('POST', "/ventas/{$ventaId}/pagos", [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 12000]],
        ], $token);
        $this->assertSame(409, $resDoble['status']);
        $this->assertSame('VENTA_NO_PENDIENTE', $resDoble['body']['error']['codigo']);

        // Efectivo con recibido 20000 y monto 12000 -> vuelto 8000
        $resVenta2 = Api::llamar('POST', '/ventas', [
            'mesa' => 4,
            'items' => [['producto_id' => $pastelId, 'cantidad' => 2]],
        ], $token);
        $venta2Id = (int) $resVenta2['body']['data']['id'];

        $resVuelto = Api::llamar('POST', "/ventas/{$venta2Id}/pagos", [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 12000, 'recibido' => 20000]],
        ], $token);
        $this->assertSame(200, $resVuelto['status']);
        $this->assertSame('8000.00', $resVuelto['body']['data']['pagos'][0]['vuelto']);
        $this->assertSame('8000.00', $resVuelto['body']['data']['vuelto_total']);
    }

    // =========================================================================
    // Listado y detalle (RF-05.2, RF-05.3)
    // =========================================================================

    public function test_RF05_listar_con_filtros_y_consultar_por_id(): void
    {
        $cajaId = Fixtures::abrirCaja();
        $panId = Fixtures::crearProducto([
            'nombre' => 'Pan de bono T41',
            'precio' => '1800.00',
            'tipo_control' => 'stock',
        ]);
        $token = Api::tokenPara('empleado');
        $resIng = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $panId,
            'tipo' => 'tanda',
            'cantidad' => 20,
        ], $token);
        $this->assertSame(201, $resIng['status']);

        $v1 = Api::llamar('POST', '/ventas', [
            'mesa' => 3,
            'items' => [['producto_id' => $panId, 'cantidad' => 2]],
        ], $token);
        $v2 = Api::llamar('POST', '/ventas', [
            'mesa' => 0,
            'items' => [['producto_id' => $panId, 'cantidad' => 1]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 1800]],
        ], $token);
        $this->assertSame(201, $v1['status']);
        $this->assertSame(201, $v2['status']);

        $resFiltro = Api::llamar('GET', '/ventas', [], $token, [
            'estado' => 'pendiente',
            'mesa' => '3',
            'caja_id' => (string) $cajaId,
        ]);
        $this->assertSame(200, $resFiltro['status']);
        $this->assertSame(1, $resFiltro['body']['data']['total']);
        $this->assertSame($v1['body']['data']['id'], $resFiltro['body']['data']['items'][0]['id']);

        $resInvalido = Api::llamar('GET', '/ventas', [], $token, ['mesa' => '9']);
        $this->assertSame(422, $resInvalido['status']);

        $resNoExiste = Api::llamar('GET', '/ventas/999999', [], $token);
        $this->assertSame(404, $resNoExiste['status']);

        $this->assertSumaMovimientosIgualStock($panId);
    }

    // =========================================================================
    // Contratos inter-módulo (TAREAS.md sección 4)
    // =========================================================================

    public function test_contrato_resumenParaArqueo_sobre_datos_prueba(): void
    {
        $this->cargarDatosPrueba();

        /** @var VentasService $servicio */
        $servicio = Contenedor::get(VentasService::class);
        $resumen = $servicio->resumenParaArqueo(1);

        $this->assertSame('90600.00', $resumen['efectivo_cobrado']);
        $this->assertSame(6, $resumen['ventas_pagadas']);
        $this->assertSame(1, $resumen['ventas_anuladas']);
        $this->assertSame([], $resumen['pendientes']);
    }

    public function test_contrato_crearVentaDeEncargo_con_saldo_y_saldo_cero(): void
    {
        $cajaId = Fixtures::abrirCaja();
        $pastelId = Fixtures::crearProducto([
            'nombre' => 'Pastel encargo',
            'precio' => '80000.00',
            'tipo_control' => 'estado',
            'disponible' => 1,
        ]);

        $pdo = $this->pdo();
        $pdo->exec(
            "INSERT INTO pedidos_encargo (id, nombre_cliente, producto_id, entrega_en, precio_total, abono, estado, usuario_id)
             VALUES (1, 'Cliente 1', {$pastelId}, '2026-12-01 10:00:00', 80000.00, 30000.00, 'listo', 2),
                    (2, 'Cliente 2', {$pastelId}, '2026-12-01 11:00:00', 60000.00, 60000.00, 'listo', 2)"
        );

        /** @var VentasService $servicio */
        $servicio = Contenedor::get(VentasService::class);

        $venta1 = Db::transaccion(static fn(): array => $servicio->crearVentaDeEncargo(
            ['id' => 1, 'producto_id' => $pastelId],
            '50000.00',
            [['metodo' => 'efectivo', 'monto' => 50000]],
            ['id' => $cajaId],
            2
        ));

        $this->assertSame(0, $venta1['mesa']);
        $this->assertSame(1, $venta1['encargo_id']);
        $this->assertSame('pagada', $venta1['estado']);
        $this->assertSame('50000.00', $venta1['total']);

        $venta2 = Db::transaccion(static fn(): array => $servicio->crearVentaDeEncargo(
            ['id' => 2, 'producto_id' => $pastelId],
            '0.00',
            [],
            ['id' => $cajaId],
            2
        ));

        $this->assertSame('pagada', $venta2['estado']);
        $this->assertSame('0.00', $venta2['total']);
        $this->assertSame([], $venta2['pagos']);
    }

    public function test_venta_total_cero_en_mesa_0_y_mesa_1_permite_cerrar_caja(): void
    {
        Fixtures::abrirCaja();
        $gratisId = Fixtures::crearProducto([
            'nombre' => 'Muestra gratis',
            'precio' => '0.00',
            'modalidad' => 'ambas',
            'tipo_control' => 'estado',
            'disponible' => 1,
        ]);
        $token = Api::tokenPara('empleado');

        $resMesa0 = Api::llamar('POST', '/ventas', [
            'mesa' => 0,
            'items' => [['producto_id' => $gratisId, 'cantidad' => 1]],
        ], $token);
        $this->assertSame(201, $resMesa0['status']);
        $this->assertSame('pagada', $resMesa0['body']['data']['estado']);
        $this->assertSame('0.00', $resMesa0['body']['data']['total']);

        $resMesa1 = Api::llamar('POST', '/ventas', [
            'mesa' => 1,
            'items' => [['producto_id' => $gratisId, 'cantidad' => 1]],
        ], $token);
        $this->assertSame(201, $resMesa1['status']);
        $venta1Id = (int) $resMesa1['body']['data']['id'];

        $resPagar = Api::llamar('POST', "/ventas/{$venta1Id}/pagos", ['pagos' => []], $token);
        $this->assertSame(200, $resPagar['status']);
        $this->assertSame('pagada', $resPagar['body']['data']['estado']);

        $resCierre = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $token);
        $this->assertSame(200, $resCierre['status']);
    }
}
