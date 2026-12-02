<?php

declare(strict_types=1);

namespace App\Exports;

use App\Dto\DeviceRouteReport;
use App\Dto\GroupRouteReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Hoja "Resumen" del reporte grupal: una fila por unidad más el total consolidado.
 */
class GroupSummarySheet implements FromCollection, ShouldAutoSize, WithEvents, WithHeadings, WithTitle
{
    public function __construct(
        private readonly GroupRouteReport $report,
    ) {}

    public function collection(): Collection
    {
        $rows = collect($this->report->units)->map(fn (DeviceRouteReport $unit): array => [
            $unit->imei,
            $unit->userName ?? 'Sin asignar',
            $unit->userEmail ?? '—',
            $unit->pointsCount,
            $unit->hasData() ? $unit->distanceHuman : '—',
            $unit->hasData() ? $unit->durationHuman : '—',
            $unit->firstTimeHuman ?? '—',
            $unit->lastTimeHuman ?? '—',
        ]);

        return $rows
            ->push([
                'TOTAL',
                '',
                '',
                $this->report->pointsCount,
                $this->report->distanceHuman,
                $this->report->durationHuman,
                '',
                '',
            ])
            ->push(['', '', '', '', '', '', '', ''])
            ->push(['Período', $this->report->periodLabel, '', '', '', '', '', ''])
            ->push([
                'Exportado el',
                now()->setTimezone('America/Lima')->format('d/m/Y H:i:s'),
                '', '', '', '', '', '',
            ]);
    }

    public function headings(): array
    {
        return ['IMEI', 'Usuario', 'Email', 'Puntos', 'Distancia', 'Duración', 'Primera lectura', 'Última lectura'];
    }

    public function title(): string
    {
        return 'Resumen';
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $lastDataRow = count($this->report->units) + 2; // encabezado + filas + total

                $sheet->freezePane('A2');
                $sheet->getStyle('A1:H1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '6366F1']],
                ]);
                $sheet->getStyle("A{$lastDataRow}:H{$lastDataRow}")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
                ]);
            },
        ];
    }
}
