<?php

namespace App\Livewire\Expensas;

use App\Models\Expensa;
use App\Models\PeriodoExpensa;
use App\Models\Unidad;
use App\Services\ExpensaService;
use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Log;

class ExpensaList extends Component
{

    use AuthorizesRequests;
    use WithPagination;

    // Filtros
    public $periodoId = null;
    public $search = '';
    public $filtroEstado = '';
    public $filtroTipo = '';

    // Tab activo: 'unidades' o 'propietarios'
    public $tabActivo = 'unidades';

    // Para generar expensa individual
    public $unidadIdGenerando = null;
    public $propietarioIdRegenerando = null;
    public $generando = false;

    // === [PROGRESO] Generación/recálculo por lotes con barra en vivo ===
    // (mismo mecanismo que Periodos\CalcularExpensas: lotes de 25 unidades
    // por tick de wire:poll, con modal de progreso real en la lista)
    public array $loteIdsPendientes = [];
    public int $progresoTotal = 0;
    public int $progresoProcesadas = 0;
    public int $progresoExitosas = 0;
    public array $erroresAcumulados = [];
    public string $operacionLote = 'calculo'; // 'calculo' | 'recalculo'

    const TAMANO_LOTE = 25;

    protected ExpensaService $expensaService;

    protected $queryString = ['periodoId', 'search', 'filtroEstado', 'filtroTipo', 'tabActivo'];

    public function boot(ExpensaService $expensaService)
    {
        $this->expensaService = $expensaService;
    }

    public function mount()
    {
        // Solo asignar período por defecto si NO viene en la URL (queryString).
        // Livewire inicializa $this->periodoId desde la URL antes de mount(),
        // así que si ya tiene valor, lo respetamos para permitir recargas y links compartibles.
        if (!$this->periodoId) {
            $periodoAbierto = PeriodoExpensa::abiertos()
                ->orderBy('año', 'desc')
                ->orderBy('mes', 'desc')
                ->first();

            if ($periodoAbierto) {
                $this->periodoId = $periodoAbierto->id;
            }
        }
    }

    /**
     * Cambiar el tab activo
     */
    public function setTab($tab)
    {
        $this->tabActivo = $tab;
        $this->resetPage(); // Resetear paginación al cambiar tab
    }

    /**
     * Obtener el período actual seleccionado
     */
    #[Computed]
    public function periodo()
    {
        if (!$this->periodoId) {
            return null;
        }

        return PeriodoExpensa::find($this->periodoId);
    }

    /**
     * Obtener todos los períodos para el selector
     */
    #[Computed]
    public function periodos()
    {
        return PeriodoExpensa::orderBy('año', 'desc')
            ->orderBy('mes', 'desc')
            ->get();
    }

    /**
     * Obtener lista de unidades con sus expensas
     */
    #[Computed]
    public function unidadesConExpensas()
    {
        $query = Unidad::activos()
            ->with([
                'propietarioActual',
                'inquilinoActual',
                'expensas' => function ($query) {
                    if ($this->periodoId) {
                        $query->where('periodo_id', $this->periodoId);
                    }
                }
            ]);

        // Filtro de búsqueda
        if ($this->search) {
            // Limpiar y dividir en palabras (maneja espacios múltiples)
            $termino = trim($this->search);
            if (!empty($termino)) {
                $palabras = preg_split('/\s+/', $termino, -1, PREG_SPLIT_NO_EMPTY);
                $palabras = array_filter($palabras, fn($p) => !empty(trim($p)));

                // Closure reutilizable: busca en código, propietario o inquilino
                $aplicarFiltroNombre = function ($q, $termino) {
                    $q->where('unidades.codigo', 'like', "%{$termino}%")
                      ->orWhereHas('propietarioActual', function ($propQ) use ($termino) {
                          $propQ->where('nombre', 'like', "%{$termino}%")
                                ->orWhere('apellido', 'like', "%{$termino}%");
                      })
                      ->orWhereHas('inquilinoActual', function ($inqQ) use ($termino) {
                          $inqQ->where('nombre', 'like', "%{$termino}%")
                               ->orWhere('apellido', 'like', "%{$termino}%");
                      });
                };

                if (count($palabras) === 1) {
                    // Si es una sola palabra, búsqueda simple
                    $termino = $palabras[0];
                    $query->where(fn ($q) => $aplicarFiltroNombre($q, $termino));
                } else {
                    // Si son múltiples palabras, buscar combinaciones
                    $query->where(function ($q) use ($palabras, $aplicarFiltroNombre) {
                        foreach ($palabras as $index => $palabra) {
                            $method = $index === 0 ? 'where' : 'orWhere';
                            $q->$method(fn ($subQ) => $aplicarFiltroNombre($subQ, $palabra));
                        }
                    });
                }
            }
        }

        // Filtro por tipo de unidad
        if ($this->filtroTipo) {
            $query->where('unidades.tipo_unidad', $this->filtroTipo);
        }

        // Ordenar por tipo de unidad (departamento, oficina, local, parqueo, baulera)
        // y luego orden natural por código (ej: DEP-1, DEP-2, ..., DEP-10, DEP-11)
        $query->orderByRaw(Unidad::ordenPorTipoUnidadRaw('unidades.tipo_unidad'))
              ->orderByRaw(Unidad::ordenPorCodigoRaw('unidades.codigo', 'ASC'));

        // Paginar
        return $query->paginate(20);
    }

