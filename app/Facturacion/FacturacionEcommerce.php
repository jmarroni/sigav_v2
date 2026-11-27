<?php

namespace App\Facturacion;

use App\Models\AfipConfig;
use App\Models\Factura;
use App\Models\Stock;
use App\Models\Stock_log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Factura un pedido del e-commerce (un comprobante por pedido, Factura C).
 *
 * No toca carrito ni stock: el stock ya se descontó al recibir la venta. Sólo
 * pide el comprobante a AFIP, guarda `factura`, marca los renglones de `ventas`
 * como facturados (estado 2) y genera el PDF con RegeneradorPdfFactura.
 *
 * Seguridad ante reintentos: un pedido tiene un bloqueo (facturando_at) que se
 * toma antes de llamar a AFIP. Si AFIP responde con error se libera; si la
 * llamada queda en duda (timeout) el bloqueo se mantiene: puede que AFIP ya haya
 * autorizado el comprobante y un reintento emitiría otro.
 *
 * Anulación: un pedido sin facturar y sin bloqueo se puede anular. Se devuelve el
 * stock a la sucursal e-commerce y los renglones quedan en ESTADO_VENTA_ANULADA.
 * Facturar y anular se excluyen con UPDATE condicionales sobre la misma fila del
 * pedido (facturando_at / anulado_at): el que llega segundo no reclama nada.
 */
class FacturacionEcommerce
{
    /**
     * Estado de `ventas` para un renglón de un pedido e-commerce anulado.
     *
     * Valores que ya usa el código legacy (public/migration.php, ventas_post.php,
     * facturar.php, devoluciones.php): 1 = sin facturar, 2 = facturado,
     * 3 = venta de mostrador sin factura electrónica (¡es una venta real!),
     * 5 = resto de venta cerrado/descartado por facturar.php y devoluciones.php.
     * El 3 NO sirve para anular (facturar.php toma los estado 3 del día y
     * devoluciones.php los pasa a 5). El 4 no lo usa nadie: se toma para anulación.
     */
    public const ESTADO_VENTA_ANULADA = 4;

    /** Estados del filtro del listado. */
    public const FILTROS_ESTADO = ['sin_facturar', 'facturado', 'anulado', 'todos'];

    /** Tope de pedidos por listado: la tabla crece con cada venta de la web. */
    public const LIMITE_LISTADO = 200;

    private const TIPO_DOCUMENTO = ['80' => 'CUIT', '96' => 'DNI'];

    private const CONDICION_IVA = [
        1 => 'Responsable inscripto', 2 => 'Monotributo', 3 => 'Exento', 4 => 'Consumidor final',
    ];

    /** @var EmisorComprobanteAfip */
    private $emisor;

    /** @var RegeneradorPdfFactura */
    private $pdf;

    public function __construct(EmisorComprobanteAfip $emisor, RegeneradorPdfFactura $pdf)
    {
        $this->emisor = $emisor;
        $this->pdf = $pdf;
    }

