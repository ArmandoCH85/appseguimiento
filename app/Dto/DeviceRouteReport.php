<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Resultado del recorrido de UNA unidad.
 *
 * Es un objeto de sólo lectura con todo lo que la vista necesita: métricas ya
 * calculadas, trazos decimados para el mapa y datos listos para la tabla.
 * Al ser un DTO, ni la vista ni el componente vuelven a consultar la base.
 */
final readonly class DeviceRouteReport
{
    /**
     * @param  array<int, array<int, array{latitude: float, longitude: float}>>  $segments
     * @param  array<int, array{latitude: float, longitude: float, time_human: string}>  $mapPoints
     */
    public function __construct(
        public string $deviceId,
        public string $imei,
        public ?string $userName,
        public ?string $userEmail,
        public string $color,
        public int $pointsCount,
        public float $distanceMeters,
        public string $distanceHuman,
        public int $durationMs,
        public string $durationHuman,
        public ?string $firstTimeHuman,
        public ?string $lastTimeHuman,
        public ?string $firstTimeShort,
        public ?string $lastTimeShort,
        public ?int $firstTimeMs,
        public ?int $lastTimeMs,
        public array $segments,
        public array $mapPoints,
    ) {}

    public function hasData(): bool
    {
        return $this->pointsCount > 0;
    }

    /** Etiqueta corta para la leyenda del mapa y la tabla. */
    public function label(): string
    {
        return $this->userName !== null && $this->userName !== ''
            ? "{$this->imei} · {$this->userName}"
            : $this->imei;
    }

    /**
     * Etiqueta compacta para la leyenda: el IMEI completo repetido nueve veces
     * es ilegible, así que se muestran los últimos dígitos.
     */
    public function shortLabel(): string
    {
        $short = strlen($this->imei) > 6 ? '…' . substr($this->imei, -6) : $this->imei;

        return $this->userName !== null && $this->userName !== ''
            ? "{$short} · {$this->userName}"
            : $short;
    }

    /** Representación usada por la tabla del reporte. */
    public function toTableRow(): array
    {
        return [
            'device_id' => $this->deviceId,
            'imei' => $this->imei,
            'user_name' => $this->userName ?? 'Sin asignar',
            'color' => $this->color,
            'points' => $this->pointsCount,
            'distance' => $this->hasData() ? $this->distanceHuman : '—',
            'duration' => $this->hasData() ? $this->durationHuman : '—',
            'first_time' => $this->firstTimeHuman ?? '—',
            'last_time' => $this->lastTimeHuman ?? '—',
            'first_time_short' => $this->firstTimeShort ?? '—',
            'last_time_short' => $this->lastTimeShort ?? '—',
            'has_data' => $this->hasData(),
        ];
    }

    /** Representación usada por el mapa (una polilínea por segmento). */
    public function toMapRoute(): array
    {
        return [
            'device_id' => $this->deviceId,
            'imei' => $this->imei,
            'label' => $this->label(),
            'short_label' => $this->shortLabel(),
            'color' => $this->color,
            'segments' => $this->segments,
        ];
    }
}