    /**
     * Obtener estadísticas del período
     *
     * [RENDIMIENTO] Cacheadas 120s: este computed corre en CADA render
     * (filtros, acciones, polls) e incluye la carga de TODAS las expensas
     * del período + agregados de saldos. Se invalida explícitamente en
     * generar/recalcular/cerrar/reabrir; para pagos desde otros componentes
     * el staleness máximo es 2 minutos.
     */
    #[Computed]
    public function estadisticas()
    {
        if (!$this->periodoId) {
            return [
                'total_unidades' => 0,
                'expensas_calculadas' => 0,
                'con_deuda' => 0,
                'pagadas' => 0,
                'monto_total_emision' => 0,
                'monto_deuda_total' => 0,
                'monto_pagado' => 0,
                'saldo_a_favor' => 0,
            ];
        }

        return \Illuminate\Support\Facades\Cache::remember(
            "expensas.stats.{$this->periodoId}",
            now()->addSeconds(120),
            function () {
                return $this->calcularEstadisticas();
            }
        );
    }

    protected function calcularEstadisticas(): array
    {
        // Contar unidades activas
        $totalUnidades = Unidad::activos()->count();

        // Obtener estadísticas desde expensas
        $expensas = Expensa::where('periodo_id', $this->periodoId)->get();

        $expensasCalculadas = $expensas->count();
        $montoTotalEmision = $expensas->sum('monto_total');

        // Contar expensas con deuda (expensa_pendiente > 0 o agua_pendiente > 0)
        $conDeuda = $expensas->filter(fn($e) => $e->tieneDeuda())->count();

        // Contar expensas pagadas (ambos saldos en 0)
        $pagadas = $expensas->filter(fn($e) => $e->estaPagada())->count();

        // Monto total de deuda
        $montoDeudaTotal = $expensas->sum('expensa_pendiente') + $expensas->sum('agua_pendiente');

        // Monto pagado
        $montoPagado = $montoTotalEmision - $montoDeudaTotal;

        // Total saldos a favor del período
        $saldoAFavor = \App\Models\SaldoAFavor::whereHas('ingreso', function ($q) {
            $q->where('tipo_ingreso', 'expensa');
        })->where('estado', 'disponible')->sum('monto_saldo');

        return [
            'total_unidades' => $totalUnidades,
            'expensas_calculadas' => $expensasCalculadas,
            'con_deuda' => $conDeuda,
            'pagadas' => $pagadas,
            'monto_total_emision' => $montoTotalEmision,
            'monto_deuda_total' => $montoDeudaTotal,
            'monto_pagado' => $montoPagado,
            'saldo_a_favor' => $saldoAFavor,
        ];
    }

    /**
     * [RENDIMIENTO] Invalidar el cache de estadísticas del período activo
     */
    public function invalidarCacheEstadisticas(): void
    {
        if ($this->periodoId) {
            \Illuminate\Support\Facades\Cache::forget("expensas.stats.{$this->periodoId}");
        }
    }

