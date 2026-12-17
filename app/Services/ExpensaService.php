<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Expensa;
use App\Models\IngresoDetalle;
use App\Models\Unidad;
use App\Models\PeriodoExpensa;
use App\Models\LecturaMedidor;
use App\Models\FacturaAguaPeriodo;
use App\Models\SaldoAFavor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ExpensaService
{
    /*
    | [RENDIMIENTO] Memoización por INSTANCIA del service. El service se
    | re-resuelve en cada petición (cada lote), así que la memo vive solo
    | dentro de un lote: datos siempre frescos, pero sin repetir las mismas
    | queries 300+ veces dentro del lote.
    |
    | Antes: por CADA unidad se ejecutaban ~20 queries y calcularDeudaHistorica
    | se llamaba 3 veces (2 de ellas SOLO para el log), hidratando cientos de
    | filas cada vez → 331 unidades ≈ 6600+ queries y minutos de espera.
    */
    protected array $memoPeriodos = [];

    /** @var array<int, array<int, ?LecturaMedidor>> [periodoId => [unidadId => lectura]] */
    protected array $memoLecturas = [];

    protected function periodoMemo(int $periodoId): PeriodoExpensa
    {
        return $this->memoPeriodos[$periodoId] ??= PeriodoExpensa::findOrFail($periodoId);
    }

    protected function lecturaMemo(int $periodoId, int $unidadId): ?LecturaMedidor
    {
        if (!array_key_exists($periodoId, $this->memoLecturas)) {
            // Una sola query trae TODAS las lecturas del período (lote)
            $this->memoLecturas[$periodoId] = LecturaMedidor::where('periodo_id', $periodoId)
                ->get()
                ->keyBy('unidad_id');
        }

        return $this->memoLecturas[$periodoId][$unidadId] ?? null;
    }

    /**
     * Generar todas las expensas para un período
     *
     * @param int $periodoId
     * @return array{exitosas: int, errores: array, detalles: array}
     */
    public function generarExpensas(int $periodoId): array
    {
        $unidadIds = $this->prepararCalculoExpensas($periodoId);

        $resultados = $this->generarExpensasLote($periodoId, $unidadIds);

        $this->invalidarCacheReportes();

        return $resultados;
    }

    /**
     * [PROGRESO] Validar el período y devolver los IDs de unidades a calcular.
     * Paso 1 del cálculo por lotes (ver generarExpensasLote).
     *
     * @return int[]
     */
    public function prepararCalculoExpensas(int $periodoId): array
    {
        $periodo = PeriodoExpensa::findOrFail($periodoId);

        // Validar que el período esté abierto
        if ($periodo->estado !== 'abierto') {
            throw new \Exception("El período debe estar abierto para calcular expensas");
        }

        // Validar que el período tenga los factores de agua calculados
        if (is_null($periodo->factor_domiciliario) || is_null($periodo->factor_comercial)) {
            throw new \Exception("El período {$periodo->nombre_periodo} no tiene los factores de agua calculados. Debe calcular los factores antes de generar las expensas.");
        }

        return Unidad::activos()->orderBy('id')->pluck('id')->all();
    }

    /**
     * [PROGRESO] Generar expensas para UN LOTE de unidades.
     *
     * Misma lógica por unidad que generarExpensas(), pero acotada a un
     * subconjunto: el componente de Livewire la invoca repetidamente (lotes
     * de ~25) para mostrar progreso real en vivo sin que la petición
     * expire. Cada lote es transaccional; los errores por unidad se
     * acumulan igual que en el flujo original.
     *
     * @param  int[]  $unidadIds
     * @return array{exitosas: int, errores: array, detalles: array}
     */
    public function generarExpensasLote(int $periodoId, array $unidadIds): array
    {
        $periodo = PeriodoExpensa::findOrFail($periodoId);

        if ($periodo->estado !== 'abierto') {
            throw new \Exception("El período debe estar abierto para calcular expensas");
        }

        $resultados = [
            'exitosas' => 0,
            'errores' => [],
            'detalles' => []
        ];

        DB::beginTransaction();

        try {
            foreach ($unidadIds as $unidadId) {
                try {
                    // Usar bloqueo pesimista para evitar condiciones de carrera
                    $expensa = $this->generarExpensaUnidadConBloqueo($periodoId, $unidadId);
                    $resultados['exitosas']++;
                    $resultados['detalles'][] = [
                        'unidad' => $expensa->unidad->nombre_completo,
                        'monto_total' => $expensa->monto_total,
                        'expensa_pendiente' => $expensa->expensa_pendiente,
                        'agua_pendiente' => $expensa->agua_pendiente,
                    ];
                } catch (\Exception $e) {
                    $resultados['errores'][] = [
                        'unidad' => Unidad::find($unidadId)?->nombre_completo ?? "Unidad #{$unidadId}",
                        'error' => $e->getMessage()
                    ];
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $resultados;
    }

    /**
     * [PROGRESO] Preparar un recálculo por lotes: validaciones del recálculo,
     * eliminación de las expensas existentes del período y devolución de los
     * IDs de unidades a regenerar.
     *
     * Nota: a diferencia de recalcularExpensas(), la eliminación y la
     * regeneración NO comparten transacción (el borrado se confirma antes
     * del primer lote). Si el proceso se interrumpe a medias, basta con
     * volver a ejecutar el recálculo para regenerar todo.
     *
     * @return int[]
     */
    public function prepararRecalculoExpensas(int $periodoId): array
    {
        $periodo = PeriodoExpensa::findOrFail($periodoId);

        if ($periodo->estado === 'cerrado') {
            throw new \Exception("No se puede recalcular un período cerrado. Reabra el período primero.");
        }

        // [REMEDIACIÓN-2.1] No destruir expensas con pagos registrados: el
        // delete en cascada borraba ingreso_detalles (la evidencia de la
        // aplicación del pago) mientras el recibo sobrevivía — deuda doble.
        $hayPagos = IngresoDetalle::whereHas('expensa', function ($q) use ($periodoId) {
            $q->where('periodo_id', $periodoId);
        })->exists();

        if ($hayPagos) {
            throw new \Exception("No se puede recalcular: el período tiene pagos registrados. Anule los recibos primero o use el ajuste temporal.");
        }

        DB::transaction(function () use ($periodoId) {
            Expensa::where('periodo_id', $periodoId)->delete();
        });

        return Unidad::activos()->orderBy('id')->pluck('id')->all();
    }

    /**
     * Generar expensa para una unidad con bloqueo pesimista
     *
     * @param int $periodoId
     * @param int $unidadId
     * @return Expensa
     */
    protected function generarExpensaUnidadConBloqueo(int $periodoId, int $unidadId): Expensa
    {
        // Bloqueo pesimista en unidad para evitar condiciones de carrera
        $unidad = Unidad::lockForUpdate()->findOrFail($unidadId);

        return $this->generarExpensaUnidad($periodoId, $unidad);
    }

    /**
     * Generar expensa para una unidad específica
     *
     * @param int $periodoId
     * @param Unidad $unidad
     * @return Expensa
     */
    public function generarExpensaUnidad(int $periodoId, Unidad $unidad): Expensa
    {
        $periodo = $this->periodoMemo($periodoId);

        // [REMEDIACIÓN-2.1] Guard interno de estado: la inmutabilidad del
        // período cerrado se aplica AQUÍ (fuente única), no en cada caller.
        // Antes dos callers wire-reachable regeneraban expensas de períodos
        // cerrados reseteando pendientes y desmarcando la inmutabilidad.
        if ($periodo->estado !== 'abierto') {
            throw new \Exception("El período {$periodo->nombre_periodo} está cerrado: no se pueden generar/regenerar sus expensas. Reabra el período primero.");
        }

        // 1. Calcular montos de emisión (no cambian si el periodo está cerrado)
        $montoExpensa = $this->calcularMontoExpensa($unidad);
        $montoAgua = $unidad->tiene_medidor
            ? $this->calcularMontoAgua($periodoId, $unidad)
            : 0;

        // 2. Obtener deuda histórica (calculado al vuelo, sin columna deuda_anterior)
        //    [RENDIMIENTO] Se calcula UNA sola vez (antes el log la recalculaba 2 veces más)
        $deudaHistorica = $this->calcularDeudaHistorica($unidad->id, $periodoId);

        // 3. Obtener y aplicar saldos a favor disponibles
        $saldoAFavorDisponible = $this->obtenerSaldoAFavorDisponible($unidad->id);
        $saldoAFavorAplicado = 0;

        if ($saldoAFavorDisponible > 0 && $deudaHistorica > 0) {
            // Aplicar saldo a favor a la deuda histórica primero
            $saldoAplicar = min($saldoAFavorDisponible, $deudaHistorica);
            $deudaHistorica -= $saldoAplicar;
            $saldoAFavorAplicado = $saldoAplicar;

            // Consumir saldos a favor
            $this->consumirSaldosAFavor($unidad->id, $saldoAplicar);
        }

        // 4. Redondear montos de emisión primero
        $montoExpensa = $this->redondear($montoExpensa);
        $montoAgua = $this->redondear($montoAgua);

        // 5. Calcular total de emisión CON los montos ya redondeados
        $montoTotal = $montoExpensa + $montoAgua;

        // 6. Crear o actualizar expensa
        // [REMEDIACIÓN-2.1] En UPDATE nunca resetear pendientes a la emisión:
        // se recalculan desde lo efectivamente pagado (ingreso_detalles), tal
        // como lo hace el ajuste temporal. Antes, regenerar un período con
        // pagos parciales borraba el estado de pago (doble cobro).
        $expensa = Expensa::where('periodo_id', $periodoId)
            ->where('unidad_id', $unidad->id)
            ->first();

        if ($expensa) {
            $pagado = \App\Models\IngresoDetalle::where('expensa_id', $expensa->id)
                ->selectRaw('COALESCE(SUM(monto_expensa_aplicado), 0) AS pagado_expensa, COALESCE(SUM(monto_agua_aplicado), 0) AS pagado_agua')
                ->first();

            $expensa->update([
                'monto_expensa' => $montoExpensa,
                'monto_agua' => $montoAgua,
                'monto_total' => $montoTotal,
                'expensa_pendiente' => max(0, $montoExpensa - (float) $pagado->pagado_expensa),
                'agua_pendiente' => max(0, $montoAgua - (float) $pagado->pagado_agua),
                // periodo_cerrado NO se toca en update: es marca de inmutabilidad
            ]);
        } else {
            // Al crear, todo está pendiente (los saldos pendientes son solo del periodo actual)
            $expensa = Expensa::create([
                'periodo_id' => $periodoId,
                'unidad_id' => $unidad->id,
                'monto_expensa' => $montoExpensa,
                'monto_agua' => $montoAgua,
                'monto_total' => $montoTotal,
                'expensa_pendiente' => $montoExpensa,
                'agua_pendiente' => $montoAgua,
                'periodo_cerrado' => false,
            ]);
        }

        // [FIX B — OPCIÓN 3 2026-10-15] Si aún queda saldo a favor disponible
        // (la unidad estaba al día y la deuda histórica no lo consumió), se
        // aplica a la expensa NUEVA como pago automático, registrado como
        // ingreso_detalle del ingreso que generó el saldo (trazabilidad
        // contable completa). Así el mes siguiente "nace pagado" o pagado
        // parcial según cubra el saldo.
        $this->aplicarSaldoAFavorANuevaExpensa($expensa);

        // [RENDIMIENTO] Log liviano por unidad: los cálculos de deuda
        // "antes/después" del log antiguo duplicaban el costo de cada unidad
        Log::debug('Expensa generada', [
            'periodo' => $periodo->nombre_periodo,
            'unidad' => $unidad->nombre_completo,
            'monto_total' => $montoTotal,
            'saldo_a_favor_aplicado' => $saldoAFavorAplicado,
        ]);

        return $expensa;
    }

    /**
     * [FIX B — OPCIÓN 3 2026-10-15] Aplicar el saldo a favor disponible de la
     * unidad a la expensa recién generada (pago automático).
     *
     * Se registra como ingreso_detalle(s) del ingreso que generó cada saldo
     * (misma trazabilidad que un pago normal), se consume el saldo FIFO con
     * sus estados (disponible → parcialmente_consumido → consumido) y se
     * recomputan los pendientes desde los detalles. Es seguro ante
     * regeneración: el pendiente SIEMPRE se recalcula desde ingreso_detalles.
     */
    protected function aplicarSaldoAFavorANuevaExpensa(Expensa $expensa): void
    {
        DB::transaction(function () use ($expensa) {
            $saldoDisponible = $this->obtenerSaldoAFavorDisponible($expensa->unidad_id);
            if ($saldoDisponible <= 0) {
                return;
            }

            $expensa->refresh();

            // Primero cubre expensa, luego agua (convención del sistema)
            $porExpensa = (float) min($saldoDisponible, max(0, (float) $expensa->expensa_pendiente));
            $porAgua = (float) min(round($saldoDisponible - $porExpensa, 2), max(0, (float) $expensa->agua_pendiente));
            $totalAplicar = round($porExpensa + $porAgua, 2);

            if ($totalAplicar <= 0) {
                return;
            }

            // Incluye parcialmente_consumidos: aún tienen monto_saldo aplicable
            $saldos = SaldoAFavor::deUnidad($expensa->unidad_id)
                ->whereIn('estado', ['disponible', 'parcialmente_consumido'])
                ->where('monto_saldo', '>', 0)
                ->orderBy('created_at', 'asc') // FIFO
                ->lockForUpdate()
                ->get();

            $faltaExpensa = $porExpensa;
            $faltaAgua = $porAgua;

            foreach ($saldos as $saldo) {
                if ($faltaExpensa <= 0 && $faltaAgua <= 0) {
                    break;
                }

                $delSaldoExpensa = (float) min($faltaExpensa, $saldo->monto_saldo);
                $delSaldoAgua = (float) min($faltaAgua, round($saldo->monto_saldo - $delSaldoExpensa, 2));
                $aplicado = round($delSaldoExpensa + $delSaldoAgua, 2);

                if ($aplicado <= 0) {
                    continue;
                }

                IngresoDetalle::create([
                    'ingreso_id' => $saldo->ingreso_id,
                    'expensa_id' => $expensa->id,
                    'concepto' => ($delSaldoExpensa > 0 && $delSaldoAgua > 0) ? 'ambos' : ($delSaldoAgua > 0 ? 'agua' : 'expensa'),
                    'monto_aplicado' => $aplicado,
                    'monto_expensa_aplicado' => $delSaldoExpensa,
                    'monto_agua_aplicado' => $delSaldoAgua,
                ]);

                $saldo->aplicarParcialmente($aplicado);

                $faltaExpensa = round($faltaExpensa - $delSaldoExpensa, 2);
                $faltaAgua = round($faltaAgua - $delSaldoAgua, 2);
            }

            // Recomputar pendientes desde los detalles (misma fórmula del update)
            $pagado = IngresoDetalle::where('expensa_id', $expensa->id)
                ->selectRaw('COALESCE(SUM(monto_expensa_aplicado), 0) AS pe, COALESCE(SUM(monto_agua_aplicado), 0) AS pa')
                ->first();

            $expensa->update([
                'expensa_pendiente' => max(0, (float) $expensa->monto_expensa - (float) $pagado->pe),
                'agua_pendiente' => max(0, (float) $expensa->monto_agua - (float) $pagado->pa),
            ]);

            Log::info('Saldo a favor aplicado a expensa nueva', [
                'expensa_id' => $expensa->id,
                'unidad_id' => $expensa->unidad_id,
                'periodo_id' => $expensa->periodo_id,
                'aplicado_expensa' => $porExpensa,
                'aplicado_agua' => $porAgua,
                'pendiente_expensa' => $expensa->fresh()->expensa_pendiente,
                'pendiente_agua' => $expensa->fresh()->agua_pendiente,
            ]);
        });
    }

    /**
     * Calcular deuda histórica al vuelo (sin columna estática)
     *
     * @param int $unidadId
     * @param int $periodoIdActual
     * @return float
     */
    protected function calcularDeudaHistorica(int $unidadId, int $periodoIdActual): float
    {
        $periodoActual = $this->periodoMemo($periodoIdActual);

        // [RENDIMIENTO] Agregado en SQL (1 fila de resultado) en vez de
        // hidratar TODAS las expensas anteriores de la unidad con whereHas
        $deuda = Expensa::where('unidad_id', $unidadId)
            ->join('periodos_expensa as pe', 'pe.id', '=', 'expensas.periodo_id')
            ->where(function ($query) use ($periodoActual) {
                $query->where('pe.año', '<', $periodoActual->año)
                      ->orWhere(function ($q2) use ($periodoActual) {
                          $q2->where('pe.año', '=', $periodoActual->año)
                             ->where('pe.mes', '<', $periodoActual->mes);
                      });
            })
            ->selectRaw('COALESCE(SUM(expensas.expensa_pendiente), 0) + COALESCE(SUM(expensas.agua_pendiente), 0) AS deuda')
            ->value('deuda');

        return max(0, (float) $deuda);
    }

    /**
     * Obtener saldo a favor disponible de una unidad
     *
     * @param int $unidadId
     * @return float
     */
    protected function obtenerSaldoAFavorDisponible(int $unidadId): float
    {
        return SaldoAFavor::deUnidad($unidadId)
            ->disponibles()
            ->sum('monto_saldo');
    }

    /**
     * Consumir saldos a favor de una unidad (FIFO)
     *
     * @param int $unidadId
     * @param float $montoAConsumir
     * @return void
     */
    protected function consumirSaldosAFavor(int $unidadId, float $montoAConsumir): void
    {
        $saldos = SaldoAFavor::deUnidad($unidadId)
            ->disponibles()
            ->orderBy('created_at', 'asc') // FIFO: consumir los más antiguos primero
            ->lockForUpdate()
            ->get();

        $montoRestante = $montoAConsumir;

        foreach ($saldos as $saldo) {
            if ($montoRestante <= 0) {
                break;
            }

            $montoAConsumirSaldo = min($montoRestante, $saldo->monto_saldo);
            $saldo->aplicarParcialmente($montoAConsumirSaldo);
            $montoRestante -= $montoAConsumirSaldo;

            Log::info('Saldo a favor consumido', [
                'unidad_id' => $unidadId,
                'saldo_id' => $saldo->id,
                'monto_consumido' => $montoAConsumirSaldo,
                'saldo_restante' => $saldo->monto_saldo,
            ]);
        }
    }

    /**
     * Calcular el monto de expensa de departamento/oficina
     * Fórmula: m² × factor de categoría
     *
     * @param Unidad $unidad
     * @return float
     */
    protected function calcularMontoExpensa(Unidad $unidad): float
    {
        $metrosCuadrados = $unidad->metros_cuadrados;
        $factor = $unidad->factor_prorrateo;

        return $metrosCuadrados * $factor;
    }

    /**
     * Calcular el monto de agua para una unidad
     * Fórmula: consumo_m3 × factor_agua (según categoría de la unidad)
     *
     * [RENDIMIENTO] Usa el modelo de unidad recibido y memoiza el período y
     * las lecturas (1 query de lecturas por LOTE en vez de 1 por unidad).
     *
     * @param int $periodoId
     * @param Unidad $unidad
     * @return float
     */
    protected function calcularMontoAgua(int $periodoId, Unidad $unidad): float
    {
        $periodo = $this->periodoMemo($periodoId);

        if (is_null($periodo->factor_domiciliario) || is_null($periodo->factor_comercial)) {
            throw new \Exception("El período {$periodo->nombre_periodo} no tiene los factores de agua calculados");
        }

        $lectura = $this->lecturaMemo($periodoId, $unidad->id);

        if (!$lectura) {
            return 0;
        }

        $consumoM3 = $lectura->consumo_m3;
        $factorAgua = $unidad->categoria_unidad === \App\Enums\CategoriaUnidad::DOMICILIARIA
            ? $periodo->factor_domiciliario
            : $periodo->factor_comercial;

        return $consumoM3 * $factorAgua;
    }

    /**
     * Calcular el factor de agua del período
     * Fórmula: Suma(importes facturas) / Suma(consumos facturas)
     *
     * @param int $periodoId
     * @return float
     */
    public function calcularFactorAgua(int $periodoId): float
    {
        $facturas = FacturaAguaPeriodo::where('periodo_id', $periodoId)->get();

        if ($facturas->isEmpty()) {
            throw new \Exception("No hay facturas de agua registradas para este período");
        }

        $totalImporte = $facturas->sum('importe');
        $totalConsumo = $facturas->sum('consumo_m3');

        $factorAgua = $totalConsumo > 0
            ? ($totalImporte / $totalConsumo)
            : 0.0;

        // Guardar el factor en el período
        $periodo = PeriodoExpensa::find($periodoId);
        $periodo->factor_domiciliario = $factorAgua;
        $periodo->factor_comercial = $factorAgua; // Mismo factor para ambos
        $periodo->factores_calculados_at = now();
        $periodo->factores_calculados_por = auth()->id();
        $periodo->save();

        return $factorAgua;
    }

    /**
     * Redondear monto según reglas del negocio
     * < 0.50 → redondear hacia ABAJO
     * >= 0.50 → redondear hacia ARRIBA
     *
     * @param float $monto
     * @return float
     */
    public function redondear(float $monto): float
    {
        $decimal = $monto - floor($monto);

        if ($decimal < 0.50) {
            return floor($monto);
        } else {
            return ceil($monto);
        }
    }

    /**
     * [FASE 3 — SET-BASED] Generar/regenerar el período COMPLETO en pocas
     * queries SQL (vs. el flujo por lotes de ~8 queries/unidad).
     *
     * 1) INSERT ... SELECT: expensa base de cada unidad activa SIN expensa en
     *    el período (m² × factor_prorrateo; agua = consumo × factor según
     *    categoría). Todo nace pendiente.
     * 2) UPDATE ... JOIN: expensas YA existentes (regeneración) — montos de
     *    emisión recalculados solo de unidades activas; los pendientes se
     *    recomputan desde los pagos reales (ingreso_detalles), igual que el
     *    flujo unitario.
     * 3) Flujo unitario completo SOLO para unidades con saldo a favor
     *    disponible (minoría): consumo de saldos contra deuda histórica +
     *    pago automático de la nueva expensa vía ingreso_detalles.
     *
     * El redondeo SQL FLOOR(x + 0.5) replica exactamente ExpensaService::redondear()
     * (floor si decimal < 0.5, ceil si >= 0.5, para montos no negativos).
     *
     * @return array{exitosas: int, errores: array, detalles: array}
     */
    public function generarExpensasSetBased(int $periodoId): array
    {
        $periodo = $this->periodoMemo($periodoId);

        // Validaciones idénticas a prepararCalculoExpensas
        if ($periodo->estado !== 'abierto') {
            throw new \Exception("El período debe estar abierto para calcular expensas");
        }

        if (is_null($periodo->factor_domiciliario) || is_null($periodo->factor_comercial)) {
            throw new \Exception("El período {$periodo->nombre_periodo} no tiene los factores de agua calculados. Debe calcular los factores antes de generar las expensas.");
        }

        $now = now();
        $errores = [];

        // Expresiones de montos (compartidas INSERT/UPDATE).
        // El factor de prorrateo replica Unidad::getFactorProrrateoAttribute():
        // factor vigente por categoría (factor_prorrateo activo más reciente,
        // vigencia_desde <= NOW) con fallback 2.1/3.5 por compatibilidad.
        // Los factores del período van interpolados (floats del cast decimal).
        $fd = (float) $periodo->factor_domiciliario;
        $fc = (float) $periodo->factor_comercial;
        $sqlFactor = "COALESCE(
            (SELECT f.factor FROM factor_prorrateo f
             WHERE f.categoria = u.categoria_unidad AND f.activo = 1
               AND f.vigencia_desde <= NOW()
             ORDER BY f.vigencia_desde DESC LIMIT 1),
            CASE WHEN u.categoria_unidad = 'domiciliaria' THEN 2.1 ELSE 3.5 END
        )";
        $sqlMontoExpensa = "FLOOR(u.metros_cuadrados * {$sqlFactor} + 0.5)";
        $sqlMontoAgua = "CASE WHEN u.tiene_medidor = 1 AND lm.consumo_m3 IS NOT NULL
            THEN FLOOR(lm.consumo_m3 * (CASE WHEN u.categoria_unidad = 'domiciliaria' THEN {$fd} ELSE {$fc} END) + 0.5)
            ELSE 0 END";

        $resultado = DB::transaction(function () use ($periodoId, $periodo, $now, $sqlMontoExpensa, $sqlMontoAgua, &$errores) {
            // 1) INSERT de unidades activas sin expensa en el período
            $insertados = DB::affectingStatement(
                "INSERT INTO expensas
                    (periodo_id, unidad_id, monto_expensa, monto_agua, monto_total,
                     expensa_pendiente, agua_pendiente, periodo_cerrado, created_at, updated_at)
                SELECT
                    ?, u.id,
                    {$sqlMontoExpensa},
                    {$sqlMontoAgua},
                    {$sqlMontoExpensa} + {$sqlMontoAgua},
                    {$sqlMontoExpensa},
                    {$sqlMontoAgua},
                    0, ?, ?
                FROM unidades u
                LEFT JOIN lecturas_medidor lm
                    ON lm.unidad_id = u.id AND lm.periodo_id = ?
                WHERE u.activo = 1
                  AND NOT EXISTS (
                      SELECT 1 FROM expensas e
                      WHERE e.periodo_id = ? AND e.unidad_id = u.id
                  )",
                [$periodoId, $now, $now, $periodoId, $periodoId]
            );

            // 2) UPDATE de expensas ya existentes (regeneración): montos de
            //    emisión solo de unidades ACTIVAS (las de inactivas quedan intactas)
            $actualizados = DB::affectingStatement(
                "UPDATE expensas e
                INNER JOIN unidades u ON u.id = e.unidad_id AND u.activo = 1
                LEFT JOIN lecturas_medidor lm
                    ON lm.unidad_id = e.unidad_id AND lm.periodo_id = ?
                SET e.monto_expensa = {$sqlMontoExpensa},
                    e.monto_agua = {$sqlMontoAgua},
                    e.monto_total = {$sqlMontoExpensa} + {$sqlMontoAgua},
                    e.updated_at = ?
                WHERE e.periodo_id = ?",
                [$periodoId, $now, $periodoId]
            );

            // 2b) Pendientes recomputados desde los pagos reales (igual que el
            //     flujo unitario: max(0, emisión - aplicado))
            DB::statement(
                "UPDATE expensas e
                LEFT JOIN (
                    SELECT d.expensa_id,
                           COALESCE(SUM(d.monto_expensa_aplicado), 0) AS pe,
                           COALESCE(SUM(d.monto_agua_aplicado), 0) AS pa
                    FROM ingreso_detalles d
                    GROUP BY d.expensa_id
                ) pg ON pg.expensa_id = e.id
                SET e.expensa_pendiente = GREATEST(0, e.monto_expensa - COALESCE(pg.pe, 0)),
                    e.agua_pendiente = GREATEST(0, e.monto_agua - COALESCE(pg.pa, 0)),
                    e.updated_at = ?
                WHERE e.periodo_id = ?",
                [$now, $periodoId]
            );

            // 3) Flujo unitario SOLO para unidades activas con saldo a favor
            //    disponible (consumo de saldos + pago automático de la expensa)
            $unidadesConSaldo = SaldoAFavor::query()
                ->join('unidades', 'unidades.id', '=', 'saldos_a_favor.unidad_id')
                ->whereIn('saldos_a_favor.estado', ['disponible', 'parcialmente_consumido'])
                ->where('saldos_a_favor.monto_saldo', '>', 0)
                ->where('unidades.activo', 1)
                ->distinct()
                ->pluck('saldos_a_favor.unidad_id');

            foreach ($unidadesConSaldo as $unidadId) {
                try {
                    $unidad = Unidad::find($unidadId);
                    if ($unidad) {
                        $this->generarExpensaUnidad($periodoId, $unidad);
                    }
                } catch (\Exception $e) {
                    $errores[] = [
                        'unidad' => ($unidad?->nombre_completo) ?? "Unidad #{$unidadId}",
                        'error' => $e->getMessage(),
                    ];
                }
            }

            return ['insertados' => $insertados, 'actualizados' => $actualizados];
        });

        // [CONTEO REAL] El UPDATE puede reportar 0 filas afectadas si los
        // montos ya eran idénticos; el número honesto de "exitosas" es
        // unidades activas CON expensa en el período tras el proceso.
        $exitosas = Expensa::where('periodo_id', $periodoId)
            ->whereIn('unidad_id', Unidad::activos()->select('id'))
            ->count();

        $this->invalidarCacheReportes();

        Log::info('Expensas generadas (set-based)', [
            'periodo_id' => $periodoId,
            'usuario' => auth()->user()?->id,
            'exitosas' => $exitosas,
            'insertadas' => $resultado['insertados'],
            'actualizadas' => $resultado['actualizados'],
            'errores' => count($errores),
        ]);

        return [
            'exitosas' => $exitosas,
            'errores' => $errores,
            'detalles' => [],
        ];
    }

    /**
     * Cerrar un período (hace inmutables los montos de emisión)
     *
     * @param int $periodoId
     * @return void
     */
    public function cerrarPeriodo(int $periodoId, ?string $motivo = null): void
    {
        DB::transaction(function () use ($periodoId, $motivo) {
            $periodo = PeriodoExpensa::findOrFail($periodoId);

            if ($periodo->estado === 'cerrado') {
                throw new \Exception("El período ya está cerrado");
            }

            // Marcar expensas como inmutables
            Expensa::where('periodo_id', $periodoId)
                ->update(['periodo_cerrado' => true]);

            // Cerrar período
            $periodo->update([
                'estado' => 'cerrado',
                'fecha_cierre' => now(),
                'cerrado_por' => auth()->id(),
            ]);

            // Auditoría: el motivo del cierre (opcional) vive en activity_logs,
            // NO en una columna del período (decisión 2026-10-15: sin esquema nuevo).
            try {
                ActivityLog::create([
                    'user_id' => auth()->id(),
                    'action' => 'cierre_periodo',
                    'model_type' => PeriodoExpensa::class,
                    'model_id' => $periodo->id,
                    'description' => 'Cierre del período ' . $periodo->nombre_periodo . ($motivo ? ': ' . $motivo : ''),
                    'properties' => ['motivo' => $motivo, 'fecha_cierre' => now()->toDateTimeString()],
                ]);
            } catch (\Exception $e) {
                // El log de auditoría no debe romper el cierre
            }

            Log::info('Período cerrado', [
                'periodo' => $periodo->nombre_periodo,
                'cerrado_por' => auth()->id(),
                'motivo' => $motivo,
            ]);
        });

        $this->invalidarCacheReportes();
    }

    /**
     * Reabrir un período (permite modificar montos de emisión)
     *
     * @param int $periodoId
     * @param string|null $motivo
     * @return void
     */
    public function reabrirPeriodo(int $periodoId, ?string $motivo = null): void
    {
        DB::transaction(function () use ($periodoId, $motivo) {
            $periodo = PeriodoExpensa::findOrFail($periodoId);

            if ($periodo->estado === 'abierto') {
                throw new \Exception("El período ya está abierto");
            }

            // Desmarcar expensas como inmutables
            Expensa::where('periodo_id', $periodoId)
                ->update(['periodo_cerrado' => false]);

            // Reabrir período
            $periodo->update([
                'estado' => 'abierto',
                'fecha_cierre' => null,
                'motivo_reapertura' => $motivo,
                'cerrado_por' => null,
            ]);

            Log::info('Período reabierto', [
                'periodo' => $periodo->nombre_periodo,
                'motivo' => $motivo,
            ]);
        });

        $this->invalidarCacheReportes();
    }

    /**
     * Invalida el cache de reportes (cálculos afectan Generado/Deuda)
     */
    private function invalidarCacheReportes(): void
    {
        app(ReporteService::class)->invalidarCacheReportes();
    }

    /**
     * Recalcular todas las expensas de un período
     *
     * @param int $periodoId
     * @return array
     */
    public function recalcularExpensas(int $periodoId): array
    {
        $periodo = PeriodoExpensa::findOrFail($periodoId);

        if ($periodo->estado === 'cerrado') {
            throw new \Exception("No se puede recalcular un período cerrado. Reabra el período primero.");
        }

        // [REMEDIACIÓN-2.1] No destruir expensas con pagos registrados: el
        // delete en cascada borraba ingreso_detalles (la evidencia de la
        // aplicación del pago) mientras el recibo sobrevivía — deuda doble.
        $hayPagos = \App\Models\IngresoDetalle::whereHas('expensa', function ($q) use ($periodoId) {
            $q->where('periodo_id', $periodoId);
        })->exists();

        if ($hayPagos) {
            throw new \Exception("No se puede recalcular: el período tiene pagos registrados. Anule los recibos primero o use el ajuste temporal.");
        }

        // Eliminar expensas existentes del período y regenerar de forma atómica
        return DB::transaction(function () use ($periodoId) {
            Expensa::where('periodo_id', $periodoId)->delete();

            return $this->generarExpensas($periodoId);
        });
    }

    /**
     * Obtener resumen de deuda de una unidad
     *
     * @param int $unidadId
     * @return array
     */
    public function obtenerResumenDeudaUnidad(int $unidadId): array
    {
        $unidad = Unidad::findOrFail($unidadId);

        // Obtener todas las expensas
        $expensas = Expensa::where('unidad_id', $unidadId)
            ->with('periodo')
            ->orderBy('periodo_id', 'desc')
            ->get();

        // Calcular totales
        $totalExpensaPendiente = $expensas->sum('expensa_pendiente');
        $totalAguaPendiente = $expensas->sum('agua_pendiente');
        $totalDeuda = $totalExpensaPendiente + $totalAguaPendiente;

        // Obtener saldo a favor
        $saldoAFavor = $this->obtenerSaldoAFavorDisponible($unidadId);

        // Agrupar por estado
        $pendientes = $expensas->filter(fn($e) => $e->expensa_pendiente > 0 || $e->agua_pendiente > 0);
        $pagadas = $expensas->filter(fn($e) => $e->expensa_pendiente == 0 && $e->agua_pendiente == 0);

        return [
            'unidad' => $unidad->nombre_completo,
            'deuda_total' => $totalDeuda,
            'deuda_expensa' => $totalExpensaPendiente,
            'deuda_agua' => $totalAguaPendiente,
            'saldo_a_favor' => $saldoAFavor,
            'neta_pagar' => max(0, $totalDeuda - $saldoAFavor),
            'expensas_pendientes' => $pendientes->count(),
            'expensas_pagadas' => $pagadas->count(),
            'expensas' => $expensas,
        ];
    }

    /**
     * Obtener deuda total de una unidad (al vuelo)
     *
     * @param int $unidadId
     * @param int|null $periodoId (si se especifica, solo calcula deuda hasta ese período)
     * @return array{deuda_total: float, deuda_expensa: float, deuda_agua: float, detalles: array}
     */
    public function obtenerDeudaUnidad(int $unidadId, ?int $periodoId = null): array
    {
        $query = Expensa::where('unidad_id', $unidadId);

        if ($periodoId) {
            $query->where('periodo_id', '<=', $periodoId);
        }

        $expensas = $query->get();

        $deudaExpensa = $expensas->sum('expensa_pendiente');
        $deudaAgua = $expensas->sum('agua_pendiente');
        $deudaTotal = $deudaExpensa + $deudaAgua;

        // Obtener detalle por período
        $detalles = $expensas->map(function ($expensa) {
            return [
                'periodo' => $expensa->periodo->nombre_periodo,
                'expensa_pendiente' => $expensa->expensa_pendiente,
                'agua_pendiente' => $expensa->agua_pendiente,
                'total_pendiente' => $expensa->total_pendiente,
                'periodo_cerrado' => $expensa->periodo_cerrado,
            ];
        });

        return [
            'deuda_total' => $deudaTotal,
            'deuda_expensa' => $deudaExpensa,
            'deuda_agua' => $deudaAgua,
            'detalles' => $detalles,
        ];
    }

    /**
     * Validar que el período esté completo para calcular expensas
     *
     * @param int $periodoId
     * @return array{valido: bool, errores: array, advertencias: array}
     */
    public function validarPeriodoCompleto(int $periodoId): array
    {
        $errores = [];
        $advertencias = [];

        // Verificar que hay facturas de agua
        $facturas = FacturaAguaPeriodo::where('periodo_id', $periodoId)->count();
        if ($facturas === 0) {
            $errores[] = "No hay facturas de agua registradas";
        }

        // Verificar que hay unidades activas
        $unidades = Unidad::activos()->count();
        if ($unidades === 0) {
            $errores[] = "No hay unidades activas";
        }

        // Advertir si faltan lecturas (NO es bloqueante)
        $unidadesConMedidor = Unidad::activos()->conMedidor()->count();
        $lecturas = LecturaMedidor::where('periodo_id', $periodoId)->count();

        if ($unidadesConMedidor > 0 && $lecturas < $unidadesConMedidor) {
            $faltantes = $unidadesConMedidor - $lecturas;
            $advertencias[] = "Faltan lecturas de medidor ({$lecturas} de {$unidadesConMedidor}). Las unidades sin lectura tendrán consumo de agua en 0. Podrás recalcular luego.";
        }

        return [
            'valido' => empty($errores),
            'errores' => $errores,
            'advertencias' => $advertencias
        ];
    }
}
