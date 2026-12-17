<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte General de Expensas</title>
    <style>
        /* Mismo estilo base que boleta/recibos — solo tablas, compatible DomPDF */
        @page {
            margin: 0;
            size: Letter landscape; /* 279mm x 216mm */
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 7px;
            line-height: 1.3;
            color: #000;
            background: #fff;
            padding: 0;
            margin: 0;
            width: 279mm;
        }

        .page-wrapper {
            width: 279mm;
            padding: 8mm;
            margin: 0;
            box-sizing: border-box;
        }

        .header {
            text-align: center;
            margin-bottom: 3mm;
            width: 263mm;
        }

        .edificio-nombre {
            font-size: 13px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 1mm;
        }

        .titulo-reporte {
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 1mm;
        }

        .reporte-info {
            font-size: 7px;
            color: #444;
            margin-bottom: 2mm;
        }

        table {
            width: 263mm;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 6.5px;
            border: 2px solid #000;
        }

        th, td {
            padding: 1mm 0.8mm;
            border: 1px solid #000;
            word-wrap: break-word;
            overflow: hidden;
        }

        thead {
            background: #f0f0f0;
        }

        th {
            font-weight: bold;
            text-transform: uppercase;
            font-size: 6px;
            text-align: center;
        }

        .text-right { text-align: right; }
        .text-center { text-align: center; }

        tbody tr {
            page-break-inside: avoid;
        }

        tr:nth-child(even) td {
            background: #f7f7f7;
        }

        .total-general {
            font-weight: bold;
            background: #000 !important;
            color: #fff;
        }

        .total-general td {
            background: #000 !important;
            color: #fff;
            border-color: #000;
        }

        .footer {
            margin-top: 3mm;
            text-align: center;
            font-size: 6.5px;
            color: #666;
            border-top: 1px solid #ddd;
            padding-top: 1.5mm;
            width: 263mm;
        }
    </style>
