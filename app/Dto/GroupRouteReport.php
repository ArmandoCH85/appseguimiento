<?php

declare(strict_types=1);

namespace App\Dto;

use Illuminate\Support\Collection;

/**
 * Reporte consolidado de VARIAS unidades para un período.
 *
 * Contiene los reportes individuales (DTOs) y los totales del grupo.
 * Inmutable: se arma una vez, en el servicio, a partir de consultas por lote.
 */
final readonly class GroupRouteReport
{
    /**
     * @param  array<int, DeviceRouteReport>  $units
     * @param  array<string, \Illuminate\Support\Collection<int, object>>  $rawPointsByDevice
     *         Sólo se rellena cuando se pide explícitamente (exportaciones).
     */
    public function __construct(
        public array $units,
        public string $periodLabel,
        public int $unitsRequested,
        public int $unitsWithData,
        public int $pointsCount,
        public float $distanceMeters,
        public string $distanceHuman,
        public int $durationMs,
        public string $durationHuman,
        public int $spanMs,
        public string $spanHuman,
        public array $rawPointsByDevice = [],
    ) {}

    public function hasData(): bool
    {
        return $this->pointsCount > 0;
    }

    /**
     * @return array<int, DeviceRouteReport>
     */
    public function unitsWithData(): array
    {
        return array_values(array_filter($this->units, fn (DeviceRouteReport $unit): bool => $unit->hasData()));
    }

    /**
     * Filas de la tabla resumen, ya listas para la vista.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tableRows(): array
    {
        return array_map(fn (DeviceRouteReport $unit): array => $unit->toTableRow(), $this->units);
    }

    /**
     * Rutas para el mapa: sólo unidades con datos.
     *
     * @return array<int, array<string, mixed>>
     */
    public function mapRoutes(): array
    {
        return array_values(array_map(
            fn (DeviceRouteReport $unit): array => $unit->toMapRoute(),
            $this->unitsWithData(),
        ));
    }

    /**
     * Totales del grupo, listos para las tarjetas de la vista.
     *
     * `duration` es la ventana real con actividad (de la primera lectura de
     * cualquier unidad a la última), que es lo que tiene sentido a nivel
     * grupal. La suma de duraciones por unidad queda en `duration_sum`.
     *
     * @return array<string, mixed>
     */
    public function totals(): array
    {
        return [
            'units' => $this->unitsWithData,
            'units_requested' => $this->unitsRequested,
            'points' => $this->pointsCount,
            'distance' => $this->distanceHuman,
            'duration' => $this->spanHuman,
            'duration_sum' => $this->durationHuman,
        ];
    }

    /**
     * Unidades con datos como colección (para exportaciones).
     *
     * @return Collection<int, DeviceRouteReport>
     */
    public function unitsWithDataCollection(): Collection
    {
        return collect($this->unitsWithData());
    }
}
