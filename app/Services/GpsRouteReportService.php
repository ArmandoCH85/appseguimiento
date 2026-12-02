<?php

declare(strict_types=1);

namespace App\Services;

use App\Dto\DeviceRouteReport;
use App\Dto\GroupRouteReport;
use App\Models\Tenant\Device;
use App\Repositories\GpsTrackReportRepository;
use Illuminate\Support\Collection;

class GpsRouteReportService
{
    private const SEGMENT_GAP_MS = 1800000; // 30 minutos — cubre gaps de hasta ~25 min entre lecturas reales del dispositivo

    /** Decimación del trazo en modo grupal: más liviana que el detalle de una unidad. */
    private const GROUP_DECIMATION_MS = 300_000; // 5 minutos

    /** Paleta de respaldo para la leyenda del mapa. */
    private const FALLBACK_COLORS = ['#4f46e5', '#0d9488', '#d97706', '#db2777', '#2563eb', '#059669', '#9333ea', '#dc2626'];

    public function __construct(
        private readonly ?GpsTrackReportRepository $repository = null,
    ) {}

    private function repository(): GpsTrackReportRepository
    {
        return $this->repository ?? app(GpsTrackReportRepository::class);
    }

    public function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371000;

        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    public function calculateTotalDistance(Collection $points): float
    {
        $pointsArray = $points->all();
        $count        = count($pointsArray);

        if ($count < 2) {
            return 0.0;
        }

        $totalDistance = 0.0;

        for ($i = 1; $i < $count; $i++) {
            $prev    = $pointsArray[$i - 1];
            $current = $pointsArray[$i];

            $totalDistance += $this->calculateDistance(
                (float) $prev->latitude,
                (float) $prev->longitude,
                (float) $current->latitude,
                (float) $current->longitude
            );
        }

        return $totalDistance;
    }

    public function calculateDuration(Collection $points): int
    {
        if ($points->count() < 2) {
            return 0;
        }

        $firstTime = (int) $points->first()->time;
        $lastTime = (int) $points->last()->time;

        return max(0, $lastTime - $firstTime);
    }

    public function formatDuration(int $durationMs): string
    {
        $totalMinutes = (int) floor($durationMs / 60000);
        $hours = (int) floor($totalMinutes / 60);
        $minutes = $totalMinutes % 60;

        if ($hours === 0) {
            return "{$minutes}min";
        }

        return "{$hours}h {$minutes}min";
    }

    public function formatDistance(float $distanceMeters): string
    {
        if ($distanceMeters >= 1000) {
            return number_format($distanceMeters / 1000, 2, ',', '.') . ' km';
        }

        return number_format($distanceMeters, 0, ',', '.') . ' m';
    }

    public function calculateSpeed(float $lat1, float $lon1, float $lat2, float $lon2, int $timeDiffMs): ?float
    {
        if ($timeDiffMs <= 0) {
            return null;
        }

        $distanceKm = $this->calculateDistance($lat1, $lon1, $lat2, $lon2) / 1000;
        $timeHours = $timeDiffMs / 3600000;

        return round($distanceKm / $timeHours, 1);
    }

    public function getTracksForReport(string $deviceId, ?int $startTimeMs = null, ?int $endTimeMs = null): Collection
    {
        return $this->repository()
            ->pointsByDevice([$deviceId], $startTimeMs, $endTimeMs)
            ->get($deviceId, collect());
    }

    /**
     * Decimate a segment to ~1 point per minute for map rendering.
     * Always keeps first and last point. Short segments (≤2 points) are returned as-is.
     *
     * @return object[]
     */
    public function decimateSegmentForMap(Collection $segment, int $intervalMs = 60_000): array
    {
        $arr   = $segment->all();
        $count = count($arr);

        if ($count <= 2) {
            return $arr;
        }

        $result       = [$arr[0]];
        $lastKeptTime = (int) $arr[0]->time;

        for ($i = 1; $i < $count - 1; $i++) {
            if ((int) $arr[$i]->time - $lastKeptTime >= $intervalMs) {
                $result[]     = $arr[$i];
                $lastKeptTime = (int) $arr[$i]->time;
            }
        }

        $result[] = $arr[$count - 1];

        return $result;
    }

