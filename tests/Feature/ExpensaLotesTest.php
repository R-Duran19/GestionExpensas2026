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

    /*
    |--------------------------------------------------------------------------
    | [FASE 3 — SET-BASED] Paridad y reglas del cálculo en una sola pasada SQL
    |--------------------------------------------------------------------------
    */

    /** Snapshot comparable de las expensas del período */
    protected function snapshotExpensas(): array
    {
        return Expensa::where('periodo_id', $this->periodo->id)
            ->orderBy('unidad_id')
            ->get([
                'unidad_id', 'monto_expensa', 'monto_agua', 'monto_total',
                'expensa_pendiente', 'agua_pendiente', 'periodo_cerrado',
            ])
            ->toArray();
    }

    public function test_set_based_parity_con_flujo_por_lotes(): void
    {
        $ids = $this->service->prepararCalculoExpensas($this->periodo->id);

        // Camino A: set-based
        $setBased = $this->service->generarExpensasSetBased($this->periodo->id);
        $this->assertEquals(3, $setBased['exitosas']);
        $snapshotA = $this->snapshotExpensas();

        // Camino B: flujo por lotes (tras regenerar)
        $this->service->prepararRecalculoExpensas($this->periodo->id);
        foreach (array_chunk($ids, 25) as $lote) {
            $this->service->generarExpensasLote($this->periodo->id, $lote);
        }
        $snapshotB = $this->snapshotExpensas();

        $this->assertEquals($snapshotB, $snapshotA);
    }

    public function test_set_based_monto_agua_con_lectura_y_medidor(): void
    {
        $lector = User::factory()->create();

        // Unidad con medidor: 50 m³ × factor domiciliario 2.0 = 100 Bs de agua
        $unidadMedidor = Unidad::create([
            'codigo' => 'DEP-LOTE-MED',
            'tipo_unidad' => 'departamento',
            'piso' => 5,
            'metros_cuadrados' => 100,
            'categoria_unidad' => 'domiciliaria',
            'tiene_medidor' => true,
            'activo' => true,
        ]);
        $unidadMedidor->propietarios()->attach($this->unidades[0]->propietarios->first()->id, [
            'fecha_inicio' => now()->subYear(),
            'es_propietario_actual' => true,
        ]);
        \App\Models\LecturaMedidor::create([
            'periodo_id' => $this->periodo->id,
            'unidad_id' => $unidadMedidor->id,
            'lectura_anterior' => 100,
            'lectura_actual' => 150,
            'consumo_m3' => 50,
            'registrado_por' => $lector->id,
        ]);

        // Unidad con medidor pero SIN lectura => agua 0
        $unidadSinLectura = Unidad::create([
            'codigo' => 'DEP-LOTE-MED2',
            'tipo_unidad' => 'departamento',
            'piso' => 6,
            'metros_cuadrados' => 100,
            'categoria_unidad' => 'domiciliaria',
            'tiene_medidor' => true,
            'activo' => true,
        ]);
        $unidadSinLectura->propietarios()->attach($this->unidades[0]->propietarios->first()->id, [
            'fecha_inicio' => now()->subYear(),
            'es_propietario_actual' => true,
        ]);

        $this->service->generarExpensasSetBased($this->periodo->id);

        $conAgua = Expensa::where('unidad_id', $unidadMedidor->id)->first();
        $this->assertEquals(200.0, (float) $conAgua->monto_expensa); // 100 m² × 2.0
        $this->assertEquals(100.0, (float) $conAgua->monto_agua);    // 50 m³ × 2.0
        $this->assertEquals(300.0, (float) $conAgua->monto_total);
        $this->assertEquals(300.0, (float) $conAgua->expensa_pendiente + (float) $conAgua->agua_pendiente);

        $sinAgua = Expensa::where('unidad_id', $unidadSinLectura->id)->first();
        $this->assertEquals(0.0, (float) $sinAgua->monto_agua);
        $this->assertEquals(200.0, (float) $sinAgua->monto_total);
    }

    public function test_set_based_respeta_pagos_parciales_en_regeneracion(): void
    {
        // Expensa YA existente con pago parcial registrado
        $this->service->generarExpensasLote($this->periodo->id, [$this->unidades[0]->id]);
        $expensa = Expensa::where('periodo_id', $this->periodo->id)->first();

        $categoria = CategoriaIngreso::create([
            'nombre' => 'Expensas Parcial', 'color' => '#10B981', 'descripcion' => '', 'icono' => 'dollar-sign',
            'creado_por' => User::factory()->create()->id,
        ]);
        $ingreso = Ingreso::create([
            'numero_recibo' => 'REC-TEST-2',
            'fecha' => now()->toDateString(),
            'categoria_ingreso_id' => $categoria->id,
            'tipo_ingreso' => 'expensa',
            'importe' => 50,
            'monto_total' => 50,
            'metodo_pago' => 'efectivo',
            'creado_por' => User::factory()->create()->id,
        ]);
        IngresoDetalle::create([
            'ingreso_id' => $ingreso->id,
            'expensa_id' => $expensa->id,
            'concepto' => 'expensa',
            'monto_aplicado' => 50,
            'monto_expensa_aplicado' => 50,
            'monto_agua_aplicado' => 0,
        ]);

        // Recalcular NO puede usar prepararRecalculo (hay pagos): el UPDATE
        // del set-based regenera montos SIN borrar la expensa
        $resultado = $this->service->generarExpensasSetBased($this->periodo->id);

        // La unidad de la expensa existente va por el camino UPDATE
        $this->assertEquals(3, $resultado['exitosas']);

        $expensa->refresh();
        $this->assertEquals(200.0, (float) $expensa->monto_expensa);
        $this->assertEquals(150.0, (float) $expensa->expensa_pendiente); // 200 - 50 pagado
        // Sin duplicados para la unidad con pago Y generó las demás unidades
        $this->assertEquals(1, Expensa::where('periodo_id', $this->periodo->id)
            ->where('unidad_id', $this->unidades[0]->id)->count());
        $this->assertEquals(3, Expensa::where('periodo_id', $this->periodo->id)->count());
    }

    public function test_set_based_procesa_unidades_con_saldo_a_favor(): void
    {
        $categoria = CategoriaIngreso::create([
            'nombre' => 'Expensas Saldo', 'color' => '#10B981', 'descripcion' => '', 'icono' => 'dollar-sign',
            'creado_por' => User::factory()->create()->id,
        ]);
        $ingreso = Ingreso::create([
            'numero_recibo' => 'REC-TEST-3',
            'fecha' => now()->toDateString(),
            'categoria_ingreso_id' => $categoria->id,
            'tipo_ingreso' => 'expensa',
            'importe' => 120,
            'monto_total' => 120,
            'metodo_pago' => 'efectivo',
            'creado_por' => User::factory()->create()->id,
        ]);

        // Saldo a favor de 120 Bs para la primera unidad (sin deuda histórica)
        $this->service->generarExpensasLote($this->periodo->id, [$this->unidades[1]->id]);
        $expensaSaldo = Expensa::where('unidad_id', $this->unidades[1]->id)->first();
        $expensaSaldo->update(['expensa_pendiente' => 0]);
        \App\Models\SaldoAFavor::create([
            'unidad_id' => $this->unidades[0]->id,
            'ingreso_id' => $ingreso->id,
            'monto_original' => 120,
            'monto_aplicado' => 0,
            'monto_saldo' => 120,
            'estado' => 'disponible',
            'creado_por' => User::factory()->create()->id,
        ]);

        $this->service->generarExpensasSetBased($this->periodo->id);

        // La unidad con saldo nace con el saldo aplicado como pago (120 de 200)
        $expensa = Expensa::where('unidad_id', $this->unidades[0]->id)->first();
        $this->assertEquals(80.0, (float) $expensa->expensa_pendiente); // 200 - 120 aplicado

        // El saldo quedó consumido
        $saldo = \App\Models\SaldoAFavor::where('unidad_id', $this->unidades[0]->id)->first();
        $this->assertEquals(0.0, (float) $saldo->monto_saldo);
    }
}
