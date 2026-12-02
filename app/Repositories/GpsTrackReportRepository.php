<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Tenant\Device;
use App\Models\Tenant\GpsTrack;
use Illuminate\Support\Collection;

/**
 * Acceso a datos del reporte de recorrido, siempre por lote.
 *
 * Concentra las consultas para que el reporte grupal se resuelva con una
 * cantidad fija de consultas (3), sin importar cuántas unidades se incluyan.
 * Ningún método consulta dentro de un bucle: así no puede aparecer un N+1.
 */
class GpsTrackReportRepository
{
    /**
     * Dispositivos con su usuario asignado, indexados por id.
     *
     * 2 consultas en total: una para dispositivos y otra para los usuarios
     * (eager loading), independientemente de la cantidad de unidades.
     *
     * @param  array<int, string>  $deviceIds
     * @return Collection<string, Device>
     */
    public function devicesWithUser(array $deviceIds): Collection
    {
        if ($deviceIds === []) {
            return collect();
        }

        return Device::query()
            ->select(['id', 'imei', 'user_id'])
            ->with('user:id,name,email')
            ->whereIn('id', $deviceIds)
            ->get()
            ->keyBy('id');
    }

    /**
     * Puntos GPS de todas las unidades en UNA sola consulta, agrupados por dispositivo.
     *
     * El orden `device_id, time` permite que groupBy() conserve la secuencia
     * temporal dentro de cada unidad sin volver a ordenar en PHP.
     *
     * @param  array<int, string>  $deviceIds
     * @return Collection<string, Collection<int, object>>
     */
    public function pointsByDevice(array $deviceIds, ?int $startTimeMs = null, ?int $endTimeMs = null): Collection
    {
        if ($deviceIds === []) {
            return collect();
        }

        return GpsTrack::query()
            ->select(['device_id', 'latitude', 'longitude', 'time', 'accuracy'])
            ->whereIn('device_id', $deviceIds)
            ->when(
                $startTimeMs !== null && $endTimeMs !== null,
                fn ($query) => $query->whereBetween('time', [$startTimeMs, $endTimeMs]),
            )
            ->orderBy('device_id')
            ->orderBy('time')
            ->toBase()
            ->get()
            ->groupBy('device_id');
    }
}
