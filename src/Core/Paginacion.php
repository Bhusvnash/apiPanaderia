<?php

declare(strict_types=1);

namespace App\Core;

final class Paginacion
{
    public const POR_PAGINA_DEFECTO = 20;
    public const POR_PAGINA_MAXIMO = 100;

    /**
     * @return array{pagina: int, por_pagina: int, offset: int}
     */
    public static function desde(Request $request): array
    {
        $paginaRaw = $request->query('pagina', 1);
        $porPaginaRaw = $request->query('por_pagina', self::POR_PAGINA_DEFECTO);

        $pagina = is_numeric($paginaRaw) ? (int) $paginaRaw : 1;
        $porPagina = is_numeric($porPaginaRaw) ? (int) $porPaginaRaw : self::POR_PAGINA_DEFECTO;

        if ($pagina < 1) {
            $pagina = 1;
        }

        if ($porPagina < 1) {
            $porPagina = self::POR_PAGINA_DEFECTO;
        } elseif ($porPagina > self::POR_PAGINA_MAXIMO) {
            $porPagina = self::POR_PAGINA_MAXIMO;
        }

        $maxPagina = intdiv(PHP_INT_MAX, $porPagina);
        if ($pagina > $maxPagina) {
            $pagina = $maxPagina;
        }

        return [
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
            'offset' => ($pagina - 1) * $porPagina,
        ];
    }

    /**
     * @param array<int, mixed> $items
     * @param array{pagina: int, por_pagina: int, offset?: int} $pag
     * @return array{items: array<int, mixed>, pagina: int, por_pagina: int, total: int}
     */
    public static function envolver(array $items, int $total, array $pag): array
    {
        return [
            'items' => array_values($items),
            'pagina' => (int) $pag['pagina'],
            'por_pagina' => (int) $pag['por_pagina'],
            'total' => $total,
        ];
    }
}
