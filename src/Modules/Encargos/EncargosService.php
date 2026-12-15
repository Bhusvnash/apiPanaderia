<?php

declare(strict_types=1);

namespace App\Modules\Encargos;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\Dinero;
use App\Core\HttpError;
use App\Core\Paginacion;
use App\Core\Request;
use App\Core\Validador;
use App\Modules\Cajas\CajasService;
use App\Modules\Productos\ProductosService;
use App\Modules\Ventas\VentasService;

final class EncargosService
{
    private const ESTADOS = ['en_espera', 'listo', 'reclamado', 'cancelado'];

    // =========================================================================
    // Contrato público para otros módulos (TAREAS.md sección 4)
    // =========================================================================

    /**
     * Bloquea el encargo antes de bloquear la venta al anular (orden encargo -> venta).
     */
    public function bloquearParaAnulacion(int $encargoId): void
    {
        if (!Db::enTransaccion()) {
            throw new \RuntimeException('bloquearParaAnulacion debe ejecutarse dentro de una transacción.');
        }

        $this->repo()->buscarPorId($encargoId, true);
    }

    /**
     * Libera un encargo reclamado volviendo a 'listo' cuando su venta se anula (RN-37).
     * Debe ejecutarse dentro de una transacción abierta por el llamador.
     */
    public function liberarPorAnulacion(int $encargoId): void
    {
        if (!Db::enTransaccion()) {
            throw new \RuntimeException('liberarPorAnulacion debe ejecutarse dentro de una transacción.');
        }

        $fila = $this->repo()->buscarPorId($encargoId, true);
        if ($fila === null) {
            throw new \RuntimeException("Encargo {$encargoId} no encontrado.");
        }

        $estadoActual = (string) $fila['estado'];
        if ($estadoActual !== 'reclamado') {
            throw new \RuntimeException("No se puede liberar un encargo en estado '{$estadoActual}'. Solo se pueden liberar encargos reclamados.");
        }

        $this->repo()->actualizarEstado($encargoId, 'listo');
    }

    // =========================================================================
    // Endpoints RF-06.1 a RF-06.5
    // =========================================================================

    /**
     * RF-06.1 · Registra un nuevo pedido de encargo.
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function registrar(array $datos, int $usuarioId): array
    {
        $validado = Validador::validar($datos, [
            'nombre_cliente' => ['tipo' => 'string',  'requerido' => true,  'max' => 100],
            'telefono'       => ['tipo' => 'string',  'nullable'  => true,  'max' => 20],
            'producto_id'    => ['tipo' => 'entero',  'requerido' => true,  'min' => 1],
            'nota'           => ['tipo' => 'string',  'nullable'  => true],
            'entrega_en'     => ['tipo' => 'string',  'requerido' => true],
            'precio_total'   => ['tipo' => 'dinero',  'requerido' => true,  'min' => '0'],
            'abono'          => ['tipo' => 'dinero',  'requerido' => true,  'min' => '0'],
        ]);

        // Validar que entrega_en sea una fecha/hora futura en zona Colombia.
        $entregaEn = $this->validarFechaFutura((string) $validado['entrega_en']);

        $precioTotal = Dinero::normalizar((string) $validado['precio_total']);
        $abono       = Dinero::normalizar((string) $validado['abono']);

        if (Dinero::comparar($abono, $precioTotal) > 0) {
            throw new HttpError(422, 'ABONO_INVALIDO', 'El abono no puede superar el precio total.');
        }

        // Verificar que el producto exista y esté activo.
        $producto = $this->productos()->obtener((int) $validado['producto_id']);
        if (!(bool) $producto['activo']) {
            throw new HttpError(422, 'PRODUCTO_INACTIVO', 'El producto no está activo.');
        }

        $datosFila = [
            'nombre_cliente' => (string) $validado['nombre_cliente'],
            'telefono'       => isset($validado['telefono']) ? (string) $validado['telefono'] : null,
            'producto_id'    => (int) $validado['producto_id'],
            'nota'           => isset($validado['nota']) ? (string) $validado['nota'] : null,
            'entrega_en'     => $entregaEn,
            'precio_total'   => $precioTotal,
            'abono'          => $abono,
        ];

        $id   = $this->repo()->insertar($datosFila, $usuarioId);
        $fila = $this->repo()->buscarPorId($id);

        if ($fila === null) {
            throw new \RuntimeException('No se encontró el encargo recién creado.');
        }

        return $this->formatear($fila);
    }

    /**
     * RF-06.2 · Lista encargos paginados con filtros opcionales.
     *
     * @return array<string, mixed>
     */
    public function listar(Request $request): array
    {
        $pag     = Paginacion::desde($request);
        $filtros = $this->extraerFiltros($request);

        $filas  = $this->repo()->listar($filtros, $pag);
        $total  = $this->repo()->contar($filtros);
        $items  = array_map(fn(array $fila): array => $this->formatear($fila), $filas);

        return Paginacion::envolver($items, $total, $pag);
    }

