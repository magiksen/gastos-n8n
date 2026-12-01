<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Gasto;
use App\Models\GastoMensual;
use App\Models\MetodoPago;
use App\Models\User;
use App\Support\ResumenMensual;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GestionServiciosMensualesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Cache::put('bcv_tasa_usd', 40.0, 3600);
        $this->travelTo(Carbon::create(2026, 12, 10, 10));
        $this->user = User::factory()->create();
    }

    public function test_deactivating_service_removes_unpaid_current_month_before_due_date_and_future_months(): void
    {
        $gasto = Gasto::factory()->create(['servicio' => 'OpenCode', 'dia_pago' => 13, 'activo' => true]);
        $otro = Gasto::factory()->create(['servicio' => 'Internet', 'dia_pago' => 5, 'activo' => true]);

        $pasado = GastoMensual::factory()->for($gasto)->create(['mes' => 11, 'anio' => 2026, 'pagado' => true]);
        $actual = GastoMensual::factory()->for($gasto)->create(['mes' => 12, 'anio' => 2026, 'pagado' => false]);
        $siguiente = GastoMensual::factory()->for($gasto)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);
        $otroActual = GastoMensual::factory()->for($otro)->create(['mes' => 12, 'anio' => 2026, 'pagado' => false]);
        $otroSiguiente = GastoMensual::factory()->for($otro)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);

        $this->actingAs($this->user)
            ->patch(route('gastos.toggle-activo', $gasto))
            ->assertRedirect(route('gastos.servicios'));

        $this->assertFalse($gasto->fresh()->activo);
        $this->assertModelExists($pasado);
        $this->assertModelMissing($actual);
        $this->assertModelMissing($siguiente);
        $this->assertModelExists($otroActual);
        $this->assertModelExists($otroSiguiente);

        $this->actingAs($this->user)
            ->get(route('gastos.index', ['mes' => 12, 'anio' => 2026]))
            ->assertOk()
            ->assertViewHas('resumen', fn (ResumenMensual $resumen): bool => $resumen->mensuales->pluck('gasto.servicio')->all() === ['Internet']);

        $this->actingAs($this->user)
            ->get(route('gastos.index', ['mes' => 1, 'anio' => 2027]))
            ->assertOk()
            ->assertViewHas('resumen', fn (ResumenMensual $resumen): bool => $resumen->mensuales->pluck('gasto.servicio')->all() === ['Internet']);
    }

    public function test_deactivating_service_keeps_current_month_when_due_date_already_arrived_or_passed(): void
    {
        $vencido = Gasto::factory()->create(['servicio' => 'Luz', 'dia_pago' => 5, 'activo' => true]);
        $venceHoy = Gasto::factory()->create(['servicio' => 'Agua', 'dia_pago' => 10, 'activo' => true]);

        $vencidoActual = GastoMensual::factory()->for($vencido)->create(['mes' => 12, 'anio' => 2026, 'pagado' => false]);
        $vencidoSiguiente = GastoMensual::factory()->for($vencido)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);
        $hoyActual = GastoMensual::factory()->for($venceHoy)->create(['mes' => 12, 'anio' => 2026, 'pagado' => false]);
        $hoySiguiente = GastoMensual::factory()->for($venceHoy)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);

        $this->actingAs($this->user)->patch(route('gastos.toggle-activo', $vencido));
        $this->actingAs($this->user)->patch(route('gastos.toggle-activo', $venceHoy));

        $this->assertModelExists($vencidoActual);
        $this->assertModelMissing($vencidoSiguiente);
        $this->assertModelExists($hoyActual);
        $this->assertModelMissing($hoySiguiente);
    }

    public function test_deactivating_service_keeps_already_paid_current_and_future_months_and_unpaid_past_months(): void
    {
        $gasto = Gasto::factory()->create(['servicio' => 'Claude Mama', 'dia_pago' => 12, 'activo' => true]);

        $pasadoImpago = GastoMensual::factory()->for($gasto)->create(['mes' => 11, 'anio' => 2026, 'pagado' => false]);
        $actualPagado = GastoMensual::factory()->for($gasto)->create(['mes' => 12, 'anio' => 2026, 'pagado' => true]);
        $eneroPagado = GastoMensual::factory()->for($gasto)->create(['mes' => 1, 'anio' => 2027, 'pagado' => true]);
        $febreroPendiente = GastoMensual::factory()->for($gasto)->create(['mes' => 2, 'anio' => 2027, 'pagado' => false]);

        $this->actingAs($this->user)->patch(route('gastos.toggle-activo', $gasto));

        $this->assertModelExists($pasadoImpago);
        $this->assertModelExists($actualPagado);
        $this->assertModelExists($eneroPagado);
        $this->assertModelMissing($febreroPendiente);
    }

    public function test_deactivating_service_handles_payment_day_beyond_short_month_length(): void
    {
        $gasto = Gasto::factory()->create(['dia_pago' => 31, 'activo' => true]);
        $noviembre = GastoMensual::factory()->for($gasto)->create(['mes' => 11, 'anio' => 2026, 'pagado' => false]);

        $this->travelTo(Carbon::create(2026, 11, 30, 10));
        $this->actingAs($this->user)->patch(route('gastos.toggle-activo', $gasto));
        $this->assertModelExists($noviembre);

        $gasto2 = Gasto::factory()->create(['dia_pago' => 31, 'activo' => true]);
        $noviembre2 = GastoMensual::factory()->for($gasto2)->create(['mes' => 11, 'anio' => 2026, 'pagado' => false]);

        $this->travelTo(Carbon::create(2026, 11, 29, 10));
        $this->actingAs($this->user)->patch(route('gastos.toggle-activo', $gasto2));
        $this->assertModelMissing($noviembre2);
    }

    public function test_reactivating_service_restores_current_month_if_not_past_due_and_already_generated_future_months(): void
    {
        $otro = Gasto::factory()->create(['dia_pago' => 5, 'activo' => true]);
        GastoMensual::factory()->for($otro)->create(['mes' => 12, 'anio' => 2026]);
        GastoMensual::factory()->for($otro)->create(['mes' => 1, 'anio' => 2027]);

        $futuro = Gasto::factory()->create(['servicio' => 'Netflix', 'dia_pago' => 15, 'activo' => false]);
        $pasadoDeFecha = Gasto::factory()->create(['servicio' => 'Spotify', 'dia_pago' => 5, 'activo' => false]);

        $this->actingAs($this->user)->patch(route('gastos.toggle-activo', $futuro));
        $this->actingAs($this->user)->patch(route('gastos.toggle-activo', $pasadoDeFecha));

        $this->assertDatabaseHas('gastos_mensuales', ['gasto_id' => $futuro->id, 'mes' => 12, 'anio' => 2026]);
        $this->assertDatabaseHas('gastos_mensuales', ['gasto_id' => $futuro->id, 'mes' => 1, 'anio' => 2027]);
        $this->assertDatabaseMissing('gastos_mensuales', ['gasto_id' => $pasadoDeFecha->id, 'mes' => 12, 'anio' => 2026]);
        $this->assertDatabaseHas('gastos_mensuales', ['gasto_id' => $pasadoDeFecha->id, 'mes' => 1, 'anio' => 2027]);
    }

    public function test_deleting_service_without_history_removes_future_unpaid_rows_and_force_deletes_service(): void
    {
        $gasto = Gasto::factory()->create(['servicio' => 'Prueba', 'dia_pago' => 20, 'activo' => true]);
        $actual = GastoMensual::factory()->for($gasto)->create(['mes' => 12, 'anio' => 2026, 'pagado' => false]);
        $siguiente = GastoMensual::factory()->for($gasto)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);

        $this->actingAs($this->user)
            ->delete(route('gastos.destroy', $gasto))
            ->assertRedirect(route('gastos.servicios'));

        $this->assertModelMissing($actual);
        $this->assertModelMissing($siguiente);
        $this->assertDatabaseMissing('gastos', ['id' => $gasto->id]);
    }

    public function test_deleting_service_with_history_removes_unpaid_future_rows_and_preserves_past_paid_and_due_months(): void
    {
        $zelle = MetodoPago::factory()->create(['nombre' => 'Zelle']);
        $gasto = Gasto::factory()->create([
            'servicio' => 'Dominio Viejo',
            'dia_pago' => 5,
            'monto' => 15,
            'activo' => true,
            'metodo_pago_id' => $zelle->id,
        ]);
        $otro = Gasto::factory()->create(['servicio' => 'Internet', 'dia_pago' => 20, 'activo' => true]);

        $pasado = GastoMensual::factory()->for($gasto)->create(['mes' => 11, 'anio' => 2026, 'pagado' => true, 'metodo_pago_id' => $zelle->id]);
        $actualVencido = GastoMensual::factory()->for($gasto)->create(['mes' => 12, 'anio' => 2026, 'pagado' => false]);
        $eneroPendiente = GastoMensual::factory()->for($gasto)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);
        GastoMensual::factory()->for($otro)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);

        $this->actingAs($this->user)
            ->delete(route('gastos.destroy', $gasto))
            ->assertRedirect(route('gastos.servicios'));

        $this->assertModelExists($pasado);
        $this->assertModelExists($actualVencido);
        $this->assertModelMissing($eneroPendiente);

        $this->actingAs($this->user)
            ->get(route('gastos.servicios'))
            ->assertOk()
            ->assertViewHas('gastos', fn (Collection $gastos): bool => $gastos->pluck('servicio')->all() === ['Internet']);

        $this->actingAs($this->user)
            ->get(route('gastos.index', ['mes' => 12, 'anio' => 2026]))
            ->assertOk()
            ->assertViewHas('resumen', fn (ResumenMensual $resumen): bool => $resumen->mensuales->pluck('gasto.servicio')->all() === ['Dominio Viejo', 'Internet']);

        $this->actingAs($this->user)
            ->get(route('gastos.index', ['mes' => 1, 'anio' => 2027]))
            ->assertOk()
            ->assertViewHas('resumen', fn (ResumenMensual $resumen): bool => $resumen->mensuales->pluck('gasto.servicio')->all() === ['Internet']);

        $this->actingAs($this->user)
            ->get(route('gastos.index', ['mes' => 2, 'anio' => 2027]))
            ->assertOk()
            ->assertViewHas('resumen', fn (ResumenMensual $resumen): bool => $resumen->mensuales->pluck('gasto.servicio')->all() === ['Internet']);

        $this->actingAs($this->user)
            ->post(route('gastos.toggle', $actualVencido))
            ->assertRedirect();

        $this->assertTrue($actualVencido->fresh()->pagado);
    }

    public function test_deleting_service_before_due_date_removes_current_month_while_preserving_paid_past_months(): void
    {
        $gasto = Gasto::factory()->create(['servicio' => 'Streaming', 'dia_pago' => 20, 'activo' => true]);
        $pasado = GastoMensual::factory()->for($gasto)->create(['mes' => 11, 'anio' => 2026, 'pagado' => true]);
        $actual = GastoMensual::factory()->for($gasto)->create(['mes' => 12, 'anio' => 2026, 'pagado' => false]);
        $siguiente = GastoMensual::factory()->for($gasto)->create(['mes' => 1, 'anio' => 2027, 'pagado' => false]);

        $this->actingAs($this->user)->delete(route('gastos.destroy', $gasto));

        $this->assertModelExists($pasado);
        $this->assertModelMissing($actual);
        $this->assertModelMissing($siguiente);

        $this->actingAs($this->user)
            ->get(route('gastos.index', ['mes' => 11, 'anio' => 2026]))
            ->assertOk()
            ->assertSee('Streaming');

        $this->actingAs($this->user)
            ->get(route('gastos.index', ['mes' => 12, 'anio' => 2026]))
            ->assertOk()
            ->assertDontSee('Streaming');
    }
}
