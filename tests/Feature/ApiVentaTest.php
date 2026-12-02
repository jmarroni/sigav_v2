<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiVentaTest extends TestCase
{
    use RefreshDatabase;

    private const SUCURSAL_ECOMMERCE = 1;
    private const SUCURSAL_OTRA = 2;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('sucursales', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre');
        });
        Schema::create('relacion_users_sucursales', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('sucursal_id');
            $t->integer('user_id');
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->increments('id');
            $t->string('codigo_barras')->unique();
            $t->string('nombre')->nullable();
            $t->integer('stock')->default(0);
            $t->integer('stock_minimo')->default(0);
            $t->string('precio_unidad')->nullable();
            $t->string('costo')->nullable();
            $t->boolean('venta_online')->default(false);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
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

        $this->artisan('passport:client', ['--personal' => true, '--name' => 'test']);

        config(['ecommerce.sucursal_id' => self::SUCURSAL_ECOMMERCE, 'ecommerce.recargo_online_pct' => 10]);

        DB::table('sucursales')->insert([
            ['id' => self::SUCURSAL_ECOMMERCE, 'nombre' => 'e-commerce'],
            ['id' => self::SUCURSAL_OTRA, 'nombre' => 'Otra'],
        ]);
        // productos.stock global en 0 a propósito: la venta NO debe usarlo.
        DB::table('productos')->insert([
            ['id' => 1, 'codigo_barras' => '13_ACER00076217185', 'nombre' => 'Mate', 'stock' => 0, 'precio_unidad' => '60000.00', 'costo' => '400', 'venta_online' => 1],
            ['id' => 2, 'codigo_barras' => '18_ALAN00084500323', 'nombre' => 'Cuchillo', 'stock' => 0, 'precio_unidad' => '15.000', 'costo' => '90', 'venta_online' => 1],
            ['id' => 30, 'codigo_barras' => '99_SOLO_MOSTRADOR', 'nombre' => 'Poncho', 'stock' => 0, 'precio_unidad' => '9000', 'costo' => '10', 'venta_online' => 0],
        ]);
        DB::table('stock')->insert([
            ['productos_id' => 1, 'sucursal_id' => self::SUCURSAL_ECOMMERCE, 'stock' => 5],
            ['productos_id' => 2, 'sucursal_id' => self::SUCURSAL_ECOMMERCE, 'stock' => 1],
            ['productos_id' => 1, 'sucursal_id' => self::SUCURSAL_OTRA, 'stock' => 100],
            ['productos_id' => 30, 'sucursal_id' => self::SUCURSAL_ECOMMERCE, 'stock' => 9],
        ]);
    }

    private function usuarioApi(): User
    {
        return User::create([
            'name' => 'E-commerce',
            'email' => 'ecom@example.com',
            'password' => bcrypt('clave-segura-123'),
        ]);
    }

    /** Un solo login por test: el segundo login en la misma app de test falla (RequestGuard::attempt). */
    private ?string $token = null;

    private function headers(): array
    {
        if ($this->token === null) {
            $this->token = $this->postJson('/api/auth/login', [
                'email' => 'ecom@example.com',
                'password' => 'clave-segura-123',
            ])->assertOk()->json('access_token');
        }

        return ['Authorization' => 'Bearer ' . $this->token];
    }

    private function venta(string $referencia, array $items)
    {
        return $this->withHeaders($this->headers())
            ->postJson('/api/auth/productos/venta', ['referencia' => $referencia, 'items' => $items]);
    }

    private function stock(int $productoId, int $sucursalId = self::SUCURSAL_ECOMMERCE): int
    {
        return (int) DB::table('stock')
            ->where('productos_id', $productoId)
            ->where('sucursal_id', $sucursalId)
            ->value('stock');
    }

    /** @test */
    public function sin_token_responde_401()
    {
        $this->postJson('/api/auth/productos/venta', [])->assertStatus(401);
    }

    /** @test */
    public function una_venta_descuenta_el_stock_de_la_sucursal_ecommerce_y_registra_el_log()
    {
        $this->usuarioApi();

        $this->venta('PED-1', [
            ['codigo_barras' => '13_ACER00076217185', 'cantidad' => 2],
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame(3, $this->stock(1));
        $this->assertSame(100, $this->stock(1, self::SUCURSAL_OTRA), 'no toca otras sucursales');
        $this->assertDatabaseHas('stock_logs', [
            'productos_id' => 1,
            'sucursal_id' => self::SUCURSAL_ECOMMERCE,
            'stock_anterior' => 5,
            'stock' => 3,
            'tipo_operacion' => 'Venta e-commerce',
            'barra' => '13_ACER00076217185',
        ]);
    }

    /** @test */
    public function repetir_la_misma_referencia_no_descuenta_dos_veces()
    {
        $this->usuarioApi();
        $items = [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 2]];

        $this->venta('PED-2', $items)->assertOk()->assertExactJson(['ok' => true]);
        $this->venta('PED-2', $items)->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame(3, $this->stock(1));
    }

    /** @test */
    public function si_un_item_no_alcanza_no_se_descuenta_ninguno_y_se_informa_disponible()
    {
        $this->usuarioApi();

        $this->venta('PED-3', [
            ['codigo_barras' => '13_ACER00076217185', 'cantidad' => 2],
            ['codigo_barras' => '18_ALAN00084500323', 'cantidad' => 4],
        ])->assertStatus(409)->assertExactJson([
            'ok' => false,
            'motivo' => 'sin_stock',
            'items' => [['codigo_barras' => '18_ALAN00084500323', 'disponible' => 1]],
        ]);

        $this->assertSame(5, $this->stock(1));
        $this->assertSame(1, $this->stock(2));
        $this->assertDatabaseMissing('stock_logs', ['tipo_operacion' => 'Venta e-commerce']);
    }

    /** @test */
    public function un_producto_sin_fila_de_stock_en_la_sucursal_figura_con_cero()
    {
        $this->usuarioApi();
        DB::table('productos')->insert(['id' => 3, 'codigo_barras' => 'SIN-FILA', 'nombre' => 'Otro', 'stock' => 50, 'precio_unidad' => '100', 'venta_online' => 1]);

        $this->venta('PED-S', [['codigo_barras' => 'SIN-FILA', 'cantidad' => 1]])
            ->assertStatus(409)
            ->assertExactJson([
                'ok' => false,
                'motivo' => 'sin_stock',
                'items' => [['codigo_barras' => 'SIN-FILA', 'disponible' => 0]],
            ]);
    }

    /** @test */
    public function la_venta_crea_renglones_sin_facturar_con_la_referencia_y_el_precio_online()
    {
        $this->usuarioApi();

        $this->venta('PED-V', [
            ['codigo_barras' => '13_ACER00076217185', 'cantidad' => 2],
            ['codigo_barras' => '18_ALAN00084500323', 'cantidad' => 1],
        ])->assertOk();

        $this->assertDatabaseHas('ventas', [
            'productos_id' => 1, 'cantidad' => 2, 'precio' => '66000.00', 'costo' => '400',
            'sucursal_id' => self::SUCURSAL_ECOMMERCE, 'estado' => 1, 'factura_id' => null,
            'referencia_api' => 'PED-V', 'lista_precio' => 1,
        ]);
        $this->assertDatabaseHas('ventas', [
            'productos_id' => 2, 'cantidad' => 1, 'precio' => '16500.00', 'referencia_api' => 'PED-V',
        ]);
    }

    /** @test */
    public function el_comprador_opcional_queda_guardado_en_el_pedido()
    {
        $this->usuarioApi();

        $this->withHeaders($this->headers())->postJson('/api/auth/productos/venta', [
            'referencia' => 'PED-C',
            'items' => [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]],
            'cliente' => ['tipo_documento' => 'CUIT', 'numero_documento' => '20123456786', 'nombre' => 'Juan Perez', 'condicion_iva' => 1],
        ])->assertOk();

        $this->assertDatabaseHas('api_ventas_referencias', [
            'referencia' => 'PED-C', 'cliente_tipo_documento' => '80', 'cliente_documento' => '20123456786',
            'cliente_nombre' => 'Juan Perez', 'cliente_condicion_iva' => 1,
        ]);
    }

    /** @test */
    public function un_cliente_incompleto_responde_422_y_no_descuenta()
    {
        $this->usuarioApi();

        $this->withHeaders($this->headers())->postJson('/api/auth/productos/venta', [
            'referencia' => 'PED-I',
            'items' => [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]],
            'cliente' => ['tipo_documento' => 'PASAPORTE'],
        ])->assertStatus(422)->assertJsonPath('motivo', 'datos_invalidos');

        $this->assertSame(5, $this->stock(1));
    }

    /** @test */
    public function un_producto_sin_precio_valido_se_rechaza_sin_descontar()
    {
        $this->usuarioApi();
        DB::table('productos')->where('id', 1)->update(['precio_unidad' => 'consultar']);

        $this->venta('PED-P', [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]])
            ->assertStatus(409)
            ->assertJsonPath('motivo', 'precio_invalido');

        $this->assertSame(5, $this->stock(1));
        $this->assertDatabaseMissing('ventas', ['referencia_api' => 'PED-P']);
    }

    /** @test */
    public function sin_sucursal_configurada_la_venta_se_rechaza_sin_descontar()
    {
        $this->usuarioApi();
        config(['ecommerce.sucursal_id' => null]);

        $this->venta('PED-N', [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]])
            ->assertStatus(409)
            ->assertJsonPath('motivo', 'sin_stock');

        $this->assertSame(5, $this->stock(1));
        $this->assertDatabaseMissing('api_ventas_referencias', ['referencia' => 'PED-N']);
    }

    /** @test */
    public function tras_un_rechazo_la_misma_referencia_se_procesa_al_reponer_stock()
    {
        $this->usuarioApi();
        $items = [['codigo_barras' => '18_ALAN00084500323', 'cantidad' => 2]];

        $this->venta('PED-4', $items)->assertStatus(409);
        DB::table('stock')->where('productos_id', 2)->where('sucursal_id', self::SUCURSAL_ECOMMERCE)->update(['stock' => 4]);

        $this->venta('PED-4', $items)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(2, $this->stock(2));
    }

    /** @test */
    public function un_codigo_inexistente_responde_codigo_desconocido_sin_descontar()
    {
        $this->usuarioApi();

        $this->venta('PED-5', [
            ['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1],
            ['codigo_barras' => 'NO-EXISTE', 'cantidad' => 1],
        ])->assertStatus(409)->assertExactJson([
            'ok' => false,
            'motivo' => 'codigo_desconocido',
            'items' => [['codigo_barras' => 'NO-EXISTE', 'disponible' => 0]],
        ]);

        $this->assertSame(5, $this->stock(1));
    }

    /** @test */
    public function el_mismo_codigo_en_dos_items_se_suma_antes_de_validar_stock()
    {
        $this->usuarioApi();

        $this->venta('PED-6', [
            ['codigo_barras' => '13_ACER00076217185', 'cantidad' => 3],
            ['codigo_barras' => '13_ACER00076217185', 'cantidad' => 3],
        ])->assertStatus(409)->assertJsonPath('items.0.disponible', 5);

        $this->assertSame(5, $this->stock(1));
    }

    /** @test */
    public function datos_invalidos_responde_422()
    {
        $this->usuarioApi();

        $this->venta('PED-7', [])->assertStatus(422)->assertJsonPath('motivo', 'datos_invalidos');
        $this->venta('', [['codigo_barras' => 'X', 'cantidad' => 0]])->assertStatus(422);
    }

    /** @test */
    public function un_producto_no_marcado_para_venta_online_se_rechaza_y_no_se_descuenta_nada()
    {
        $this->usuarioApi();

        $this->venta('PED-OFF', [
            ['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1],
            ['codigo_barras' => '99_SOLO_MOSTRADOR', 'cantidad' => 1],
        ])->assertStatus(409)->assertExactJson([
            'ok' => false,
            'motivo' => 'no_disponible_online',
            'items' => [['codigo_barras' => '99_SOLO_MOSTRADOR', 'disponible' => 0]],
        ]);

        $this->assertSame(5, $this->stock(1), 'todo o nada: el ítem online tampoco se descuenta');
        $this->assertSame(9, $this->stock(30));
        $this->assertDatabaseMissing('ventas', ['referencia_api' => 'PED-OFF']);
        $this->assertDatabaseMissing('api_ventas_referencias', ['referencia' => 'PED-OFF']);
    }

    /** @test */
    public function un_reintento_de_un_pedido_confirmado_sigue_ok_aunque_el_producto_se_despublique()
    {
        $this->usuarioApi();
        $this->venta('PED-R', [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]])->assertOk();

        DB::table('productos')->where('id', 1)->update(['venta_online' => 0]);

        $this->venta('PED-R', [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]])
            ->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(4, $this->stock(1), 'no descuenta dos veces');
    }

    /** @test */
    public function un_precio_cero_se_rechaza_como_precio_invalido()
    {
        $this->usuarioApi();
        DB::table('productos')->where('id', 1)->update(['precio_unidad' => '0']);

        $this->venta('PED-0', [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]])
            ->assertStatus(409)
            ->assertJsonPath('motivo', 'precio_invalido');

        $this->assertSame(5, $this->stock(1));
    }

    /** @test */
    public function un_codigo_desconocido_manda_sobre_uno_no_marcado()
    {
        $this->usuarioApi();

        $this->venta('PED-MIX', [
            ['codigo_barras' => '99_SOLO_MOSTRADOR', 'cantidad' => 1],
            ['codigo_barras' => 'NO-EXISTE', 'cantidad' => 1],
        ])->assertStatus(409)->assertExactJson([
            'ok' => false,
            'motivo' => 'codigo_desconocido',
            'items' => [['codigo_barras' => 'NO-EXISTE', 'disponible' => 0]],
        ]);
        $this->assertSame(9, $this->stock(30));
    }
    /** Pedido completo como lo manda la web, con contacto, envío y pago. */
    private function ventaCompleta(string $referencia, array $extra = [])
    {
        return $this->withHeaders($this->headers())->postJson('/api/auth/productos/venta', array_merge([
            'referencia' => $referencia,
            'items' => [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]],
            'cliente' => ['tipo_documento' => 'DNI', 'numero_documento' => '30111222', 'nombre' => 'Ana Pérez'],
            'contacto' => ['email' => 'ana@example.com', 'telefono' => '2944123456'],
            'envio' => [
                'costo' => 15461.13, 'transportista' => 'Via Cargo', 'modalidad' => 'domicilio',
                'direccion' => 'Mitre 123', 'ciudad' => 'Viedma', 'provincia' => 'Río Negro', 'codigo_postal' => '8500',
            ],
            'pago' => ['total' => 81461.13, 'pagado_at' => '2026-11-26T17:00:00-03:00', 'medio_pago' => 'Visa crédito'],
        ], $extra));
    }

    /** @test */
    public function contacto_envio_y_pago_opcionales_quedan_guardados_en_el_pedido()
    {
        $this->usuarioApi();

        $this->ventaCompleta('PED-E')->assertOk()->assertExactJson(['ok' => true]);

        $pedido = DB::table('api_ventas_referencias')->where('referencia', 'PED-E')->first();
        $this->assertSame('ana@example.com', $pedido->contacto_email);
        $this->assertSame('2944123456', $pedido->contacto_telefono);
        $this->assertEquals(15461.13, (float) $pedido->envio_costo);
        $this->assertSame('Via Cargo', $pedido->envio_transportista);
        $this->assertSame('domicilio', $pedido->envio_modalidad);
        $this->assertSame('Mitre 123', $pedido->envio_direccion);
        $this->assertSame('Viedma', $pedido->envio_ciudad);
        $this->assertSame('Río Negro', $pedido->envio_provincia);
        $this->assertSame('8500', $pedido->envio_codigo_postal);
        $this->assertEquals(81461.13, (float) $pedido->total_cobrado);
        $this->assertSame('Visa crédito', $pedido->medio_pago);
        // La fecha de pago se guarda en la zona horaria de la app.
        $this->assertSame(
            \Carbon\Carbon::parse('2026-11-26T17:00:00-03:00')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
            \Carbon\Carbon::parse($pedido->pagado_at)->format('Y-m-d H:i:s')
        );
        // El precio de los renglones sigue siendo el de SIGAV, no lo que informó la web.
        $this->assertDatabaseHas('ventas', ['referencia_api' => 'PED-E', 'precio' => '66000.00']);
    }

    /** @test */
    public function las_fechas_se_guardan_en_hora_argentina_como_el_sigav_viejo()
    {
        $this->usuarioApi();
        // 01:30 UTC del 2 de diciembre son las 22:30 del 1 en Argentina: con UTC la
        // venta caería en el día siguiente en los reportes del SIGAV viejo.
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-02T01:30:00Z'));

        try {
            $this->ventaCompleta('PED-TZ', [
                'pago' => ['total' => 81461.13, 'pagado_at' => '2026-12-02T01:25:00Z'],
            ])->assertOk();
        } finally {
            \Carbon\Carbon::setTestNow();
        }

        $this->assertDatabaseHas('ventas', ['referencia_api' => 'PED-TZ', 'fecha' => '2026-12-01 22:30:00']);
        $pedido = DB::table('api_ventas_referencias')->where('referencia', 'PED-TZ')->first();
        $this->assertSame('2026-12-01 22:25:00', \Carbon\Carbon::parse($pedido->pagado_at)->format('Y-m-d H:i:s'));
    }

    /** @test */
    public function sin_contacto_envio_ni_pago_el_pedido_sigue_funcionando_igual()
    {
        $this->usuarioApi();

        $this->venta('PED-SIN', [['codigo_barras' => '13_ACER00076217185', 'cantidad' => 1]])
            ->assertOk()->assertExactJson(['ok' => true]);

        $pedido = DB::table('api_ventas_referencias')->where('referencia', 'PED-SIN')->first();
        $this->assertNull($pedido->contacto_email);
        $this->assertNull($pedido->envio_costo);
        $this->assertNull($pedido->envio_modalidad);
        $this->assertNull($pedido->total_cobrado);
        $this->assertNull($pedido->pagado_at);
        $this->assertNull($pedido->anulado_at);
        $this->assertSame(4, $this->stock(1));
    }

    /** @test */
    public function contacto_envio_o_pago_invalidos_responden_422_y_no_descuentan()
    {
        $this->usuarioApi();
        $invalidos = [
            'email' => ['contacto' => ['email' => 'no-es-un-mail']],
            'telefono largo' => ['contacto' => ['telefono' => str_repeat('9', 51)]],
            'costo negativo' => ['envio' => ['costo' => -1]],
            'costo no numérico' => ['envio' => ['costo' => 'gratis']],
            'modalidad' => ['envio' => ['modalidad' => 'drone']],
            'transportista largo' => ['envio' => ['transportista' => str_repeat('x', 51)]],
            'codigo postal largo' => ['envio' => ['codigo_postal' => str_repeat('1', 21)]],
            'total negativo' => ['pago' => ['total' => -5]],
            'fecha' => ['pago' => ['pagado_at' => 'ayer a la tarde']],
            'medio largo' => ['pago' => ['medio_pago' => str_repeat('x', 121)]],
            'envio no es objeto' => ['envio' => 'domicilio'],
        ];

        foreach ($invalidos as $caso => $extra) {
            $this->ventaCompleta('PED-X', $extra)
                ->assertStatus(422)
                ->assertJsonPath('motivo', 'datos_invalidos');
        }

        $this->assertSame(5, $this->stock(1));
        $this->assertDatabaseMissing('api_ventas_referencias', ['referencia' => 'PED-X']);
    }
}
