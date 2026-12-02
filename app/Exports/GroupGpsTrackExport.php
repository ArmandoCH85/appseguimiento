<?php

declare(strict_types=1);

namespace App\Exports;

use App\Dto\GroupRouteReport;
use App\Services\GpsRouteReportService;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Exportación del reporte grupal: una hoja de resumen y una hoja de recorrido
 * por unidad. Los puntos crudos ya vienen dentro del DTO (una sola consulta
 * por lote), así que la exportación no vuelve a consultar la base por unidad.
 */
class GroupGpsTrackExport implements WithMultipleSheets
{
    public function __construct(
        private readonly GroupRouteReport $report,
        private readonly GpsRouteReportService $reportService,
    ) {}

    public function sheets(): array
    {
        $sheets = [new GroupSummarySheet($this->report)];

        foreach ($this->report->units as $unit) {
            $points = $this->report->rawPointsByDevice[$unit->deviceId] ?? collect();

            if ($points->isEmpty()) {
                continue;
            }

            $sheets[] = new PointsSheet($points, $this->reportService, $unit->imei);
        }

        return $sheets;
    }
}
