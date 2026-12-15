<?php

declare(strict_types=1);

namespace Tests\Productos;

use Tests\Soporte\Api;
use Tests\Soporte\TestCase;

/**
 * Suite de integración para T2.2 · Catálogo de productos.
 *
 * Cada test arranca con esquema limpio + 3 usuarios del seed de prueba.
 * Los fixtures de productos se crean en cada test que los necesita.
 */
final class ProductosTest extends TestCase
{
    // =========================================================================
    // Helpers de fixture
    // =========================================================================

    /**
     * Crea un producto mínimo válido y devuelve la respuesta completa.
     *
     * @param array<string, mixed> $extra  — campos opcionales a sobreescribir
     * @return array{status: int, body: array<string, mixed>}
     */
    private function crearProducto(array $extra = []): array
    {
        $token = Api::tokenPara('admin');
        $datos = array_merge([
            'nombre'       => 'Croissant ' . uniqid(),
            'categoria'    => 'Panadería',
            'precio'       => 3500,
            'unidad'       => 'und',
            'modalidad'    => 'ambas',
            'tipo_control' => 'estado',
        ], $extra);

        return Api::llamar('POST', '/productos', $datos, $token);
    }

    // =========================================================================
    // RF-02.1 Listar productos
    // =========================================================================

    public function test_RF02_1_lista_paginada_solo_activos_por_defecto(): void
    {
        $this->crearProducto(['nombre' => 'Pan A', 'activo' => false]); // inactivo vía PUT
        $this->crearProducto(['nombre' => 'Pan B']);

        // Desactivar "Pan A"
        $resPanA = $this->crearProducto(['nombre' => 'Pan C Inactivo']);
        $idInactivo = $resPanA['body']['data']['id'];
        $token = Api::tokenPara('admin');
        Api::llamar('PUT', "/productos/{$idInactivo}", ['activo' => false], $token);

        $res = Api::llamar('GET', '/productos', [], $token);
        $this->assertSame(200, $res['status']);
        $ids = array_column($res['body']['data']['items'], 'id');
        $this->assertNotContains($idInactivo, $ids, 'Inactivo no debe aparecer por defecto');
    }

    public function test_RF02_1_filtro_mesa_0_devuelve_solo_llevar_y_ambas(): void
    {
        $token = Api::tokenPara('admin');
        $this->crearProducto(['nombre' => 'Solo Mesa',   'modalidad' => 'mesa']);
        $this->crearProducto(['nombre' => 'Solo Llevar', 'modalidad' => 'llevar']);
        $this->crearProducto(['nombre' => 'Ambas',       'modalidad' => 'ambas']);

        $res = Api::llamar('GET', '/productos', [], $token, ['mesa' => '0']);
        $this->assertSame(200, $res['status']);

        $modalidades = array_unique(array_column($res['body']['data']['items'], 'modalidad'));
        $this->assertNotContains('mesa', $modalidades, '"mesa=0" no debe devolver modalidad mesa');
        $this->assertContains('llevar', $modalidades);
        $this->assertContains('ambas',  $modalidades);
    }

    public function test_RF02_1_filtro_mesa_1_devuelve_solo_mesa_y_ambas(): void
    {
        $token = Api::tokenPara('admin');
        $this->crearProducto(['nombre' => 'Solo Mesa2',   'modalidad' => 'mesa']);
        $this->crearProducto(['nombre' => 'Solo Llevar2', 'modalidad' => 'llevar']);
        $this->crearProducto(['nombre' => 'Ambas2',       'modalidad' => 'ambas']);

        $res = Api::llamar('GET', '/productos', [], $token, ['mesa' => '1']);
        $this->assertSame(200, $res['status']);

        $modalidades = array_unique(array_column($res['body']['data']['items'], 'modalidad'));
        $this->assertNotContains('llevar', $modalidades, '"mesa=1" no debe devolver modalidad llevar');
        $this->assertContains('mesa',  $modalidades);
        $this->assertContains('ambas', $modalidades);
    }

    public function test_RF02_1_filtro_mesa_fuera_de_rango_da_422(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('GET', '/productos', [], $token, ['mesa' => '6']);
        $this->assertSame(422, $res['status']);
    }

    // =========================================================================
    // RF-02.2 Consultar un producto
    // =========================================================================

