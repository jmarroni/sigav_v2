@extends('layout.layout')
@section('body')
<div class="sigav-carga">
    <h2>Ventas e-commerce</h2>
    <p class="text-muted">Pedidos recibidos por el web service. El stock ya se descontó; falta facturar cada pedido. El envío se muestra como referencia: no se factura.</p>

    @if(session('ok'))
        <div class="alert alert-success">{{ session('ok') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif
    @if($errorFiltros)
        <div class="alert alert-warning">{{ $errorFiltros }}</div>
    @endif

    @php
        $nombresEstado = ['sin_facturar' => 'Sin facturar', 'facturado' => 'Facturados', 'anulado' => 'Anulados', 'todos' => 'Todos'];
    @endphp
    <form method="GET" action="/ventas-ecommerce" class="form-inline" style="margin-bottom:15px">
        <div class="form-group">
            <label for="filtro-estado">Estado</label>
            <select id="filtro-estado" name="estado" class="form-control input-sm">
                @foreach($estados as $estado)
                    <option value="{{ $estado }}" @if($filtros['estado'] === $estado) selected @endif>{{ $nombresEstado[$estado] ?? $estado }}</option>
                @endforeach
            </select>
        </div>
        <div class="form-group">
            <label for="filtro-desde">Desde</label>
            <input id="filtro-desde" type="date" name="desde" value="{{ $filtros['desde'] }}" class="form-control input-sm">
        </div>
        <div class="form-group">
            <label for="filtro-hasta">Hasta</label>
            <input id="filtro-hasta" type="date" name="hasta" value="{{ $filtros['hasta'] }}" class="form-control input-sm">
        </div>
        <button type="submit" class="btn btn-default btn-sm">Filtrar</button>
        <a href="/ventas-ecommerce" class="btn btn-link btn-sm">Limpiar</a>
    </form>

    @if($recortado)
        <div class="alert alert-info">Se muestran los {{ $limite }} pedidos más nuevos. Acotá con las fechas para ver los anteriores.</div>
    @endif

    <table class="table table-striped">
        <thead>
            <tr>
                <th>Fecha</th>
                <th>Pedido</th>
                <th>Renglones</th>
                <th>Comprador</th>
                <th class="text-right">Total</th>
                <th class="text-right">Envío</th>
                <th>Estado</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        @forelse($pedidos as $p)
            <tr>
                <td>{{ $p['fecha'] }}</td>
                <td><a href="/ventas-ecommerce/{{ $p['id'] }}">{{ $p['referencia'] }}</a></td>
                <td>@foreach($p['renglones'] as $r)<div>{{ $r }}</div>@endforeach</td>
                <td>{{ $p['cliente'] }}</td>
                <td class="text-right">$ {{ $p['total'] }}</td>
                <td class="text-right">@if($p['envio'] !== null)$ {{ $p['envio'] }}@else<span class="text-muted">—</span>@endif</td>
                <td>
                    @if($p['anulado'])
                        <span class="label label-danger">Anulado</span>
                    @elseif($p['facturado'])
                        <span class="label label-success">Facturado</span>
                    @elseif($p['bloqueado'])
                        <span class="label label-warning">Bloqueado: verificar en AFIP</span>
                    @else
                        <span class="label label-default">Sin facturar</span>
                    @endif
                </td>
                <td>
                    <a href="/ventas-ecommerce/{{ $p['id'] }}" class="btn btn-default btn-sm">Ver detalle</a>
                    @if(! $p['facturado'] && ! $p['anulado'])
                        <form method="POST" action="/ventas-ecommerce/{{ $p['id'] }}/facturar" style="display:inline">
                            @csrf
                            <button type="submit" class="btn btn-primary btn-sm" @if($p['bloqueado']) disabled @endif>Facturar</button>
                        </form>
                        @if($p['bloqueado'])
                            <form method="POST" action="/ventas-ecommerce/{{ $p['id'] }}/liberar" style="display:inline"
                                  onsubmit="return confirm('Confirmá en AFIP que el comprobante NO fue emitido antes de liberar.');">
                                @csrf
                                <button type="submit" class="btn btn-default btn-sm">Liberar bloqueo</button>
                            </form>
                        @endif
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8">No hay pedidos del e-commerce con estos filtros.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