    /**
     * @return array{factura_id:int, numero:string, cae:string, aviso:?string}
     * @throws \RuntimeException con un motivo legible para el operador
     */
    public function facturar(int $pedidoId): array
    {
        // Primero lo que dice el pedido y después la configuración: a quien
        // aprieta "Facturar" en un pedido anulado le sirve saber eso, no que
        // falta el punto de venta.
        $pedido = DB::table('api_ventas_referencias')->where('id', $pedidoId)->first();
        if ($pedido === null) {
            throw new \RuntimeException('el pedido no existe.');
        }
        if ($pedido->factura_id) {
            throw new \RuntimeException('el pedido ya está facturado.');
        }
        if ($pedido->anulado_at) {
            throw new \RuntimeException('el pedido está anulado: el stock ya se devolvió y no se puede facturar.');
        }

        $sucursalId = (int) config('ecommerce.sucursal_id');
        $sucursal = $sucursalId > 0 ? DB::table('sucursales')->where('id', $sucursalId)->first() : null;
        if ($sucursal === null) {
            throw new \RuntimeException('no hay sucursal e-commerce configurada (ECOMMERCE_SUCURSAL_ID).');
        }
        $ptoVta = (int) $sucursal->pto_vta;
        if ($ptoVta <= 0) {
            throw new \RuntimeException('la sucursal e-commerce no tiene punto de venta AFIP cargado.');
        }

        // whereNull('anulado_at'): si se anuló entre la lectura y acá, no se reclama.
        $reclamado = DB::table('api_ventas_referencias')
            ->where('id', $pedidoId)
            ->whereNull('factura_id')
            ->whereNull('facturando_at')
            ->whereNull('anulado_at')
            ->update(['facturando_at' => now()]);
        if ($reclamado !== 1) {
            if (DB::table('api_ventas_referencias')->where('id', $pedidoId)->whereNotNull('anulado_at')->exists()) {
                throw new \RuntimeException('el pedido está anulado: el stock ya se devolvió y no se puede facturar.');
            }
            throw new \RuntimeException('el pedido se está facturando o quedó bloqueado: revisá en AFIP antes de liberarlo.');
        }

        // Desde acá, cualquier error de validación libera el bloqueo (todavía no se llamó a AFIP).
        try {
            $lineas = DB::table('ventas')
                ->where('referencia_api', $pedido->referencia)
                ->where('sucursal_id', $sucursalId)
                ->where('estado', 1)
                ->whereNull('factura_id')
                ->orderBy('id')
                ->get();
            if ($lineas->isEmpty()) {
                throw new \RuntimeException('el pedido no tiene renglones sin facturar.');
            }

            $totalCentavos = 0;
            foreach ($lineas as $linea) {
                $totalCentavos += (int) round((float) $linea->precio * 100) * (int) $linea->cantidad;
            }
            if ($totalCentavos <= 0) {
                throw new \RuntimeException('el total del pedido es cero.');
            }
            $total = number_format($totalCentavos / 100, 2, '.', '');

            $config = AfipConfig::activa();
            if ($config === null) {
                throw new \RuntimeException('no hay entorno AFIP activo.');
            }
            $cbteTipo = (int) $config->comprobante;
            if ($cbteTipo !== 11) {
                throw new \RuntimeException('la facturación del e-commerce sólo emite Factura C (tipo 11).');
            }

            $conDocumento = $pedido->cliente_tipo_documento !== null;
            $docTipo = $conDocumento ? (int) $pedido->cliente_tipo_documento : 99;
            $docNro = $conDocumento ? (int) $pedido->cliente_documento : 0;
            $condicionIva = $pedido->cliente_condicion_iva ?? 4;

            $data = [
                'CantReg' => 1,
                'PtoVta' => $ptoVta,
                'CbteTipo' => $cbteTipo,
                'Concepto' => 1,
                'DocTipo' => $docTipo,
                'DocNro' => $docNro,
                'CbteFch' => now()->format('Ymd'),
                'ImpTotal' => $total,
                'ImpTotConc' => 0,
                'ImpNeto' => $total,
                'ImpOpEx' => 0,
                'ImpIVA' => 0,
                'ImpTrib' => 0,
                'MonId' => 'PES',
                'MonCotiz' => 1,
                'CondicionIVAReceptorId' => $this->condicionReceptor((int) $condicionIva),
            ];
        } catch (\RuntimeException $e) {
            $this->liberar($pedidoId);
            throw $e;
        }

        try {
            $res = $this->emisor->emitir($data);
        } catch (\Throwable $e) {
            // Duda: no se libera. Ver el docblock de la clase.
            report($e);
            throw new \RuntimeException('AFIP no confirmó la factura del pedido (pedido '.$pedido->referencia.'). Verificá en AFIP si se emitió antes de liberar el bloqueo.');
        }

        $numero = str_pad((string) $res['voucher_number'], 6, '0', STR_PAD_LEFT);
        $pdfRuta = '/facturas/'.$ptoVta.'_'.$res['CAE'].'_'.$numero.'.pdf';
        $ids = $lineas->pluck('id')->all();

        try {
            $facturaId = DB::transaction(function () use ($sucursalId, $numero, $res, $total, $pdfRuta, $docNro, $docTipo, $condicionIva, $pedido, $ids, $pedidoId) {
                $facturaId = DB::table('factura')->insertGetId([
                    'sucursal_id' => $sucursalId,
                    'fecha' => now()->format('Y-m-d H:i:s'),
                    'usuario' => 'API e-commerce',
                    'numero' => $numero,
                    'cae' => $res['CAE'],
                    'fechacae' => $res['CAEFchVto'],
                    'total' => $total,
                    'pdf' => $pdfRuta,
                    'presupuesto' => 0,
                    'nro_presupuesto' => 0,
                    'nombre' => $pedido->cliente_nombre ?: 'CONSUMIDOR FINAL',
                    'direccion' => '',
                    'documento' => (string) $docNro,
                    'tipo_documento' => (string) $docTipo,
                    'iva' => (string) $condicionIva,
                    'descuento_total' => 0,
                ]);
                DB::table('ventas')->whereIn('id', $ids)->update(['factura_id' => $facturaId, 'estado' => 2]);
                DB::table('api_ventas_referencias')->where('id', $pedidoId)
                    ->update(['factura_id' => $facturaId, 'facturando_at' => null]);

                return $facturaId;
            });
        } catch (\Throwable $e) {
            report($e);
            Log::critical('Factura e-commerce autorizada por AFIP pero no guardada', [
                'pedido' => $pedido->referencia, 'numero' => $numero, 'cae' => $res['CAE'],
            ]);
            throw new \RuntimeException("AFIP autorizó la factura $numero (CAE {$res['CAE']}) pero no se pudo guardar en el sistema. Avisar al administrador; no reintentar.");
        }

        $aviso = null;
        try {
            $this->pdf->regenerar(Factura::find($facturaId));
        } catch (\Throwable $e) {
            report($e);
            $aviso = 'La factura se emitió, pero no se pudo generar el PDF: usá "Regenerar PDF" en el reporte de facturación.';
        }

        return ['factura_id' => $facturaId, 'numero' => $numero, 'cae' => $res['CAE'], 'aviso' => $aviso];
    }

