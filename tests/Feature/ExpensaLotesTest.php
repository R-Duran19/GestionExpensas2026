<?php

namespace Tests\Feature;

use App\Models\CategoriaIngreso;
use App\Models\Expensa;
use App\Models\Ingreso;
use App\Models\IngresoDetalle;
use App\Models\PeriodoExpensa;
use App\Models\Propietario;
use App\Models\Unidad;
use App\Models\User;
use App\Services\ExpensaService;
use App\Services\FactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * [PROGRESO] Cálculo de expensas por LOTES con barra de progreso en vivo.
 *
 * El cálculo total de ~331 unidades tarda minutos en una sola petición.
 * Se divide en lotes (preparar -> generarExpensasLote por trozo) para dar
 * feedback real. Estos tests aseguran que:
 * - prepararCalculoExpensas valide período abierto + factores calculados.
 * - generarExpensasLote genere solo su subconjunto y acumule errores sin
 *   detener el resto.
 * - prepararRecalculoExpensas borre las expensas del período (sin pagos)
 *   y rechace si hay pagos registrados.
 * - El resultado total por lotes sea equivalente al flujo completo.
 */
class ExpensaLotesTest extends TestCase
{
    use RefreshDatabase;

    protected ExpensaService $service;
    protected PeriodoExpensa $periodo;
    protected array $unidades = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'propietario'] as $rol) {
            Role::firstOrCreate(['name' => $rol, 'guard_name' => 'web']);
        }

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->actingAs($admin);

        app(FactorService::class)->crearFactorInicial('domiciliaria', 2.0);

        $propietario = Propietario::create([
            'nombre' => 'Lote', 'apellido' => 'Test', 'ci' => '4445556',
        ]);

        // 3 unidades activas + 1 inactiva (no debe calcularse)
        for ($i = 1; $i <= 3; $i++) {
            $unidad = Unidad::create([
                'codigo' => "DEP-LOTE-{$i}",
                'tipo_unidad' => 'departamento',
                'piso' => $i,
                'metros_cuadrados' => 100,
                'categoria_unidad' => 'domiciliaria',
                'tiene_medidor' => false,
                'activo' => true,
            ]);
            $unidad->propietarios()->attach($propietario->id, [
                'fecha_inicio' => now()->subYear(),
                'es_propietario_actual' => true,
            ]);
            $this->unidades[] = $unidad;
        }

        Unidad::create([
            'codigo' => 'DEP-LOTE-INACTIVA',
            'tipo_unidad' => 'departamento',
            'piso' => 9,
            'metros_cuadrados' => 100,
            'categoria_unidad' => 'domiciliaria',
            'tiene_medidor' => false,
            'activo' => false,
        ]);

        $this->periodo = PeriodoExpensa::create([
            'mes' => 10, 'año' => 2026,
            'fecha_apertura' => now()->subDays(5),
            'estado' => 'abierto',
            'factor_domiciliario' => 2.0,
            'factor_comercial' => 2.5,
        ]);

        $this->service = new ExpensaService();
    }

    public function test_preparar_calculo_lista_solo_unidades_activas(): void
    {
        $ids = $this->service->prepararCalculoExpensas($this->periodo->id);

        $this->assertCount(3, $ids);
        $this->assertEquals(
            collect($this->unidades)->pluck('id')->sort()->values()->all(),
            collect($ids)->sort()->values()->all()
        );
    }

    public function test_preparar_calculo_rechaza_periodo_sin_factores(): void
    {
        $this->periodo->update(['factor_domiciliario' => null, 'factor_comercial' => null]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/factores de agua/');

        $this->service->prepararCalculoExpensas($this->periodo->id);
    }

    public function test_generar_lote_crea_expensas_solo_de_su_subconjunto(): void
    {
        // Lote con la primera unidad únicamente
        $resultado = $this->service->generarExpensasLote($this->periodo->id, [$this->unidades[0]->id]);

        $this->assertEquals(1, $resultado['exitosas']);
        $this->assertEmpty($resultado['errores']);
        $this->assertEquals(1, Expensa::where('periodo_id', $this->periodo->id)->count());

        // Segundo lote con el resto
        $resultado2 = $this->service->generarExpensasLote(
            $this->periodo->id,
            [$this->unidades[1]->id, $this->unidades[2]->id]
        );

        $this->assertEquals(2, $resultado2['exitosas']);
        $this->assertEquals(3, Expensa::where('periodo_id', $this->periodo->id)->count());
    }

    public function test_generar_lote_acumula_errores_sin_detener_el_resto(): void
    {
        // El último id NO existe: genera error por unidad pero no rompe el lote
        $resultado = $this->service->generarExpensasLote($this->periodo->id, [
            $this->unidades[0]->id,
            999999,
            $this->unidades[1]->id,
        ]);

        $this->assertEquals(2, $resultado['exitosas']);
        $this->assertCount(1, $resultado['errores']);
        $this->assertEquals(2, Expensa::where('periodo_id', $this->periodo->id)->count());
    }

    public function test_por_lotes_equivale_al_calculo_completo(): void
    {
        $ids = $this->service->prepararCalculoExpensas($this->periodo->id);

        // Mismo flujo que el componente: lotes de 25
        $total = 0;
        foreach (array_chunk($ids, 25) as $lote) {
            $total += $this->service->generarExpensasLote($this->periodo->id, $lote)['exitosas'];
        }

        $this->assertEquals(3, $total);
        $this->assertEquals(3, Expensa::where('periodo_id', $this->periodo->id)->count());

        // Montos correctos: 100 m2 x factor 2.0 = 200 Bs por unidad
        Expensa::where('periodo_id', $this->periodo->id)->get()->each(function ($expensa) {
            $this->assertEquals(200.0, (float) $expensa->monto_total);
        });
    }

    public function test_preparar_recalculo_borra_expensas_y_lista_unidades(): void
    {
        // Generar expensas primero
        $this->service->generarExpensasLote($this->periodo->id, array_column($this->unidades, 'id'));
        $this->assertEquals(3, Expensa::where('periodo_id', $this->periodo->id)->count());

        $ids = $this->service->prepararRecalculoExpensas($this->periodo->id);

        $this->assertCount(3, $ids);
        $this->assertEquals(0, Expensa::where('periodo_id', $this->periodo->id)->count());
    }

    public function test_preparar_recalculo_rechaza_con_pagos_registrados(): void
    {
        $this->service->generarExpensasLote($this->periodo->id, array_column($this->unidades, 'id'));
        $expensa = Expensa::where('periodo_id', $this->periodo->id)->first();
        $expensa->update(['expensa_pendiente' => 0]);

        $categoria = CategoriaIngreso::create([
            'nombre' => 'Expensas', 'color' => '#10B981', 'descripcion' => '', 'icono' => 'dollar-sign',
            'creado_por' => User::factory()->create()->id,
        ]);

        $ingreso = Ingreso::create([
            'numero_recibo' => 'REC-TEST-1',
            'fecha' => now()->toDateString(),
            'categoria_ingreso_id' => $categoria->id,
            'tipo_ingreso' => 'expensa',
            'importe' => 200,
            'monto_total' => 200,
            'metodo_pago' => 'efectivo',
            'creado_por' => User::factory()->create()->id,
        ]);

        IngresoDetalle::create([
            'ingreso_id' => $ingreso->id,
            'expensa_id' => $expensa->id,
            'concepto' => 'expensa',
            'monto_aplicado' => 200,
            'monto_expensa_aplicado' => 200,
            'monto_agua_aplicado' => 0,
        ]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/pagos registrados/');

        $this->service->prepararRecalculoExpensas($this->periodo->id);
    }
}