    public function test_RF02_2_consultar_producto_existente(): void
    {
        $token = Api::tokenPara('empleado');
        $creado = $this->crearProducto(['nombre' => 'Muffin']);
        $id = $creado['body']['data']['id'];

        $res = Api::llamar('GET', "/productos/{$id}", [], $token);
        $this->assertSame(200, $res['status']);
        $this->assertSame($id, $res['body']['data']['id']);
        $this->assertSame('Muffin', $res['body']['data']['nombre']);
    }

    public function test_RF02_2_producto_inexistente_da_404(): void
    {
        $token = Api::tokenPara('empleado');
        $res = Api::llamar('GET', '/productos/99999', [], $token);
        $this->assertSame(404, $res['status']);
        $this->assertSame('NO_ENCONTRADO', $res['body']['error']['codigo']);
    }

    public function test_RF02_2_id_no_entero_da_404(): void
    {
        $token = Api::tokenPara('empleado');
        $res = Api::llamar('GET', '/productos/abc', [], $token);
        $this->assertSame(404, $res['status']);
    }

    // =========================================================================
    // RF-02.3 Crear producto
    // =========================================================================

    public function test_RF02_3_crear_producto_exitoso_201(): void
    {
        $res = $this->crearProducto(['nombre' => 'Torta de queso']);
        $this->assertSame(201, $res['status']);
        $this->assertTrue($res['body']['ok']);

        $p = $res['body']['data'];
        $this->assertSame('Torta de queso', $p['nombre']);
        $this->assertSame(0, $p['stock'], 'Stock inicial siempre 0');
        $this->assertSame('3500.00', $p['precio']);
    }

    public function test_RF02_3_crear_rechaza_stock_en_entrada_422(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/productos', [
            'nombre'       => 'Pan con stock',
            'categoria'    => 'Panadería',
            'precio'       => 1000,
            'unidad'       => 'und',
            'modalidad'    => 'ambas',
            'tipo_control' => 'stock',
            'stock'        => 50,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('stock', $res['body']['error']['detalles']);
    }

    public function test_RF02_3_crear_tipo_control_stock_unidad_no_und_422(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/productos', [
            'nombre'       => 'Harina por kg',
            'categoria'    => 'Ingredientes',
            'precio'       => 2000,
            'unidad'       => 'kg',
            'modalidad'    => 'ambas',
            'tipo_control' => 'stock',
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('unidad', $res['body']['error']['detalles']);
    }

    public function test_RF02_3_crear_es_preparado_sin_control_stock_422(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/productos', [
            'nombre'       => 'Pastel especial',
            'categoria'    => 'Pastelería',
            'precio'       => 15000,
            'unidad'       => 'und',
            'modalidad'    => 'ambas',
            'tipo_control' => 'estado',
            'es_preparado' => true,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('es_preparado', $res['body']['error']['detalles']);
    }

    public function test_RF02_3_crear_umbral_alerta_sin_control_stock_422(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/productos', [
            'nombre'        => 'Pastel especial 2',
            'categoria'     => 'Pastelería',
            'precio'        => 15000,
            'unidad'        => 'und',
            'modalidad'     => 'ambas',
            'tipo_control'  => 'estado',
            'umbral_alerta' => 5,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('umbral_alerta', $res['body']['error']['detalles']);
    }

