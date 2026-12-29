<?php

namespace App\Tests\Repository;

use App\Doctrine\RegexpLikeFunction;
use App\Doctrine\ReplaceFunction;
use App\Entity\StockAdvisor;
use App\Repository\StockAdvisorRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;

/**
 * ManagerRegistry mínimo: ServiceEntityRepository solo necesita
 * getManagerForClass() para resolver el EntityManager de prueba.
 */
final class FakeManagerRegistry implements ManagerRegistry
{
    public function __construct(private EntityManager $em) {}

    public function getDefaultManagerName(): string { return 'default'; }
    public function getManager(?string $name = null): ObjectManager { return $this->em; }
    public function getManagers(): array { return ['default' => $this->em]; }
    public function resetManager(?string $name = null): ObjectManager { return $this->em; }
    public function getManagerNames(): array { return ['default']; }
    public function getRepository(string $persistentObject, ?string $persistentManagerName = null): \Doctrine\Persistence\ObjectRepository
    {
        return $this->em->getRepository($persistentObject);
    }
    public function getManagerForClass(string $class): ?ObjectManager { return $this->em; }
    public function getDefaultConnectionName(): string { return 'default'; }
    public function getConnection(?string $name = null): object { return $this->em->getConnection(); }
    public function getConnections(): array { return ['default' => $this->em->getConnection()]; }
    public function getConnectionNames(): array { return ['default']; }
}

/**
 * Fija el comportamiento real de la búsqueda de catálogo contra una tabla
 * sqlite con el mismo esquema que Advisor_Stock (ver docs/contratos-busqueda-catalogo.md).
 *
 * Ticket soporte: buscar "powerflex 525" traía productos donde cada palabra
 * matcheaba en una columna distinta (ej. "powerflex" en Descripcion y "525"
 * como subcadena de un Codigo_Rockwell sin relación real), en vez de exigir
 * que ambas palabras aparezcan juntas en la misma columna.
 */