    /**
     * Generar todas las expensas del período (por lotes, con progreso en vivo)
     */
    public function generarTodasExpensas()
    {
        $this->authorize('create', \App\Models\Expensa::class);
        try {
            if (!$this->periodoId) {
                throw new \Exception('Debe seleccionar un período primero');
            }

            // Preparar: valida período abierto + factores, lista unidades
            $this->loteIdsPendientes = $this->expensaService->prepararCalculoExpensas($this->periodoId);

            // [UX] NO procesar el primer lote aquí: al devolver el render YA,
            // el modal de progreso aparece al instante y el wire:poll empieza
            // a procesar los lotes (~500ms después)
            $this->iniciarProgresoLote('calculo');
        } catch (\Exception $e) {
            $this->generando = false;
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Generar expensa para una unidad específica
     */
    public function generarExpensaIndividual($unidadId)
    {
        $this->authorize('create', \App\Models\Expensa::class);
        try {
            if (!$this->periodoId) {
                throw new \Exception('Debe seleccionar un período primero');
            }

            $this->unidadIdGenerando = $unidadId;
            $this->generando = true;

            $unidad = Unidad::findOrFail($unidadId);
            $expensa = $this->expensaService->generarExpensaUnidad(
                $this->periodoId,
                $unidad
            );

            $this->invalidarCacheEstadisticas();

            $this->dispatch('alerta', [
                'tipo' => 'success',
                'titulo' => 'Expensa generada',
                'mensaje' => "Expensa de {$unidad->nombre_completo}: {$this->formatoMoneda($expensa->monto_total)} Bs",
            ]);

        } catch (\Exception $e) {
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => $e->getMessage(),
            ]);
        } finally {
            $this->unidadIdGenerando = null;
            $this->generando = false;
        }
    }

