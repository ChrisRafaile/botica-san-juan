<?php

namespace Tests\Unit;

use App\Services\Catalogo\EmparejadorImagenes;
use PHPUnit\Framework\TestCase;

/**
 * Los nombres de producto de estas pruebas son copias literales del catálogo
 * importado de SYSVGES: el emparejador tiene que lidiar con esa escritura.
 */
class EmparejadorImagenesTest extends TestCase
{
    private function producto(int $id, string $nombre, string $laboratorio = 'PORTUGAL', ?string $barras = null, string $concentracion = ''): array
    {
        return [
            'id' => $id,
            'nombre' => $nombre,
            'concentracion' => $concentracion,
            'presentacion' => 'Unidad',
            'laboratorio' => $laboratorio,
            'codigo_barras' => $barras,
        ];
    }

    private function foto(string $archivo, string $nombre, string $concentracion, string $presentacion = 'Caja Envase Blister Tabletas', array $extra = []): array
    {
        return array_merge([
            'archivo' => $archivo,
            'nombre' => $nombre,
            'concentracion' => $concentracion,
            'presentacion' => $presentacion,
            'laboratorios' => [],
            'codigo_barras' => null,
        ], $extra);
    }

    public function test_normaliza_mayusculas_tildes_signos_y_separa_numeros_de_letras(): void
    {
        $this->assertSame('ACIDO FOLICO 0 5 MG X 100 TAB', EmparejadorImagenes::normalizar('  Ácido  fólico 0,5mg x100-TAB. '));
        $this->assertSame('GYNOCANESTEN', EmparejadorImagenes::normalizar('GYNOCANESTEN®'));
    }

    public function test_quita_la_abreviatura_de_laboratorio_que_sysvges_pega_al_final(): void
    {
        $this->assertSame('ACICLOVIR TAB 200MGx20-F', EmparejadorImagenes::nombreSinSufijoLaboratorio('ACICLOVIR TAB 200MGx20-F - GENE'));
        $this->assertSame('AMOXICILINA 500MG X100 CAP', EmparejadorImagenes::nombreSinSufijoLaboratorio('AMOXICILINA 500MG X100 CAP'));
    }

    public function test_extrae_concentraciones_como_conjunto_valor_unidad(): void
    {
        $this->assertSame(['400MG', '30MG', '5ML'], EmparejadorImagenes::concentraciones('400 mg + 30 mg / 5 mL'));
        $this->assertSame(['1G'], EmparejadorImagenes::concentraciones('SUPRACALM 1GR. X10 TAB'));
        $this->assertSame(['0.5MG'], EmparejadorImagenes::concentraciones('ACIDO FOLICO 0,5MG x100'));
        $this->assertSame(['400MG'], EmparejadorImagenes::concentraciones('DOLONET FORTE CAP 400MGX100 UND'));
        $this->assertSame([], EmparejadorImagenes::concentraciones('PANADOL ANTIGRIPAL X52 SOBRES'));
        $this->assertSame(['250MG'], EmparejadorImagenes::concentracionesPrincipales('250 mg / 5 mL'));
    }