    public function test_RF02_3_crear_campo_desconocido_422(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/productos', [
            'nombre'       => 'Pan X',
            'categoria'    => 'P',
            'precio'       => 1000,
            'unidad'       => 'und',
            'modalidad'    => 'ambas',
            'tipo_control' => 'estado',
            'campo_raro'   => 'hola',
        ], $token);

        $this->assertSame(422, $res['status']);
    }

    // =========================================================================
    // RN-20 Nombre duplicado
    // =========================================================================

    public function test_RN20_nombre_duplicado_409(): void
    {
        $this->crearProducto(['nombre' => 'Empanada Única']);
        $res = $this->crearProducto(['nombre' => 'Empanada Única']);

        $this->assertSame(409, $res['status']);
        $this->assertSame('PRODUCTO_DUPLICADO', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // RN-21 Variantes
    // =========================================================================

    public function test_RN21_variante_base_no_existe_422(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/productos', [
            'nombre'           => 'Variante huérfana',
            'categoria'        => 'P',
            'precio'           => 1000,
            'unidad'           => 'und',
            'modalidad'        => 'ambas',
            'tipo_control'     => 'estado',
            'producto_base_id' => 99999,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('PRODUCTO_BASE_INVALIDO', $res['body']['error']['codigo']);
    }

    public function test_RN21_base_que_ya_tiene_base_422(): void
    {
        // Crear base real
        $base = $this->crearProducto(['nombre' => 'Café Base']);
        $idBase = $base['body']['data']['id'];

        // Crear variante de la base
        $variante = $this->crearProducto([
            'nombre'           => 'Café Llevar',
            'producto_base_id' => $idBase,
        ]);
        $idVariante = $variante['body']['data']['id'];

        // Intentar crear variante de la variante
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/productos', [
            'nombre'           => 'Café Nieto',
            'categoria'        => 'Bebidas',
            'precio'           => 2000,
            'unidad'           => 'und',
            'modalidad'        => 'ambas',
            'tipo_control'     => 'estado',
            'producto_base_id' => $idVariante,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('PRODUCTO_BASE_INVALIDO', $res['body']['error']['codigo']);
    }

    public function test_RN21_dar_base_a_producto_que_ya_es_base_422(): void
    {
        // Crear un producto que YA es base de otro
        $base = $this->crearProducto(['nombre' => 'Pan Base']);
        $idBase = $base['body']['data']['id'];

        $this->crearProducto([
            'nombre'           => 'Pan Variante',
            'producto_base_id' => $idBase,
        ]);

        // Otra base para intentar asignar al primer producto (que ya ES base)
        $otraBase = $this->crearProducto(['nombre' => 'Otra Base']);
        $idOtraBase = $otraBase['body']['data']['id'];

        // Intentar asignar base al producto que ya es base de otros via PUT
        $token = Api::tokenPara('admin');
        $res = Api::llamar('PUT', "/productos/{$idBase}", [
            'producto_base_id' => $idOtraBase,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('PRODUCTO_BASE_INVALIDO', $res['body']['error']['codigo']);
    }

    public function test_RN21_variante_mismo_producto_en_put_422(): void
    {
        $p = $this->crearProducto(['nombre' => 'Auto-variante']);
        $id = $p['body']['data']['id'];

        $token = Api::tokenPara('admin');
        $res = Api::llamar('PUT', "/productos/{$id}", [
            'producto_base_id' => $id,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('PRODUCTO_BASE_INVALIDO', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // RF-02.4 Actualizar (PUT)
    // =========================================================================

    public function test_RF02_4_put_rechaza_stock_422(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pan PUT stock']);
        $id = $p['body']['data']['id'];
        $token = Api::tokenPara('admin');

        $res = Api::llamar('PUT', "/productos/{$id}", ['stock' => 10], $token);
        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('stock', $res['body']['error']['detalles']);
    }

    public function test_RF02_4_put_rechaza_es_preparado_422(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pan PUT es_preparado']);
        $id = $p['body']['data']['id'];
        $token = Api::tokenPara('admin');

        $res = Api::llamar('PUT', "/productos/{$id}", ['es_preparado' => true], $token);
        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('es_preparado', $res['body']['error']['detalles']);
    }

    public function test_RF02_4_put_rechaza_unidad_422(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pan PUT unidad']);
        $id = $p['body']['data']['id'];
        $token = Api::tokenPara('admin');

        $res = Api::llamar('PUT', "/productos/{$id}", ['unidad' => 'kg'], $token);
        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('unidad', $res['body']['error']['detalles']);
    }

    public function test_RF02_4_put_rechaza_tipo_control_422(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pan PUT tipo_control']);
        $id = $p['body']['data']['id'];
        $token = Api::tokenPara('admin');

        $res = Api::llamar('PUT', "/productos/{$id}", ['tipo_control' => 'stock'], $token);
        $this->assertSame(422, $res['status']);
        $this->assertArrayHasKey('tipo_control', $res['body']['error']['detalles']);
    }

    public function test_RF02_4_put_actualiza_precio_200(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pan PUT precio', 'precio' => 1000]);
        $id = $p['body']['data']['id'];
        $token = Api::tokenPara('admin');

        $res = Api::llamar('PUT', "/productos/{$id}", ['precio' => 1500], $token);
        $this->assertSame(200, $res['status']);
        $this->assertSame('1500.00', $res['body']['data']['precio']);
    }

    // =========================================================================
    // RF-02.5 / H1 — PATCH /productos/{id}/disponible
    // =========================================================================

    public function test_RF02_5_patch_disponible_tres_roles(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pastel PATCH', 'tipo_control' => 'estado']);
        $id = $p['body']['data']['id'];

        foreach (['admin', 'empleado', 'panadero'] as $rol) {
            $token = Api::tokenPara($rol);
            $res = Api::llamar('PATCH', "/productos/{$id}/disponible", ['disponible' => false], $token);
            $this->assertSame(200, $res['status'], "Rol {$rol} debe poder hacer PATCH disponible");
            $this->assertFalse($res['body']['data']['disponible']);

            // Volver a true para la siguiente iteración
            Api::llamar('PATCH', "/productos/{$id}/disponible", ['disponible' => true], $token);
        }
    }

    public function test_RF02_5_patch_disponible_en_stock_da_422(): void
    {
        $p = $this->crearProducto([
            'nombre'       => 'Pan Stock PATCH',
            'tipo_control' => 'stock',
            'unidad'       => 'und',
        ]);
        $id = $p['body']['data']['id'];

        $token = Api::tokenPara('empleado');
        $res = Api::llamar('PATCH', "/productos/{$id}/disponible", ['disponible' => false], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('OPERACION_INVALIDA', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // RNF-09 Permisos
    // =========================================================================

    public function test_RNF09_empleado_no_puede_crear_403(): void
    {
        $token = Api::tokenPara('empleado');
        $res = Api::llamar('POST', '/productos', [
            'nombre'       => 'Intentado por empleado',
            'categoria'    => 'P',
            'precio'       => 1000,
            'unidad'       => 'und',
            'modalidad'    => 'ambas',
            'tipo_control' => 'estado',
        ], $token);

        $this->assertSame(403, $res['status']);
    }

    public function test_RNF09_empleado_no_puede_editar_403(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pan solo admin']);
        $id = $p['body']['data']['id'];

        $token = Api::tokenPara('empleado');
        $res = Api::llamar('PUT', "/productos/{$id}", ['precio' => 999], $token);

        $this->assertSame(403, $res['status']);
    }

    // =========================================================================
    // Contrato público ProductosService::obtener y obtenerVarios
    // =========================================================================

    public function test_contrato_obtener_404_si_no_existe(): void
    {
        $service = new \App\Modules\Productos\ProductosService();

        $this->expectException(\App\Core\HttpError::class);
        $service->obtener(99999);
    }

    public function test_contrato_obtenerVarios_indexado_por_id(): void
    {
        $p1 = $this->crearProducto(['nombre' => 'OV Pan 1'])['body']['data'];
        $p2 = $this->crearProducto(['nombre' => 'OV Pan 2'])['body']['data'];

        $service = new \App\Modules\Productos\ProductosService();

        $resultado = $service->obtenerVarios([$p1['id'], $p2['id'], 99999]);

        $this->assertArrayHasKey($p1['id'], $resultado);
        $this->assertArrayHasKey($p2['id'], $resultado);
        $this->assertCount(2, $resultado, 'El id inexistente se omite');
    }

    // =========================================================================
    // Sin token → 401
    // =========================================================================

    public function test_sin_token_da_401(): void
    {
        $res = Api::llamar('GET', '/productos');
        $this->assertSame(401, $res['status']);
    }

    public function test_put_desactivar_rechazar_vacios_y_filtro_q_invalido(): void
    {
        $p = $this->crearProducto(['nombre' => 'Pan Regresión Prod']);
        $id = $p['body']['data']['id'];
        $token = Api::tokenPara('admin');

        $resDesactivar = Api::llamar('PUT', "/productos/{$id}", ['activo' => false], $token);
        $this->assertSame(200, $resDesactivar['status']);
        $this->assertFalse($resDesactivar['body']['data']['activo']);

        $resVacios = Api::llamar('PUT', "/productos/{$id}", ['nombre' => '   ', 'categoria' => ''], $token);
        $this->assertSame(422, $resVacios['status']);
        $this->assertArrayHasKey('nombre', $resVacios['body']['error']['detalles']);
        $this->assertArrayHasKey('categoria', $resVacios['body']['error']['detalles']);

        $resQArray = Api::llamar('GET', '/productos', [], $token, ['q' => ['pan']]);
        $this->assertSame(422, $resQArray['status']);
        $this->assertArrayHasKey('q', $resQArray['body']['error']['detalles']);
    }
}
