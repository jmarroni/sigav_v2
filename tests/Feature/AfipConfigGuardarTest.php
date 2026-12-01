<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\AfipConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * /afip/configuracion: el select "Tipo Comprobante" se llena consultando a
 * AFIP. Si AFIP no responde (p. ej. certificado vencido) viene vacío, y
 * "Guardar datos" no debe pisar el comprobante ya configurado con NULL.
 */
class AfipConfigGuardarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('usuarios')) {
            Schema::create('usuarios', function (Blueprint $t) {
                $t->increments('id');
                $t->string('usuario');
                $t->integer('rol_id')->default(1);
                $t->integer('sucursal_id')->default(1);
            });
        }

        DB::table('afip_config')->insert([
            'entorno' => 'prod', 'cuit' => '30715251988', 'ptovta' => 20,
            'comprobante' => 11, 'condicion_iva' => 'IVA EXENTO', 'activo' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['kiosco'], $_COOKIE['rol'], $_COOKIE['sucursal']);
        parent::tearDown();
    }

    private function logueadoAdmin(): self
    {
        config(['app.legacy_semilla' => 'semilla-de-test']);
        DB::table('usuarios')->insert(['usuario' => 'admin', 'rol_id' => 2, 'sucursal_id' => 1]);
        $_COOKIE['kiosco'] = 'admin';
        $_COOKIE['rol'] = sha1('semilla-de-test2semilla-de-test');
        $_COOKIE['sucursal'] = sha1('semilla-de-test1semilla-de-test');
        $sesion = User::firstOrCreate(['email' => 'admin@legacy.local'], ['name' => 'admin', 'password' => bcrypt('x')]);

        return $this->actingAs($sesion);
    }

    private function datos(array $extra = []): array
    {
        return array_merge([
            'cuit' => '30715251988', 'ptovta' => '20', 'comprobante' => '',
            'condicion_iva' => 'IVA EXENTO', 'emitir' => '1', 'solicitar_datos' => '1',
        ], $extra);
    }

    /** @test */
    public function guardar_sin_comprobante_conserva_el_configurado()
    {
        $this->logueadoAdmin()->post('/afip/configuracion/prod', $this->datos())->assertRedirect();

        $this->assertSame(11, (int) DB::table('afip_config')->where('entorno', 'prod')->value('comprobante'));
    }

    /** @test */
    public function guardar_con_comprobante_lo_actualiza()
    {
        $this->logueadoAdmin()->post('/afip/configuracion/prod', $this->datos(['comprobante' => '6']))->assertRedirect();

        $this->assertSame(6, (int) DB::table('afip_config')->where('entorno', 'prod')->value('comprobante'));
    }

    /** @test */
    public function sin_respuesta_de_afip_las_opciones_incluyen_el_comprobante_actual()
    {
        $cfg = AfipConfig::where('entorno', 'prod')->first();

        $opciones = $cfg->opcionesComprobante([]);

        $this->assertCount(1, $opciones);
        $this->assertSame('11', (string) $opciones[0]->Id);
    }

    /** @test */
    public function con_respuesta_de_afip_las_opciones_son_las_de_afip()
    {
        $cfg = AfipConfig::where('entorno', 'prod')->first();
        $tipos = [(object) ['Id' => 11, 'Desc' => 'Factura C'], (object) ['Id' => 6, 'Desc' => 'Factura B']];

        $this->assertSame($tipos, $cfg->opcionesComprobante($tipos));
    }
}
