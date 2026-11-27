<?php

declare(strict_types=1);

namespace App\Modules\Reportes;

use App\Core\Contenedor;
use App\Core\Dinero;
use App\Core\HttpError;
use App\Core\Request;

final class ReportesService
{
    private const PERIODOS = ['semana', 'mes'];
    private const UNIDADES = ['und', 'kg', 'lb'];
    private const ZONA_COLOMBIA = 'America/Bogota';

    /**
     * RF-07.1 · Ventas por período (semana de lunes a domingo o mes calendario).
     *
     * @return array<string, mixed>
     */
    public function ventas(Request $request): array
    {
        [$periodo, $desde, $hasta] = $this->resolverPeriodo($request);
        $desdeDt = $desde . ' 00:00:00';
        $hastaDt = $hasta . ' 23:59:59';

        $repo = $this->repo();
        $resumen = $repo->resumenVentas($desdeDt, $hastaDt);
        $porDia = $repo->ventasPorDia($desdeDt, $hastaDt);
        $porMetodo = $repo->ventasPorMetodo($desdeDt, $hastaDt);

        return [
            'periodo' => $periodo,
            'desde' => $desde,
            'hasta' => $hasta,
            'total' => Dinero::normalizar($resumen['total']),
            'cantidad_ventas' => $resumen['cantidad_ventas'],
            'por_dia' => array_map(static fn(array $fila): array => [
                'fecha' => (string) $fila['fecha'],
                'total' => Dinero::normalizar((string) $fila['total']),
                'ventas' => (int) $fila['ventas'],
            ], $porDia),
            'por_metodo' => array_map(static fn(array $fila): array => [
                'metodo' => (string) $fila['metodo'],
                'total' => Dinero::normalizar((string) $fila['total']),
            ], $porMetodo),
        ];
    }

    /**
     * RF-07.2 · Producto más vendido agrupado por producto base y rankeado por unidad.
     *
     * @return array<string, mixed>
     */
    public function productoMasVendido(Request $request): array
    {
        [$periodo, $desde, $hasta] = $this->resolverPeriodo($request);
        $limite = $this->resolverLimite($request);
        $desdeDt = $desde . ' 00:00:00';
        $hastaDt = $hasta . ' 23:59:59';

        $repo = $this->repo();
        $porUnidad = [];

        foreach (self::UNIDADES as $unidad) {
            $filas = $repo->masVendidosPorUnidad($desdeDt, $hastaDt, $unidad, $limite);
            $porUnidad[$unidad] = array_map(static fn(array $fila): array => [
                'producto_base_id' => (int) $fila['producto_base_id'],
                'nombre' => (string) $fila['nombre'],
                'unidades' => $unidad === 'und'
                    ? (string) (int) round((float) $fila['unidades'])
                    : number_format((float) $fila['unidades'], 3, '.', ''),
                'valor' => Dinero::normalizar((string) $fila['valor']),
            ], $filas);
        }

        return [
            'periodo' => $periodo,
            'desde' => $desde,
            'hasta' => $hasta,
            'limite' => $limite,
            'und' => $porUnidad['und'],
            'kg' => $porUnidad['kg'],
            'lb' => $porUnidad['lb'],
        ];
    }

    /**
     * RF-07.3 · Productos activos con stock <= umbral_alerta.
     *
     * @return array<string, mixed>
     */
    public function stockBajo(): array
    {
        $filas = $this->repo()->stockBajo();

        return [
            'items' => array_map(static fn(array $fila): array => [
                'id' => (int) $fila['id'],
                'nombre' => (string) $fila['nombre'],
                'categoria' => (string) $fila['categoria'],
                'stock' => (int) $fila['stock'],
                'umbral_alerta' => (int) $fila['umbral_alerta'],
            ], $filas),
        ];
    }

    // =========================================================================
    // Helpers de validación y fechas
    // =========================================================================

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolverPeriodo(Request $request): array
    {
        $errores = [];

        $periodo = $request->query('periodo', 'semana');
        if (!is_string($periodo) || !in_array($periodo, self::PERIODOS, true)) {
            $errores['periodo'] = 'Debe ser semana o mes.';
        }

        $tz = new \DateTimeZone(self::ZONA_COLOMBIA);
        $fechaParam = $request->query('fecha');

        if ($fechaParam === null || $fechaParam === '') {
            $fecha = new \DateTimeImmutable('today', $tz);
        } elseif (!is_string($fechaParam) || !self::esFechaValida($fechaParam)) {
            $errores['fecha'] = 'Debe tener formato AAAA-MM-DD válido.';
            $fecha = new \DateTimeImmutable('today', $tz);
        } else {
            $fecha = new \DateTimeImmutable($fechaParam, $tz);
        }

        if ($errores !== []) {
            throw new HttpError(422, 'VALIDACION', 'Parámetros de reporte inválidos.', $errores);
        }

        /** @var string $periodo */
        if ($periodo === 'semana') {
            $desde = $fecha->modify('monday this week')->format('Y-m-d');
            $hasta = $fecha->modify('sunday this week')->format('Y-m-d');
        } else {
            $desde = $fecha->modify('first day of this month')->format('Y-m-d');
            $hasta = $fecha->modify('last day of this month')->format('Y-m-d');
        }

        return [$periodo, $desde, $hasta];
    }

    private function resolverLimite(Request $request): int
    {
        $limiteParam = $request->query('limite', '5');
        if (!is_string($limiteParam) && !is_int($limiteParam)) {
            throw new HttpError(422, 'VALIDACION', 'Parámetros de reporte inválidos.', [
                'limite' => 'Debe ser un entero entre 1 y 100.',
            ]);
        }

        $texto = (string) $limiteParam;
        if (preg_match('/^\d+$/', $texto) !== 1) {
            throw new HttpError(422, 'VALIDACION', 'Parámetros de reporte inválidos.', [
                'limite' => 'Debe ser un entero entre 1 y 100.',
            ]);
        }

        $limite = (int) $texto;
        if ($limite < 1 || $limite > 100) {
            throw new HttpError(422, 'VALIDACION', 'Parámetros de reporte inválidos.', [
                'limite' => 'Debe estar entre 1 y 100.',
            ]);
        }

        return $limite;
    }

    private static function esFechaValida(string $fecha): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1) {
            return false;
        }

        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha, new \DateTimeZone(self::ZONA_COLOMBIA));
        return $dt !== false && $dt->format('Y-m-d') === $fecha;
    }

    private function repo(): ReportesRepository
    {
        /** @var ReportesRepository */
        return Contenedor::get(ReportesRepository::class);
    }
}