</head>
<body>
    <div class="page-wrapper">
        <!-- Header -->
        <div class="header">
            <div class="edificio-nombre">{{ config('app.name', 'Gestión de Expensas') }}</div>
            <div class="titulo-reporte">
                REPORTE GENERAL DE EXPENSAS — VISTA {{ strtoupper($vista === 'resumido' ? 'RESUMIDA' : 'DETALLADA') }}
                ({{ $agrupacion === 'periodo' ? 'POR PERÍODO' : 'ACUMULADO' }})
            </div>
            <div class="reporte-info">
                Concepto: {{ strtoupper($concepto) }}
                &nbsp;|&nbsp; Tipo unidad: {{ strtoupper($filtros['tipo_unidad']) }}
                &nbsp;|&nbsp; Generado: {{ $fechaGeneracion }}
            </div>
        </div>

        @if(!empty($datosHorizontales) && !empty($datosHorizontales['filas']))
            @php
                $mult = $esAmbos ? 2 : 1;
                $periodos = $datosHorizontales['periodos'];
                $nPeriodos = count($periodos);

                // Anchos: primeras columnas fijas, el resto se reparte el resto
                if ($vista === 'resumido') {
                    $primeras = [['TIPO UNIDAD', 24]];
                } else {
                    $primeras = [['UNIDAD', 20], ['PROPIETARIO', 36]];
                }
                $anchoFijo = collect($primeras)->sum(1);
                // Columnas numéricas: períodos + 3 totales (+ % cobranza en detallado)
                $nNumericas = ($nPeriodos * $mult) + (3 * $mult) + ($vista === 'resumido' ? 0 : 1);
                $anchoNumerico = round((263 - $anchoFijo) / max(1, $nNumericas), 1);

                // Encabezados numéricos (mismo orden que la colección del Excel)
                $headingsNumericos = [];
                foreach ($periodos as $p) {
                    $headingsNumericos[] = strtoupper($p['nombre']) . ' GEN';
                    if ($esAmbos) $headingsNumericos[] = strtoupper($p['nombre']) . ' AGUA';
                }
                $headingsNumericos[] = 'TOT GEN Bs';
                if ($esAmbos) $headingsNumericos[] = 'TOT GEN AGUA Bs';
                $headingsNumericos[] = 'TOT PAGADO Bs';
                if ($esAmbos) $headingsNumericos[] = 'TOT PAGADO AGUA Bs';
                $headingsNumericos[] = 'TOT DEUDA Bs';
                if ($esAmbos) $headingsNumericos[] = 'TOT DEUDA AGUA Bs';
                if ($vista !== 'resumido') $headingsNumericos[] = '% COBRANZA';

                // Totales generales sumando todas las filas
                $totalesGenerales = ['generado' => 0, 'cobrado' => 0, 'deuda' => 0, 'generado_agua' => 0, 'cobrado_agua' => 0, 'deuda_agua' => 0];
                foreach ($datosHorizontales['filas'] as $fila) {
                    foreach (array_keys($totalesGenerales) as $k) {
                        $totalesGenerales[$k] += (float) ($fila['totales'][$k] ?? 0);
                    }
                }
                $pctGeneral = $totalesGenerales['generado'] > 0
                    ? round($totalesGenerales['cobrado'] / $totalesGenerales['generado'] * 100, 1)
                    : 0;
            @endphp

            <table>
                <thead>
                    <tr>
                        @foreach($primeras as [$titulo, $ancho])
                            <th style="width: {{ $ancho }}mm;">{{ $titulo }}</th>
                        @endforeach
                        @foreach($headingsNumericos as $titulo)
                            <th style="width: {{ $anchoNumerico }}mm;">{{ $titulo }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($datosHorizontales['filas'] as $fila)
                        <tr>
                            @if($vista === 'resumido')
                                <td style="font-weight: bold;">{{ strtoupper($fila['tipo_unidad']) }}</td>
                            @else
                                <td style="font-weight: bold;">{{ $fila['unidad'] }}</td>
                                <td>{{ $fila['propietario'] }}</td>
                            @endif

                            @foreach($fila['periodos'] as $periodo)
                                <td class="text-right">{{ number_format($periodo['generado'], 2, ',', '.') }}</td>
                                @if($esAmbos)
                                    <td class="text-right">{{ number_format($periodo['generado_agua'] ?? 0, 2, ',', '.') }}</td>
                                @endif
                            @endforeach

                            <td class="text-right" style="font-weight: bold;">{{ number_format($fila['totales']['generado'], 2, ',', '.') }}</td>
                            @if($esAmbos)
                                <td class="text-right">{{ number_format($fila['totales']['generado_agua'] ?? 0, 2, ',', '.') }}</td>
                            @endif
                            <td class="text-right">{{ number_format($fila['totales']['cobrado'], 2, ',', '.') }}</td>
                            @if($esAmbos)
                                <td class="text-right">{{ number_format($fila['totales']['cobrado_agua'] ?? 0, 2, ',', '.') }}</td>
                            @endif
                            <td class="text-right">{{ number_format($fila['totales']['deuda'], 2, ',', '.') }}</td>
                            @if($esAmbos)
                                <td class="text-right">{{ number_format($fila['totales']['deuda_agua'] ?? 0, 2, ',', '.') }}</td>
                            @endif
                            @if($vista !== 'resumido')
                                <td class="text-right">{{ $fila['totales']['porcentaje_cobranza'] }}%</td>
                            @endif
                        </tr>
                    @endforeach

                    {{-- Fila de totales generales --}}
                    <tr class="total-general">
                        @if($vista === 'resumido')
                            <td>TOTAL GENERAL</td>
                        @else
                            <td colspan="2">TOTAL GENERAL</td>
                        @endif
                        @foreach($headingsNumericos as $i => $titulo)
                            @php
                                // Mapear índice de heading numérico => campo del total
                                $idx = 0; $valor = '';
                                $campos = [];
                                foreach ($periodos as $p) { $campos[] = 'generado'; if ($esAmbos) $campos[] = 'generado_agua'; }
                                $campos[] = 'generado';
                                if ($esAmbos) $campos[] = 'generado_agua';
                                $campos[] = 'cobrado';
                                if ($esAmbos) $campos[] = 'cobrado_agua';
                                $campos[] = 'deuda';
                                if ($esAmbos) $campos[] = 'deuda_agua';
                                if ($vista !== 'resumido') $campos[] = 'pct';
                                $campo = $campos[$i] ?? null;
                            @endphp
                            @if($campo === 'pct')
                                <td class="text-right">{{ $pctGeneral }}%</td>
                            @elseif($campo !== null)
                                <td class="text-right">{{ number_format($totalesGenerales[$campo], 2, ',', '.') }}</td>
                            @else
                                <td></td>
                            @endif
                        @endforeach
                    </tr>
                </tbody>
            </table>

            <div class="footer">
                Reporte generado el {{ $fechaGeneracion }} — {{ count($datosHorizontales['filas']) }} fila(s)
                &nbsp;|&nbsp; Montos en Bolivianos (Bs)
            </div>
        @else
            <div style="text-align: center; padding: 10mm; background: #fff3cd; border: 2px solid #ffc107;">
                <div style="font-weight: bold; margin-bottom: 2mm; font-size: 10px;">SIN DATOS</div>
                <div style="font-size: 8px;">No hay datos para los filtros seleccionados.</div>
            </div>
        @endif
    </div>
</body>
</html>