    public function test_empareja_por_codigo_de_barras_aunque_el_nombre_no_se_parezca(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('01.webp', 'ACI BASIC', '400 mg + 30 mg / 5 mL', 'Frasco x 150 mL', ['codigo_barras' => '7750831017649'])],
            [$this->producto(7, 'ACI BASIC UVA FCOx150ML - 0020', 'TEVA', '7750831017649')]
        );

        $this->assertSame([7 => ['archivo' => '01.webp', 'metodo' => 'codigo_barras']], $r['asignaciones']);
    }

    public function test_empareja_por_nombre_ignorando_cantidades_envase_y_laboratorio(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [
                $this->foto('ibu.webp', 'IBUPROFENO', '400 mg'),
                $this->foto('lan.webp', 'LANSOPRAZOL', '30 mg', 'Caja Envase Blister Cápsulas'),
                $this->foto('amo.webp', 'AMOXICILINA', '500 mg', 'Caja Envase Blister Cápsulas'),
                $this->foto('clo.webp', 'CLORFENAMINA MALEATO', '2 mg/5 mL', 'Caja Frasco X 60 mL'),
            ],
            [
                $this->producto(1, 'IBUPROFENO 400MG X 1OO TB PORTUGAL'),
                $this->producto(2, 'LANSOPRAZOL 30MG CAP X100UND - PORT'),
                $this->producto(3, 'AMOXICILINA 500MG X100 CAP OQCORP', 'OQ PHARMA S.A.C'),
                $this->producto(4, 'CLORFENAMINA 2MG JBE X60ML - PORT'),
                $this->producto(5, 'IBUPROFENO 800MG CJA X 50 TAB.REC', 'GEN-FAR PERU S.A.'),
            ]
        );

        $this->assertSame('ibu.webp', $r['asignaciones'][1]['archivo']);
        $this->assertSame('lan.webp', $r['asignaciones'][2]['archivo']);
        $this->assertSame('amo.webp', $r['asignaciones'][3]['archivo']);
        $this->assertSame('clo.webp', $r['asignaciones'][4]['archivo'], 'la sal (MALEATO) y el "/5 mL" no se exigen');
        $this->assertArrayNotHasKey(5, $r['asignaciones'], '800 mg no es 400 mg');
    }

    public function test_una_palabra_de_mas_es_otro_producto_y_queda_como_parecido(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('ibu-jbe.webp', 'IBUPROFENO', '100 mg/5 mL', 'Frasco X 60 mL')],
            [$this->producto(9, 'IBUPROFENO 100MG X120 ML KIDS', 'GEN-FAR PERU S.A.')]
        );

        $this->assertSame([], $r['asignaciones']);
        $this->assertSame([9], $r['sin_pareja'][0]['parecidos']);
    }

    public function test_la_forma_farmaceutica_o_el_envase_descartan_candidatos(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('pred.webp', 'PREDNISONA', '5 mg')],
            [
                $this->producto(1, 'PREDNISONA 5MG X100 TAB PORTUGAL'),
                $this->producto(2, 'PREDNISONA 5MG X120ML'),   // líquido: no es la caja de tabletas
            ]
        );

        $this->assertSame([1 => ['archivo' => 'pred.webp', 'metodo' => 'nombre']], $r['asignaciones']);
    }

    public function test_varios_candidatos_no_se_asignan_y_se_informan(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('dexa.webp', 'DEXAMETASONA', '4 mg', 'Caja Envase Blister Tabletas', ['laboratorios' => ['INDUQUIMICA']])],
            [
                $this->producto(1, 'DEXAMETASONA 4MG X 100 TAB LABOGEN', 'LABOGEN'),
                $this->producto(2, 'DEXAMETASONA 4MG X 100TB PORTUGAL'),
            ]
        );

        $this->assertSame([], $r['asignaciones']);
        $this->assertSame([1, 2], $r['ambiguas'][0]['candidatos']);
    }

    public function test_el_laboratorio_de_la_foto_desempata(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('para.webp', 'PARACETAMOL', '500 mg', 'Caja Envase Blister Tabletas', ['laboratorios' => ['LUSA', 'MEDIFARMA']])],
            [
                $this->producto(1, 'PARACETAMOL 500MG X100 TAB PORTUGAL'),
                $this->producto(2, 'PARACETAMOL 500MG X100 TAB LUSA', 'LUSA GENERICOS'),
            ]
        );

        $this->assertSame([2 => ['archivo' => 'para.webp', 'metodo' => 'nombre_laboratorio']], $r['asignaciones']);
    }

    public function test_dos_fotos_distintas_para_un_mismo_producto_no_asignan_ninguna(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [
                $this->foto('a.webp', 'DOLONET', '400 mg', 'Caja Envase Blister Cápsulas'),
                $this->foto('b.webp', 'DOLONET', '', 'Caja Envase Blister Cápsulas'),
            ],
            [$this->producto(1, 'DOLONET 400MG X100 CAP', 'UNIMED')]
        );

        $this->assertSame([], $r['asignaciones']);
        $this->assertCount(2, $r['ambiguas']);
    }

    public function test_la_forma_del_titulo_separa_la_crema_del_unguento(): void
    {
        $productos = [
            $this->producto(1, 'CLOBETASOL UNG 0.05% X25GR AC', 'AC FARMA GENERICOS', null, '0.05%'),
            $this->producto(2, 'CLOBETASOL 0.05% (FARM) 25GR', 'AC FARMA S.A.', null, '0.05%'),
        ];
        $r = (new EmparejadorImagenes())->emparejar([
            $this->foto('ung.webp', 'CLOBETASOL', '0.05 %', 'Tubo X 25 g', ['titulo' => 'Clobetasol 0.05% Ungüento - Tubo 25 G']),
            $this->foto('cre.webp', 'CLOBETASOL', '0.05 %', 'Tubo X 25 g', ['titulo' => 'Clobetasol 0.05% Crema - Tubo 25 G']),
        ], $productos);

        $this->assertSame([
            1 => ['archivo' => 'ung.webp', 'metodo' => 'nombre_forma'],
            2 => ['archivo' => 'cre.webp', 'metodo' => 'nombre_forma'],
        ], $r['asignaciones']);
    }

    public function test_las_unidades_del_titulo_desempatan_por_envase(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('ena.webp', 'ENALAPRIL', '20 mg', 'Caja Envase Blister Tabletas', ['titulo' => 'Enalapril 20 Mg Tableta - Caja 100 UN'])],
            [
                $this->producto(1, 'ENALAPRIL 20MG X200 TAB PORTUGAL'),
                $this->producto(2, 'ENALAPRIL 20MG X100 TAB PORTUGAL'),
            ]
        );

        $this->assertSame([2 => ['archivo' => 'ena.webp', 'metodo' => 'nombre_envase']], $r['asignaciones']);
    }

    public function test_un_titulo_que_no_distingue_deja_la_foto_sin_asignar(): void
    {
        /* Mismas 100 tabletas en los dos: el blíster de 10 de la foto no elige. */
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('dexa.webp', 'DEXAMETASONA', '4 mg', 'Caja Envase Blister Tabletas', ['titulo' => 'Dexametasona 4Mg - Blister 10 UN'])],
            [
                $this->producto(1, 'DEXAMETASONA 4MG X 100 TAB LABOGEN', 'LABOGEN'),
                $this->producto(2, 'DEXAMETASONA 4MG X 100TB PORTUGAL'),
            ]
        );

        $this->assertSame([], $r['asignaciones']);
        $this->assertSame([1, 2], $r['ambiguas'][0]['candidatos']);
    }

    public function test_farmaindustria_del_catalogo_es_farmindustria_de_la_foto(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('sim.webp', 'SIMETICONA', '80 mg', 'Caja Envase Blister Tabletas', ['laboratorios' => ['FARMINDUSTRIA']])],
            [
                $this->producto(1, 'SIMETICONA 80MG (FARM) X30', 'FARMAINDUSTRIA GENERICOS'),
                $this->producto(2, 'SIMETICONA 80MG X30', 'ABBO LABORATORIO'),
            ]
        );

        $this->assertSame([1 => ['archivo' => 'sim.webp', 'metodo' => 'nombre_laboratorio']], $r['asignaciones']);
    }

    public function test_la_abreviatura_port_y_las_erratas_con_el_laboratorio_no_son_otro_producto(): void
    {
        $r = (new EmparejadorImagenes())->emparejar([
            $this->foto('alb.webp', 'ALBENDAZOL', '100 mg/5 mL', 'Caja Frasco x 20 mL'),
            $this->foto('fen.webp', 'FENAZOPIRIDINA', '100 mg'),
        ], [
            $this->producto(1, 'ALBENDAZOL JBE 100MGx20ML-PORT - GENE', 'GENERICOS'),
            $this->producto(2, 'FENAZOPIRIDINA 100MG X100 TAB IPORTUGAL'),
        ]);

        $this->assertSame(['alb.webp', 'fen.webp'], array_column($r['asignaciones'], 'archivo'));
    }

    public function test_la_tableta_vaginal_es_el_ovulo_de_la_foto(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('clo.webp', 'CLOTRIMAZOL', '500 mg', 'Caja Envase Blister Ovulos')],
            [
                $this->producto(1, 'CLOTRIMAZOL 500MG X10 TAB VAG. PORTUGAL'),
                $this->producto(2, 'CLOTRIMAZOL 1% CREMA X20GR PORTUGAL'),
            ]
        );

        $this->assertSame([1 => ['archivo' => 'clo.webp', 'metodo' => 'nombre']], $r['asignaciones']);
    }

    public function test_un_jarabe_sin_fuerza_escrita_casa_por_el_volumen_del_frasco(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('para.webp', 'PARACETAMOL', '120 mg/5 mL', 'Frasco X 60 mL')],
            [
                $this->producto(1, 'PARACETAMOL JBE 60ML PORTUGAL'),
                $this->producto(2, 'PARACETAMOL JBE 120ML PORTUGAL'),
                $this->producto(3, 'PARACETAMOL 500MG X100 TAB PORTUGAL'),
            ]
        );

        $this->assertSame([1 => ['archivo' => 'para.webp', 'metodo' => 'nombre']], $r['asignaciones']);
    }

    public function test_la_fuerza_escrita_gana_al_frasco_que_solo_coincide_en_volumen(): void
    {
        $r = (new EmparejadorImagenes())->emparejar(
            [$this->foto('alb.webp', 'ALBENDAZOL', '100 mg/5 mL', 'Caja Frasco x 20 mL', ['laboratorios' => ['FARMINDUSTRIA']])],
            [
                $this->producto(1, 'ALBENDAZOL (FARM) 20ML X2', 'FARMAINDUSTRIA GENERICOS'),
                $this->producto(2, 'ALBENDAZOL JBE 100MGx20ML-PORT - GENE', 'GENERICOS'),
            ]
        );

        $this->assertSame([2 => ['archivo' => 'alb.webp', 'metodo' => 'nombre_concentracion']], $r['asignaciones']);
    }

    public function test_lee_las_unidades_del_envase_sin_confundirlas_con_volumenes(): void
    {
        $this->assertSame(['100'], EmparejadorImagenes::unidadesDelNombre('ENALAPRIL 20MG X100 TAB PORTUGAL'));
        $this->assertSame(['2'], EmparejadorImagenes::unidadesDelNombre('FLUCONAZOL 150MG CJA X 2 CAP'));
        $this->assertSame([], EmparejadorImagenes::unidadesDelNombre('ALBENDAZOL JBE 100MGx20ML-PORT'));
        $this->assertSame('30', EmparejadorImagenes::unidadesDelTitulo('Simeticona 80 mg  - Caja 30UN'));
        $this->assertSame('100', EmparejadorImagenes::unidadesDelTitulo('Orfenadrina Citrato 100MG - Caja 100 tabletas'));
        $this->assertNull(EmparejadorImagenes::unidadesDelTitulo('Clobetasol 0.05% Crema - Tubo 25 G'));
    }

    public function test_es_determinista_al_repetir_la_misma_entrada(): void
    {
        $emparejador = new EmparejadorImagenes();
        $fotos = [$this->foto('ibu.webp', 'IBUPROFENO', '400 mg')];
        $productos = [$this->producto(1, 'IBUPROFENO 400MG X 1OO TB PORTUGAL')];

        $this->assertSame($emparejador->emparejar($fotos, $productos), $emparejador->emparejar($fotos, $productos));
    }
}
