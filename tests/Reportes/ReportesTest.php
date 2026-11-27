<?php

declare(strict_types=1);

namespace Tests\Reportes;

use Tests\Soporte\Api;
use Tests\Soporte\TestCase;

final class ReportesTest extends TestCase
{
    public function test_RN04_reportes_requieren_autenticacion(): void
    {
        foreach (['/reportes/ventas', '/reportes/producto-mas-vendido', '/reportes/stock-bajo'] as $ruta) {
            $res = Api::llamar('GET', $ruta);
            $this->assertSame(401, $res['status'], "GET {$ruta} debe exigir token");
            $this->assertSame('TOKEN_INVALIDO', $res['body']['error']['codigo']);
        }
    }

    public function test_RN04_empleado_y_panadero_reciben_403(): void
    {
        $this->cargarDatosPrueba();

        foreach (['empleado', 'panadero'] as $rol) {
            $token = Api::tokenPara($rol);
            foreach (['/reportes/ventas', '/reportes/producto-mas-vendido', '/reportes/stock-bajo'] as $ruta) {
                $res = Api::llamar('GET', $ruta, [], $token);
                $this->assertSame(403, $res['status'], "Rol {$rol} debe recibir 403 en {$ruta}");
                $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
            }
        }
    }

    public function test_periodo_o_fecha_invalidos_devuelven_422(): void
    {
        $this->cargarDatosPrueba();
        $token = Api::tokenPara('admin');

        $resPeriodo = Api::llamar('GET', '/reportes/ventas', [], $token, ['periodo' => 'anio']);
        $this->assertSame(422, $resPeriodo['status']);
        $this->assertSame('VALIDACION', $resPeriodo['body']['error']['codigo']);
        $this->assertArrayHasKey('periodo', $resPeriodo['body']['error']['detalles']);

        $resFecha = Api::llamar('GET', '/reportes/ventas', [], $token, [
            'periodo' => 'semana',
            'fecha' => '2026-02-30',
        ]);
        $this->assertSame(422, $resFecha['status']);
        $this->assertSame('VALIDACION', $resFecha['body']['error']['codigo']);
        $this->assertArrayHasKey('fecha', $resFecha['body']['error']['detalles']);
    }

    public function test_RN35_semana_lunes_a_domingo_y_mes_calendario(): void
    {
        $this->cargarDatosPrueba();
        $token = Api::tokenPara('admin');

        $resSemana = Api::llamar('GET', '/reportes/ventas', [], $token, [
            'periodo' => 'semana',
            'fecha' => '2026-11-26',
        ]);
        $this->assertSame(200, $resSemana['status']);
        $this->assertSame('2026-11-23', $resSemana['body']['data']['desde']);
        $this->assertSame('2026-11-29', $resSemana['body']['data']['hasta']);

        $resMes = Api::llamar('GET', '/reportes/ventas', [], $token, [
            'periodo' => 'mes',
            'fecha' => '2026-11-26',
        ]);
        $this->assertSame(200, $resMes['status']);
        $this->assertSame('2026-11-01', $resMes['body']['data']['desde']);
        $this->assertSame('2026-11-30', $resMes['body']['data']['hasta']);
    }

    public function test_RN32_solo_ventas_pagadas_cuentan_y_anulacion_reduce_total(): void
    {
        $this->cargarDatosPrueba();
        $token = Api::tokenPara('admin');

        // Escenario datos_prueba: ayer 2026-11-25 hubo 7 ventas (6 pagadas y 1 anulada).
        // Venta 7 es encargo y aporta su saldo (70.000). Total ventas pagadas: 153.800.
        $res = Api::llamar('GET', '/reportes/ventas', [], $token, [
            'periodo' => 'semana',
            'fecha' => '2026-11-25',
        ]);
        $this->assertSame(200, $res['status']);
        $this->assertSame('153800.00', $res['body']['data']['total']);
        $this->assertSame(6, $res['body']['data']['cantidad_ventas']);

        // Anular una venta pagada (venta 1 con total 5.600) reduce el total del reporte
        $resAnular = Api::llamar('POST', '/ventas/1/anular', [
            'motivo' => 'Devolución completa de la compra',
        ], $token);
        $this->assertSame(200, $resAnular['status']);

        $resDespues = Api::llamar('GET', '/reportes/ventas', [], $token, [
            'periodo' => 'semana',
            'fecha' => '2026-11-25',
        ]);
        $this->assertSame(200, $resDespues['status']);
        $this->assertSame('148200.00', $resDespues['body']['data']['total']);
        $this->assertSame(5, $resDespues['body']['data']['cantidad_ventas']);
    }

    public function test_RN34_producto_mas_vendido_agrupa_por_base_y_separa_unidades(): void
    {
        $this->cargarDatosPrueba();
        $token = Api::tokenPara('admin');

        $res = Api::llamar('GET', '/reportes/producto-mas-vendido', [], $token, [
            'periodo' => 'semana',
            'fecha' => '2026-11-25',
            'limite' => 5,
        ]);
        $this->assertSame(200, $res['status']);

        // Café en mesa (id 1) y Café para llevar (id 2, base 1) suman juntos
        $itemsUnd = $res['body']['data']['und'];
        $cafe = null;
        foreach ($itemsUnd as $item) {
            if ($item['producto_base_id'] === 1) {
                $cafe = $item;
                break;
            }
        }
        $this->assertNotNull($cafe, 'Café (base 1) debe aparecer en ranking und');
        // Venta 1 (2 und) + Venta 2 (2 und) + Venta 6 (4 und) = 8 unidades
        $this->assertSame('8', (string) $cafe['unidades']);

        // Pastel por libra (unidad lb) no se mezcla en und, aparece en lb
        $this->assertNotEmpty($res['body']['data']['lb']);
        $this->assertSame(6, $res['body']['data']['lb'][0]['producto_base_id']);
    }

    public function test_RN26_stock_bajo_respeta_umbral_y_excluye_sin_umbral(): void
    {
        $this->cargarDatosPrueba();
        $token = Api::tokenPara('admin');

        // En datos_prueba:
        // Pan (id 5, umbral 15): stock es 16 -> NO aparece
        // Gaseosa (id 9, umbral 6): stock es 5 -> SÍ aparece
        // Empanada (id 3, umbral NULL): NUNCA aparece
        $res = Api::llamar('GET', '/reportes/stock-bajo', [], $token);
        $this->assertSame(200, $res['status']);

        $ids = array_column($res['body']['data']['items'], 'id');
        $this->assertContains(9, $ids, 'Gaseosa con stock 5 <= umbral 6 debe aparecer');
        $this->assertNotContains(5, $ids, 'Pan con stock 16 > umbral 15 no debe aparecer');
        $this->assertNotContains(3, $ids, 'Empanada sin umbral nunca debe aparecer');

        // Si el stock de Pan baja a 15, ahora sí debe aparecer
        $this->pdo()->exec('UPDATE productos SET stock = 15 WHERE id = 5');

        $res2 = Api::llamar('GET', '/reportes/stock-bajo', [], $token);
        $ids2 = array_column($res2['body']['data']['items'], 'id');
        $this->assertContains(5, $ids2, 'Pan con stock 15 <= umbral 15 debe aparecer');
    }
}