class StockAdvisorQueryTraitTest extends TestCase
{
    private EntityManager $em;
    private StockAdvisorRepository $repo;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname(__DIR__, 2) . '/src/Entity'],
            isDevMode: true,
        );
        $config->addCustomStringFunction('REGEXP_LIKE', RegexpLikeFunction::class);
        $config->addCustomStringFunction('REPLACE', ReplaceFunction::class);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->em = new EntityManager($connection, $config);

        // sqlite no trae REGEXP_LIKE: se registra un UDF equivalente al de MySQL
        // (mismo contrato: \b = límite de palabra, case-insensitive) para poder
        // ejercitar la query real de punta a punta en el test. REPLACE sí es
        // nativo de sqlite, no necesita UDF.
        $connection->getNativeConnection()->sqliteCreateFunction(
            'REGEXP_LIKE',
            static fn (?string $subject, string $pattern): int => (int) (bool) @preg_match('/' . $pattern . '/ui', $subject ?? ''),
            2,
        );

        $metadata = $this->em->getClassMetadata(StockAdvisor::class);
        (new SchemaTool($this->em))->createSchema([$metadata]);

        $this->repo = new StockAdvisorRepository(new FakeManagerRegistry($this->em));
    }

    private function insertarArticulo(
        string $codigo,
        ?string $descripcion,
        ?string $descripcionAdvisor,
        ?string $codigoRockwell,
        ?string $categoriaAdvisor = null,
        ?string $subcategoriaAdvisor = null,
    ): void {
        $this->em->getConnection()->insert('Advisor_Stock', [
            'Codigo_Calipso' => $codigo,
            'Descripcion' => $descripcion,
            'Descripcion_Advisor' => $descripcionAdvisor,
            'Codigo_Rockwell' => $codigoRockwell,
            'Categoria_Advisor' => $categoriaAdvisor,
            'SubCategoria_Advisor' => $subcategoriaAdvisor,
            'Stock' => '10',
            'Visible_Advisor' => '1',
        ]);
    }

    public function testBusquedaDeDosPalabrasExigeAmbasEnLaMismaColumna(): void
    {
        // Falso positivo del bug reportado: "powerflex" matchea en Descripcion,
        // "525" matchea como subcadena de un Codigo_Rockwell sin relación real
        // (el producto es un PowerFlex 755, no un 525).
        $this->insertarArticulo('01-000001', 'PowerFlex 755 AC Drive', null, '20AD5P0A0AYNAEE0525');

        // Coincidencia real: ambas palabras aparecen juntas en la misma columna.
        $this->insertarArticulo('01-000002', 'PowerFlex 525 AC Drive', null, '25B-D2P3N104');

        // Control: no matchea ninguna palabra, no debe aparecer nunca.
        $this->insertarArticulo('01-000003', 'Switch industrial Stratix', null, '1783-BMS10CGL');

        $resultado = $this->repo->buscarConFiltros('powerflex 525', null, null, null);

        $codigos = array_map(fn($a) => $a->getCodigoCalipso(), $resultado['items']);

        $this->assertSame(['01-000002'], $codigos);
    }

    public function testBusquedaDeDosPalabrasEnColumnasDistintasDeDescripcionYDescripcionAdvisor(): void
    {
        // "powerflex" en Descripcion, "525" en Descripcion_Advisor: columnas
        // distintas aunque ambas sean texto descriptivo. No debe matchear:
        // el contrato exige ambas palabras en la MISMA columna.
        $this->insertarArticulo('01-000004', 'PowerFlex 755 AC Drive', 'Variador 525 compatible', null);

        $resultado = $this->repo->buscarConFiltros('powerflex 525', null, null, null);

        $this->assertSame([], array_map(fn($a) => $a->getCodigoCalipso(), $resultado['items']));
    }

    public function testTokensCortosExigenPalabraCompletaNoSubcadena(): void
    {
        // Hallazgo post-fix (ver docs/contratos-busqueda-catalogo.md): buscar
        // "CONTACTOR 9 A" en Test devolvía 251 resultados porque "A" y "9"
        // matcheaban como subcadena de cualquier texto/código.

        // Coincidencia real: "Contactor", "9" y "A" aparecen como palabras
        // sueltas (ej. nomenclatura Rockwell "Size 9, Frame A").
        $this->insertarArticulo('01-000006', 'Contactor industrial Size 9 Frame A', null, null);

        // Falso positivo del bug: "9" y "A" son subcadenas de "9A" (rating de
        // amperaje), no las palabras sueltas "9" y "A" que se buscaron.
        $this->insertarArticulo('01-000007', 'Contactor 9A 100 Amperios', null, null);

        $resultado = $this->repo->buscarConFiltros('CONTACTOR 9 A', null, null, null);

        $codigos = array_map(fn($a) => $a->getCodigoCalipso(), $resultado['items']);

        $this->assertSame(['01-000006'], $codigos);
    }

    public function testBusquedaDeUnaSolaPalabraSigueFuncionandoEnCualquierColumna(): void
    {
        $this->insertarArticulo('01-000005', 'PowerFlex 755 AC Drive', null, null);

        $resultado = $this->repo->buscarConFiltros('powerflex', null, null, null);

        $this->assertSame(['01-000005'], array_map(fn($a) => $a->getCodigoCalipso(), $resultado['items']));
    }

    public function testBusquedaPorCodigoParcialEncuentraLaFamiliaDeProductos(): void
    {
        // Ticket soporte: buscar "1756-L9" no traía nada porque el word-boundary
        // exige palabra completa y el código real es "1756-L902TS" (sin separador
        // entre "L9" y "02TS", no hay límite de palabra ahí). Los códigos se buscan
        // por prefijo/fragmento, no por palabra completa.
        $this->insertarArticulo('011756L902TS', 'ControlLogix 5590 Controller', null, '1756-L902TS');
        $this->insertarArticulo('011756L905TS', 'ControlLogix 5590 Controller', null, '1756-L905TS');
        $this->insertarArticulo('011756L908TS', 'ControlLogix 5590 Controller', null, '1756-L908TS');
        $this->insertarArticulo('01-000010', 'Switch industrial Stratix', null, '1783-BMS10CGL');

        $resultado = $this->repo->buscarConFiltros('1756-L9', null, null, null);

        $codigos = array_map(fn($a) => $a->getCodigoCalipso(), $resultado['items']);
        sort($codigos);

        $this->assertSame(['011756L902TS', '011756L905TS', '011756L908TS'], $codigos);
    }

    public function testBusquedaPorCodigoIgnoraGuionAunqueLaBaseNoLoTenga(): void
    {
        // Ticket soporte (verificado contra prod): el cliente buscó "5034-L9004TS"
        // (con guión, como lo escribe Rockwell en sus datasheets) pero en Calypso
        // ese código está cargado SIN guión ("5034L9004TS"), mientras que la
        // variante XT del mismo producto sí tiene guión ("5034-L9004TSXT") —
        // la inconsistencia es del dato de origen, no se puede asumir un formato.
        $this->insertarArticulo('015034L9004TS', 'Controlador CompactLogix 5390 SIL2, 0,4 MB / 0,4 MB', null, '5034L9004TS');
        $this->insertarArticulo('015034L9004TSXT', 'CompactLogix SIL2 0.4/0.4M - XT', null, '5034-L9004TSXT');
        $this->insertarArticulo('01-000011', 'Switch industrial Stratix', null, '1783-BMS10CGL');

        $conGuion = $this->repo->buscarConFiltros('5034-L9004TS', null, null, null);
        $sinGuion = $this->repo->buscarConFiltros('5034L9004TS', null, null, null);

        $codigosConGuion = array_map(fn($a) => $a->getCodigoCalipso(), $conGuion['items']);
        $codigosSinGuion = array_map(fn($a) => $a->getCodigoCalipso(), $sinGuion['items']);
        sort($codigosConGuion);
        sort($codigosSinGuion);

        // Ambas variantes (con y sin guión en la búsqueda) deben encontrar ambos
        // productos: "5034L9004TS" es subcadena de "5034-L9004TSXT" sin guión.
        $this->assertSame(['015034L9004TS', '015034L9004TSXT'], $codigosConGuion);
        $this->assertSame(['015034L9004TS', '015034L9004TSXT'], $codigosSinGuion);
    }

    public function testBusquedaPorNombreDeCategoriaONombreDeSubcategoria(): void
    {
        // Ticket soporte: con el filtro de categoría "Arranques Suaves" marcado,
        // buscar "arranques" no devolvía nada porque la palabra está en el
        // nombre de la categoría, no en Descripcion/Descripcion_Advisor/códigos.
        $this->insertarArticulo(
            '01-000008',
            'SMC Flex 25A 480V',
            null,
            null,
            categoriaAdvisor: 'Arranques Suaves',
            subcategoriaAdvisor: 'Arranque Suave Compacto',
        );

        $this->insertarArticulo('01-000009', 'Switch industrial Stratix', null, null, categoriaAdvisor: 'Comunicaciones Wireless');

        $porCategoria = $this->repo->buscarConFiltros('arranques', null, null, null);
        $this->assertSame(['01-000008'], array_map(fn($a) => $a->getCodigoCalipso(), $porCategoria['items']));

        $porSubcategoria = $this->repo->buscarConFiltros('compacto', null, null, null);
        $this->assertSame(['01-000008'], array_map(fn($a) => $a->getCodigoCalipso(), $porSubcategoria['items']));
    }
}
