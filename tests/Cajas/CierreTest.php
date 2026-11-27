<?php

declare(strict_types=1);

namespace Tests\Cajas;

use App\Core\Dinero;
use Tests\Soporte\Api;
use Tests\Soporte\Fixtures;
use Tests\Soporte\TestCase;

/**
 * Suite de integración para T5.2 · Cierre de caja y arqueo (RF-04.1, RF-04.3, RN-11).
 */
final class CierreTest extends TestCase
{
    private string $tokenAdmin;
    private string $tokenEmpleado;
    private string $tokenPanadero;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokenAdmin    = Api::tokenPara('admin');
        $this->tokenEmpleado = Api::tokenPara('empleado');
        $this->tokenPanadero = Api::tokenPara('panadero');
    }

    // =========================================================================
    // Permisos y autenticación (RN-04)
    // =========================================================================

    public function test_cerrar_sin_token_da_401(): void
    {
        $res = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000]);
        $this->assertSame(401, $res['status']);
    }

    public function test_panadero_recibe_403_al_cerrar_caja(): void
    {
        Fixtures::abrirCaja();
        $res = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenPanadero);
        $this->assertSame(403, $res['status']);
        $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
    }

    public function test_empleado_puede_cerrar_caja(): void
    {
        Fixtures::abrirCaja();
        $res = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenEmpleado);
        $this->assertSame(200, $res['status']);
        $this->assertSame('cerrada', $res['body']['data']['estado']);
    }

    // =========================================================================
    // Validaciones de entrada
    // =========================================================================

    public function test_cerrar_sin_efectivo_contado_da_422(): void
    {
        Fixtures::abrirCaja();
        $res = Api::llamar('POST', '/cajas/cerrar', [], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
    }

    public function test_cerrar_con_efectivo_contado_negativo_da_422(): void
    {
        Fixtures::abrirCaja();
        $res = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => -100], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
    }

    public function test_cerrar_con_campo_no_permitido_da_422(): void
    {
        Fixtures::abrirCaja();
        $res = Api::llamar('POST', '/cajas/cerrar', [
            'efectivo_contado' => 200000,
            'otro_campo' => 'invalido',
        ], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // Estados de caja
    // =========================================================================

    public function test_cerrar_sin_caja_abierta_da_404(): void
    {
        $res = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenAdmin);
        $this->assertSame(404, $res['status']);
        $this->assertSame('CAJA_NO_ABIERTA', $res['body']['error']['codigo']);
    }

    public function test_cerrar_caja_ya_cerrada_da_404(): void
    {
        Fixtures::abrirCaja();
        $res1 = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenAdmin);
        $this->assertSame(200, $res1['status']);

        $res2 = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenAdmin);
        $this->assertSame(404, $res2['status']);
        $this->assertSame('CAJA_NO_ABIERTA', $res2['body']['error']['codigo']);
    }

    // =========================================================================
    // Ventas pendientes impiden el cierre (RN-11)
    // =========================================================================

    public function test_cerrar_con_ventas_pendientes_da_409_con_lista_en_detalles(): void
    {
        $cajaId = Fixtures::abrirCaja();
        $ventaPendienteId = Fixtures::crearVenta([
            'caja_id' => $cajaId,
            'mesa'    => 3,
            'total'   => '15000.00',
            'estado'  => 'pendiente',
        ]);

        $res = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenAdmin);
        $this->assertSame(409, $res['status']);
        $this->assertSame('VENTAS_PENDIENTES', $res['body']['error']['codigo']);

        $pendientes = $res['body']['error']['detalles']['pendientes'] ?? [];
        $this->assertNotEmpty($pendientes);
        $this->assertSame($ventaPendienteId, $pendientes[0]['id']);
        $this->assertSame(3, $pendientes[0]['mesa']);
        $this->assertSame('15000.00', $pendientes[0]['total']);
    }

    // =========================================================================
    // Arqueo y cálculo de diferencias (RN-11, RF-04.3)
    // Base 200000 + efectivo 35000 + contado 235000 -> diferencia 0
    // =========================================================================

    public function test_cierre_camino_feliz_base_200000_mas_35000_contado_235000_da_diferencia_cero(): void
    {
        $cajaId = Fixtures::abrirCaja(2, '200000.00');

        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Producto Venta Cierre',
            'tipo_control' => 'estado',
            'precio'       => '35000.00',
            'modalidad'    => 'ambas',
        ]);

        // Venta de 35.000 pagada con 50.000 en efectivo (vuelto 15.000)
        // El esperado debe usar 'monto' (35000), no 'recibido' (50000)
        $resVenta = Api::llamar('POST', '/ventas', [
            'mesa'  => 0,
            'items' => [['producto_id' => $prodId, 'cantidad' => 1]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 35000, 'recibido' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $resVenta['status']);

        // Cerrar caja con contado exacto 235.000
        $resCierre = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 235000], $this->tokenAdmin);
        $this->assertSame(200, $resCierre['status']);

        $data = $resCierre['body']['data'];
        $this->assertSame('cerrada', $data['estado']);
        $this->assertSame('200000.00', $data['base_inicial']);
        $this->assertSame('235000.00', $data['efectivo_esperado']);
        $this->assertSame('235000.00', $data['efectivo_contado']);
        $this->assertSame('0.00', $data['diferencia']);
        $this->assertSame(1, $data['ventas_pagadas']);
        $this->assertSame(0, $data['ventas_anuladas']);

        $this->assertNotEmpty($data['por_metodo']);
        $this->assertSame('efectivo', $data['por_metodo'][0]['metodo']);
        $this->assertSame('35000.00', $data['por_metodo'][0]['total']);
    }

    public function test_cierre_con_sobrante_y_faltante(): void
    {
        // Sobrante (+5000.00)
        $cajaId1 = Fixtures::abrirCaja(2, '200000.00');
        $resSob = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 205000], $this->tokenAdmin);
        $this->assertSame(200, $resSob['status']);
        $this->assertSame('5000.00', $resSob['body']['data']['diferencia']);

        // Faltante (-10000.00) tras abrir nueva caja
        $cajaId2 = Fixtures::abrirCaja(2, '200000.00');
        $resFal = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 190000], $this->tokenAdmin);
        $this->assertSame(200, $resFal['status']);
        $this->assertSame('-10000.00', $resFal['body']['data']['diferencia']);
    }

    public function test_ventas_anuladas_no_suman_en_efectivo_esperado(): void
    {
        $cajaId = Fixtures::abrirCaja(2, '200000.00');
        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Producto Anulado Cierre',
            'tipo_control' => 'estado',
            'precio'       => '10000.00',
            'modalidad'    => 'ambas',
        ]);

        $resVenta = Api::llamar('POST', '/ventas', [
            'mesa'  => 0,
            'items' => [['producto_id' => $prodId, 'cantidad' => 1]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 10000, 'recibido' => 10000]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $resVenta['status']);
        $ventaId = $resVenta['body']['data']['id'];

        // Anular la venta
        $resAnular = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Anulación antes de cierre'], $this->tokenAdmin);
        $this->assertSame(200, $resAnular['status']);

        // Al cerrar, el efectivo esperado debe seguir siendo solo la base 200.000
        $resCierre = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenAdmin);
        $this->assertSame(200, $resCierre['status']);

        $data = $resCierre['body']['data'];
        $this->assertSame('200000.00', $data['efectivo_esperado']);
        $this->assertSame('0.00', $data['diferencia']);
        $this->assertSame(0, $data['ventas_pagadas']);
        $this->assertSame(1, $data['ventas_anuladas']);
    }

    public function test_abono_de_encargo_no_pasa_por_caja(): void
    {
        $pdo = $this->pdo();
        $cajaId = Fixtures::abrirCaja(2, '200000.00');
        $prodId = Fixtures::crearProducto(['nombre' => 'Torta Abono Cierre', 'modalidad' => 'ambas']);

        // Crear encargo con abono de 20.000 directamente en BD (RN-28: informativo, no pasa por caja)
        $pdo->exec(
            "INSERT INTO pedidos_encargo
                (usuario_id, producto_id, nombre_cliente, nota, precio_total, abono, estado, entrega_en)
             VALUES (2, {$prodId}, 'Cliente Abono', NULL, '60000.00', '20000.00', 'listo', DATE_ADD(CURDATE(), INTERVAL 1 DAY))"
        );

        // El esperado debe ser exactamente 200.000
        $resCierre = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 200000], $this->tokenAdmin);
        $this->assertSame(200, $resCierre['status']);
        $this->assertSame('200000.00', $resCierre['body']['data']['efectivo_esperado']);
    }

    public function test_solo_cierra_una_abierta_y_tras_cerrar_se_puede_abrir_otra(): void
    {
        // 1. Abrir primera caja
        $resAbrir1 = Api::llamar('POST', '/cajas/abrir', ['base_inicial' => 150000], $this->tokenAdmin);
        $this->assertSame(201, $resAbrir1['status']);

        // 2. Cerrarla
        $resCerrar = Api::llamar('POST', '/cajas/cerrar', ['efectivo_contado' => 150000], $this->tokenAdmin);
        $this->assertSame(200, $resCerrar['status']);
        $this->assertSame('cerrada', $resCerrar['body']['data']['estado']);

        // 3. Abrir segunda caja sin conflicto
        $resAbrir2 = Api::llamar('POST', '/cajas/abrir', ['base_inicial' => 200000], $this->tokenAdmin);
        $this->assertSame(201, $resAbrir2['status']);
        $this->assertSame('abierta', $resAbrir2['body']['data']['estado']);
    }

    // =========================================================================
    // RF-04.1 · GET /cajas/actual refleja efectivo esperado hasta el momento
    // =========================================================================

    public function test_RF04_actual_muestra_efectivo_esperado_en_tiempo_real(): void
    {
        $cajaId = Fixtures::abrirCaja(2, '200000.00');

        // Antes de ventas: efectivo esperado = base = 200.000
        $resAct1 = Api::llamar('GET', '/cajas/actual', [], $this->tokenAdmin);
        $this->assertSame(200, $resAct1['status']);
        $this->assertSame('200000.00', $resAct1['body']['data']['efectivo_esperado']);

        // Venta de 12.000 en efectivo
        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Empanada Actual',
            'tipo_control' => 'estado',
            'precio'       => '6000.00',
            'modalidad'    => 'ambas',
        ]);
        Api::llamar('POST', '/ventas', [
            'mesa'  => 0,
            'items' => [['producto_id' => $prodId, 'cantidad' => 2]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 12000, 'recibido' => 12000]],
        ], $this->tokenAdmin);

        // Después de venta: efectivo esperado = 200.000 + 12.000 = 212.000
        $resAct2 = Api::llamar('GET', '/cajas/actual', [], $this->tokenAdmin);
        $this->assertSame(200, $resAct2['status']);
        $this->assertSame('212000.00', $resAct2['body']['data']['efectivo_esperado']);
    }
}