    /**
     * Recalcular todas las expensas del período (por lotes, con progreso)
     */
    public function recalcularExpensas()
    {
        $this->authorize('recalcular', \App\Models\Expensa::class);
        try {
            if (!$this->periodoId) {
                throw new \Exception('Debe seleccionar un período primero');
            }

            // Preparar: valida estado + pagos registrados, borra expensas del período
            $this->loteIdsPendientes = $this->expensaService->prepararRecalculoExpensas($this->periodoId);

            // [UX] Modal instantáneo; el wire:poll procesa los lotes
            $this->iniciarProgresoLote('recalculo');
        } catch (\Exception $e) {
            $this->generando = false;
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => $e->getMessage(),
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | [PROGRESO] Cálculo por lotes (compartido por generar y recalcular)
    |--------------------------------------------------------------------------
    */

    protected function iniciarProgresoLote(string $operacion): void
    {
        $this->operacionLote = $operacion;
        $this->progresoTotal = count($this->loteIdsPendientes);
        $this->progresoProcesadas = 0;
        $this->progresoExitosas = 0;
        $this->erroresAcumulados = [];
        $this->generando = true;
    }

    /**
     * Procesar el siguiente lote (invocado por wire:poll mientras generando)
     */
    public function procesarSiguienteLote(): void
    {
        if (!$this->generando || empty($this->loteIdsPendientes)) {
            return;
        }

        $lote = array_splice($this->loteIdsPendientes, 0, self::TAMANO_LOTE);

        try {
            $resultado = $this->expensaService->generarExpensasLote($this->periodoId, $lote);
            $this->progresoExitosas += $resultado['exitosas'];
            $this->erroresAcumulados = array_merge($this->erroresAcumulados, $resultado['errores']);
        } catch (\Exception $e) {
            Log::warning('Lote de expensas falló (lista)', [
                'periodo_id' => $this->periodoId,
                'unidades' => $lote,
                'error' => $e->getMessage(),
            ]);
            $this->erroresAcumulados[] = [
                'unidad' => 'Lote (' . count($lote) . ' unidades)',
                'error' => $e->getMessage(),
            ];
        }

        $this->progresoProcesadas += count($lote);

        if (empty($this->loteIdsPendientes)) {
            $this->finalizarGeneracionLote();
        }
    }

    protected function finalizarGeneracionLote(): void
    {
        $this->generando = false;

        app(\App\Services\ReporteService::class)->invalidarCacheReportes();
        $this->invalidarCacheEstadisticas();

        $esRecalculo = $this->operacionLote === 'recalculo';

        Log::info($esRecalculo ? 'Expensas recalculadas (lista)' : 'Expensas generadas (lista)', [
            'periodo_id' => $this->periodoId,
            'usuario' => auth()->user()?->id,
            'exitosas' => $this->progresoExitosas,
            'errores' => count($this->erroresAcumulados),
        ]);

        foreach ($this->erroresAcumulados as $error) {
            \Log::warning("Error generando expensa: {$error['unidad']} - {$error['error']}");
        }

        $mensaje = ($esRecalculo ? 'Se recalcularon ' : 'Se generaron ')
            . $this->progresoExitosas . ' expensas';

        if (count($this->erroresAcumulados) > 0) {
            $mensaje .= ' con ' . count($this->erroresAcumulados) . ' errores';
        }

        $this->dispatch('alerta', [
            'tipo' => count($this->erroresAcumulados) > 0 ? 'warning' : 'success',
            'titulo' => $esRecalculo ? 'Expensas recalculadas' : 'Expensas generadas',
            'mensaje' => $mensaje,
        ]);
    }

    /**
     * Cerrar período (motivo opcional viene del diálogo Swal)
     */
    public function cerrarPeriodo(?string $motivo = null)
    {
        $this->authorize('cerrar', \App\Models\PeriodoExpensa::class);
        try {
            if (!$this->periodoId) {
                throw new \Exception('Debe seleccionar un período primero');
            }

            $this->expensaService->cerrarPeriodo($this->periodoId, $motivo ?: null);
            $this->invalidarCacheEstadisticas();

            $this->dispatch('alerta', [
                'tipo' => 'success',
                'titulo' => 'Período cerrado',
                'mensaje' => 'El período ha sido cerrado correctamente',
            ]);

        } catch (\Exception $e) {
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Reabrir período (motivo opcional viene del diálogo Swal)
     */
    public function reabrirPeriodo(?string $motivo = null)
    {
        $this->authorize('reabrir', \App\Models\PeriodoExpensa::class);
        try {
            if (!$this->periodoId) {
                throw new \Exception('Debe seleccionar un período primero');
            }

            $this->expensaService->reabrirPeriodo($this->periodoId, $motivo ?: null);
            $this->invalidarCacheEstadisticas();

            $this->dispatch('alerta', [
                'tipo' => 'success',
                'titulo' => 'Período reabierto',
                'mensaje' => 'El período ha sido reabierto correctamente',
            ]);

        } catch (\Exception $e) {
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ir al formulario de pago de una unidad
     */
    public function pagarUnidad($unidadId)
    {
        return $this->redirect(route('expensas.pago', $unidadId));
    }

    /**
     * Ver detalle de expensa de una unidad
     */
    public function verDetalleUnidad($unidadId)
    {
        return $this->redirect(route('expensas.unidad.detalle', [
            'unidad' => $unidadId,
            'periodoId' => $this->periodoId,
        ]));
    }

    /**
     * Obtener color según estado de deuda
     */
    public function getDeudaColor($expensa)
    {
        if ($expensa->estaPagada()) {
            return 'bg-green-100 text-green-800';
        } elseif ($expensa->tieneDeuda()) {
            return 'bg-red-100 text-red-800';
        } else {
            return 'bg-yellow-100 text-yellow-800';
        }
    }

    /**
     * Obtener texto del estado de deuda
     */
    public function getDeudaTexto($expensa)
    {
        if ($expensa->estaPagada()) {
            return 'Pagado';
        } elseif ($expensa->tieneDeuda()) {
            return 'Con deuda';
        } else {
            return 'Parcial';
        }
    }

    /**
     * Obtener propietarios con sus unidades y expensas consolidadas
     */
    #[Computed]
    public function propietariosConExpensas()
    {
        if (!$this->periodoId) {
            return collect();
        }

        $responsables = collect();

        // Cargar TODAS las expensas del período UNA vez (evita 1 query por responsable)
        $expensasPorUnidad = Expensa::where('periodo_id', $this->periodoId)
            ->get()
            ->keyBy('unidad_id');

        // 1. Obtener PROPIETARIOS con unidades activas (solo unidades SIN inquilino actual)
        $propietarios = \App\Models\Propietario::whereHas('unidadesActuales', function ($q) {
            $q->where('activo', true);
        })
        ->with(['unidadesActuales' => function ($q) {
            $q->where('activo', true)->with('inquilinoActual');
        }])
        ->get()
        ->map(function ($propietario) use ($expensasPorUnidad) {
            // Solo unidades que NO tienen inquilino actual
            $unidades = $propietario->unidadesActuales
                ->filter(fn($u) => $u->activo && !$u->tieneInquilinoActual());

            if ($unidades->isEmpty()) {
                return null;
            }

            // Expensas ya cargadas en lote (sin query por propietario)
            $expensas = $expensasPorUnidad->only($unidades->pluck('id')->all());

            // Calcular totales
            $totalUnidades = $unidades->count();
            $totalExpensas = 0;
            $totalAgua = 0;
            $totalPagado = 0;
            $totalPendiente = 0;
            $unidadesConDeuda = 0;
            $unidadesPagadas = 0;

            foreach ($unidades as $unidad) {
                $expensa = $expensas->get($unidad->id);
                if ($expensa) {
                    $totalExpensas += $expensa->monto_expensa;
                    $totalAgua += $expensa->monto_agua;
                    $totalPagado += $expensa->total_pagado;
                    $totalPendiente += $expensa->total_pendiente;

                    if ($expensa->tieneDeuda()) {
                        $unidadesConDeuda++;
                    }
                    if ($expensa->estaPagada()) {
                        $unidadesPagadas++;
                    }
                }
            }

            return (object) [
                'id' => $propietario->id,
                'tipo' => 'propietario',
                'nombre' => $propietario->nombre,
                'apellido' => $propietario->apellido,
                'nombre_completo' => $propietario->nombre_completo,
                'ci' => $propietario->ci,
                'telefono' => $propietario->telefono,
                'email' => $propietario->email,
                'unidades' => $unidades,
                'expensas' => $expensas,
                'total_unidades' => $totalUnidades,
                'total_expensas' => $totalExpensas,
                'total_agua' => $totalAgua,
                'total_emision' => $totalExpensas + $totalAgua,
                'total_pagado' => $totalPagado,
                'total_pendiente' => $totalPendiente,
                'unidades_con_deuda' => $unidadesConDeuda,
                'unidades_pagadas' => $unidadesPagadas,
                'tiene_deuda' => $totalPendiente > 0.01,
                'esta_pagado' => $totalPendiente <= 0.01 && ($totalExpensas + $totalAgua) > 0,
                'porcentaje_pagado' => ($totalExpensas + $totalAgua) > 0
                    ? ($totalPagado / ($totalExpensas + $totalAgua)) * 100
                    : 0,
            ];
        })
        ->filter(fn($p) => $p !== null);

        // 2. Obtener INQUILINOS con unidades activas
        $inquilinos = \App\Models\Inquilino::whereHas('unidadesActuales', function ($q) {
            $q->where('activo', true);
        })
        ->with(['unidadesActuales' => function ($q) {
            $q->where('activo', true)->with('inquilinoActual');
        }])
        ->get()
        ->map(function ($inquilino) use ($expensasPorUnidad) {
            $unidades = $inquilino->unidadesActuales;

            if ($unidades->isEmpty()) {
                return null;
            }

            // Expensas ya cargadas en lote (sin query por inquilino)
            $expensas = $expensasPorUnidad->only($unidades->pluck('id')->all());

            // Calcular totales
            $totalUnidades = $unidades->count();
            $totalExpensas = 0;
            $totalAgua = 0;
            $totalPagado = 0;
            $totalPendiente = 0;
            $unidadesConDeuda = 0;
            $unidadesPagadas = 0;

            foreach ($unidades as $unidad) {
                $expensa = $expensas->get($unidad->id);
                if ($expensa) {
                    $totalExpensas += $expensa->monto_expensa;
                    $totalAgua += $expensa->monto_agua;
                    $totalPagado += $expensa->total_pagado;
                    $totalPendiente += $expensa->total_pendiente;

                    if ($expensa->tieneDeuda()) {
                        $unidadesConDeuda++;
                    }
                    if ($expensa->estaPagada()) {
                        $unidadesPagadas++;
                    }
                }
            }

            return (object) [
                'id' => $inquilino->id,
                'tipo' => 'inquilino',
                'nombre' => $inquilino->nombre,
                'apellido' => $inquilino->apellido,
                'nombre_completo' => $inquilino->nombre_completo,
                'ci' => $inquilino->ci,
                'telefono' => $inquilino->telefono,
                'email' => $inquilino->email,
                'unidades' => $unidades,
                'expensas' => $expensas,
                'total_unidades' => $totalUnidades,
                'total_expensas' => $totalExpensas,
                'total_agua' => $totalAgua,
                'total_emision' => $totalExpensas + $totalAgua,
                'total_pagado' => $totalPagado,
                'total_pendiente' => $totalPendiente,
                'unidades_con_deuda' => $unidadesConDeuda,
                'unidades_pagadas' => $unidadesPagadas,
                'tiene_deuda' => $totalPendiente > 0.01,
                'esta_pagado' => $totalPendiente <= 0.01 && ($totalExpensas + $totalAgua) > 0,
                'porcentaje_pagado' => ($totalExpensas + $totalAgua) > 0
                    ? ($totalPagado / ($totalExpensas + $totalAgua)) * 100
                    : 0,
            ];
        })
        ->filter(fn($p) => $p !== null);

        // 3. Fusionar propietarios e inquilinos
        $responsables = $propietarios->concat($inquilinos);

        // 4. Aplicar búsqueda si existe
        if ($this->search) {
            $termino = trim($this->search);
            if (!empty($termino)) {
                $palabras = preg_split('/\s+/', $termino, -1, PREG_SPLIT_NO_EMPTY);
                $palabras = array_filter($palabras, fn($p) => !empty(trim($p)));

                $responsables = $responsables->filter(function ($responsable) use ($palabras) {
                    $nombreCompleto = strtolower($responsable->nombre_completo);
                    $ci = strtolower($responsable->ci ?? '');

                    foreach ($palabras as $palabra) {
                        $palabra = strtolower($palabra);
                        if (str_contains($nombreCompleto, $palabra) || str_contains($ci, $palabra)) {
                            return true;
                        }
                    }
                    return false;
                });
            }
        }

        // 5. Ordenar alfabéticamente por nombre
        return $responsables->sortBy('nombre_completo');
    }

    /**
     * Generar expensas para todas las unidades de un propietario o inquilino
     */
    public function regenerarExpensasPropietario($propietarioId, $tipo = 'propietario')
    {
        $this->authorize('create', \App\Models\Expensa::class);
        try {
            if (!$this->periodoId) {
                throw new \Exception('Debe seleccionar un período primero');
            }

            if ($this->periodo->estado !== 'abierto') {
                throw new \Exception('Solo se pueden generar expensas en períodos abiertos');
            }

            // Cargar según tipo
            if ($tipo === 'inquilino') {
                $responsable = \App\Models\Inquilino::with('unidadesActuales')->findOrFail($propietarioId);
            } else {
                $responsable = \App\Models\Propietario::with('unidadesActuales')->findOrFail($propietarioId);
            }

            $unidades = $responsable->unidadesActuales->filter(fn($u) => $u->activo);

            if ($unidades->isEmpty()) {
                $tipoLabel = $tipo === 'inquilino' ? 'El inquilino' : 'El propietario';
                throw new \Exception("{$tipoLabel} no tiene unidades activas");
            }

            $this->propietarioIdRegenerando = $propietarioId;
            $this->generando = true;

            $exitosas = 0;
            $errores = [];

            foreach ($unidades as $unidad) {
                try {
                    $expensa = $this->expensaService->generarExpensaUnidad($this->periodoId, $unidad);
                    $exitosas++;
                } catch (\Exception $e) {
                    $errores[] = [
                        'unidad' => $unidad->nombre_completo,
                        'error' => $e->getMessage(),
                    ];
                }
            }

            $mensaje = "Se generaron {$exitosas} de {$unidades->count()} expensas para {$responsable->nombre_completo}";
            if (!empty($errores)) {
                $mensaje .= ". " . count($errores) . " errores.";
            }

            $this->dispatch('alerta', [
                'tipo' => empty($errores) ? 'success' : 'warning',
                'titulo' => 'Expensas generadas',
                'mensaje' => $mensaje,
            ]);

        } catch (\Exception $e) {
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => $e->getMessage(),
            ]);
        } finally {
            $this->invalidarCacheEstadisticas();
            $this->propietarioIdRegenerando = null;
            $this->generando = false;
        }
    }

    /**
     * Redirigir al detalle de expensas de un propietario (vista con todas sus unidades)
     */
    public function verDetallePropietario($propietarioId)
    {
        return $this->redirect(route('expensas.propietario.detalle', [$this->periodoId, $propietarioId]));
    }

    /**
     * Formatear monto a moneda
     */
    protected function formatoMoneda($monto): string
    {
        return number_format($monto, 2, ',', '.');
    }

    /**
     * Obtener nombre del propietario
     */
    public function getPropietarioNombre($unidad): string
    {
        if ($unidad->propietarioActual) {
            return trim($unidad->propietarioActual->nombre . ' ' . $unidad->propietarioActual->apellido);
        }
        return 'Sin propietario';
    }

    public function render()
    {
        return view('livewire.expensas.expensa-list')
            ->layout('layouts.app')
            ->title('Expensas - Lista');
    }
}