    public function deduplicateConsecutivePoints(Collection $points): Collection
    {
        $arr = $points->all();
        $count = count($arr);

        if ($count <= 1) {
            return $points;
        }

        $result = [$arr[0]];

        for ($i = 1; $i < $count; $i++) {
            $prevLat = (float) $arr[$i - 1]->latitude;
            $prevLng = (float) $arr[$i - 1]->longitude;
            $currLat = (float) $arr[$i]->latitude;
            $currLng = (float) $arr[$i]->longitude;
            $prevTime = (int) $arr[$i - 1]->time;
            $currTime = (int) $arr[$i]->time;

            if ($currLat === $prevLat && $currLng === $prevLng && $currTime === $prevTime) {
                continue;
            }

            $result[] = $arr[$i];
        }

        return collect($result);
    }

    public function segmentTracks(Collection $points, int $gapMs = self::SEGMENT_GAP_MS): array
    {
        $pointsArray = $points->all();
        $count        = count($pointsArray);

        if ($count === 0) {
            return [];
        }

        $segments       = [];
        $currentSegment = [$pointsArray[0]];

        for ($i = 1; $i < $count; $i++) {
            if ((int) $pointsArray[$i]->time - (int) $pointsArray[$i - 1]->time > $gapMs) {
                $segments[]     = collect($currentSegment);
                $currentSegment = [];
            }

            $currentSegment[] = $pointsArray[$i];
        }

        $segments[] = collect($currentSegment);

        return $segments;
    }

    /**
     * Reporte consolidado de varias unidades, resuelto en 3 consultas fijas.
     *
     * Consulta 1 y 2: dispositivos + usuarios (eager loading).
     * Consulta 3: todos los puntos de todas las unidades con whereIn.
     * La agrupación y todos los cálculos se hacen en memoria, nunca dentro de un bucle.
     *
     * @param  array<int, string>  $deviceIds
     */
    public function buildGroupReport(
        array $deviceIds,
        ?int $startTimeMs = null,
        ?int $endTimeMs = null,
        string $periodLabel = '',
        int $decimationMs = self::GROUP_DECIMATION_MS,
        bool $includeRawPoints = false,
    ): GroupRouteReport {
        $deviceIds = array_values(array_unique(array_filter(
            $deviceIds,
            fn ($deviceId): bool => filled($deviceId),
        )));

        $devices = $this->repository()->devicesWithUser($deviceIds);
        $pointsByDevice = $this->repository()->pointsByDevice($deviceIds, $startTimeMs, $endTimeMs);

        $units = [];
        $rawPointsByDevice = [];
        $position = 0;

        foreach ($deviceIds as $deviceId) {
            $device = $devices->get($deviceId);

            if (! $device instanceof Device) {
                continue;
            }

            $rawPoints = $pointsByDevice->get($deviceId, collect());

            $units[] = $this->buildDeviceReport(
                $device,
                $rawPoints,
                $this->colorForPosition($position, count($deviceIds)),
                $decimationMs,
            );

            if ($includeRawPoints) {
                $rawPointsByDevice[$deviceId] = $this->deduplicateConsecutivePoints($rawPoints);
            }

            $position++;
        }

        $pointsCount = (int) array_sum(array_map(fn (DeviceRouteReport $unit): int => $unit->pointsCount, $units));
        $distanceMeters = (float) array_sum(array_map(fn (DeviceRouteReport $unit): float => $unit->distanceMeters, $units));
        $durationMs = (int) array_sum(array_map(fn (DeviceRouteReport $unit): int => $unit->durationMs, $units));

        // Ventana real con actividad: de la primera lectura de cualquier unidad
        // a la última. Sumar duraciones daría un número sin sentido grupal.
        $firstTimes = array_filter(array_map(fn (DeviceRouteReport $unit): ?int => $unit->firstTimeMs, $units));
        $lastTimes = array_filter(array_map(fn (DeviceRouteReport $unit): ?int => $unit->lastTimeMs, $units));

        $spanMs = ($firstTimes !== [] && $lastTimes !== [])
            ? max(0, max($lastTimes) - min($firstTimes))
            : 0;

        return new GroupRouteReport(
            units: $units,
            periodLabel: $periodLabel,
            unitsRequested: count($deviceIds),
            unitsWithData: count(array_filter($units, fn (DeviceRouteReport $unit): bool => $unit->hasData())),
            pointsCount: $pointsCount,
            distanceMeters: $distanceMeters,
            distanceHuman: $this->formatDistance($distanceMeters),
            durationMs: $durationMs,
            durationHuman: $this->formatDuration($durationMs),
            spanMs: $spanMs,
            spanHuman: $this->formatDuration($spanMs),
            rawPointsByDevice: $rawPointsByDevice,
        );
    }

