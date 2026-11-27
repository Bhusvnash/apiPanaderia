<?php

declare(strict_types=1);

namespace App\Core;

final class HttpError extends \RuntimeException
{
    private int $status;
    private string $codigo;
    /** @var array<string, mixed> */
    private array $detalles;

    /**
     * @param array<string, mixed> $detalles
     */
    public function __construct(
        int $status,
        string $codigo,
        string $mensaje,
        array $detalles = [],
        ?\Throwable $anterior = null
    ) {
        parent::__construct($mensaje, $status, $anterior);
        $this->status = $status;
        $this->codigo = $codigo;
        $this->detalles = $detalles;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function codigo(): string
    {
        return $this->codigo;
    }

    /**
     * @return array<string, mixed>
     */
    public function detalles(): array
    {
        return $this->detalles;
    }
}
