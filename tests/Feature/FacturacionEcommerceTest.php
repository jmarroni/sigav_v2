<?php

namespace Tests\Feature;

use App\Exceptions\VentaRechazada;
use App\Facturacion\EmisorComprobanteAfip;
use App\Facturacion\FacturacionEcommerce;
use App\Facturacion\RegeneradorPdfFactura;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FacturacionEcommerceTest extends TestCase
{
    use RefreshDatabase;

    private const SUCURSAL = 1;

    /** @var array<int, array> datos que recibió el emisor AFIP */
    public $emitidos = [];

    /** @var \Throwable|null si está seteado, el emisor falla con esta excepción */
    public $falloAfip = null;

    /** @var bool si es true, la generación del PDF falla */
    public $falloPdf = false;

    /** @var string|null carpeta temporal con el layout de prueba */
    private $vistasDePrueba = null;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('sucursales', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre');
            $t->integer('pto_vta')->nullable();
        });
        Schema::create('ventas', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('productos_id');
            $t->integer('cantidad');
            $t->string('precio');
            $t->string('costo');
            $t->string('fecha');
            $t->string('usuario');
            $t->integer('sucursal_id');
            $t->integer('estado')->nullable();
            $t->integer('factura_id')->nullable();
            $t->integer('tipo_pago')->nullable();
            $t->integer('lista_precio')->nullable();
            $t->decimal('descuento', 5, 2)->default(0);
            $t->string('referencia_api', 100)->nullable();
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->increments('id');
            $t->string('codigo_barras')->nullable();
            $t->string('nombre');
        });
        Schema::create('stock', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('productos_id');
            $t->integer('sucursal_id');
            $t->integer('stock')->default(0);
            $t->integer('stock_minimo')->default(0);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('stock_logs', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('productos_id')->nullable();
            $t->integer('sucursal_id')->nullable();
            $t->integer('stock_anterior')->nullable();
            $t->integer('stock_minimo_anterior')->nullable();
            $t->integer('stock')->nullable();
            $t->integer('stock_minimo')->nullable();
            $t->string('usuario')->nullable();
            $t->string('tipo_operacion')->nullable();
            $t->string('barra')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id');
            $t->string('usuario');
            $t->string('clave')->nullable();
            $t->integer('rol_id');
            $t->string('nombre')->nullable();
            $t->string('apellido')->nullable();
        });
        Schema::create('factura', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('sucursal_id');
            $t->string('fecha');
            $t->string('usuario');
            $t->string('numero');
            $t->string('cae')->nullable();
            $t->string('fechacae')->nullable();
            $t->string('total');
            $t->string('pdf')->nullable();
            $t->integer('presupuesto')->default(0);
            $t->integer('nro_presupuesto')->default(0);
            $t->string('nombre')->nullable();
            $t->string('direccion')->nullable();
            $t->string('documento')->nullable();
            $t->string('tipo_documento')->nullable();
            $t->string('iva')->nullable();
            $t->decimal('descuento_total', 5, 2)->default(0);
        });

        DB::table('sucursales')->insert(['id' => self::SUCURSAL, 'nombre' => 'e-commerce', 'pto_vta' => 20]);
        // afip_config la crea una migración del proyecto: sólo se carga el entorno activo.
        DB::table('afip_config')->insert(['entorno' => 'prod', 'activo' => true, 'comprobante' => 11]);
        DB::table('productos')->insert([
            ['id' => 1, 'codigo_barras' => 'MATE-01', 'nombre' => 'Mate'],
            ['id' => 2, 'codigo_barras' => 'LLAV-02', 'nombre' => 'Llaveros'],
        ]);
        // Stock que quedó en la sucursal e-commerce después de las ventas de los pedidos de prueba.
        DB::table('stock')->insert([
            ['productos_id' => 1, 'sucursal_id' => self::SUCURSAL, 'stock' => 3, 'stock_minimo' => 1],
            ['productos_id' => 2, 'sucursal_id' => self::SUCURSAL, 'stock' => 0, 'stock_minimo' => 0],
            ['productos_id' => 1, 'sucursal_id' => 99, 'stock' => 50, 'stock_minimo' => 0],
        ]);

        config(['ecommerce.sucursal_id' => self::SUCURSAL]);

        $test = $this;
        $this->app->instance(EmisorComprobanteAfip::class, new class($test) extends EmisorComprobanteAfip {
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function emitir(array $data): array
            {
                $this->test->registrarEmision($data);
                return ['CAE' => '74111111111111', 'CAEFchVto' => '2026-11-07', 'voucher_number' => 12];
            }
        });
        $this->app->instance(RegeneradorPdfFactura::class, new class($test) extends RegeneradorPdfFactura {
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function regenerar($factura, ?string $fechaEmision = null): string
            {
                if ($this->test->falloPdf) {
                    throw new \RuntimeException('pdf roto');
                }
                return '';
            }
        });
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['kiosco'], $_COOKIE['rol']);
        if ($this->vistasDePrueba !== null) {
            exec('rm -rf '.escapeshellarg($this->vistasDePrueba));
        }
        parent::tearDown();
    }

    /** Llamado por el doble del emisor. */
    public function registrarEmision(array $data): void
    {
        $this->emitidos[] = $data;
        if ($this->falloAfip) {
            throw $this->falloAfip;
        }
    }

    /**
     * Pedido con dos renglones: 2 × 60000.00 + 1 × 15000.00 = 135000.00.
     */
    private function pedido(string $referencia = 'PED-1', array $cliente = [], ?string $fecha = null): int
    {
        $fecha = $fecha ?? now()->toDateTimeString();
        $id = DB::table('api_ventas_referencias')->insertGetId(array_merge([
            'user_id' => 1, 'referencia' => $referencia, 'created_at' => $fecha,
        ], $cliente));
        DB::table('ventas')->insert([
            ['productos_id' => 1, 'cantidad' => 2, 'precio' => '60000.00', 'costo' => '400', 'fecha' => $fecha,
                'usuario' => 'API e-commerce', 'sucursal_id' => self::SUCURSAL, 'estado' => 1, 'lista_precio' => 1, 'referencia_api' => $referencia],
            ['productos_id' => 2, 'cantidad' => 1, 'precio' => '15000.00', 'costo' => '90', 'fecha' => $fecha,
                'usuario' => 'API e-commerce', 'sucursal_id' => self::SUCURSAL, 'estado' => 1, 'lista_precio' => 1, 'referencia_api' => $referencia],
        ]);

        return $id;
    }

    private function facturar(int $pedidoId): array
    {
        return app(FacturacionEcommerce::class)->facturar($pedidoId);
    }

    /** @test */
    public function factura_el_pedido_como_factura_c_a_consumidor_final()
    {
        $id = $this->pedido();

        $r = $this->facturar($id);

        $this->assertCount(1, $this->emitidos);
        $data = $this->emitidos[0];
        $this->assertSame(11, $data['CbteTipo']);
        $this->assertSame(20, $data['PtoVta']);
        $this->assertSame(99, $data['DocTipo']);
        $this->assertSame(0, $data['DocNro']);
        $this->assertSame(5, $data['CondicionIVAReceptorId']);
        $this->assertSame('135000.00', $data['ImpTotal']);
        $this->assertSame('135000.00', $data['ImpNeto']);
        $this->assertSame(0, $data['ImpIVA']);

        $this->assertDatabaseHas('factura', [
            'id' => $r['factura_id'], 'sucursal_id' => self::SUCURSAL, 'numero' => '000012',
            'cae' => '74111111111111', 'total' => '135000.00', 'nombre' => 'CONSUMIDOR FINAL',
            'pdf' => '/facturas/20_74111111111111_000012.pdf',
        ]);
        $this->assertSame(2, DB::table('ventas')->where('factura_id', $r['factura_id'])->where('estado', 2)->count());
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'factura_id' => $r['factura_id'], 'facturando_at' => null]);
        $this->assertNull($r['aviso']);
    }

    /** @test */
    public function con_cliente_usa_su_documento_y_su_condicion_iva()
    {
        $this->pedido('PED-2', [
            'cliente_tipo_documento' => '80', 'cliente_documento' => '20123456786',
            'cliente_nombre' => 'Juan Perez', 'cliente_condicion_iva' => 1,
        ]);
        $id = DB::table('api_ventas_referencias')->where('referencia', 'PED-2')->value('id');

        $this->facturar($id);

        $this->assertSame(80, $this->emitidos[0]['DocTipo']);
        $this->assertSame(20123456786, $this->emitidos[0]['DocNro']);
        $this->assertSame(1, $this->emitidos[0]['CondicionIVAReceptorId']);
        $this->assertDatabaseHas('factura', ['nombre' => 'Juan Perez', 'documento' => '20123456786', 'tipo_documento' => '80']);
    }

    /** @test */
    public function sin_punto_de_venta_no_llama_a_afip_y_no_deja_bloqueo()
    {
        DB::table('sucursales')->where('id', self::SUCURSAL)->update(['pto_vta' => 0]);
        $id = $this->pedido();

        try {
            $this->facturar($id);
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('punto de venta', $e->getMessage());
        }

        $this->assertCount(0, $this->emitidos);
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'facturando_at' => null]);
    }

    /** @test */
    public function un_pedido_ya_facturado_no_se_factura_otra_vez()
    {
        $id = $this->pedido();
        $this->facturar($id);

        $this->expectException(\RuntimeException::class);
        $this->facturar($id);
    }

    /** @test */
    public function si_afip_falla_no_guarda_factura_y_deja_el_bloqueo_para_verificar()
    {
        $id = $this->pedido();
        $this->falloAfip = new \RuntimeException('timeout de AFIP');

        try {
            $this->facturar($id);
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no confirmó', $e->getMessage());
        }

        $this->assertSame(0, DB::table('factura')->count());
        $this->assertSame(0, DB::table('ventas')->where('estado', 2)->count());
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'factura_id' => null]);
        $this->assertNotNull(DB::table('api_ventas_referencias')->where('id', $id)->value('facturando_at'));

        // Mientras esté bloqueado no se reintenta sin revisar.
        $this->falloAfip = null;
        try {
            $this->facturar($id);
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bloqueado', $e->getMessage());
        }
        $this->assertCount(1, $this->emitidos);

        // Revisado en AFIP y confirmado que no se emitió: se libera y se puede facturar.
        app(FacturacionEcommerce::class)->liberar($id);
        $this->facturar($id);
        $this->assertCount(2, $this->emitidos);
    }

    /** @test */
    public function si_falla_el_pdf_la_factura_queda_guardada_con_aviso()
    {
        $id = $this->pedido();
        $this->falloPdf = true;

        $r = $this->facturar($id);

        $this->assertDatabaseHas('factura', ['id' => $r['factura_id']]);
        $this->assertNotNull($r['aviso']);
    }

    /** @test */
    public function el_listado_muestra_total_renglones_y_estado()
    {
        $facturado = $this->pedido('PED-A');
        $this->pedido('PED-B');
        $this->facturar($facturado);

        $pedidos = collect(app(FacturacionEcommerce::class)->pedidos())->keyBy('referencia');

        $this->assertSame('135.000,00', $pedidos['PED-B']['total']);
        $this->assertSame(['2 × Mate', '1 × Llaveros'], $pedidos['PED-B']['renglones']);
        $this->assertFalse($pedidos['PED-B']['facturado']);
        $this->assertTrue($pedidos['PED-A']['facturado']);
    }
    private function anular(int $pedidoId, string $motivo = 'El comprador canceló', string $usuario = 'operador'): void
    {
        app(FacturacionEcommerce::class)->anular($pedidoId, $motivo, $usuario);
    }

    private function stockEcommerce(int $productoId): int
    {
        return (int) DB::table('stock')->where('productos_id', $productoId)->where('sucursal_id', self::SUCURSAL)->value('stock');
    }

    /** Sesión Laravel + cookie legacy de un usuario con el rol dado (mismo patrón que RegenerarPdfFacturaControllerTest). */
    private function logueadoConRol(int $rol): self
    {
        config(['app.legacy_semilla' => 'semilla-de-test']);
        DB::table('usuarios')->insert(['usuario' => 'operador', 'rol_id' => $rol]);
        $_COOKIE['kiosco'] = 'operador';
        $_COOKIE['rol'] = sha1('semilla-de-test'.$rol.'semilla-de-test');
        $sesion = User::create(['name' => 'op', 'email' => 'operador@legacy.local', 'password' => bcrypt('x')]);

        return $this->actingAs($sesion);
    }

    /**
     * El layout real arma el menú legacy con mysqli: en los tests se reemplaza por
     * uno mínimo que sólo muestra la sección, para poder revisar el HTML de la pantalla.
     */
    private function conLayoutDePrueba(): void
    {
        $dir = $this->vistasDePrueba = sys_get_temp_dir().'/vistas_ecommerce_'.uniqid();
        mkdir($dir.'/layout', 0777, true);
        file_put_contents($dir.'/layout/layout.blade.php', "@yield('body')");
        $this->app['view']->getFinder()->prependLocation($dir);
    }

    /** @test */
    public function anular_devuelve_el_stock_registra_el_log_y_marca_los_renglones()
    {
        $id = $this->pedido();

        $this->anular($id, 'El comprador canceló', 'operador');

        $this->assertSame(5, $this->stockEcommerce(1));
        $this->assertSame(1, $this->stockEcommerce(2));
        $this->assertSame(50, (int) DB::table('stock')->where('productos_id', 1)->where('sucursal_id', 99)->value('stock'), 'no toca otras sucursales');
        $this->assertDatabaseHas('stock_logs', [
            'productos_id' => 1, 'sucursal_id' => self::SUCURSAL, 'stock_anterior' => 3, 'stock' => 5,
            'stock_minimo_anterior' => 1, 'stock_minimo' => 1,
            'tipo_operacion' => 'Anulación venta e-commerce', 'barra' => 'MATE-01',
        ]);
        $this->assertDatabaseHas('stock_logs', [
            'productos_id' => 2, 'stock_anterior' => 0, 'stock' => 1, 'tipo_operacion' => 'Anulación venta e-commerce',
        ]);
        $this->assertSame(2, DB::table('ventas')->where('referencia_api', 'PED-1')
            ->where('estado', FacturacionEcommerce::ESTADO_VENTA_ANULADA)->whereNull('factura_id')->count());
        $pedido = DB::table('api_ventas_referencias')->where('id', $id)->first();
        $this->assertNotNull($pedido->anulado_at);
        $this->assertSame('operador', $pedido->anulado_por);
        $this->assertSame('El comprador canceló', $pedido->anulado_motivo);
    }

    /** @test */
    public function un_pedido_anulado_no_se_puede_facturar()
    {
        $id = $this->pedido();
        $this->anular($id);

        try {
            $this->facturar($id);
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('anulado', $e->getMessage());
        }

        $this->assertCount(0, $this->emitidos);
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'facturando_at' => null, 'factura_id' => null]);
    }

    /** @test */
    public function un_pedido_anulado_avisa_que_esta_anulado_aunque_falte_el_punto_de_venta()
    {
        $id = $this->pedido();
        $this->anular($id);
        DB::table('sucursales')->where('id', self::SUCURSAL)->update(['pto_vta' => 0]);

        try {
            $this->facturar($id);
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('anulado', $e->getMessage());
        }
    }

    /** @test */
    public function no_se_puede_anular_un_pedido_facturado()
    {
        $id = $this->pedido();
        $this->facturar($id);

        try {
            $this->anular($id);
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('facturado', $e->getMessage());
        }

        $this->assertSame(3, $this->stockEcommerce(1));
        $this->assertSame(0, DB::table('stock_logs')->count());
        $this->assertSame(2, DB::table('ventas')->where('estado', 2)->count());
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'anulado_at' => null]);
    }

    /** @test */
    public function no_se_puede_anular_un_pedido_bloqueado_facturandose()
    {
        $id = $this->pedido();
        DB::table('api_ventas_referencias')->where('id', $id)->update(['facturando_at' => now()]);

        try {
            $this->anular($id);
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bloqueado', $e->getMessage());
        }

        $this->assertSame(3, $this->stockEcommerce(1));
        $this->assertSame(2, DB::table('ventas')->where('estado', 1)->count());
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'anulado_at' => null]);
    }

    /** @test */
    public function anular_dos_veces_no_devuelve_el_stock_dos_veces()
    {
        $id = $this->pedido();
        $this->anular($id, 'primera', 'operador');

        try {
            $this->anular($id, 'segunda', 'otro');
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('anulado', $e->getMessage());
        }

        $this->assertSame(5, $this->stockEcommerce(1));
        $this->assertSame(1, $this->stockEcommerce(2));
        $this->assertSame(2, DB::table('stock_logs')->count());
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'anulado_por' => 'operador', 'anulado_motivo' => 'primera']);
    }

    /** @test */
    public function anular_exige_un_motivo()
    {
        $id = $this->pedido();

        try {
            $this->anular($id, '  ab ');
            $this->fail('debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('motivo', $e->getMessage());
        }

        $this->assertSame(3, $this->stockEcommerce(1));
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'anulado_at' => null]);
    }

    /** @test */
    public function el_listado_filtra_por_estado()
    {
        $facturado = $this->pedido('PED-F');
        $anulado = $this->pedido('PED-A');
        $this->pedido('PED-S');
        $this->facturar($facturado);
        $this->anular($anulado);

        $refs = function (array $filtros) {
            return collect(app(FacturacionEcommerce::class)->pedidos($filtros))->pluck('referencia')->sort()->values()->all();
        };

        $this->assertSame(['PED-S'], $refs(['estado' => 'sin_facturar']));
        $this->assertSame(['PED-F'], $refs(['estado' => 'facturado']));
        $this->assertSame(['PED-A'], $refs(['estado' => 'anulado']));
        $this->assertSame(['PED-A', 'PED-F', 'PED-S'], $refs(['estado' => 'todos']));

        $pedidoAnulado = collect(app(FacturacionEcommerce::class)->pedidos(['estado' => 'anulado']))->first();
        $this->assertTrue($pedidoAnulado['anulado']);
        $this->assertFalse($pedidoAnulado['facturado']);
    }

    /** @test */
    public function el_listado_filtra_por_fecha_del_pedido()
    {
        $this->pedido('PED-OCT', [], '2026-10-15 10:00:00');
        $this->pedido('PED-NOV', [], '2026-11-20 23:30:00');
        $this->pedido('PED-DIC', [], '2026-12-01 00:10:00');

        $pedidos = app(FacturacionEcommerce::class)->pedidos(['estado' => 'todos', 'desde' => '2026-11-01', 'hasta' => '2026-11-20']);

        $this->assertSame(['PED-NOV'], collect($pedidos)->pluck('referencia')->all());
    }

    /** @test */
    public function la_pantalla_lista_sin_facturar_por_defecto_y_acepta_filtros()
    {
        $this->conLayoutDePrueba();
        $anulado = $this->pedido('PED-ANU');
        $this->pedido('PED-PEND', ['envio_costo' => '15461.13']);
        $this->anular($anulado);

        $this->logueadoConRol(4)->get('/ventas-ecommerce')
            ->assertOk()
            ->assertSee('PED-PEND')
            ->assertDontSee('PED-ANU')
            ->assertSee('15.461,13');

        $this->get('/ventas-ecommerce?estado=anulado')
            ->assertOk()
            ->assertSee('PED-ANU')
            ->assertDontSee('PED-PEND')
            ->assertSee('href="/ventas-ecommerce/'.$anulado.'"', false);

        // Filtros inválidos no rompen la pantalla: avisan y usan los valores por defecto.
        $this->get('/ventas-ecommerce?estado=cualquiera&desde=31-02-2026')
            ->assertOk()
            ->assertSee('Filtros inválidos')
            ->assertSee('PED-PEND');
    }

    /** @test */
    public function el_detalle_muestra_comprador_envio_pago_renglones_y_avisa_diferencias()
    {
        $this->conLayoutDePrueba();
        $id = $this->pedido('PED-D', [
            'cliente_tipo_documento' => '96', 'cliente_documento' => '30111222', 'cliente_nombre' => 'Ana Pérez',
            'cliente_condicion_iva' => 4,
            'contacto_email' => 'ana@example.com', 'contacto_telefono' => '2944123456',
            'envio_costo' => '15461.13', 'envio_transportista' => 'Via Cargo', 'envio_modalidad' => 'domicilio',
            'envio_direccion' => 'Mitre 123', 'envio_ciudad' => 'Viedma', 'envio_provincia' => 'Río Negro', 'envio_codigo_postal' => '8500',
            // 135000 SIGAV + 15461.13 envío = 150461.13; la web informa otra cosa.
            'total_cobrado' => '148461.13', 'pagado_at' => '2026-11-26 17:00:00', 'medio_pago' => 'Visa crédito',
        ]);

        $this->logueadoConRol(4)->get('/ventas-ecommerce/'.$id)
            ->assertOk()
            ->assertSee('PED-D')
            ->assertSee('Ana Pérez')
            ->assertSee('30111222')
            ->assertSee('Consumidor final')
            ->assertSee('ana@example.com')
            ->assertSee('2944123456')
            ->assertSee('Via Cargo')
            ->assertSee('Mitre 123')
            ->assertSee('15.461,13')
            ->assertSee('148.461,13')
            ->assertSee('Visa crédito')
            ->assertSee('MATE-01')
            ->assertSee('Llaveros')
            ->assertSee('120.000,00')
            ->assertSee('135.000,00')
            ->assertSee('no coincide')
            ->assertSee('/ventas-ecommerce/'.$id.'/facturar', false)
            ->assertSee('/ventas-ecommerce/'.$id.'/anular', false);
    }

    /** @test */
    public function el_detalle_de_un_anulado_muestra_motivo_y_no_ofrece_acciones()
    {
        $this->conLayoutDePrueba();
        $id = $this->pedido('PED-X', ['total_cobrado' => '135000.00']);
        $this->anular($id, 'Pago rechazado', 'cajera');

        $this->logueadoConRol(4)->get('/ventas-ecommerce/'.$id)
            ->assertOk()
            ->assertSee('Anulado')
            ->assertSee('Pago rechazado')
            ->assertSee('cajera')
            ->assertDontSee('no coincide')
            ->assertDontSee('/ventas-ecommerce/'.$id.'/facturar', false)
            ->assertDontSee('/ventas-ecommerce/'.$id.'/anular', false);
    }

    /** @test */
    public function un_pedido_inexistente_da_404()
    {
        $this->logueadoConRol(4)->get('/ventas-ecommerce/999')->assertNotFound();
    }

    /** @test */
    public function con_rol_insuficiente_no_ve_ni_anula()
    {
        $id = $this->pedido();

        $this->logueadoConRol(3)->get('/ventas-ecommerce/'.$id)->assertStatus(403);
        $this->get('/ventas-ecommerce')->assertStatus(403);
        $this->post('/ventas-ecommerce/'.$id.'/anular', ['motivo' => 'no corresponde'])->assertStatus(403);

        $this->assertSame(3, $this->stockEcommerce(1));
        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'anulado_at' => null]);
    }

    /** @test */
    public function anular_desde_la_pantalla_guarda_quien_y_vuelve_al_detalle()
    {
        $id = $this->pedido();

        $this->logueadoConRol(4)->post('/ventas-ecommerce/'.$id.'/anular', ['motivo' => 'Sin stock real'])
            ->assertRedirect('/ventas-ecommerce/'.$id)
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'anulado_por' => 'operador', 'anulado_motivo' => 'Sin stock real']);
        $this->assertSame(5, $this->stockEcommerce(1));
    }

    /** @test */
    public function anular_desde_la_pantalla_sin_motivo_no_anula()
    {
        $id = $this->pedido();

        $this->logueadoConRol(4)->post('/ventas-ecommerce/'.$id.'/anular', ['motivo' => ''])
            ->assertRedirect()
            ->assertSessionHasErrors('motivo');

        $this->assertDatabaseHas('api_ventas_referencias', ['id' => $id, 'anulado_at' => null]);
        $this->assertSame(3, $this->stockEcommerce(1));
    }
}
