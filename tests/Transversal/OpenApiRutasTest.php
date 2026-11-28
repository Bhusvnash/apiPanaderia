<?php

declare(strict_types=1);

namespace Tests\Transversal;

use App\Core\Router;
use PHPUnit\Framework\TestCase;

final class OpenApiRutasTest extends TestCase
{
    public function test_RNF30_rutas_router_coinciden_exactamente_con_openapi_yaml(): void
    {
        $router = new Router();
        $router->cargarModulos();

        $ref = new \ReflectionClass($router);
        $prop = $ref->getProperty('rutas');
        $prop->setAccessible(true);

        /** @var array<int, array{metodo: string, ruta: string}> $rutasRouterRaw */
        $rutasRouterRaw = $prop->getValue($router);
        $rutasRouter = [];
        foreach ($rutasRouterRaw as $item) {
            $this->assertStringStartsWith('/api/', $item['ruta'], 'Toda ruta de módulo debe iniciar con /api/');
            $rutaSinPrefijo = substr($item['ruta'], 4);
            $clave = strtoupper($item['metodo']) . ' ' . $rutaSinPrefijo;
            $rutasRouter[$clave] = true;
        }

        $rutasYaml = $this->extraerRutasDeOpenApi(
            dirname(__DIR__, 2) . '/public/swagger/openapi.yaml'
        );

        $faltantesEnYaml = array_values(array_diff(array_keys($rutasRouter), array_keys($rutasYaml)));
        $sobrantesEnYaml = array_values(array_diff(array_keys($rutasYaml), array_keys($rutasRouter)));

        $this->assertSame([], $faltantesEnYaml, 'Rutas del Router faltantes en openapi.yaml');
        $this->assertSame([], $sobrantesEnYaml, 'Rutas en openapi.yaml que no existen en el Router');
        $this->assertCount(31, $rutasRouter);
    }

    /**
     * @return array<string, bool>
     */
    private function extraerRutasDeOpenApi(string $rutaOpenApi): array
    {
        $contenido = file_get_contents($rutaOpenApi);
        $this->assertIsString($contenido, 'No se pudo leer openapi.yaml');

        $dirBase = dirname($rutaOpenApi);
        $lineas = preg_split('/\R/', $contenido) ?: [];

        $enPaths = false;
        $rutaActual = null;
        $referencias = [];

        foreach ($lineas as $linea) {
            if (preg_match('/^paths:\s*$/', $linea) === 1) {
                $enPaths = true;
                continue;
            }
            if ($enPaths && preg_match('/^[a-zA-Z0-9_]+:/', $linea) === 1) {
                break;
            }
            if (!$enPaths) {
                continue;
            }

            if (preg_match('/^  (\/[^:]*):\s*$/', $linea, $m) === 1) {
                $rutaActual = $m[1];
                continue;
            }

            if ($rutaActual !== null && preg_match('/^\s+\$ref:\s*[\'"]([^\'"]+)[\'"]\s*$/', $linea, $m) === 1) {
                $referencias[$rutaActual] = $m[1];
                $rutaActual = null;
            }
        }

        $resultado = [];
        $cacheArchivos = [];

        foreach ($referencias as $ruta => $ref) {
            $partes = explode('#', $ref, 2);
            $archivoRel = $partes[0];
            $archivoAbs = realpath($dirBase . '/' . $archivoRel);
            $this->assertIsString($archivoAbs, "Archivo YAML referenciado no encontrado: {$archivoRel}");

            if (!isset($cacheArchivos[$archivoAbs])) {
                $cacheArchivos[$archivoAbs] = $this->extraerMetodosPorRuta($archivoAbs);
            }

            $metodos = $cacheArchivos[$archivoAbs][$ruta] ?? [];
            $this->assertNotEmpty($metodos, "La ruta {$ruta} no tiene métodos definidos en {$archivoRel}");

            foreach ($metodos as $metodo) {
                $resultado[$metodo . ' ' . $ruta] = true;
            }
        }

        return $resultado;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function extraerMetodosPorRuta(string $archivoYaml): array
    {
        $contenido = file_get_contents($archivoYaml);
        $this->assertIsString($contenido);

        $lineas = preg_split('/\R/', $contenido) ?: [];
        $mapa = [];
        $rutaActual = null;
        $metodosValidos = ['get', 'post', 'put', 'patch', 'delete'];

        foreach ($lineas as $linea) {
            if (preg_match('/^components:\s*$/', $linea) === 1) {
                break;
            }

            if (preg_match('/^(\/[^:]+):\s*$/', $linea, $m) === 1) {
                $rutaActual = $m[1];
                if (!isset($mapa[$rutaActual])) {
                    $mapa[$rutaActual] = [];
                }
                continue;
            }

            if ($rutaActual !== null && preg_match('/^  ([a-z]+):\s*$/', $linea, $m) === 1) {
                $metodo = strtolower($m[1]);
                if (in_array($metodo, $metodosValidos, true)) {
                    $mapa[$rutaActual][] = strtoupper($metodo);
                }
            }
        }

        return $mapa;
    }
}
