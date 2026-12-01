<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Gasto;
use App\Models\GastoMensual;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final readonly class ServicioService
{
    public function alternarEstado(Gasto $gasto): bool
    {
        return DB::transaction(function () use ($gasto): bool {
            $nuevoEstado = ! $gasto->activo;
            $gasto->update(['activo' => $nuevoEstado]);

            if ($nuevoEstado) {
                $this->restaurarMensualesSinVencer($gasto);
            } else {
                $this->eliminarMensualesSinVencer($gasto);
            }

            return $nuevoEstado;
        });
    }

    public function eliminar(Gasto $gasto): void
    {
        DB::transaction(function () use ($gasto): void {
            $this->eliminarMensualesSinVencer($gasto);

            if ($gasto->mensuales()->exists()) {
                $gasto->update(['activo' => false]);
                $gasto->delete();

                return;
            }

            $gasto->forceDelete();
        });
    }

    public function eliminarMensualesSinVencer(Gasto $gasto, ?CarbonImmutable $hoy = null): int
    {
        $fechaHoy = ($hoy ?? CarbonImmutable::now())->startOfDay();
        $eliminados = 0;

        $pendientes = $gasto->mensuales()
            ->where('pagado', false)
            ->where(fn (Builder $query) => $this->filtrarDesdeMesActual($query, $fechaHoy))
            ->get();

        foreach ($pendientes as $mensual) {
            if (! $this->fechaDePago($gasto, $mensual->mes, $mensual->anio)->greaterThan($fechaHoy)) {
                continue;
            }

            if ($mensual->comprobante_path) {
                Storage::disk('public')->delete($mensual->comprobante_path);
            }

            $mensual->delete();
            $eliminados++;
        }

        return $eliminados;
    }

    private function restaurarMensualesSinVencer(Gasto $gasto, ?CarbonImmutable $hoy = null): void
    {
        $fechaHoy = ($hoy ?? CarbonImmutable::now())->startOfDay();

        $periodos = GastoMensual::query()
            ->select('mes', 'anio')
            ->where(fn (Builder $query) => $this->filtrarDesdeMesActual($query, $fechaHoy))
            ->distinct()
            ->get();

        foreach ($periodos as $periodo) {
            if ($this->fechaDePago($gasto, $periodo->mes, $periodo->anio)->lessThan($fechaHoy)) {
                continue;
            }

            GastoMensual::firstOrCreate([
                'gasto_id' => $gasto->id,
                'mes' => $periodo->mes,
                'anio' => $periodo->anio,
            ]);
        }
    }

    /**
     * @param  Builder<GastoMensual>  $query
     */
    private function filtrarDesdeMesActual(Builder $query, CarbonImmutable $fechaHoy): void
    {
        $query->where('anio', '>', $fechaHoy->year)
            ->orWhere(function (Builder $sub) use ($fechaHoy): void {
                $sub->where('anio', $fechaHoy->year)
                    ->where('mes', '>=', $fechaHoy->month);
            });
    }

    private function fechaDePago(Gasto $gasto, int $mes, int $anio): CarbonImmutable
    {
        $inicioMes = CarbonImmutable::create($anio, $mes, 1)->startOfDay();
        $dia = min($gasto->dia_pago, $inicioMes->daysInMonth);

        return $inicioMes->day($dia);
    }
}
