<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\HttpError;
use App\Core\Validador;
use PHPUnit\Framework\TestCase;

final class ValidadorTest extends TestCase
{
    public function test_valida_y_sanea_campos_validos(): void
    {
        $datos = Validador::validar(
            [
                'nombre_usuario' => '  panadero1  ',
                'edad' => 25,
                'activo' => true,
                'precio' => '1500.5',
                'rol' => 'panadero',
            ],
            [
                'nombre_usuario' => 'requerido|string|min:3|max:50|sin_espacios',
                'edad' => 'requerido|int|min:18|max:99',
                'activo' => 'requerido|bool',
                'precio' => 'requerido|dinero|mayor_que_cero',
                'rol' => 'requerido|enum:administrador,empleado,panadero',
                'nota' => 'string|nullable',
            ]
        );

        $this->assertSame([
            'nombre_usuario' => 'panadero1',
            'edad' => 25,
            'activo' => true,
            'precio' => '1500.50',
            'rol' => 'panadero',
        ], $datos);
    }

    public function test_rechaza_tipos_no_estrictos_como_string_en_int_o_int_en_bool(): void
    {
        try {
            Validador::validar(
                [
                    'cantidad' => '5',
                    'activo' => 1,
                    'nombre' => 123,
                ],
                [
                    'cantidad' => 'requerido|int',
                    'activo' => 'requerido|bool',
                    'nombre' => 'requerido|string',
                ]
            );
            $this->fail('Se esperaba HttpError 422.');
        } catch (HttpError $e) {
            $this->assertSame(422, $e->status());
            $this->assertSame('VALIDACION', $e->codigo());
            $detalles = $e->detalles();
            $this->assertArrayHasKey('cantidad', $detalles);
            $this->assertArrayHasKey('activo', $detalles);
            $this->assertArrayHasKey('nombre', $detalles);
        }
    }

    public function test_rechaza_campos_desconocidos_con_422(): void
    {
        try {
            Validador::validar(
                [
                    'nombre' => 'Croissant',
                    'stock' => 100,
                ],
                [
                    'nombre' => 'requerido|string|max:100',
                ]
            );
            $this->fail('Se esperaba HttpError 422.');
        } catch (HttpError $e) {
            $this->assertSame(422, $e->status());
            $this->assertSame('VALIDACION', $e->codigo());
            $this->assertArrayHasKey('stock', $e->detalles());
        }
    }

    public function test_rechaza_espacios_en_nombre_usuario_y_decimales_excesivos_en_dinero(): void
    {
        try {
            Validador::validar(
                [
                    'nombre_usuario' => 'juan perez',
                    'precio' => '100.123',
                ],
                [
                    'nombre_usuario' => 'requerido|string|min:3|max:50|sin_espacios',
                    'precio' => 'requerido|dinero',
                ]
            );
            $this->fail('Se esperaba HttpError 422.');
        } catch (HttpError $e) {
            $this->assertSame(422, $e->status());
            $this->assertArrayHasKey('nombre_usuario', $e->detalles());
            $this->assertArrayHasKey('precio', $e->detalles());
        }
    }
}