    /**
     * RF-06.3 · Obtiene un encargo por id o lanza 404.
     *
     * @return array<string, mixed>
     */
    public function obtener(int $id): array
    {
        $fila = $this->repo()->buscarPorId($id);
        if ($fila === null) {
            throw new HttpError(404, 'NO_ENCONTRADO', 'Encargo no encontrado.');
        }

        return $this->formatear($fila);
    }

    /**
     * RF-06.4 · Cambia el estado de un encargo según la tabla de transiciones (RN-27).
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function cambiarEstado(int $id, array $datos, string $rolUsuario): array
    {
        $validado = Validador::validar($datos, [
            'estado' => ['tipo' => 'enum', 'requerido' => true, 'valores' => self::ESTADOS],
        ]);

        $estadoNuevo = (string) $validado['estado'];

        // Tabla de transiciones RN-27 (reclamar solo vía POST /encargos/{id}/reclamar).
        $transiciones = [
            'listo'    => ['desde' => ['en_espera'],          'roles' => ['administrador', 'panadero']],
            'cancelado'=> ['desde' => ['en_espera', 'listo'], 'roles' => ['administrador', 'empleado']],
        ];

        if (!array_key_exists($estadoNuevo, $transiciones)) {
            throw new HttpError(409, 'TRANSICION_INVALIDA', "No existe transición hacia el estado '{$estadoNuevo}'.");
        }

        $regla = $transiciones[$estadoNuevo];

        // Verificar permiso de rol antes de cargar el encargo (fallo rápido).
        if (!in_array($rolUsuario, $regla['roles'], true)) {
            throw new HttpError(403, 'SIN_PERMISO', 'No tiene permiso para realizar esta transición.');
        }

        Db::transaccion(function () use ($id, $estadoNuevo, $regla): void {
            $fila = $this->repo()->buscarPorId($id, true);
            if ($fila === null) {
                throw new HttpError(404, 'NO_ENCONTRADO', 'Encargo no encontrado.');
            }

            $estadoActual = (string) $fila['estado'];

            if (!in_array($estadoActual, $regla['desde'], true)) {
                throw new HttpError(409, 'TRANSICION_INVALIDA', "No se puede cambiar de '{$estadoActual}' a '{$estadoNuevo}'.");
            }

            $this->repo()->actualizarEstado($id, $estadoNuevo);
        });

        $filaActualizada = $this->repo()->buscarPorId($id);
        if ($filaActualizada === null) {
            throw new \RuntimeException('No se encontró el encargo tras actualizar.');
        }

        return $this->formatear($filaActualizada);
    }

    /**
     * RF-06.5 · Reclama un encargo: crea la venta del saldo en una transacción con bloqueo.
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function reclamar(int $id, array $datos, int $usuarioId): array
    {
        $validado = Validador::validar($datos, [
            'pagos' => ['tipo' => 'lista', 'nullable' => true],
        ]);

        $pagos = $validado['pagos'] ?? [];
        if (!is_array($pagos)) {
            $pagos = [];
        }

        return Db::transaccion(function () use ($id, $pagos, $usuarioId): array {
            // Orden de bloqueos: caja -> encargo -> venta (rules.md §6, RN-07).
            $caja = $this->cajas()->cajaAbiertaOFallar(true);

            // Bloquear el encargo para evitar reclamos simultáneos (RN-17).
            $fila = $this->repo()->buscarPorId($id, true);
            if ($fila === null) {
                throw new HttpError(404, 'NO_ENCONTRADO', 'Encargo no encontrado.');
            }

            $estadoActual = (string) $fila['estado'];
            if (!in_array($estadoActual, ['en_espera', 'listo'], true)) {
                throw new HttpError(409, 'TRANSICION_INVALIDA', "No se puede reclamar un encargo en estado '{$estadoActual}'.");
            }

            // Calcular saldo (precio_total - abono).
            $precioTotal = Dinero::normalizar((string) $fila['precio_total']);
            $abono       = Dinero::normalizar((string) $fila['abono']);
            $saldo       = Dinero::restar($precioTotal, $abono);

            // Crear la venta del saldo dentro de esta misma transacción.
            $encargo = $this->formatear($fila);
            $venta   = $this->ventas()->crearVentaDeEncargo($encargo, $saldo, $pagos, $caja, $usuarioId);

            // Marcar el encargo como reclamado.
            $this->repo()->actualizarEstado($id, 'reclamado');

            return $venta;
        });
    }

    // =========================================================================
    // Helpers privados
    // =========================================================================

    private function repo(): EncargosRepository
    {
        /** @var EncargosRepository */
        return Contenedor::get(EncargosRepository::class);
    }

    private function productos(): ProductosService
    {
        /** @var ProductosService */
        return Contenedor::get(ProductosService::class);
    }

    private function cajas(): CajasService
    {
        /** @var CajasService */
        return Contenedor::get(CajasService::class);
    }

    private function ventas(): VentasService
    {
        /** @var VentasService */
        return Contenedor::get(VentasService::class);
    }

    /**
     * Convierte una fila de BD en la respuesta JSON del encargo.
     *
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    private function formatear(array $fila): array
    {
        return [
            'id'              => (int) $fila['id'],
            'nombre_cliente'  => (string) $fila['nombre_cliente'],
            'telefono'        => $fila['telefono'] !== null ? (string) $fila['telefono'] : null,
            'producto_id'     => (int) $fila['producto_id'],
            'producto_nombre' => (string) $fila['producto_nombre'],
            'nota'            => $fila['nota'] !== null ? (string) $fila['nota'] : null,
            'entrega_en'      => (string) $fila['entrega_en'],
            'precio_total'    => Dinero::normalizar((string) $fila['precio_total']),
            'abono'           => Dinero::normalizar((string) $fila['abono']),
            'estado'          => (string) $fila['estado'],
            'usuario_id'      => (int) $fila['usuario_id'],
            'usuario_nombre'  => (string) $fila['nombre_usuario'],
            'venta_id'        => $fila['venta_id'] !== null ? (int) $fila['venta_id'] : null,
            'creado_en'       => (string) $fila['creado_en'],
        ];
    }

    /**
     * Extrae filtros válidos del request para listar encargos.
     *
     * @return array<string, mixed>
     */
    private function extraerFiltros(Request $request): array
    {
        $filtros = [];
        $errores = [];

        $estado = $request->query('estado');
        if ($estado !== null && $estado !== '') {
            if (!is_string($estado) || !in_array($estado, self::ESTADOS, true)) {
                $errores['estado'] = 'Estado inválido. Permitidos: ' . implode(', ', self::ESTADOS) . '.';
            } else {
                $filtros['estado'] = $estado;
            }
        }

        foreach (['desde', 'hasta'] as $campoFecha) {
            $valor = $request->query($campoFecha);
            if ($valor !== null && $valor !== '') {
                if (!is_string($valor) || !Validador::esFechaValida($valor)) {
                    $errores[$campoFecha] = 'Debe tener formato AAAA-MM-DD válido.';
                } else {
                    $filtros[$campoFecha] = $valor;
                }
            }
        }

        if ($errores !== []) {
            throw new HttpError(422, 'VALIDACION', 'Filtros de consulta inválidos.', $errores);
        }

        return $filtros;
    }

    /**
     * Valida que entrega_en sea una fecha/hora válida y futura (zona America/Bogota).
     */
    private function validarFechaFutura(string $valor): string
    {
        $tz = new \DateTimeZone('America/Bogota');
        $formatos = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'];
        $dt = null;
        foreach ($formatos as $fmt) {
            $candidato = \DateTimeImmutable::createFromFormat('!' . $fmt, $valor, $tz);
            if ($candidato !== false && $candidato->format($fmt) === $valor) {
                $dt = $candidato;
                break;
            }
        }

        if ($dt === null) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                'entrega_en' => 'Debe ser una fecha/hora válida (AAAA-MM-DD HH:MM:SS).',
            ]);
        }

        $ahora = new \DateTimeImmutable('now', $tz);
        if ($dt <= $ahora) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                'entrega_en' => 'La fecha de entrega debe ser futura.',
            ]);
        }

        return $dt->format('Y-m-d H:i:s');
    }
}
