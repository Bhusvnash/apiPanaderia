<?php

declare(strict_types=1);

namespace Tests\Cajas;

use App\Core\Contenedor;
use App\Modules\Cajas\CajasService;
use Tests\Soporte\Api;
use Tests\Soporte\Concurrencia;
use Tests\Soporte\Fixtures;
use Tests\Soporte\TestCase;

/**
 * Suite de integración para T3.2 · Apertura de caja (RF-04.1, RF-04.2, RF-04.4).
 */
final class CajasTest extends TestCase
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

    public function test_RN04_rutas_cajas_sin_token_dan_401(): void
    {
        foreach ([['GET', '/cajas/actual'], ['POST', '/cajas/abrir'], ['GET', '/cajas']] as [$metodo, $ruta]) {
            $res = Api::llamar($metodo, $ruta);
            $this->assertSame(401, $res['status'], "{$metodo} {$ruta} debe exigir token");
        }
    }

    public function test_RN04_panadero_recibe_403_y_empleado_y_admin_entran(): void
    {
        $tokenPanadero = Api::tokenPara('panadero');
        foreach ([['GET', '/cajas/actual', []], ['POST', '/cajas/abrir', []], ['GET', '/cajas', []]] as [$m, $r, $c]) {
            $res = Api::llamar($m, $r, $c, $tokenPanadero);
            $this->assertSame(403, $res['status']);
            $this->assertSame('SIN_PERMISO', $res['body']['error']['codigo']);
        }

        $tokenEmpleado = Api::tokenPara('empleado');
        $resAbrir = Api::llamar('POST', '/cajas/abrir', [], $tokenEmpleado);
        $this->assertSame(201, $resAbrir['status']);
        $this->assertSame('200000.00', $resAbrir['body']['data']['base_inicial']);

        $tokenAdmin = Api::tokenPara('admin');
        $resActual = Api::llamar('GET', '/cajas/actual', [], $tokenAdmin);
        $this->assertSame(200, $resActual['status']);
        $this->assertSame('abierta', $resActual['body']['data']['estado']);
    }

    // =========================================================================
    // GET /cajas/actual (RF-04.1)
    // =========================================================================

    public function test_RF04_actual_sin_caja_abierta_da_404(): void
    {
        $token = Api::tokenPara('empleado');
        $res = Api::llamar('GET', '/cajas/actual', [], $token);

        $this->assertSame(404, $res['status']);
        $this->assertSame('CAJA_NO_ABIERTA', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // Reinicio de preparados en apertura (RN-10, RN-35)
    // =========================================================================

    public function test_RN10_primera_apertura_del_dia_reinicia_preparados_y_segunda_no(): void
    {
        $panId = Fixtures::crearProducto([
            'nombre' => 'Pan artesanal T32',
            'tipo_control' => 'stock',
            'es_preparado' => 1,
        ]);
        $token = Api::tokenPara('empleado');

        $resIng = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $panId,
            'tipo' => 'tanda',
            'cantidad' => 12,
        ], $token);
        $this->assertSame(201, $resIng['status']);

        // Primera apertura del día -> reinicia pan a 0
        $resAbrir1 = Api::llamar('POST', '/cajas/abrir', [], $token);
        $this->assertSame(201, $resAbrir1['status']);
        $reiniciados1 = $resAbrir1['body']['data']['preparados_reiniciados'];
        $this->assertCount(1, $reiniciados1);
        $this->assertSame($panId, $reiniciados1[0]['producto_id']);
        $this->assertSame(12, $reiniciados1[0]['cantidad_descartada']);

        $pdo = $this->pdo();
        $this->assertSame(0, (int) $pdo->query("SELECT stock FROM productos WHERE id = {$panId}")->fetchColumn());
        $movReinicio = (int) $pdo->query(
            "SELECT cantidad FROM movimientos_stock WHERE producto_id = {$panId} AND tipo = 'reinicio'"
        )->fetchColumn();
        $this->assertSame(-12, $movReinicio);
        $this->assertSumaMovimientosIgualStock($panId);

        // Cerrar la caja 1 en SQL para abrir otra el mismo día
        $caja1Id = (int) $resAbrir1['body']['data']['id'];
        $pdo->exec(
            "UPDATE cajas
             SET estado = 'cerrada', usuario_cierre_id = 2, cerrada_en = NOW(),
                 efectivo_esperado = 200000.00, efectivo_contado = 200000.00, diferencia = 0.00
             WHERE id = {$caja1Id}"
        );

        // Nueva tanda de 8 panes
        Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $panId,
            'tipo' => 'tanda',
            'cantidad' => 8,
        ], $token);

        // Segunda apertura del día sin flag -> NO toca el stock
        $resAbrir2 = Api::llamar('POST', '/cajas/abrir', [], $token);
        $this->assertSame(201, $resAbrir2['status']);
        $this->assertSame([], $resAbrir2['body']['data']['preparados_reiniciados']);
        $this->assertSame(8, (int) $pdo->query("SELECT stock FROM productos WHERE id = {$panId}")->fetchColumn());

        // Cerrar la caja 2 y abrir una tercera con reiniciar_preparados: true -> SÍ reinicia
        $caja2Id = (int) $resAbrir2['body']['data']['id'];
        $pdo->exec(
            "UPDATE cajas
             SET estado = 'cerrada', usuario_cierre_id = 2, cerrada_en = NOW(),
                 efectivo_esperado = 200000.00, efectivo_contado = 200000.00, diferencia = 0.00
             WHERE id = {$caja2Id}"
        );

        $resAbrir3 = Api::llamar('POST', '/cajas/abrir', ['reiniciar_preparados' => true], $token);
        $this->assertSame(201, $resAbrir3['status']);
        $this->assertCount(1, $resAbrir3['body']['data']['preparados_reiniciados']);
        $this->assertSame(0, (int) $pdo->query("SELECT stock FROM productos WHERE id = {$panId}")->fetchColumn());
        $this->assertSumaMovimientosIgualStock($panId);
    }

    public function test_RN10_y_RN35_false_impide_reinicio_y_caja_de_ayer_no_impide_primera_de_hoy(): void
    {
        $panId = Fixtures::crearProducto([
            'nombre' => 'Croissant T32',
            'tipo_control' => 'stock',
            'es_preparado' => 1,
        ]);
        $token = Api::tokenPara('empleado');
        Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $panId,
            'tipo' => 'tanda',
            'cantidad' => 5,
        ], $token);

        // Insertar caja cerrada de ayer (hora Colombia)
        $pdo = $this->pdo();
        $pdo->exec(
            "INSERT INTO cajas (estado, base_inicial, usuario_apertura_id, abierta_en, usuario_cierre_id, cerrada_en, efectivo_esperado, efectivo_contado, diferencia)
             VALUES ('cerrada', 200000.00, 2, DATE_SUB(NOW(), INTERVAL 1 DAY), 2, DATE_SUB(NOW(), INTERVAL 1 DAY), 200000.00, 200000.00, 0.00)"
        );

        // Con reiniciar_preparados: false aunque sea la primera de hoy -> NO reinicia
        $resFalse = Api::llamar('POST', '/cajas/abrir', ['reiniciar_preparados' => false], $token);
        $this->assertSame(201, $resFalse['status']);
        $this->assertSame([], $resFalse['body']['data']['preparados_reiniciados']);
        $this->assertSame(5, (int) $pdo->query("SELECT stock FROM productos WHERE id = {$panId}")->fetchColumn());

        // Cerrar esa caja y probar validación de reiniciar_preparados no booleano -> 422
        $cajaId = (int) $resFalse['body']['data']['id'];
        $pdo->exec(
            "UPDATE cajas
             SET estado = 'cerrada', usuario_cierre_id = 2, cerrada_en = NOW(),
                 efectivo_esperado = 200000.00, efectivo_contado = 200000.00, diferencia = 0.00
             WHERE id = {$cajaId}"
        );

        $resInvalido = Api::llamar('POST', '/cajas/abrir', ['reiniciar_preparados' => 'si'], $token);
        $this->assertSame(422, $resInvalido['status']);
        $this->assertSame('VALIDACION', $resInvalido['body']['error']['codigo']);
    }

    // =========================================================================
    // Concurrencia en apertura (RN-08, RNF-19)
    // =========================================================================

    public function test_RNF19_dos_aperturas_simultaneas_una_201_y_otra_409(): void
    {
        $token = Api::tokenPara('empleado');
        $codigo = <<<PHP
\$res = \\Tests\\Soporte\\Api::llamar('POST', '/cajas/abrir', [], '{$token}');
echo json_encode(['status' => \$res['status'], 'codigo' => \$res['body']['error']['codigo'] ?? null]);
PHP;

        $resultados = Concurrencia::enParalelo([$codigo, $codigo]);
        $statuses = array_map(static fn(array $r): int => (int) ($r['json']['status'] ?? 0), $resultados);
        sort($statuses);

        $this->assertSame(201, $statuses[0]);
        $this->assertContains($statuses[1], [409, 503]);

        $errores = array_values(array_filter(
            array_map(static fn(array $r): ?string => $r['json']['codigo'] ?? null, $resultados)
        ));
        $this->assertCount(1, $errores);
        $this->assertContains($errores[0], ['CAJA_YA_ABIERTA', 'REINTENTAR']);

        $abiertas = (int) $this->pdo()->query("SELECT COUNT(*) FROM cajas WHERE estado = 'abierta'")->fetchColumn();
        $this->assertSame(1, $abiertas);
    }

    // =========================================================================
    // Listado y contrato CajasService (RF-04.4, RN-07)
    // =========================================================================

    public function test_RF04_listar_cajas_y_contrato_cajaAbiertaOFallar(): void
    {
        /** @var CajasService $servicio */
        $servicio = Contenedor::get(CajasService::class);
        $this->assertNull($servicio->cajaAbierta());

        $token = Api::tokenPara('admin');
        Api::llamar('POST', '/cajas/abrir', ['base_inicial' => 150000], $token);

        $abierta = $servicio->cajaAbiertaOFallar();
        $this->assertSame('150000.00', $abierta['base_inicial']);

        $resLista = Api::llamar('GET', '/cajas', [], $token, ['estado' => 'abierta']);
        $this->assertSame(200, $resLista['status']);
        $this->assertSame(1, $resLista['body']['data']['total']);

        $resInvalido = Api::llamar('GET', '/cajas', [], $token, ['estado' => 'invalida']);
        $this->assertSame(422, $resInvalido['status']);
    }
}