    /** Libera el bloqueo de un pedido que no quedó confirmado en AFIP. */
    public function liberar(int $pedidoId): void
    {
        $n = DB::table('api_ventas_referencias')
            ->where('id', $pedidoId)
            ->whereNull('factura_id')
            ->update(['facturando_at' => null]);
        if ($n !== 1) {
            throw new \RuntimeException('el pedido no existe o ya está facturado.');
        }
    }

    /**
     * Anula un pedido sin facturar: devuelve el stock a la sucursal e-commerce,
     * deja log en stock_logs y marca los renglones como anulados.
     *
     * @throws \RuntimeException con un motivo legible para el operador
     */
    public function anular(int $pedidoId, string $motivo, string $usuario): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) {
            throw new \RuntimeException('indicá el motivo de la anulación (mínimo 3 caracteres).');
        }
        $sucursalId = (int) config('ecommerce.sucursal_id');
        if ($sucursalId <= 0) {
            throw new \RuntimeException('no hay sucursal e-commerce configurada (ECOMMERCE_SUCURSAL_ID).');
        }

        DB::transaction(function () use ($pedidoId, $motivo, $usuario, $sucursalId) {
            $pedido = DB::table('api_ventas_referencias')->where('id', $pedidoId)->lockForUpdate()->first();
            if ($pedido === null) {
                throw new \RuntimeException('el pedido no existe.');
            }
            if ($pedido->factura_id) {
                throw new \RuntimeException('el pedido ya está facturado: para revertirlo hacé una nota de crédito.');
            }
            if ($pedido->anulado_at) {
                throw new \RuntimeException('el pedido ya está anulado.');
            }
            if ($pedido->facturando_at) {
                throw new \RuntimeException('el pedido está bloqueado facturándose: revisá en AFIP y liberalo antes de anular.');
            }

            // Reclamo con UPDATE condicional (como facturar): de dos anulaciones
            // simultáneas sólo una lo consigue, así el stock no se devuelve dos veces.
            $reclamado = DB::table('api_ventas_referencias')
                ->where('id', $pedidoId)
                ->whereNull('factura_id')
                ->whereNull('facturando_at')
                ->whereNull('anulado_at')
                ->update([
                    'anulado_at' => now(),
                    'anulado_por' => mb_substr($usuario, 0, 200),
                    'anulado_motivo' => mb_substr($motivo, 0, 500),
                ]);
            if ($reclamado !== 1) {
                throw new \RuntimeException('el pedido cambió de estado mientras se anulaba: recargá la pantalla.');
            }

            $lineas = DB::table('ventas')
                ->where('referencia_api', $pedido->referencia)
                ->where('sucursal_id', $sucursalId)
                ->where('estado', 1)
                ->whereNull('factura_id')
                ->orderBy('productos_id')
                ->lockForUpdate()
                ->get();
            if ($lineas->isEmpty()) {
                // Se deshace el reclamo: no hay nada que devolver.
                throw new \RuntimeException('el pedido no tiene renglones sin facturar para anular.');
            }

            $this->devolverStock($lineas, $sucursalId, $usuario);

            DB::table('ventas')->whereIn('id', $lineas->pluck('id')->all())
                ->update(['estado' => self::ESTADO_VENTA_ANULADA]);
        });
    }

    /** Devuelve a la sucursal e-commerce lo que descontó cada renglón (mismo log que VentaController). */
    private function devolverStock($lineas, int $sucursalId, string $usuario): void
    {
        $cantidades = [];
        foreach ($lineas as $linea) {
            $cantidades[$linea->productos_id] = ($cantidades[$linea->productos_id] ?? 0) + (int) $linea->cantidad;
        }
        ksort($cantidades);

        $codigos = DB::table('productos')->whereIn('id', array_keys($cantidades))->pluck('codigo_barras', 'id');
        $filas = Stock::where('sucursal_id', $sucursalId)
            ->whereIn('productos_id', array_keys($cantidades))
            ->orderBy('productos_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('productos_id');

        foreach ($cantidades as $productoId => $cantidad) {
            $fila = $filas->get($productoId);
            if ($fila === null) {
                // La fila de stock se borró después de la venta: se recrea para no perder la devolución.
                $fila = new Stock();
                $fila->productos_id = $productoId;
                $fila->sucursal_id = $sucursalId;
                $fila->stock = 0;
                $fila->stock_minimo = 0;
            }
            $anterior = (int) $fila->stock;
            $fila->stock = $anterior + $cantidad;
            $fila->save();

            $log = new Stock_log();
            $log->productos_id = $productoId;
            $log->sucursal_id = $sucursalId;
            $log->stock_anterior = $anterior;
            $log->stock_minimo_anterior = $fila->stock_minimo;
            $log->stock = $fila->stock;
            $log->stock_minimo = $fila->stock_minimo;
            $log->usuario = mb_substr($usuario, 0, 200);
            $log->tipo_operacion = 'Anulación venta e-commerce';
            $log->barra = $codigos[$productoId] ?? null;
            $log->created_at = now();
            $log->updated_at = now();
            $log->save();
        }
    }

    /**
     * Pedidos del e-commerce con sus renglones y total, para la pantalla de facturación.
     *
     * Filtros: estado (FILTROS_ESTADO, por defecto 'todos'), desde / hasta (Y-m-d,
     * sobre la fecha en que llegó el pedido). Trae como mucho $limite pedidos, los
     * más nuevos primero.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pedidos(array $filtros = [], int $limite = self::LIMITE_LISTADO): array
    {
        $sucursalId = (int) config('ecommerce.sucursal_id');
        if ($sucursalId <= 0) {
            return [];
        }

        $consulta = DB::table('api_ventas_referencias as p')
            // Sólo pedidos con renglones en la sucursal e-commerce (como antes).
            ->whereExists(function ($q) use ($sucursalId) {
                $q->select(DB::raw(1))->from('ventas')
                    ->whereColumn('ventas.referencia_api', 'p.referencia')
                    ->where('ventas.sucursal_id', $sucursalId);
            })
            ->orderByDesc('p.id')
            ->limit($limite);

        switch ($filtros['estado'] ?? 'todos') {
            case 'sin_facturar':
                $consulta->whereNull('p.factura_id')->whereNull('p.anulado_at');
                break;
            case 'facturado':
                $consulta->whereNotNull('p.factura_id');
                break;
            case 'anulado':
                $consulta->whereNotNull('p.anulado_at');
                break;
        }
        if (!empty($filtros['desde'])) {
            $consulta->where('p.created_at', '>=', $filtros['desde'].' 00:00:00');
        }
        if (!empty($filtros['hasta'])) {
            $consulta->where('p.created_at', '<=', $filtros['hasta'].' 23:59:59');
        }

        $pedidos = $consulta->get(['p.*']);
        if ($pedidos->isEmpty()) {
            return [];
        }

        $lineas = DB::table('ventas')
            ->join('productos', 'productos.id', '=', 'ventas.productos_id')
            ->where('ventas.sucursal_id', $sucursalId)
            ->whereIn('ventas.referencia_api', $pedidos->pluck('referencia')->all())
            ->orderBy('ventas.id')
            ->get(['ventas.referencia_api', 'ventas.cantidad', 'ventas.precio', 'ventas.fecha', 'productos.nombre']);

        $porReferencia = [];
        foreach ($lineas as $linea) {
            $ref = $linea->referencia_api;
            $porReferencia[$ref]['renglones'][] = $linea->cantidad.' × '.$linea->nombre;
            $porReferencia[$ref]['centavos'] = ($porReferencia[$ref]['centavos'] ?? 0) + $this->centavos($linea);
            $porReferencia[$ref]['fecha'] = $linea->fecha;
        }

        $salida = [];
        foreach ($pedidos as $pedido) {
            $datos = $porReferencia[$pedido->referencia] ?? null;
            if ($datos === null) {
                continue;
            }
            $salida[] = [
                'id' => $pedido->id,
                'referencia' => $pedido->referencia,
                'fecha' => $datos['fecha'],
                'renglones' => $datos['renglones'],
                'total' => $this->pesos($datos['centavos']),
                'envio' => $pedido->envio_costo !== null ? $this->pesos($this->aCentavos($pedido->envio_costo)) : null,
                'cliente' => $pedido->cliente_nombre ?: 'Consumidor final',
                'facturado' => $pedido->factura_id !== null,
                'anulado' => $pedido->anulado_at !== null,
                'bloqueado' => $pedido->facturando_at !== null && $pedido->factura_id === null,
            ];
        }

        return $salida;
    }

    /**
     * Todo lo que muestra la pantalla de detalle de un pedido, o null si no existe.
     *
     * @return array<string, mixed>|null
     */
    public function detalle(int $pedidoId): ?array
    {
        $pedido = DB::table('api_ventas_referencias')->where('id', $pedidoId)->first();
        if ($pedido === null) {
            return null;
        }
        $sucursalId = (int) config('ecommerce.sucursal_id');

        $lineas = DB::table('ventas')
            ->join('productos', 'productos.id', '=', 'ventas.productos_id')
            ->where('ventas.sucursal_id', $sucursalId)
            ->where('ventas.referencia_api', $pedido->referencia)
            ->orderBy('ventas.id')
            ->get(['ventas.cantidad', 'ventas.precio', 'ventas.fecha', 'productos.codigo_barras', 'productos.nombre']);

        $totalCentavos = 0;
        $renglones = [];
        foreach ($lineas as $linea) {
            $subtotal = $this->centavos($linea);
            $totalCentavos += $subtotal;
            $renglones[] = [
                'codigo' => $linea->codigo_barras,
                'producto' => $linea->nombre,
                'cantidad' => (int) $linea->cantidad,
                'precio' => $this->pesos($this->aCentavos($linea->precio)),
                'subtotal' => $this->pesos($subtotal),
            ];
        }

        $envioCentavos = $pedido->envio_costo !== null ? $this->aCentavos($pedido->envio_costo) : null;
        $cobradoCentavos = $pedido->total_cobrado !== null ? $this->aCentavos($pedido->total_cobrado) : null;
        // Aviso, no bloqueo: la web puede haber cobrado con otro precio o recargo.
        $diferencia = $cobradoCentavos !== null && $cobradoCentavos !== $totalCentavos + ($envioCentavos ?? 0);

        $factura = $pedido->factura_id
            ? DB::table('factura')->where('id', $pedido->factura_id)->first(['numero', 'cae', 'fecha'])
            : null;

        if ($pedido->anulado_at) {
            $estado = 'anulado';
        } elseif ($pedido->factura_id) {
            $estado = 'facturado';
        } elseif ($pedido->facturando_at) {
            $estado = 'bloqueado';
        } else {
            $estado = 'sin_facturar';
        }

        return [
            'id' => $pedido->id,
            'referencia' => $pedido->referencia,
            'fecha' => $lineas->isNotEmpty() ? $lineas->first()->fecha : $pedido->created_at,
            'estado' => $estado,
            'comprador' => [
                'nombre' => $pedido->cliente_nombre ?: 'Consumidor final',
                'documento' => $pedido->cliente_documento
                    ? (self::TIPO_DOCUMENTO[$pedido->cliente_tipo_documento] ?? $pedido->cliente_tipo_documento).' '.$pedido->cliente_documento
                    : null,
                'condicion_iva' => self::CONDICION_IVA[(int) ($pedido->cliente_condicion_iva ?? 4)] ?? 'Consumidor final',
            ],
            'contacto' => ['email' => $pedido->contacto_email, 'telefono' => $pedido->contacto_telefono],
            'envio' => [
                'costo' => $envioCentavos !== null ? $this->pesos($envioCentavos) : null,
                'transportista' => $pedido->envio_transportista,
                'modalidad' => $pedido->envio_modalidad,
                'direccion' => $pedido->envio_direccion,
                'ciudad' => $pedido->envio_ciudad,
                'provincia' => $pedido->envio_provincia,
                'codigo_postal' => $pedido->envio_codigo_postal,
            ],
            'pago' => [
                'total' => $cobradoCentavos !== null ? $this->pesos($cobradoCentavos) : null,
                'pagado_at' => $pedido->pagado_at,
                'medio' => $pedido->medio_pago,
            ],
            'renglones' => $renglones,
            'total' => $this->pesos($totalCentavos),
            'total_mas_envio' => $this->pesos($totalCentavos + ($envioCentavos ?? 0)),
            'diferencia' => $diferencia,
            'factura' => $factura,
            'anulacion' => $pedido->anulado_at
                ? ['fecha' => $pedido->anulado_at, 'por' => $pedido->anulado_por, 'motivo' => $pedido->anulado_motivo]
                : null,
        ];
    }

    /** Subtotal de un renglón de `ventas` en centavos (mismo redondeo que facturar). */
    private function centavos($linea): int
    {
        return $this->aCentavos($linea->precio) * (int) $linea->cantidad;
    }

    private function aCentavos($importe): int
    {
        return (int) round((float) $importe * 100);
    }

    private function pesos(int $centavos): string
    {
        return number_format($centavos / 100, 2, ',', '.');
    }

    /** Condición IVA del receptor (RG 5616): mismo mapeo que public/afip_bridge.php. */
    private function condicionReceptor(int $iva): int
    {
        switch ($iva) {
            case 1: return 1;
            case 2: return 6;
            case 3: return 4;
            default: return 5;
        }
    }
}
