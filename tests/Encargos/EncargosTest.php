<?php

declare(strict_types=1);

namespace Tests\Encargos;

use App\Core\Db;
use Tests\Soporte\Api;
use Tests\Soporte\Concurrencia;
use Tests\Soporte\Fixtures;
use Tests\Soporte\TestCase;

/**
 * Suite de integración para T5.3 · Encargos (RF-06.1 a 06.5, RN-27 a 31, RN-37).
 */
final class EncargosTest extends TestCase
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
    // Helpers privados
    // =========================================================================

    /**
     * Crea un encargo vía API y devuelve el array del encargo.
     *
     * @param array<string, mixed> $sobreescribir
     * @return array<string, mixed>
     */
    private function crearEncargo(array $sobreescribir = []): array
    {
        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Torta_' . uniqid('', true),
            'tipo_control' => 'estado',
            'precio'       => '80000.00',
            'modalidad'    => 'ambas',
        ]);

        $datos = array_merge([
            'nombre_cliente' => 'Cliente Prueba',
            'producto_id'    => $prodId,
            'entrega_en'     => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total'   => 80000,
            'abono'          => 30000,
        ], $sobreescribir);

        $res = Api::llamar('POST', '/encargos', $datos, $this->tokenAdmin);
        $this->assertSame(201, $res['status'], 'crearEncargo helper falló: ' . json_encode($res['body']));

        return (array) $res['body']['data'];
    }

    // =========================================================================
    // Permisos y autenticación
    // =========================================================================

    public function test_sin_token_da_401_en_todas_las_rutas(): void
    {
        $rutas = [
            ['POST',  '/encargos',              ['nombre_cliente' => 'x', 'producto_id' => 1, 'entrega_en' => '2030-01-01', 'precio_total' => 1000, 'abono' => 0]],
            ['GET',   '/encargos',              []],
            ['GET',   '/encargos/1',            []],
            ['PATCH', '/encargos/1/estado',     ['estado' => 'listo']],
            ['POST',  '/encargos/1/reclamar',   []],
        ];

        foreach ($rutas as [$metodo, $ruta, $cuerpo]) {
            $res = Api::llamar($metodo, $ruta, $cuerpo);
            $this->assertSame(401, $res['status'], "Se esperaba 401 en {$metodo} {$ruta}");
        }
    }

    public function test_panadero_recibe_403_al_registrar(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado']);
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'x',
            'producto_id'    => $prodId,
            'entrega_en'     => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total'   => 1000,
            'abono'          => 0,
        ], $this->tokenPanadero);
        $this->assertSame(403, $res['status']);
        $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
    }

    public function test_panadero_puede_listar_encargos(): void
    {
        $res = Api::llamar('GET', '/encargos', [], $this->tokenPanadero);
        $this->assertSame(200, $res['status']);
    }

    public function test_panadero_puede_obtener_encargo(): void
    {
        $encargo = $this->crearEncargo();
        $res = Api::llamar('GET', '/encargos/' . $encargo['id'], [], $this->tokenPanadero);
        $this->assertSame(200, $res['status']);
    }

    public function test_panadero_puede_marcar_listo(): void
    {
        $encargo = $this->crearEncargo();
        $res = Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'listo'], $this->tokenPanadero);
        $this->assertSame(200, $res['status']);
        $this->assertSame('listo', $res['body']['data']['estado']);
    }

    public function test_panadero_recibe_403_al_cancelar(): void
    {
        $encargo = $this->crearEncargo();
        $res = Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'cancelado'], $this->tokenPanadero);
        $this->assertSame(403, $res['status']);
        $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
    }

    public function test_panadero_recibe_403_al_reclamar(): void
    {
        $encargo = $this->crearEncargo();
        Fixtures::abrirCaja();
        $res = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', ['pagos' => []], $this->tokenPanadero);
        $this->assertSame(403, $res['status']);
        $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // RF-06.1 · Registrar encargo
    // =========================================================================

    public function test_abono_mayor_que_total_da_422_abono_invalido(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado']);
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente',
            'producto_id'    => $prodId,
            'entrega_en'     => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total'   => 50000,
            'abono'          => 60000,
        ], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('ABONO_INVALIDO', $res['body']['error']['codigo']);
    }

    public function test_abono_igual_a_total_es_valido(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado']);
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente',
            'producto_id'    => $prodId,
            'entrega_en'     => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total'   => 50000,
            'abono'          => 50000,
        ], $this->tokenAdmin);
        $this->assertSame(201, $res['status']);
        $this->assertSame('50000.00', $res['body']['data']['abono']);
    }

    public function test_abono_cero_es_valido(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado']);
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente',
            'producto_id'    => $prodId,
            'entrega_en'     => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total'   => 50000,
            'abono'          => 0,
        ], $this->tokenAdmin);
        $this->assertSame(201, $res['status']);
        $this->assertSame('0.00', $res['body']['data']['abono']);
    }

    public function test_entrega_en_el_pasado_da_422(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado']);
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente',
            'producto_id'    => $prodId,
            'entrega_en'     => '2000-01-01 10:00:00',
            'precio_total'   => 50000,
            'abono'          => 0,
        ], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
    }

    public function test_producto_inactivo_da_422_producto_inactivo(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado', 'activo' => 0]);
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente',
            'producto_id'    => $prodId,
            'entrega_en'     => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total'   => 50000,
            'abono'          => 0,
        ], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('PRODUCTO_INACTIVO', $res['body']['error']['codigo']);
    }

    public function test_campos_desconocidos_da_422(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado']);
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente',
            'producto_id'    => $prodId,
            'entrega_en'     => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total'   => 50000,
            'abono'          => 0,
            'campo_extra'    => 'inválido',
        ], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
    }

    public function test_registrar_encargo_devuelve_datos_correctos(): void
    {
        $prodId  = Fixtures::crearProducto(['nombre' => 'Torta Especial', 'tipo_control' => 'estado']);
        $entrega = date('Y-m-d H:i:s', strtotime('+7 days'));
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'María García',
            'telefono'       => '3001234567',
            'producto_id'    => $prodId,
            'nota'           => 'Sin nueces',
            'entrega_en'     => $entrega,
            'precio_total'   => 80000,
            'abono'          => 30000,
        ], $this->tokenAdmin);

        $this->assertSame(201, $res['status']);
        $data = $res['body']['data'];
        $this->assertSame('María García', $data['nombre_cliente']);
        $this->assertSame('3001234567', $data['telefono']);
        $this->assertSame($prodId, $data['producto_id']);
        $this->assertSame('Sin nueces', $data['nota']);
        $this->assertSame('80000.00', $data['precio_total']);
        $this->assertSame('30000.00', $data['abono']);
        $this->assertSame('en_espera', $data['estado']);
        $this->assertNull($data['venta_id']);
    }

    // =========================================================================
    // RF-06.2 · Listar encargos
    // =========================================================================

    public function test_listar_ordena_por_entrega_en_asc(): void
    {
        $prodId = Fixtures::crearProducto(['tipo_control' => 'estado']);

        // Crear 3 encargos con fechas distintas (en orden inverso para verificar el orden).
        foreach (['+10 days', '+3 days', '+6 days'] as $offset) {
            $res = Api::llamar('POST', '/encargos', [
                'nombre_cliente' => 'Cliente',
                'producto_id'    => $prodId,
                'entrega_en'     => date('Y-m-d H:i:s', strtotime($offset)),
                'precio_total'   => 10000,
                'abono'          => 0,
            ], $this->tokenAdmin);
            $this->assertSame(201, $res['status']);
        }

        $res = Api::llamar('GET', '/encargos', [], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);
        $items = $res['body']['data']['items'];
        $this->assertCount(3, $items);

        // Verificar orden ascendente.
        $this->assertLessThanOrEqual($items[1]['entrega_en'], $items[1]['entrega_en']);
        $this->assertTrue($items[0]['entrega_en'] <= $items[1]['entrega_en']);
        $this->assertTrue($items[1]['entrega_en'] <= $items[2]['entrega_en']);
    }

    public function test_listar_filtra_por_estado(): void
    {
        $encargo = $this->crearEncargo();

        // Marcar como listo.
        Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'listo'], $this->tokenAdmin);

        $resListo = Api::llamar('GET', '/encargos', [], $this->tokenAdmin, ['estado' => 'listo']);
        $this->assertSame(200, $resListo['status']);
        $items = $resListo['body']['data']['items'];
        $this->assertNotEmpty($items);
        foreach ($items as $item) {
            $this->assertSame('listo', $item['estado']);
        }

        $resEspera = Api::llamar('GET', '/encargos', [], $this->tokenAdmin, ['estado' => 'en_espera']);
        $this->assertSame(200, $resEspera['status']);
        foreach ($resEspera['body']['data']['items'] as $item) {
            $this->assertSame('en_espera', $item['estado']);
        }
    }

    // =========================================================================
    // RF-06.3 · Obtener encargo por id
    // =========================================================================

    public function test_obtener_encargo_inexistente_da_404(): void
    {
        $res = Api::llamar('GET', '/encargos/999999', [], $this->tokenAdmin);
        $this->assertSame(404, $res['status']);
        $this->assertSame('NO_ENCONTRADO', $res['body']['error']['codigo']);
    }

    public function test_obtener_encargo_existente(): void
    {
        $encargo = $this->crearEncargo();
        $res = Api::llamar('GET', '/encargos/' . $encargo['id'], [], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);
        $this->assertSame($encargo['id'], $res['body']['data']['id']);
    }

    // =========================================================================
    // RF-06.4 · Cambiar estado (RN-27)
    // =========================================================================

    public function test_transicion_en_espera_a_listo_por_admin(): void
    {
        $encargo = $this->crearEncargo();
        $res = Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'listo'], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);
        $this->assertSame('listo', $res['body']['data']['estado']);
    }

    public function test_transicion_en_espera_a_cancelado_por_empleado(): void
    {
        $encargo = $this->crearEncargo();
        $res = Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'cancelado'], $this->tokenEmpleado);
        $this->assertSame(200, $res['status']);
        $this->assertSame('cancelado', $res['body']['data']['estado']);
    }

    public function test_reclamado_no_se_puede_cancelar_da_409_transicion_invalida(): void
    {
        $encargo = $this->crearEncargo();
        Fixtures::abrirCaja();
        // Reclamar primero.
        Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);

        // Intentar cancelar.
        $res = Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'cancelado'], $this->tokenAdmin);
        $this->assertSame(409, $res['status']);
        $this->assertSame('TRANSICION_INVALIDA', $res['body']['error']['codigo']);
    }

    public function test_cancelado_no_puede_pasar_a_listo_da_409(): void
    {
        $encargo = $this->crearEncargo();
        Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'cancelado'], $this->tokenAdmin);

        $res = Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'listo'], $this->tokenAdmin);
        $this->assertSame(409, $res['status']);
        $this->assertSame('TRANSICION_INVALIDA', $res['body']['error']['codigo']);
    }

    public function test_patch_estado_a_reclamado_da_409_transicion_invalida(): void
    {
        $encargo = $this->crearEncargo();

        $res = Api::llamar('PATCH', '/encargos/' . $encargo['id'] . '/estado', ['estado' => 'reclamado'], $this->tokenAdmin);
        $this->assertSame(409, $res['status']);
        $this->assertSame('TRANSICION_INVALIDA', $res['body']['error']['codigo']);

        $actual = Api::llamar('GET', '/encargos/' . $encargo['id'], [], $this->tokenAdmin);
        $this->assertSame('en_espera', $actual['body']['data']['estado']);
    }

    // =========================================================================
    // RF-06.5 · Reclamar encargo (RN-29, 30)
    // =========================================================================

    public function test_encargo_80000_abono_30000_genera_venta_50000_y_arqueo_suma_50000(): void
    {
        $cajaId  = Fixtures::abrirCaja(2, '200000.00');
        $encargo = $this->crearEncargo(['precio_total' => 80000, 'abono' => 30000]);

        // Reclamar con pago efectivo de 50000 (saldo exacto, sin vuelto).
        $res = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);

        $this->assertSame(201, $res['status'], json_encode($res['body']));
        $venta = $res['body']['data'];
        $this->assertSame('50000.00', $venta['total']);
        $this->assertSame('pagada', $venta['estado']);
        $this->assertSame($encargo['id'], $venta['encargo_id']);

        // Verificar que el encargo queda en 'reclamado' y tiene venta_id.
        $resEncargo = Api::llamar('GET', '/encargos/' . $encargo['id'], [], $this->tokenAdmin);
        $this->assertSame('reclamado', $resEncargo['body']['data']['estado']);
        $this->assertSame($venta['id'], $resEncargo['body']['data']['venta_id']);

        // Verificar arqueo: efectivo_esperado = base 200000 + efectivo cobrado 50000 = 250000.
        $resCaja = Api::llamar('GET', '/cajas/actual', [], $this->tokenAdmin);
        $this->assertSame(200, $resCaja['status']);
        $this->assertSame('250000.00', $resCaja['body']['data']['efectivo_esperado']);
    }

    public function test_reclamar_dos_veces_el_mismo_encargo_segunda_vez_da_409(): void
    {
        $this->crearEncargo();
        Fixtures::abrirCaja();
        $encargo = $this->crearEncargo(['precio_total' => 50000, 'abono' => 0]);

        // Primera vez.
        $res1 = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $res1['status']);

        // Segunda vez.
        $res2 = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(409, $res2['status']);
        $this->assertSame('TRANSICION_INVALIDA', $res2['body']['error']['codigo']);
    }

    public function test_reclamar_no_genera_movimientos_de_stock(): void
    {
        Fixtures::abrirCaja();
        $encargo = $this->crearEncargo(['precio_total' => 50000, 'abono' => 0]);

        $pdo = $this->pdo();
        $movAntesStmt = $pdo->query('SELECT COUNT(*) FROM movimientos_stock');
        $movAntes = (int) $movAntesStmt->fetchColumn();

        Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);

        $movDespuesStmt = $pdo->query('SELECT COUNT(*) FROM movimientos_stock');
        $movDespues = (int) $movDespuesStmt->fetchColumn();

        $this->assertSame($movAntes, $movDespues, 'Reclamar un encargo no debe generar movimientos de stock.');
    }

    public function test_saldo_cero_reclama_sin_pagos_rn30(): void
    {
        Fixtures::abrirCaja();
        // Abono igual al total → saldo cero.
        $encargo = $this->crearEncargo(['precio_total' => 50000, 'abono' => 50000]);

        $res = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [], $this->tokenAdmin);
        $this->assertSame(201, $res['status'], json_encode($res['body']));
        $this->assertSame('0.00', $res['body']['data']['total']);
    }

    public function test_sin_caja_abierta_reclamar_da_409_caja_cerrada(): void
    {
        $encargo = $this->crearEncargo(['precio_total' => 50000, 'abono' => 0]);
        // No abrimos caja.
        $res = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(409, $res['status']);
        $this->assertSame('CAJA_CERRADA', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // Concurrencia (RNF-17) — dos reclamos simultáneos
    // =========================================================================

    public function test_dos_reclamos_simultaneos_uno_201_y_otro_409(): void
    {
        Fixtures::abrirCaja();
        $id = $this->crearEncargo(['precio_total' => 50000, 'abono' => 0])['id'];

        $script = str_replace('__ID__', (string) $id, <<<'PHP'
$res = \Tests\Soporte\Api::llamar('POST', '/encargos/__ID__/reclamar',
    ['pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]]],
    \Tests\Soporte\Api::tokenPara('admin'));
echo json_encode(['status' => $res['status']]);
PHP);

        $r = Concurrencia::enParalelo([$script, $script]);
        $statuses = array_map(static fn (array $x): int => (int) ($x['json']['status'] ?? 0), $r);
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
    }

    // =========================================================================
    // RN-37 · Integración con T5.1: anular venta libera el encargo
    // =========================================================================

    public function test_anular_venta_de_encargo_vuelve_a_listo(): void
    {
        Fixtures::abrirCaja();
        $encargo = $this->crearEncargo(['precio_total' => 50000, 'abono' => 0]);

        // Reclamar.
        $resReclamo = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $resReclamo['status']);
        $ventaId = $resReclamo['body']['data']['id'];

        // Verificar estado reclamado.
        $resAntes = Api::llamar('GET', '/encargos/' . $encargo['id'], [], $this->tokenAdmin);
        $this->assertSame('reclamado', $resAntes['body']['data']['estado']);

        // Anular la venta.
        $resAnulacion = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Prueba RN-37'], $this->tokenAdmin);
        $this->assertSame(200, $resAnulacion['status']);

        // El encargo debe haber vuelto a 'listo'.
        $resDespues = Api::llamar('GET', '/encargos/' . $encargo['id'], [], $this->tokenAdmin);
        $this->assertSame(200, $resDespues['status']);
        $this->assertSame('listo', $resDespues['body']['data']['estado']);
        $this->assertNull($resDespues['body']['data']['venta_id']);
    }

    public function test_tras_anulacion_puede_reclamarse_de_nuevo(): void
    {
        Fixtures::abrirCaja();
        $encargo = $this->crearEncargo(['precio_total' => 50000, 'abono' => 0]);

        // Primera reclamación.
        $res1 = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $res1['status']);
        $ventaId = $res1['body']['data']['id'];

        // Anular la primera venta.
        Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Reclamo mal'], $this->tokenAdmin);

        // Segunda reclamación — debe funcionar.
        $res2 = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $res2['status'], json_encode($res2['body']));
        $this->assertSame('50000.00', $res2['body']['data']['total']);
        $this->assertNotSame($ventaId, $res2['body']['data']['id']);
    }

    // =========================================================================
    // RNF-17 · Atomicidad: fallo en crearVentaDeEncargo no deja encargo reclamado
    // =========================================================================

    public function test_si_pago_invalido_encargo_no_queda_reclamado(): void
    {
        Fixtures::abrirCaja();
        $encargo = $this->crearEncargo(['precio_total' => 50000, 'abono' => 0]);

        // Pago con método inválido → crearVentaDeEncargo lanzará excepción.
        $res = Api::llamar('POST', '/encargos/' . $encargo['id'] . '/reclamar', [
            'pagos' => [['metodo' => 'tarjeta_credito', 'monto' => 50000]],
        ], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);

        // El encargo debe seguir en_espera.
        $resEncargo = Api::llamar('GET', '/encargos/' . $encargo['id'], [], $this->tokenAdmin);
        $this->assertSame('en_espera', $resEncargo['body']['data']['estado']);
    }

    public function test_fecha_inexistente_en_entrega_da_422_y_no_500(): void
    {
        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Torta Fecha Inválida',
            'tipo_control' => 'estado',
            'precio'       => '50000.00',
            'modalidad'    => 'ambas',
        ]);

        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente Fecha Mala',
            'producto_id'    => $prodId,
            'entrega_en'     => '2027-02-31 10:00:00',
            'precio_total'   => 50000,
            'abono'          => 0,
        ], $this->tokenAdmin);

        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
        $this->assertArrayHasKey('entrega_en', $res['body']['error']['detalles']);
    }
}
