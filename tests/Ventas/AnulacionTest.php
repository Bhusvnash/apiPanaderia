<?php

declare(strict_types=1);

namespace Tests\Ventas;

use App\Core\Contenedor;
use App\Modules\Ventas\VentasService;
use Tests\Soporte\Api;
use Tests\Soporte\Fixtures;
use Tests\Soporte\TestCase;

/**
 * Suite de integración para T5.1 · Anulación de ventas (RF-05.5).
 */
final class AnulacionTest extends TestCase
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
    // Permisos
    // =========================================================================

    public function test_sin_token_da_401(): void
    {
        $res = Api::llamar('POST', '/ventas/1/anular', ['motivo' => 'x']);
        $this->assertSame(401, $res['status']);
    }

    public function test_panadero_recibe_403(): void
    {
        $res = Api::llamar('POST', '/ventas/1/anular', ['motivo' => 'x'], $this->tokenPanadero);
        $this->assertSame(403, $res['status']);
        $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
    }

    public function test_empleado_recibe_403(): void
    {
        // Solo administrador puede anular (T5.1 · RF-05.5).
        $res = Api::llamar('POST', '/ventas/1/anular', ['motivo' => 'x'], $this->tokenEmpleado);
        $this->assertSame(403, $res['status']);
        $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // Validaciones de entrada
    // =========================================================================

    public function test_motivo_ausente_da_422(): void
    {
        $ventaId = Fixtures::crearVenta(['estado' => 'pendiente']);
        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", [], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('MOTIVO_OBLIGATORIO', $res['body']['error']['codigo']);
    }

    public function test_motivo_vacio_da_422(): void
    {
        $ventaId = Fixtures::crearVenta(['estado' => 'pendiente']);
        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => '   '], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('MOTIVO_OBLIGATORIO', $res['body']['error']['codigo']);
    }

    public function test_motivo_de_201_chars_da_422(): void
    {
        $ventaId = Fixtures::crearVenta(['estado' => 'pendiente']);
        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => str_repeat('x', 201)], $this->tokenAdmin);
        $this->assertSame(422, $res['status']);
        $this->assertSame('MOTIVO_OBLIGATORIO', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // Errores de negocio
    // =========================================================================

    public function test_venta_inexistente_da_404(): void
    {
        $res = Api::llamar('POST', '/ventas/999999/anular', ['motivo' => 'Prueba'], $this->tokenAdmin);
        $this->assertSame(404, $res['status']);
        $this->assertSame('NO_ENCONTRADO', $res['body']['error']['codigo']);
    }

    public function test_venta_ya_anulada_da_409(): void
    {
        $pdo = $this->pdo();
        $cajaId = Fixtures::abrirCaja();
        $ventaId = Fixtures::crearVenta(['caja_id' => $cajaId, 'estado' => 'pendiente']);

        // Primera anulación.
        $res1 = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Primera vez'], $this->tokenAdmin);
        $this->assertSame(200, $res1['status']);

        // Segunda anulación.
        $res2 = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Segunda vez'], $this->tokenAdmin);
        $this->assertSame(409, $res2['status']);
        $this->assertSame('VENTA_YA_ANULADA', $res2['body']['error']['codigo']);
    }

    // =========================================================================
    // Anulación exitosa · venta pendiente (sin stock, sin encargo)
    // =========================================================================

    public function test_anular_venta_pendiente_cambia_estado_y_graba_datos(): void
    {
        $cajaId = Fixtures::abrirCaja();
        $ventaId = Fixtures::crearVenta([
            'caja_id' => $cajaId,
            'estado'  => 'pendiente',
            'mesa'    => 2,
            'total'   => '8000.00',
        ]);

        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Cliente canceló'], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);

        $data = $res['body']['data'];
        $this->assertSame('anulada', $data['estado']);
        $this->assertSame('Cliente canceló', $data['motivo_anulacion']);
        $this->assertNotNull($data['anulada_en']);
        $this->assertNotNull($data['anulada_por']);
        $this->assertNull($data['pagado_en']);
    }

    // =========================================================================
    // Anulación exitosa · venta pagada (sin stock)
    // =========================================================================

    public function test_anular_venta_pagada_cambia_estado(): void
    {
        $cajaId = Fixtures::abrirCaja();
        $ventaId = Fixtures::crearVenta([
            'caja_id'   => $cajaId,
            'estado'    => 'pagada',
            'mesa'      => 0,
            'total'     => '5000.00',
            'pagado_en' => date('Y-m-d H:i:s'),
        ]);

        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Error en cobro'], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);
        $this->assertSame('anulada', $res['body']['data']['estado']);
    }

    // =========================================================================
    // Devolución de stock al anular (RN-19)
    // =========================================================================

    public function test_anular_venta_de_hoy_devuelve_stock(): void
    {
        $pdo = $this->pdo();
        Fixtures::abrirCaja();

        // Producto con stock.
        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Pan Anular Stock T51',
            'tipo_control' => 'stock',
            'stock'        => 10,
            'modalidad'    => 'ambas',
        ]);
        $pdo->exec("INSERT INTO movimientos_stock (producto_id, tipo, cantidad, usuario_id, nota) VALUES ({$prodId}, 'ajuste', 10, 1, 'Stock inicial')");

        // Creamos la venta usando la API (esto descuenta stock).
        $resCrear = Api::llamar('POST', '/ventas', [
            'mesa'  => 1,
            'items' => [['producto_id' => $prodId, 'cantidad' => 3]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $resCrear['status'], 'No se pudo crear la venta de prueba');
        $ventaId = $resCrear['body']['data']['id'];

        // Verificamos stock descontado.
        $stockTras = (int) $pdo->query("SELECT stock FROM productos WHERE id = {$prodId}")->fetchColumn();
        $this->assertSame(7, $stockTras, 'El stock debería ser 7 tras crear la venta');

        // Anulamos.
        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Devolver stock'], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);

        // El stock debe haber vuelto a 10.
        $stockFinal = (int) $pdo->query("SELECT stock FROM productos WHERE id = {$prodId}")->fetchColumn();
        $this->assertSame(10, $stockFinal, 'El stock debe recuperarse al anular la venta del día');

        // RNF-23: sum(movimientos) == stock.
        $sumaMovs = (int) $pdo->query(
            "SELECT COALESCE(SUM(cantidad),0) FROM movimientos_stock WHERE producto_id = {$prodId}"
        )->fetchColumn();
        $this->assertSame(10, $sumaMovs, 'RNF-23: suma de movimientos debe coincidir con stock final');
    }

    // =========================================================================
    // RN-19 · Preparados de días anteriores NO devuelven stock
    // =========================================================================

    public function test_RN19_preparado_de_dia_anterior_no_devuelve_stock(): void
    {
        $pdo = $this->pdo();

        // Producto preparado con stock.
        $prodId = Fixtures::crearProducto([
            'nombre'        => 'Croissant RN19 T51',
            'tipo_control'  => 'stock',
            'es_preparado'  => 1,
            'stock'         => 5,
            'modalidad'     => 'ambas',
        ]);

        // Simulamos una venta de ayer directamente en BD (bypass API para poder fijar fecha).
        $cajaId = Fixtures::abrirCaja();
        $pdo->exec(
            "INSERT INTO ventas (caja_id, mesa, total, estado, usuario_id, creado_en, pagado_en)
             VALUES ({$cajaId}, 1, '3000.00', 'pendiente', 2, DATE_SUB(NOW(), INTERVAL 1 DAY), NULL)"
        );
        $ventaId = (int) $pdo->lastInsertId();

        $pdo->exec(
            "INSERT INTO detalle_venta (venta_id, producto_id, cantidad, precio_unitario, subtotal)
             VALUES ({$ventaId}, {$prodId}, 2, '1500.00', '3000.00')"
        );

        // Descontamos el stock manualmente (simula lo que haría la venta real).
        $pdo->exec("UPDATE productos SET stock = stock - 2 WHERE id = {$prodId}");
        $pdo->exec(
            "INSERT INTO movimientos_stock (producto_id, tipo, cantidad, venta_id, usuario_id)
             VALUES ({$prodId}, 'venta', -2, {$ventaId}, 2)"
        );

        $stockAntes = (int) $pdo->query("SELECT stock FROM productos WHERE id = {$prodId}")->fetchColumn();
        $this->assertSame(3, $stockAntes);

        // Anulamos la venta de ayer.
        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'RN-19 test'], $this->tokenAdmin);
        $this->assertSame(200, $res['status'], json_encode($res['body']));

        // El stock NO debe haber cambiado.
        $stockFinal = (int) $pdo->query("SELECT stock FROM productos WHERE id = {$prodId}")->fetchColumn();
        $this->assertSame(3, $stockFinal, 'RN-19: preparados de días anteriores no devuelven stock');
    }

    // =========================================================================
    // Anular con encargo_id — doble de EncargosService inyectado en Contenedor
    // =========================================================================

    public function test_anular_venta_con_encargo_llama_liberarPorAnulacion(): void
    {
        // Doble de EncargosService — clase anónima simple sin referencias.
        $doble = new class {
            public bool $llamado = false;
            public int $encargoIdRecibido = 0;

            public function liberarPorAnulacion(int $encargoId): void
            {
                $this->encargoIdRecibido = $encargoId;
                $this->llamado = true;
            }
        };

        Contenedor::set('App\\Modules\\Encargos\\EncargosService', $doble);

        $pdo = $this->pdo();

        // Necesitamos un encargo en BD para satisfacer la FK de ventas.
        $prodId = Fixtures::crearProducto([
            'nombre'    => 'Torta Encargo T51',
            'modalidad' => 'ambas',
        ]);
        $pdo->exec(
            "INSERT INTO pedidos_encargo
                (usuario_id, producto_id, nombre_cliente, nota, precio_total, abono, estado, entrega_en)
             VALUES (2, {$prodId}, 'Cliente T51', 'Prueba T51', '50000.00', '10000.00', 'listo', DATE_ADD(CURDATE(), INTERVAL 1 DAY))"
        );
        $encargoId = (int) $pdo->lastInsertId();

        $cajaId = Fixtures::abrirCaja();
        $ventaId = Fixtures::crearVenta([
            'caja_id'    => $cajaId,
            'estado'     => 'pendiente',
            'encargo_id' => $encargoId,
        ]);

        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Encargo test'], $this->tokenAdmin);
        $this->assertSame(200, $res['status'], json_encode($res['body']));
        $this->assertTrue($doble->llamado, 'liberarPorAnulacion debería haber sido llamado');
        $this->assertSame($encargoId, $doble->encargoIdRecibido);
    }

    // =========================================================================
    // Casos adicionales T5.1 · RN-18 y RN-19
    // =========================================================================

    public function test_RN18_anular_venta_con_caja_cerrada_funciona(): void
    {
        $pdo = $this->pdo();
        $cajaId = Fixtures::abrirCaja();
        $ventaId = Fixtures::crearVenta([
            'caja_id'   => $cajaId,
            'estado'    => 'pagada',
            'mesa'      => 0,
            'total'     => '5000.00',
            'pagado_en' => date('Y-m-d H:i:s'),
        ]);

        // Cerrar la caja directamente en BD.
        $pdo->exec(
            "UPDATE cajas
             SET estado = 'cerrada',
                 usuario_cierre_id = 1,
                 cerrada_en = NOW(),
                 efectivo_esperado = '205000.00',
                 efectivo_contado = '205000.00',
                 diferencia = '0.00'
             WHERE id = {$cajaId}"
        );

        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Caja ya cerrada'], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);
        $this->assertSame('anulada', $res['body']['data']['estado']);
    }

    public function test_RN19_no_preparado_de_dia_anterior_devuelve_stock(): void
    {
        $pdo = $this->pdo();

        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Gaseosa RN19 T51',
            'tipo_control' => 'stock',
            'es_preparado' => 0,
            'stock'        => 5,
            'modalidad'    => 'ambas',
        ]);
        $pdo->exec("INSERT INTO movimientos_stock (producto_id, tipo, cantidad, usuario_id, nota) VALUES ({$prodId}, 'ajuste', 5, 1, 'Stock inicial')");

        $cajaId = Fixtures::abrirCaja();
        $pdo->exec(
            "INSERT INTO ventas (caja_id, mesa, total, estado, usuario_id, creado_en, pagado_en)
             VALUES ({$cajaId}, 1, '6000.00', 'pendiente', 2, DATE_SUB(NOW(), INTERVAL 1 DAY), NULL)"
        );
        $ventaId = (int) $pdo->lastInsertId();

        $pdo->exec(
            "INSERT INTO detalle_venta (venta_id, producto_id, cantidad, precio_unitario, subtotal)
             VALUES ({$ventaId}, {$prodId}, 2, '3000.00', '6000.00')"
        );
        $pdo->exec("UPDATE productos SET stock = stock - 2 WHERE id = {$prodId}");
        $pdo->exec(
            "INSERT INTO movimientos_stock (producto_id, tipo, cantidad, venta_id, usuario_id)
             VALUES ({$prodId}, 'venta', -2, {$ventaId}, 2)"
        );

        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Devolución no preparado ayer'], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);

        $stockFinal = (int) $pdo->query("SELECT stock FROM productos WHERE id = {$prodId}")->fetchColumn();
        $this->assertSame(5, $stockFinal, 'RN-19: productos no preparados de días anteriores sí devuelven stock');

        $sumaMovs = (int) $pdo->query(
            "SELECT COALESCE(SUM(cantidad), 0) FROM movimientos_stock WHERE producto_id = {$prodId}"
        )->fetchColumn();
        $this->assertSame(5, $sumaMovs);
    }

    public function test_RN19_venta_de_encargo_no_devuelve_stock(): void
    {
        $pdo = $this->pdo();

        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Ponqué Stock Encargo T51',
            'tipo_control' => 'stock',
            'stock'        => 5,
            'modalidad'    => 'ambas',
        ]);
        $pdo->exec("INSERT INTO movimientos_stock (producto_id, tipo, cantidad, usuario_id, nota) VALUES ({$prodId}, 'ajuste', 5, 1, 'Stock inicial')");

        $pdo->exec(
            "INSERT INTO pedidos_encargo
                (usuario_id, producto_id, nombre_cliente, nota, precio_total, abono, estado, entrega_en)
             VALUES (2, {$prodId}, 'Cliente Encargo Stock', NULL, '50000.00', '10000.00', 'reclamado', DATE_ADD(CURDATE(), INTERVAL 1 DAY))"
        );
        $encargoId = (int) $pdo->lastInsertId();

        $cajaId = Fixtures::abrirCaja();
        $ventaId = Fixtures::crearVenta([
            'caja_id'    => $cajaId,
            'estado'     => 'pagada',
            'mesa'       => 0,
            'encargo_id' => $encargoId,
            'total'      => '40000.00',
            'pagado_en'  => date('Y-m-d H:i:s'),
        ]);
        $pdo->exec(
            "INSERT INTO detalle_venta (venta_id, producto_id, cantidad, precio_unitario, subtotal)
             VALUES ({$ventaId}, {$prodId}, 1, '40000.00', '40000.00')"
        );

        $res = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Encargo sin devolución de stock'], $this->tokenAdmin);
        $this->assertSame(200, $res['status']);

        $stockFinal = (int) $pdo->query("SELECT stock FROM productos WHERE id = {$prodId}")->fetchColumn();
        $this->assertSame(5, $stockFinal, 'RN-19: una venta de encargo nunca devuelve stock');

        $movsAnulacion = (int) $pdo->query(
            "SELECT COUNT(*) FROM movimientos_stock WHERE producto_id = {$prodId} AND tipo = 'anulacion'"
        )->fetchColumn();
        $this->assertSame(0, $movsAnulacion);
    }

    public function test_RN18_venta_anulada_desaparece_de_arqueo_y_reportes(): void
    {
        $cajaId = Fixtures::abrirCaja();
        $prodId = Fixtures::crearProducto([
            'nombre'       => 'Café Arqueo T51',
            'tipo_control' => 'estado',
            'precio'       => '6000.00',
            'modalidad'    => 'ambas',
        ]);

        $resCrear = Api::llamar('POST', '/ventas', [
            'mesa'  => 0,
            'items' => [['producto_id' => $prodId, 'cantidad' => 2]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 12000, 'recibido' => 12000]],
        ], $this->tokenAdmin);
        $this->assertSame(201, $resCrear['status']);
        $ventaId = $resCrear['body']['data']['id'];

        /** @var VentasService $ventasService */
        $ventasService = Contenedor::get(VentasService::class);
        $arqueoAntes = $ventasService->resumenParaArqueo($cajaId);
        $this->assertSame('12000.00', $arqueoAntes['efectivo_cobrado']);
        $this->assertSame(1, $arqueoAntes['ventas_pagadas']);

        $resAnular = Api::llamar('POST', "/ventas/{$ventaId}/anular", ['motivo' => 'Error de registro'], $this->tokenAdmin);
        $this->assertSame(200, $resAnular['status']);

        $arqueoDespues = $ventasService->resumenParaArqueo($cajaId);
        $this->assertSame('0.00', $arqueoDespues['efectivo_cobrado']);
        $this->assertSame(0, $arqueoDespues['ventas_pagadas']);
        $this->assertSame(1, $arqueoDespues['ventas_anuladas']);

        $resReporte = Api::llamar('GET', '/reportes/ventas', [], $this->tokenAdmin, ['periodo' => 'semana']);
        $this->assertSame(200, $resReporte['status']);
        $this->assertSame('0.00', $resReporte['body']['data']['total']);
    }
}
