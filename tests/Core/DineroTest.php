<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\Dinero;
use App\Core\HttpError;
use PHPUnit\Framework\TestCase;

final class DineroTest extends TestCase
{
    public function test_RNF20_multiplicar_medio_kilo_por_sesenta_mil(): void
    {
        $this->assertSame('30000.00', Dinero::multiplicar('0.5', '60000'));
    }

    public function test_RNF20_sumar_cero_punto_uno_mas_cero_punto_dos(): void
    {
        $this->assertSame('0.30', Dinero::sumar(0.1, 0.2));
        $this->assertSame('0.30', Dinero::sumar('0.1', '0.2'));
    }

    public function test_rechaza_tres_decimales_en_dinero(): void
    {
        $this->expectException(HttpError::class);
        $this->expectExceptionCode(422);

        Dinero::normalizar('10.123');
    }

    public function test_multiplicar_redondea_al_peso_mitad_hacia_arriba(): void
    {
        // 0.5 * 1001 = 500.5 -> 501.00
        $this->assertSame('501.00', Dinero::multiplicar('0.5', '1001'));
        // 0.4 * 1001 = 400.4 -> 400.00
        $this->assertSame('400.00', Dinero::multiplicar('0.4', '1001'));
        // 0.333 * 1000 = 333.0 -> 333.00
        $this->assertSame('333.00', Dinero::multiplicar('0.333', '1000'));
    }

    public function test_cantidad_admite_tres_decimales_y_rechaza_cuatro(): void
    {
        $this->assertSame('1.500', Dinero::cantidad('1.5'));
        $this->assertSame('0.255', Dinero::cantidad('0.255'));

        $this->expectException(HttpError::class);
        Dinero::cantidad('0.1234');
    }

    public function test_restar_y_comparar(): void
    {
        $this->assertSame('1500.50', Dinero::restar('2000.75', '500.25'));
        $this->assertSame(0, Dinero::comparar('100.0', '100.00'));
        $this->assertSame(-1, Dinero::comparar('99.99', '100.00'));
        $this->assertSame(1, Dinero::comparar('100.01', '100.00'));
    }

    public function test_normaliza_cero_negativo_compara_escala_3_y_rechaza_fuera_de_rango(): void
    {
        $this->assertSame('0.00', Dinero::normalizar('-0.00'));
        $this->assertSame('0.000', Dinero::cantidad('-0.000'));
        $this->assertSame(0, Dinero::comparar('1.250', '1.25', 3));
        $this->assertSame(-1, Dinero::comparar('1.249', '1.250', 3));
        $this->assertSame('0.00', Dinero::multiplicar('0.000', '5000'));

        $this->expectException(HttpError::class);
        $this->expectExceptionCode(422);
        Dinero::normalizar('1000000000000');
    }
}
