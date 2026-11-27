<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ReferenciaDuplicada;
use App\Exceptions\VentaRechazada;
use App\Http\Controllers\Controller;
use App\Models\Producto;
use App\Models\Stock;
use App\Models\Stock_log;
use App\Support\Precio;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/auth/productos/venta
 *
 * Descuenta stock de un pedido del e-commerce. Es una VENTA (resta), no un "poner
 * stock en N", así dos pedidos simultáneos no se pisan.
 *
 * - Todo o nada: todos los ítems se validan bajo bloqueo; si uno falla no se descuenta ninguno.
 * - Idempotente por `referencia` (por usuario de API): un reintento con la misma referencia
 *   ya confirmada responde ok sin descontar otra vez.
 * - `contacto`, `envio` y `pago` son opcionales e informativos: se guardan en el pedido
 *   para la pantalla "Ventas e-commerce", pero no cambian el precio que se factura
 *   (sigue siendo el de SIGAV) y el envío no se factura.
 */
class VentaController extends Controller
{
    /** Código de documento AFIP por tipo que acepta la API. */
    private const CODIGO_DOC = ['CUIT' => '80', 'DNI' => '96'];

    public function venta(Request $request)
    {
        $validador = Validator::make($request->all(), [
            'referencia' => 'required|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.codigo_barras' => 'required|string|max:100',
            'items.*.cantidad' => 'required|integer|min:1|max:100000',
            // Opcional: si falta, la factura va a Consumidor final.
            'cliente' => 'nullable|array',
            'cliente.tipo_documento' => 'required_with:cliente|in:CUIT,DNI',
            'cliente.numero_documento' => 'required_with:cliente|digits_between:7,11',
            'cliente.nombre' => 'required_with:cliente|string|max:200',
            'cliente.condicion_iva' => 'nullable|in:1,2,3,4',
            // Opcionales e informativos (ver docblock de la clase).
            'contacto' => 'nullable|array',
            'contacto.email' => 'nullable|email|max:255',
            'contacto.telefono' => 'nullable|string|max:50',
            'envio' => 'nullable|array',
            'envio.costo' => 'nullable|numeric|min:0|max:99999999',
            'envio.transportista' => 'nullable|string|max:50',
            'envio.modalidad' => 'nullable|in:domicilio,retiro',
            'envio.direccion' => 'nullable|string|max:255',
            'envio.ciudad' => 'nullable|string|max:100',
            'envio.provincia' => 'nullable|string|max:100',
            'envio.codigo_postal' => 'nullable|string|max:20',
            'pago' => 'nullable|array',
            'pago.total' => 'nullable|numeric|min:0|max:9999999999',
            'pago.pagado_at' => 'nullable|date',
            'pago.medio_pago' => 'nullable|string|max:120',
        ]);
        if ($validador->fails()) {
            return response()->json([
                'ok' => false,
                'motivo' => 'datos_invalidos',
                'errores' => $validador->errors(),
            ], 422);
        }

        $usuario = $request->user();
        $referencia = $request->input('referencia');

        if ($this->yaConfirmada($usuario->id, $referencia)) {
            return response()->json(['ok' => true]);
        }

        // Mismo código repetido en dos ítems se suma; ksort fija el orden de bloqueo.
        $pedido = [];
        foreach ($request->input('items') as $item) {
            $codigo = $item['codigo_barras'];
            $pedido[$codigo] = ($pedido[$codigo] ?? 0) + (int) $item['cantidad'];
        }
        ksort($pedido);

        try {
            $cliente = $request->input('cliente');
            $extras = $this->datosInformativos($request);
            DB::transaction(function () use ($usuario, $referencia, $pedido, $cliente, $extras) {
                $this->descontar($usuario, $referencia, $pedido, $cliente, $extras);
            });
        } catch (ReferenciaDuplicada $e) {
            // Otro pedido con la misma referencia confirmó en paralelo.
            return response()->json(['ok' => true]);
        } catch (VentaRechazada $e) {
            return response()->json([
                'ok' => false,
                'motivo' => $e->motivo,
                'items' => $e->items,
            ], 409);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Contacto, envío y pago ya validados, como columnas de api_ventas_referencias.
     * Los largos ya los controla el validador; mb_substr queda como red por si
     * cambia una regla y no la columna.
     */
    private function datosInformativos(Request $request): array
    {
        $texto = function (string $clave, int $largo) use ($request) {
            $valor = $request->input($clave);
            if ($valor === null || $valor === '') {
                return null;
            }

            return mb_substr(trim((string) $valor), 0, $largo);
        };
        $importe = function (string $clave) use ($request) {
            $valor = $request->input($clave);

            return $valor === null || $valor === '' ? null : number_format((float) $valor, 2, '.', '');
        };
        $pagadoAt = $request->input('pago.pagado_at');

        return [
            'contacto_email' => $texto('contacto.email', 255),
            'contacto_telefono' => $texto('contacto.telefono', 50),
            'envio_costo' => $importe('envio.costo'),
            'envio_transportista' => $texto('envio.transportista', 50),
            'envio_modalidad' => $request->input('envio.modalidad'),
            'envio_direccion' => $texto('envio.direccion', 255),
            'envio_ciudad' => $texto('envio.ciudad', 100),
            'envio_provincia' => $texto('envio.provincia', 100),
            'envio_codigo_postal' => $texto('envio.codigo_postal', 20),
            'total_cobrado' => $importe('pago.total'),
            // La web manda ISO 8601 con offset: se guarda en la zona horaria de la app.
            'pagado_at' => $pagadoAt
                ? Carbon::parse($pagadoAt)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')
                : null,
            'medio_pago' => $texto('pago.medio_pago', 120),
        ];
    }

    private function yaConfirmada($userId, string $referencia): bool
    {
        return DB::table('api_ventas_referencias')
            ->where('user_id', $userId)
            ->where('referencia', $referencia)
            ->exists();
    }

    /**
     * Dentro de una transacción. Si algo falla lanza excepción y se deshace todo,
     * incluida la fila de referencia (así un reintento tras reponer stock sí procesa).
     * El stock que se descuenta es el de la sucursal configurada en ECOMMERCE_SUCURSAL_ID.
     */
    private function descontar($usuario, string $referencia, array $pedido, ?array $cliente, array $extras): void
    {
        $sucursalId = (int) config('ecommerce.sucursal_id');
        if ($sucursalId <= 0) {
            // Falla cerrada: sin sucursal configurada no se descuenta nada.
            throw new VentaRechazada('sin_stock', array_map(function ($codigo) {
                return ['codigo_barras' => $codigo, 'disponible' => 0];
            }, array_keys($pedido)));
        }

        try {
            DB::table('api_ventas_referencias')->insert($extras + [
                'user_id' => $usuario->id,
                'referencia' => $referencia,
                'created_at' => now(),
                'cliente_tipo_documento' => $cliente ? self::CODIGO_DOC[$cliente['tipo_documento']] : null,
                'cliente_documento' => $cliente['numero_documento'] ?? null,
                'cliente_nombre' => $cliente ? mb_substr($cliente['nombre'], 0, 200) : null,
                'cliente_condicion_iva' => $cliente['condicion_iva'] ?? null,
            ]);
        } catch (QueryException $e) {
            if (strpos($e->getMessage(), 'Duplicate entry') !== false
                || strpos($e->getMessage(), 'UNIQUE constraint failed') !== false) {
                throw new ReferenciaDuplicada($referencia);
            }
            throw $e;
        }

        $productos = Producto::whereIn('codigo_barras', array_keys($pedido))
            ->orderBy('codigo_barras')
            ->lockForUpdate()
            ->get()
            ->keyBy('codigo_barras');

        $filas = Stock::where('sucursal_id', $sucursalId)
            ->whereIn('productos_id', $productos->pluck('id')->all())
            ->orderBy('productos_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('productos_id');

        $faltantes = [];
        $desconocido = false;
        $sinPrecio = [];
        $noOnline = [];
        // Precio de cada código al momento de vender: precio_unidad + recargo online, al entero.
        $recargo = Precio::recargoOnline();
        $precios = [];
        foreach ($pedido as $codigo => $cantidad) {
            $producto = $productos->get($codigo);
            if ($producto === null) {
                $desconocido = true;
                $faltantes[] = ['codigo_barras' => $codigo, 'disponible' => 0];
                continue;
            }
            if ((int) $producto->venta_online !== 1) {
                $noOnline[] = ['codigo_barras' => $codigo, 'disponible' => 0];
                continue;
            }
            $precios[$codigo] = Precio::online($producto->precio_unidad, $recargo);
            if ($precios[$codigo] === null) {
                $sinPrecio[] = ['codigo_barras' => $codigo, 'disponible' => 0];
                continue;
            }
            $disponible = $filas->has($producto->id) ? (int) $filas[$producto->id]->stock : 0;
            if ($disponible < $cantidad) {
                $faltantes[] = ['codigo_barras' => $codigo, 'disponible' => $disponible];
            }
        }
        // Un código inexistente manda sobre el resto (mismo contrato que antes).
        if ($noOnline && !$desconocido) {
            throw new VentaRechazada('no_disponible_online', $noOnline);
        }
        if ($sinPrecio && !$desconocido) {
            throw new VentaRechazada('precio_invalido', $sinPrecio);
        }
        if ($faltantes) {
            throw new VentaRechazada($desconocido ? 'codigo_desconocido' : 'sin_stock', $faltantes);
        }

        foreach ($pedido as $codigo => $cantidad) {
            $producto = $productos->get($codigo);
            $fila = $filas[$producto->id];
            $anterior = (int) $fila->stock;
            $fila->stock = $anterior - $cantidad;
            $fila->save();

            // Renglón en `ventas` (estado 1 = sin facturar) para que aparezca en reportes y se facture.
            DB::table('ventas')->insert([
                'productos_id' => $producto->id,
                'cantidad' => $cantidad,
                // Precio online (con recargo): es lo que cobró la web y lo que se factura.
                'precio' => $precios[$codigo],
                'costo' => (string) $producto->costo,
                'fecha' => now()->format('Y-m-d H:i:s'),
                'usuario' => mb_substr('API e-commerce', 0, 100),
                'sucursal_id' => $sucursalId,
                'estado' => 1,
                'factura_id' => null,
                'tipo_pago' => null,
                'lista_precio' => 1,
                'descuento' => 0,
                'referencia_api' => $referencia,
            ]);

            $log = new Stock_log();
            $log->productos_id = $producto->id;
            $log->sucursal_id = $sucursalId;
            $log->stock_anterior = $anterior;
            $log->stock_minimo_anterior = $fila->stock_minimo;
            $log->stock = $fila->stock;
            $log->stock_minimo = $fila->stock_minimo;
            $log->usuario = mb_substr('API e-commerce: ' . $usuario->name, 0, 200);
            $log->tipo_operacion = 'Venta e-commerce';
            $log->barra = $codigo;
            $log->created_at = now();
            $log->updated_at = now();
            $log->save();
        }
    }
}
