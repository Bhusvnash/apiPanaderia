<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    public const MAX_CUERPO_BYTES = 1048576; // 1 MB

    private string $metodo;
    private string $ruta;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, string> */
    private array $cabeceras = [];
    private string $cuerpoCrudo;
    /** @var array<string, mixed> */
    private array $params;
    /** @var array{id: int, nombre_usuario: string, rol: string}|null */
    private ?array $usuario;
    /** @var array<string, mixed>|null */
    private ?array $jsonDecodificado = null;

    /**
     * @param string|array<string, mixed> $metodo
     * @param array<string, mixed> $query
     * @param array<string, string> $cabeceras
     * @param array<string, mixed> $params
     * @param array{id: int, nombre_usuario: string, rol: string}|null $usuario
     */
    public function __construct(
        string|array $metodo = 'GET',
        string $ruta = '/',
        array $query = [],
        array $cabeceras = [],
        string $cuerpoCrudo = '',
        array $params = [],
        ?array $usuario = null
    ) {
        if (is_array($metodo)) {
            $query = $metodo;
            $metodo = 'GET';
        }
        $this->metodo = strtoupper(trim($metodo));
        $this->ruta = self::normalizarRuta($ruta);
        $this->query = $query;
        foreach ($cabeceras as $nombre => $valor) {
            $this->cabeceras[strtolower((string) $nombre)] = (string) $valor;
        }
        $this->cuerpoCrudo = $cuerpoCrudo;
        $this->params = $params;
        $this->usuario = $usuario;
    }

    public static function desdeGlobals(): self
    {
        $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $ruta = parse_url($uri, PHP_URL_PATH);
        if (!is_string($ruta) || $ruta === '') {
            $ruta = '/';
        }

        // Si el front controller corre bajo un subdirectorio (p. ej. XAMPP local), se recorta el prefijo base.
        $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $baseDir = str_replace('\\', '/', dirname($scriptName));
        if ($baseDir !== '/' && $baseDir !== '.' && str_starts_with($ruta, $baseDir)) {
            $ruta = substr($ruta, strlen($baseDir));
            if ($ruta === '' || $ruta === false) {
                $ruta = '/';
            }
        }

        $cabeceras = self::extraerCabeceras($_SERVER);
        $cuerpoCrudo = file_get_contents('php://input', false, null, 0, self::MAX_CUERPO_BYTES + 1);
        if ($cuerpoCrudo === false) {
            $cuerpoCrudo = '';
        }

        return new self($metodo, $ruta, $_GET, $cabeceras, $cuerpoCrudo);
    }

    /**
     * Extrae cabeceras HTTP normalizadas, asegurando la lectura de Authorization
     * desde getallheaders(), HTTP_AUTHORIZATION y REDIRECT_HTTP_AUTHORIZATION.
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    public static function extraerCabeceras(array $server): array
    {
        $cabeceras = [];

        if (function_exists('getallheaders')) {
            $todas = getallheaders();
            if (is_array($todas)) {
                foreach ($todas as $nombre => $valor) {
                    $cabeceras[strtolower((string) $nombre)] = (string) $valor;
                }
            }
        }

        foreach ($server as $clave => $valor) {
            if (!is_string($clave) || !is_string($valor)) {
                continue;
            }
            if (str_starts_with($clave, 'HTTP_')) {
                $nombre = strtolower(str_replace('_', '-', substr($clave, 5)));
                if (!isset($cabeceras[$nombre]) || $cabeceras[$nombre] === '') {
                    $cabeceras[$nombre] = $valor;
                }
            }
        }

        if ((!isset($cabeceras['authorization']) || $cabeceras['authorization'] === '')) {
            $auth = $server['HTTP_AUTHORIZATION']
                ?? $server['REDIRECT_HTTP_AUTHORIZATION']
                ?? null;
            if (is_string($auth) && $auth !== '') {
                $cabeceras['authorization'] = $auth;
            }
        }

        return $cabeceras;
    }

    public function metodo(): string
    {
        return $this->metodo;
    }

    public function ruta(): string
    {
        return $this->ruta;
    }

    public function cuerpoCrudo(): string
    {
        return $this->cuerpoCrudo;
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if (strlen($this->cuerpoCrudo) > self::MAX_CUERPO_BYTES) {
            throw new HttpError(
                413,
                'CUERPO_DEMASIADO_GRANDE',
                'El cuerpo de la petición excede el tamaño máximo permitido de 1 MB.'
            );
        }

        if ($this->jsonDecodificado !== null) {
            return $this->jsonDecodificado;
        }

        if (trim($this->cuerpoCrudo) === '') {
            $this->jsonDecodificado = [];
            return $this->jsonDecodificado;
        }

        try {
            $datos = json_decode($this->cuerpoCrudo, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido.');
        }

        if (!is_array($datos)) {
            throw new HttpError(400, 'JSON_INVALIDO', 'El cuerpo JSON debe ser un objeto o arreglo.');
        }

        $this->jsonDecodificado = $datos;
        return $this->jsonDecodificado;
    }

    public function query(string $k, mixed $defecto = null): mixed
    {
        return $this->query[$k] ?? $defecto;
    }

    public function param(string $k, mixed $defecto = null): mixed
    {
        return $this->params[$k] ?? $defecto;
    }

    public function cabecera(string $k, ?string $defecto = null): ?string
    {
        return $this->cabeceras[strtolower($k)] ?? $defecto;
    }

    /**
     * @return array{id: int, nombre_usuario: string, rol: string}|null
     */
    public function usuario(): ?array
    {
        return $this->usuario;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function establecerParams(array $params): void
    {
        $this->params = $params;
    }

    /**
     * @param array{id: int, nombre_usuario: string, rol: string}|null $usuario
     */
    public function establecerUsuario(?array $usuario): void
    {
        $this->usuario = $usuario;
    }

    private static function normalizarRuta(string $ruta): string
    {
        $ruta = '/' . ltrim($ruta, '/');
        if ($ruta !== '/') {
            $ruta = rtrim($ruta, '/');
        }
        return $ruta;
    }
}
