@extends('layout.layout')
@section('body')
@php
    $p = $pedido;
    $modalidades = ['domicilio' => 'Envío a domicilio', 'retiro' => 'Retiro'];
    $nada = '—';
@endphp
<div class="sigav-carga">
    <p><a href="/ventas-ecommerce">&larr; Volver a Ventas e-commerce</a></p>
    <h2>Pedido {{ $p['referencia'] }}</h2>
    <p class="text-muted">Recibido: {{ $p['fecha'] }}</p>

    @if(session('ok'))
        <div class="alert alert-success">{{ session('ok') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    {{-- Estado --}}
    @if($p['estado'] === 'anulado')
        <div class="alert alert-danger">
            <strong>Anulado</strong> el {{ $p['anulacion']['fecha'] }} por {{ $p['anulacion']['por'] }}.
            Motivo: {{ $p['anulacion']['motivo'] }}. El stock se devolvió a la sucursal e-commerce.
        </div>
    @elseif($p['estado'] === 'facturado')
        <div class="alert alert-success">
            <strong>Facturado</strong>
            @if($p['factura']) — Factura C {{ $p['factura']->numero }} (CAE {{ $p['factura']->cae }}), {{ $p['factura']->fecha }}@endif
        </div>
    @elseif($p['estado'] === 'bloqueado')
        <div class="alert alert-warning">
            <strong>Facturando / bloqueado:</strong> verificá en AFIP si el comprobante se emitió antes de liberar el bloqueo.
        </div>
    @else
        <div class="alert alert-info"><strong>Sin facturar</strong></div>
    @endif

    @if($p['diferencia'])
        <div class="alert alert-warning">
            <strong>Atención:</strong> lo cobrado por la web ($ {{ $p['pago']['total'] }}) no coincide con el total SIGAV más el envío
            ($ {{ $p['total_mas_envio'] }}). Revisalo antes de facturar; se factura el total SIGAV.
        </div>
    @endif

    <div class="row">
        <div class="col-sm-6">
            <h4>Comprador</h4>
            <dl class="dl-horizontal">
                <dt>Nombre</dt><dd>{{ $p['comprador']['nombre'] }}</dd>
                <dt>Documento</dt><dd>{{ $p['comprador']['documento'] ?? $nada }}</dd>
                <dt>Condición IVA</dt><dd>{{ $p['comprador']['condicion_iva'] }}</dd>
                <dt>Email</dt><dd>{{ $p['contacto']['email'] ?? $nada }}</dd>
                <dt>Teléfono</dt><dd>{{ $p['contacto']['telefono'] ?? $nada }}</dd>
            </dl>
        </div>
        <div class="col-sm-6">
            <h4>Envío <small>(informativo, no se factura)</small></h4>
            <dl class="dl-horizontal">
                <dt>Costo</dt><dd>@if($p['envio']['costo'] !== null)$ {{ $p['envio']['costo'] }}@else{{ $nada }}@endif</dd>
                <dt>Transportista</dt><dd>{{ $p['envio']['transportista'] ?? $nada }}</dd>
                <dt>Modalidad</dt><dd>{{ $p['envio']['modalidad'] ? ($modalidades[$p['envio']['modalidad']] ?? $p['envio']['modalidad']) : $nada }}</dd>
                <dt>Dirección</dt>
                <dd>
                    {{ $p['envio']['direccion'] ?? $nada }}
                    @if($p['envio']['ciudad'] || $p['envio']['provincia'] || $p['envio']['codigo_postal'])
                        <br>{{ implode(', ', array_filter([$p['envio']['ciudad'], $p['envio']['provincia']])) }}
                        @if($p['envio']['codigo_postal']) ({{ $p['envio']['codigo_postal'] }})@endif
                    @endif
                </dd>
            </dl>
            <h4>Pago en la web</h4>
            <dl class="dl-horizontal">
                <dt>Total cobrado</dt><dd>@if($p['pago']['total'] !== null)$ {{ $p['pago']['total'] }}@else{{ $nada }}@endif</dd>
                <dt>Fecha</dt><dd>{{ $p['pago']['pagado_at'] ?? $nada }}</dd>
                <dt>Medio</dt><dd>{{ $p['pago']['medio'] ?? $nada }}</dd>
            </dl>
        </div>
    </div>

    <h4>Renglones</h4>
    <table class="table table-striped">
        <thead>
            <tr>
                <th>Código</th>
                <th>Producto</th>
                <th class="text-right">Cantidad</th>
                <th class="text-right">Precio SIGAV</th>
                <th class="text-right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
        @foreach($p['renglones'] as $r)
            <tr>
                <td>{{ $r['codigo'] }}</td>
                <td>{{ $r['producto'] }}</td>
                <td class="text-right">{{ $r['cantidad'] }}</td>
                <td class="text-right">$ {{ $r['precio'] }}</td>
                <td class="text-right">$ {{ $r['subtotal'] }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr>
                <th colspan="4" class="text-right">Total a facturar (SIGAV)</th>
                <th class="text-right">$ {{ $p['total'] }}</th>
            </tr>
        </tfoot>
    </table>

    @if($p['estado'] === 'sin_facturar')
        <form method="POST" action="/ventas-ecommerce/{{ $p['id'] }}/facturar" style="display:inline-block; margin-right:20px">
            @csrf
            <button type="submit" class="btn btn-primary">Facturar $ {{ $p['total'] }}</button>
        </form>

        <form method="POST" action="/ventas-ecommerce/{{ $p['id'] }}/anular" class="form-inline" style="display:inline-block"
              onsubmit="return confirm('¿Anular este pedido? Se devuelve el stock y no se va a poder facturar.');">
            @csrf
            <div class="form-group @if($errors->has('motivo')) has-error @endif">
                <label for="motivo-anulacion">Motivo</label>
                <input id="motivo-anulacion" type="text" name="motivo" value="{{ old('motivo') }}" class="form-control"
                       required minlength="3" maxlength="500" placeholder="Ej.: el comprador canceló">
            </div>
            <button type="submit" class="btn btn-danger">No facturar / anular</button>
            @if($errors->has('motivo'))
                <span class="help-block text-danger">{{ $errors->first('motivo') }}</span>
            @endif
        </form>
    @elseif($p['estado'] === 'bloqueado')
        <form method="POST" action="/ventas-ecommerce/{{ $p['id'] }}/liberar" style="display:inline"
              onsubmit="return confirm('Confirmá en AFIP que el comprobante NO fue emitido antes de liberar.');">
            @csrf
            <button type="submit" class="btn btn-default">Liberar bloqueo</button>
        </form>
    @endif
</div>
@endsection
