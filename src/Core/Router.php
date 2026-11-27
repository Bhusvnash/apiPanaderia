<?php

declare(strict_types=1);

namespace App\Core;

final class Router
{
    /**
     * @var array<int, array{
     *     metodo: string,
     *     ruta: string,
     *     regex: string,
     *     handler: callable,
     *     acceso: null|string|array<int, string>
     * }>
     */
    private array $rutas = [];

    /** @var callable|null */
    private $verificadorAcceso;

    private string $prefijoActivo = '';

    public function __construct(?callable $verificadorAcceso = null)
    {
        $this->verificadorAcceso = $verificadorAcceso;
    }

    /**
     * @param null|string|array<int, string> $acceso
     *        null = público, '*' = cualquier usuario autenticado, array = roles permitidos
     */
    public function registrar(string $metodo, string $ruta, callable $handler, null|string|array $acceso = null): void
    {
        if ($this->prefijoActivo !== '') {
            $ruta = $this->prefijoActivo . '/' . ltrim($ruta, '/');
        }
        $rutaNormalizada = $this->normalizarRuta($ruta);

        $this->rutas[] = [
            'metodo' => strtoupper(trim($metodo)),
            'ruta' => $rutaNormalizada,
            'regex' => $this->compilarRegex($rutaNormalizada),
            'handler' => $handler,
            'acceso' => $acceso,
        ];
    }

    public function cargarModulos(?string $directorioModulos = null, string $prefijo = '/api'): void
    {
        $base = $directorioModulos ?? dirname(__DIR__) . '/Modules';
        if (!is_dir($base)) {
            return;
        }

        $archivos = glob($base . '/*/routes.php');
        if ($archivos === false) {
            return;
        }

        sort($archivos);
        $router = $this;
        $prefijoAnterior = $this->prefijoActivo;
        $this->prefijoActivo = $prefijo === '' ? '' : $this->normalizarRuta($prefijo);

        try {
            foreach ($archivos as $archivo) {
                $resultado = require $archivo;
                if (is_callable($resultado)) {
                    $resultado($this);
                }
            }
        } finally {
            $this->prefijoActivo = $prefijoAnterior;
        }
    }

    public function despachar(Request $request): mixed
    {
        try {
            $rutaPeticion = $this->normalizarRuta($request->ruta());
            $metodoPeticion = $request->metodo();

            $coincidenciasPath = [];
            foreach ($this->rutas as $ruta) {
                if (preg_match($ruta['regex'], $rutaPeticion, $capturas) === 1) {
                    $params = [];
                    foreach ($capturas as $clave => $valor) {
                        if (is_string($clave)) {
                            $params[$clave] = ($clave === 'id' || str_ends_with($clave, '_id'))
                                ? (int) $valor
                                : $valor;
                        }
                    }
                    $coincidenciasPath[] = ['ruta' => $ruta, 'params' => $params];
                }
            }

            if ($coincidenciasPath === []) {
                throw new HttpError(404, 'RUTA_NO_ENCONTRADA', 'La ruta solicitada no existe.');
            }

            $coincidencia = null;
            foreach ($coincidenciasPath as $item) {
                if ($item['ruta']['metodo'] === $metodoPeticion) {
                    $coincidencia = $item;
                    break;
                }
            }

            if ($coincidencia === null) {
                throw new HttpError(405, 'METODO_NO_PERMITIDO', 'Método HTTP no permitido para esta ruta.');
            }

            $request->establecerParams($coincidencia['params']);

            $acceso = $coincidencia['ruta']['acceso'];
            if ($acceso !== null) {
                $this->verificarAcceso($request, $acceso);
            }

            return ($coincidencia['ruta']['handler'])($request);
        } catch (\Throwable $e) {
            $usuario = $request->usuario();
            $usuarioId = is_array($usuario) && isset($usuario['id']) ? (int) $usuario['id'] : null;
            return ErrorHandler::manejar($e, $request->ruta(), $usuarioId);
        }
    }

    /**
     * @param string|array<int, string> $acceso
     */
    private function verificarAcceso(Request $request, string|array $acceso): void
    {
        if ($this->verificadorAcceso !== null) {
            ($this->verificadorAcceso)($request, $acceso);
            return;
        }

        $claseAuth = 'App\\Middleware\\Auth';
        if (class_exists($claseAuth)) {
            if ($acceso === '*') {
                $claseAuth::requerirToken($request);
                return;
            }
            $roles = is_array($acceso) ? $acceso : [$acceso];
            $claseAuth::requerirRol($request, $roles);
            return;
        }

        throw new HttpError(401, 'TOKEN_INVALIDO', 'Autenticación requerida.');
    }

    private function normalizarRuta(string $ruta): string
    {
        $ruta = '/' . ltrim($ruta, '/');
        if ($ruta !== '/') {
            $ruta = rtrim($ruta, '/');
        }
        return $ruta;
    }

    private function compilarRegex(string $ruta): string
    {
        $patron = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static function (array $m): string {
                $nombre = $m[1];
                // Los identificadores de ruta deben ser enteros positivos (rules.md §8).
                if ($nombre === 'id' || str_ends_with($nombre, '_id')) {
                    return '(?P<' . $nombre . '>[1-9][0-9]*)';
                }
                return '(?P<' . $nombre . '>[^/]+)';
            },
            $ruta
        );

        return '#^' . $patron . '$#';
    }
}
