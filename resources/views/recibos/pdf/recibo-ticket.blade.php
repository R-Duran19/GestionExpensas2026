<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recibo {{ $ingreso->numero_recibo }}</title>
    <style>
        /* Mismo estilo base que la boleta de expensa — solo tablas, compatible DomPDF */
        @page {
            margin: 0;
            size: Letter portrait;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 9px;
            line-height: 1.4;
            color: #000;
            background: #fff;
            padding: 0;
            margin: 0;
            width: 216mm;
        }

        .page-wrapper {
            width: 216mm;
            padding: 10mm 15mm 0 15mm;
            margin: 0;
            box-sizing: border-box;
        }

        .container {
            width: 186mm;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        .content-section {
            margin-top: 0;
            width: 186mm;
        }

        .content-section + .content-section {
            margin-top: 5mm;
        }

        .header {
            text-align: center;
            margin-bottom: 2mm;
            padding: 4mm 2mm 2mm 2mm;
            width: 186mm;
        }

        .logo {
            max-width: 40mm;
            max-height: 18mm;
            margin: 0 auto 2mm auto;
            display: block;
        }

        .edificio-nombre {
            font-size: 14px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 1.5mm;
        }

        .edificio-datos {
            font-size: 8px;
            color: #555;
            margin-bottom: 1mm;
        }

        .titulo-recibo {
            text-align: center;
            font-size: 12px;
            font-weight: bold;
            margin: 2mm 0 1mm 0;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .recibo-info {
            text-align: center;
            font-size: 10px;
            font-weight: bold;
            margin-bottom: 3mm;
            padding: 1.5mm;
            background: #f9f9f9;
            border: 1px solid #ddd;
            width: 186mm;
        }

        .section-title {
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            background: #f0f0f0;
            border: 1px solid #000;
            padding: 1.5mm 2mm;
            margin-bottom: 2mm;
            width: 186mm;
        }

        table {
            width: 186mm;
            border-collapse: collapse;
            margin-bottom: 2mm;
            font-size: 8px;
            border: 2px solid #000;
            table-layout: fixed;
        }

        th, td {
            padding: 1.5mm;
            text-align: left;
            border: 1px solid #000;
            word-wrap: break-word;
        }

        tbody tr {
            page-break-inside: avoid;
            page-break-after: auto;
        }

        thead {
            page-break-inside: avoid;
            page-break-after: auto;
            background: #f0f0f0;
            border-bottom: 2px solid #000;
        }

        th {
            font-weight: bold;
            text-transform: uppercase;
            font-size: 8px;
        }

        .text-right {
            text-align: right;
        }

        .text-center {
            text-align: center;
        }

        .subtotal-row {
            background: #e8e8e8;
            font-weight: bold;
        }

        .gran-total {
            font-size: 10px;
            font-weight: bold;
            background: #000;
            color: #fff;
            border-top: 2px solid #000;
            border-bottom: 2px solid #000;
        }

        .concepto {
            font-weight: bold;
            text-transform: uppercase;
            color: #fff;
            font-size: 7px;
            text-align: center;
            padding: 1mm;
        }

        .concepto-expensa {
            background: #3498db;
        }

        .concepto-agua {
            background: #1abc9c;
        }

        .concepto-ambos {
            background: #9b59b6;
        }

        .tabla-info {
            width: 186mm;
        }

        .tabla-info td {
            padding: 1.5mm;
            font-size: 9px;
        }

        .tabla-info .label {
            font-weight: bold;
            width: 60mm;
            background: #f9f9f9;
        }

        .total-pagado-row {
            font-size: 11px;
            font-weight: bold;
            background: #e8f5e9;
        }

        .saldos-tabla {
            width: 186mm;
            border-color: #27ae60;
        }

        .saldos-tabla th {
            background: #27ae60;
            color: #fff;
            border-color: #27ae60;
        }

        .saldos-tabla td {
            border-color: #27ae60;
            font-size: 9px;
        }

        .saldo-monto {
            font-weight: bold;
            color: #1b5e20;
        }

        .notas {
            margin-top: 3mm;
            padding: 2mm;
            background: #fff;
            border: 2px solid #000;
            font-size: 7.5px;
            line-height: 1.5;
            page-break-inside: avoid;
            width: 186mm;
        }

        .notas-title {
            font-weight: bold;
            margin-bottom: 1.5mm;
            text-transform: uppercase;
            font-size: 8px;
            border-bottom: 1px solid #000;
            padding-bottom: 1mm;
        }

        .observaciones-box {
            padding: 2mm;
            background: #fff9e6;
            border: 1px solid #f39c12;
            font-size: 8px;
            font-style: italic;
            color: #555;
            width: 186mm;
            page-break-inside: avoid;
        }

        .footer {
            margin-top: 4mm;
            margin-bottom: 4mm;
            padding: 2mm;
            text-align: center;
            font-size: 7.5px;
            color: #666;
            border-top: 1px solid #ddd;
            width: 186mm;
        }

        .footer-gracias {
            font-size: 10px;
            font-weight: bold;
            color: #1b5e20;
            margin-bottom: 1.5mm;
        }
    </style>
</head>
<body>
    <div class="page-wrapper">
        <div class="container">
        <!-- Header -->
        <div class="header">
            @if($configuracion->logo_url)
                <img src="{{ $configuracion->logo_url }}" alt="Logo" class="logo">
            @endif

            <div class="edificio-nombre">{{ $configuracion->nombre_edificio }}</div>

            @if($configuracion->direccion)
                <div class="edificio-datos">{{ $configuracion->direccion }}</div>
            @endif

            @if($configuracion->telefono || $configuracion->email)
                <div class="edificio-datos">
                    @if($configuracion->telefono)
                        Tel: {{ $configuracion->telefono }}
                    @endif
                    @if($configuracion->telefono && $configuracion->email)
                        &nbsp;|&nbsp;
                    @endif
                    @if($configuracion->email)
                        {{ $configuracion->email }}
                    @endif
                </div>
            @endif
        </div>

        <!-- Título -->
        <div class="titulo-recibo">RECIBO DE PAGO</div>
        <div class="recibo-info">
            RECIBO Nº {{ $ingreso->numero_recibo }} &nbsp;&nbsp;|&nbsp;&nbsp; FECHA: {{ $ingreso->fecha->format('d/m/Y') }}
        </div>

        {{-- Información del Propietario --}}
        @if(isset($propietario) && $propietario)
        <div class="content-section">
            <div class="section-title">Datos del Propietario</div>
            <div class="recibo-info" style="margin-bottom: 0;">
                {{ mb_strtoupper($propietario->nombre_completo ?? ($propietario->nombre . ' ' . $propietario->apellido)) }}
                @if($propietario->ci)
                    &nbsp;&nbsp;—&nbsp;&nbsp;CI: {{ $propietario->ci }}
                @endif
                @if($propietario->telefono)
                    &nbsp;&nbsp;—&nbsp;&nbsp;Tel: {{ $propietario->telefono }}
                @endif
            </div>
        </div>
        @endif

        {{-- Detalle del Pago --}}
        <div class="content-section">
            <div class="section-title">Detalle del Pago</div>

            @if(isset($tiene_detalles) && $tiene_detalles && isset($detalles_por_periodo))
                {{-- Tabla de detalles agrupados por período --}}
                @php
                    $totalDetalles = 0;
                @endphp

                <table>
                    <thead>
                        <tr>
                            <th style="width: 32mm;">PERÍODO</th>
                            <th style="width: 20mm;" class="text-center">UNIDAD</th>
                            <th style="width: 28mm;" class="text-center">CONCEPTO</th>
                            <th style="width: 32mm;" class="text-right">EXPENSA</th>
                            <th style="width: 32mm;" class="text-right">AGUA</th>
                            <th style="width: 42mm;" class="text-right">TOTAL Bs.-</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($detalles_por_periodo as $periodoId => $detalles)
                            @php
                                $periodo = $detalles->first()->expensa->periodo;
                                $subtotalPeriodo = $detalles->sum('monto_aplicado');
                                $totalDetalles += $subtotalPeriodo;
                                $rowCount = $detalles->count();
                            @endphp

                            @foreach($detalles as $index => $detalle)
                                <tr>
                                    @if($index === 0)
                                        <td rowspan="{{ $rowCount }}" style="vertical-align: middle; font-weight: bold;">
                                            {{ $periodo->nombre_periodo }}
                                        </td>
                                    @endif
                                    <td class="text-center">{{ $detalle->expensa->unidad->codigo }}</td>
                                    <td class="text-center">
                                        @if($detalle->concepto === 'expensa')
                                            <span class="concepto concepto-expensa">EXPENSA</span>
                                        @elseif($detalle->concepto === 'agua')
                                            <span class="concepto concepto-agua">AGUA</span>
                                        @elseif($detalle->concepto === 'ambos')
                                            <span class="concepto concepto-ambos">AMBOS</span>
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        @if($detalle->monto_expensa_aplicado > 0)
                                            {{ number_format($detalle->monto_expensa_aplicado, 2, ',', '.') }}
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        @if($detalle->monto_agua_aplicado > 0)
                                            {{ number_format($detalle->monto_agua_aplicado, 2, ',', '.') }}
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td class="text-right" style="font-weight: bold;">
                                        {{ number_format($detalle->monto_aplicado, 2, ',', '.') }}
                                    </td>
                                </tr>
                            @endforeach

                            {{-- Fila de subtotal por período --}}
                            <tr class="subtotal-row">
                                <td colspan="5" class="text-right">
                                    SUBTOTAL {{ mb_strtoupper($periodo->nombre_periodo) }}
                                </td>
                                <td class="text-right">
                                    {{ number_format($subtotalPeriodo, 2, ',', '.') }}
                                </td>
                            </tr>
                        @endforeach

                        {{-- Fila del total general --}}
                        <tr class="gran-total">
                            <td colspan="5">TOTAL GENERAL BS</td>
                            <td class="text-right">
                                {{ number_format($totalDetalles, 2, ',', '.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>

                {{-- Cuadro de totales --}}
                <table class="tabla-info">
                    <tbody>
                        <tr>
                            <td class="label">Expensas Pagadas:</td>
                            <td>{{ $ingreso->detalles->count() }} expensa(s)</td>
                        </tr>
                        <tr>
                            <td class="label">Período(s):</td>
                            <td>{{ $detalles_por_periodo->count() }} período(s)</td>
                        </tr>
                        @if($ingreso->referencia_bancaria)
                            <tr>
                                <td class="label">Referencia Bancaria:</td>
                                <td>{{ $ingreso->referencia_bancaria }}</td>
                            </tr>
                        @endif
                        <tr>
                            <td class="label">Método de Pago:</td>
                            <td>{{ mb_strtoupper($metodos_pago[$ingreso->metodo_pago] ?? ucfirst($ingreso->metodo_pago)) }}</td>
                        </tr>
                        <tr class="total-pagado-row">
                            <td>TOTAL PAGADO BS</td>
                            <td class="text-right" style="font-size: 12px;">
                                {{ number_format($ingreso->importe, 2, ',', '.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>

                {{-- Saldos a favor --}}
                @if(isset($saldos_favor) && $saldos_favor->isNotEmpty())
                    <table class="saldos-tabla">
                        <thead>
                            <tr>
                                <th colspan="2">SALDOS A FAVOR GENERADOS</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($saldos_favor as $saldo)
                                <tr>
                                    <td>Unidad {{ $saldo->unidad->codigo }}</td>
                                    <td class="text-right saldo-monto">
                                        {{ number_format($saldo->monto_saldo, 2, ',', '.') }}
                                    </td>
                                </tr>
                            @endforeach
                            <tr>
                                <td colspan="2" style="font-style: italic; font-size: 7.5px;">
                                    Estos saldos pueden ser aplicados en futuros pagos de expensas.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                @endif
            @else
                {{-- Ingreso ordinario --}}
                <table class="tabla-info">
                    <tbody>
                        @if($ingreso->descripcion)
                            <tr>
                                <td class="label">Concepto:</td>
                                <td>{{ $ingreso->descripcion }}</td>
                            </tr>
                        @endif
                        @if($ingreso->categoria)
                            <tr>
                                <td class="label">Categoría:</td>
                                <td>{{ $ingreso->categoria->nombre }}</td>
                            </tr>
                        @endif
                        <tr>
                            <td class="label">Método de Pago:</td>
                            <td>{{ mb_strtoupper($metodos_pago[$ingreso->metodo_pago] ?? ucfirst($ingreso->metodo_pago)) }}</td>
                        </tr>
                        @if($ingreso->referencia_bancaria)
                            <tr>
                                <td class="label">Referencia:</td>
                                <td>{{ $ingreso->referencia_bancaria }}</td>
                            </tr>
                        @endif
                        @if($ingreso->unidad)
                            <tr>
                                <td class="label">Unidad:</td>
                                <td>{{ $ingreso->unidad->codigo }}</td>
                            </tr>
                        @endif
                        <tr class="total-pagado-row">
                            <td>TOTAL PAGADO BS</td>
                            <td class="text-right" style="font-size: 12px;">
                                {{ number_format($ingreso->importe, 2, ',', '.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            @endif
        </div>

        {{-- Observaciones --}}
        @if($ingreso->observaciones)
        <div class="content-section">
            <div class="section-title">Observaciones</div>
            <div class="observaciones-box">{{ $ingreso->observaciones }}</div>
        </div>
        @endif

        {{-- Notas / Información Adicional --}}
        @if($configuracion->informacion_adicional)
        <div class="content-section">
            <div class="notas">
                <div class="notas-title">Notas:</div>
                <div>{{ $configuracion->informacion_adicional }}</div>
            </div>
        </div>
        @endif

        <!-- Footer -->
        <div class="footer">
            <div class="footer-gracias">¡Gracias por su pago!</div>
            @if($configuracion->cuit)
                <div>CUIT: {{ $configuracion->cuit }}</div>
            @endif
            <div>Generado: {{ $fecha_generacion }}</div>
        </div>
        </div>
    </div>
</body>
</html>
