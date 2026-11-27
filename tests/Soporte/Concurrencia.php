<?php

declare(strict_types=1);

namespace Tests\Soporte;

final class Concurrencia
{
    /**
     * Ejecuta fragmentos PHP en procesos paralelos contra la misma base de pruebas,
     * sincronizados mediante un archivo de barrera compartido.
     *
     * @param array<int, string> $codigosPhp Cada elemento es código PHP (sin <?php) que imprime JSON o texto.
     * @return array<int, array{exit_code: int, stdout: string, stderr: string, json: mixed}>
     */
    public static function enParalelo(array $codigosPhp): array
    {
        $bootstrap = __DIR__ . '/bootstrap.php';
        $barrera = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'panaderia_barrera_' . uniqid('', true) . '.lock';
        file_put_contents($barrera, 'esperar');

        $archivosTemp = [];
        $procesos = [];
        $pipesLista = [];

        foreach ($codigosPhp as $indice => $codigo) {
            $scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'panaderia_worker_' . uniqid((string) $indice, true) . '.php';
            $envoltura = "<?php\n"
                . "declare(strict_types=1);\n"
                . "require_once " . var_export($bootstrap, true) . ";\n"
                . "\$barrera = " . var_export($barrera, true) . ";\n"
                . "while (is_file(\$barrera) && file_get_contents(\$barrera) !== 'iniciar') {\n"
                . "    usleep(5000);\n"
                . "}\n"
                . $codigo . "\n";

            file_put_contents($scriptPath, $envoltura);
            $archivosTemp[] = $scriptPath;

            $cmd = [PHP_BINARY, $scriptPath];
            $descriptores = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $proc = proc_open($cmd, $descriptores, $pipes, dirname(__DIR__, 2));
            if (!is_resource($proc)) {
                @unlink($barrera);
                throw new \RuntimeException('No se pudo iniciar el proceso paralelo.');
            }

            fclose($pipes[0]);
            $procesos[$indice] = $proc;
            $pipesLista[$indice] = $pipes;
        }

        // Dar un breve margen para que todos los procesos lleguen a la barrera y luego liberar juntos.
        usleep(100000);
        file_put_contents($barrera, 'iniciar');

        $resultados = [];
        foreach ($procesos as $indice => $proc) {
            $stdout = stream_get_contents($pipesLista[$indice][1]) ?: '';
            $stderr = stream_get_contents($pipesLista[$indice][2]) ?: '';
            fclose($pipesLista[$indice][1]);
            fclose($pipesLista[$indice][2]);

            $exitCode = proc_close($proc);
            $json = json_decode(trim($stdout), true);

            $resultados[$indice] = [
                'exit_code' => $exitCode,
                'stdout' => trim($stdout),
                'stderr' => trim($stderr),
                'json' => json_last_error() === JSON_ERROR_NONE ? $json : null,
            ];
        }

        @unlink($barrera);
        foreach ($archivosTemp as $archivo) {
            @unlink($archivo);
        }

        return $resultados;
    }
}
