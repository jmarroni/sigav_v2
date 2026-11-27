<?php

namespace App\Http\Controllers;

use App\Facturacion\FacturacionEcommerce;
use App\Http\Controllers\Concerns\AutorizaRolAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Pantalla "Ventas e-commerce": lista los pedidos del web service, muestra el
 * detalle de cada uno y permite facturarlos o anularlos. Mismo rol mínimo que la
 * facturación manual.
 */
class EcommerceFacturaController extends Controller
{
    use AutorizaRolAdmin;

    private const ROL_MINIMO = 4;

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request, FacturacionEcommerce $facturacion)
    {
        $this->autorizar(self::ROL_MINIMO);

        $filtros = ['estado' => 'sin_facturar', 'desde' => null, 'hasta' => null];
        $validador = Validator::make($request->only(['estado', 'desde', 'hasta']), [
            'estado' => 'nullable|in:'.implode(',', FacturacionEcommerce::FILTROS_ESTADO),
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde',
        ]);
        // Un GET con filtros mal armados no redirige (podría quedar en bucle): avisa y
        // lista con los valores por defecto.
        $errorFiltros = null;
        if ($validador->fails()) {
            $errorFiltros = 'Filtros inválidos: '.implode(' ', $validador->errors()->all());
        } else {
            $filtros = array_merge($filtros, array_filter($validador->validated(), function ($v) {
                return $v !== null && $v !== '';
            }));
        }

        // Uno de más para saber si se cortó el listado.
        $pedidos = $facturacion->pedidos($filtros, FacturacionEcommerce::LIMITE_LISTADO + 1);
        $recortado = count($pedidos) > FacturacionEcommerce::LIMITE_LISTADO;

        return view('ventas_ecommerce.index', [
            'pedidos' => array_slice($pedidos, 0, FacturacionEcommerce::LIMITE_LISTADO),
            'filtros' => $filtros,
            'estados' => FacturacionEcommerce::FILTROS_ESTADO,
            'errorFiltros' => $errorFiltros,
            'recortado' => $recortado,
            'limite' => FacturacionEcommerce::LIMITE_LISTADO,
        ]);
    }

    public function detalle(int $id, FacturacionEcommerce $facturacion)
    {
        $this->autorizar(self::ROL_MINIMO);

        $pedido = $facturacion->detalle($id);
        if ($pedido === null) {
            abort(404);
        }

        return view('ventas_ecommerce.detalle', ['pedido' => $pedido]);
    }

    public function facturar(int $id, FacturacionEcommerce $facturacion)
    {
        $this->autorizar(self::ROL_MINIMO);

        try {
            $r = $facturacion->facturar($id);
        } catch (\RuntimeException $e) {
            return back()->with('error', 'No se facturó el pedido: '.$e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            return back()->with('error', 'No se pudo facturar el pedido. Avisar al administrador.');
        }

        $mensaje = 'Factura '.$r['numero'].' emitida (CAE '.$r['cae'].').';

        return back()->with('ok', $r['aviso'] ? $mensaje.' '.$r['aviso'] : $mensaje);
    }

    public function anular(Request $request, int $id, FacturacionEcommerce $facturacion)
    {
        $this->autorizar(self::ROL_MINIMO);

        $datos = $request->validate(['motivo' => 'required|string|min:3|max:500']);
        // autorizar() ya garantizó que hay usuario legacy válido.
        $usuario = $this->usuarioActual()->usuario;

        try {
            $facturacion->anular($id, $datos['motivo'], $usuario);
        } catch (\RuntimeException $e) {
            return back()->with('error', 'No se anuló el pedido: '.$e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            return back()->with('error', 'No se pudo anular el pedido. Avisar al administrador.');
        }

        return redirect('/ventas-ecommerce/'.$id)
            ->with('ok', 'Pedido anulado: el stock volvió a la sucursal e-commerce.');
    }

    public function liberar(int $id, FacturacionEcommerce $facturacion)
    {
        $this->autorizar(self::ROL_MINIMO);

        try {
            $facturacion->liberar($id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('ok', 'Bloqueo liberado: el pedido puede volver a facturarse.');
    }
}
