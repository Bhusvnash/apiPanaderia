<?php

declare(strict_types=1);

namespace Tests\Soporte;

final class ArnesEjemploTest extends TestCase
{
    public function test_arnes_recrea_esquema_limpio_y_api_responde(): void
    {
        $totalCajas = (int) $this->pdo()->query('SELECT COUNT(*) FROM cajas')->fetchColumn();
        $this->assertSame(0, $totalCajas);

        $token = Api::tokenPara('admin');
        $res = Api::llamar('GET', '/auth/me', [], $token);

        $this->assertSame(200, $res['status']);
        $this->assertSame('admin', $res['body']['data']['nombre_usuario']);

        $this->cargarDatosPrueba();
        $totalCajasConDemo = (int) $this->pdo()->query('SELECT COUNT(*) FROM cajas')->fetchColumn();
        $this->assertSame(1, $totalCajasConDemo);
    }

    public function test_arnes_parte_de_cero_tras_cargar_datos_prueba(): void
    {
        $totalCajas = (int) $this->pdo()->query('SELECT COUNT(*) FROM cajas')->fetchColumn();
        $this->assertSame(0, $totalCajas);
    }

    public function test_RNF19_concurrencia_en_dos_procesos_paralelos_contra_la_base(): void
    {
        $codigo = <<<'PHP'
try {
    $pdo = \App\Core\Db::conectar();
    $stmt = $pdo->prepare(
        "INSERT INTO cajas (estado, base_inicial, usuario_apertura_id, abierta_en)
         VALUES ('abierta', 200000.00, 2, NOW())"
    );
    $stmt->execute();
    echo json_encode(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
} catch (\PDOException $e) {
    echo json_encode(['ok' => false, 'code' => (int) ($e->errorInfo[1] ?? 0)]);
}
PHP;

        $resultados = Concurrencia::enParalelo([$codigo, $codigo]);
        $this->assertCount(2, $resultados);

        $exitos = array_filter($resultados, static fn (array $r): bool => ($r['json']['ok'] ?? false) === true);
        $duplicados = array_filter($resultados, static fn (array $r): bool => ($r['json']['ok'] ?? true) === false && ($r['json']['code'] ?? 0) === 1062);

        $this->assertCount(1, $exitos);
        $this->assertCount(1, $duplicados);
    }
}