    /**
     * Métricas y trazos de una unidad a partir de sus puntos ya cargados.
     *
     * @param  Collection<int, object>  $rawPoints
     */
    private function buildDeviceReport(Device $device, Collection $rawPoints, string $color, int $decimationMs): DeviceRouteReport
    {
        $points = $this->deduplicateConsecutivePoints($rawPoints);
        $count = $points->count();

        $distanceMeters = $count > 1 ? $this->calculateTotalDistance($points) : 0.0;
        $durationMs = $this->calculateDuration($points);

        $segments = [];
        $mapPoints = [];

        foreach ($this->segmentTracks($points) as $segment) {
            $decimated = $this->decimateSegmentForMap($segment, $decimationMs);

            $segments[] = array_map(
                fn (object $point): array => [
                    'latitude' => (float) $point->latitude,
                    'longitude' => (float) $point->longitude,
                ],
                $decimated,
            );

            foreach ($decimated as $point) {
                $mapPoints[] = [
                    'latitude' => (float) $point->latitude,
                    'longitude' => (float) $point->longitude,
                    'time_human' => $this->humanTime((int) $point->time),
                ];
            }
        }

        return new DeviceRouteReport(
            deviceId: (string) $device->getKey(),
            imei: (string) $device->imei,
            userName: $device->user?->name,
            userEmail: $device->user?->email,
            color: $color,
            pointsCount: $count,
            distanceMeters: $distanceMeters,
            distanceHuman: $this->formatDistance($distanceMeters),
            durationMs: $durationMs,
            durationHuman: $this->formatDuration($durationMs),
            firstTimeHuman: $count > 0 ? $this->humanTime((int) $points->first()->time) : null,
            lastTimeHuman: $count > 0 ? $this->humanTime((int) $points->last()->time) : null,
            firstTimeShort: $count > 0 ? $this->humanTimeOnly((int) $points->first()->time) : null,
            lastTimeShort: $count > 0 ? $this->humanTimeOnly((int) $points->last()->time) : null,
            firstTimeMs: $count > 0 ? (int) $points->first()->time : null,
            lastTimeMs: $count > 0 ? (int) $points->last()->time : null,
            segments: $segments,
            mapPoints: $mapPoints,
        );
    }

    /** Hora legible en la zona horaria de operación. */
    public function humanTime(int $timestampMs): string
    {
        return now()
            ->setTimestamp((int) ($timestampMs / 1000))
            ->setTimezone('America/Lima')
            ->format('d/m/Y H:i:s');
    }

    /** Sólo la hora: se usa cuando el período es de un único día. */
    public function humanTimeOnly(int $timestampMs): string
    {
        return now()
            ->setTimestamp((int) ($timestampMs / 1000))
            ->setTimezone('America/Lima')
            ->format('H:i:s');
    }

    /**
     * Color estable y distinguible para cada unidad.
     *
     * Con pocas unidades usa la paleta fija; con muchas reparte los tonos con
     * el ángulo áureo para que dos unidades nunca queden del mismo color.
     */
    public function colorForPosition(int $position, int $total): string
    {
        if ($total > 0 && $total <= count(self::FALLBACK_COLORS)) {
            return self::FALLBACK_COLORS[$position % count(self::FALLBACK_COLORS)];
        }

        return $this->hslToHex(fmod($position * 137.508, 360.0), 0.68, 0.45);
    }

    private function hslToHex(float $hue, float $saturation, float $lightness): string
    {
        $chroma = (1 - abs(2 * $lightness - 1)) * $saturation;
        $segment = $hue / 60;
        $second = $chroma * (1 - abs(fmod($segment, 2) - 1));
        $match = $lightness - $chroma / 2;

        [$red, $green, $blue] = match (true) {
            $segment < 1 => [$chroma, $second, 0],
            $segment < 2 => [$second, $chroma, 0],
            $segment < 3 => [0, $chroma, $second],
            $segment < 4 => [0, $second, $chroma],
            $segment < 5 => [$second, 0, $chroma],
            default => [$chroma, 0, $second],
        };

        return sprintf(
            '#%02x%02x%02x',
            (int) round(($red + $match) * 255),
            (int) round(($green + $match) * 255),
            (int) round(($blue + $match) * 255),
        );
    }
}
