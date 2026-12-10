<?php

namespace App\Controller\Secure\External\Catalogo;

use App\Repository\ClientesRepository;
use App\Repository\ProyectoRepository;
use App\Services\CalypsoLeadtimeService;
use App\Services\CalypsoPreciosService;
use App\Services\CatalogoStockResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/catalogo')]
class CatalogoController extends AbstractController
{
    public function __construct(
        private CatalogoStockResolver $stockResolver,
        private ClientesRepository $clientesRepo,
        private ProyectoRepository $proyectoRepo,
        private EntityManagerInterface $em,
        private CalypsoPreciosService $preciosService,
        private CalypsoLeadtimeService $leadtimeService,
    ) {}

    #[Route('/switch-empresa', name: 'app_catalogo_switch_empresa', methods: ['POST'])]
    public function switchEmpresa(Request $request): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');

        $codigo = trim($request->request->get('cliente_codigo', ''));
        $user = $this->getUser();

        if ($this->isGranted('ROLE_ADMIN')) {
            if ($codigo === '') {
                $user->setActiveCliente(null);
                $user->setActiveProyectoId(null);
                $this->em->flush();
                $referer = $request->headers->get('referer');
                return $this->redirect($referer ?: $this->generateUrl('app_catalogo_index'));
            }
            if (!$this->clientesRepo->find($codigo)) {
                throw $this->createNotFoundException('Empresa no encontrada.');
            }
        } else {
            $valido = false;
            foreach ($user->getUserCustomers() as $uc) {
                if ($uc->getClienteCodigo() === $codigo) {
                    $valido = true;
                    break;
                }
            }
            if (!$valido) {
                throw $this->createAccessDeniedException('Empresa no asociada al usuario.');
            }
        }

        $user->setActiveCliente($codigo);

        if ($user->getActiveProyectoId() !== null) {
            $proyecto = $this->proyectoRepo->find($user->getActiveProyectoId());
            if ($proyecto === null || $proyecto->getClienteCodigo() !== $codigo) {
                $user->setActiveProyectoId(null);
            }
        }

        $this->em->flush();

        $referer = $request->headers->get('referer');
        return $this->redirect($referer ?: $this->generateUrl('app_catalogo_index'));
    }

    #[Route('', name: 'app_catalogo_index')]
    public function index(): Response
    {
        $stockAdvisorRepo = $this->stockResolver->paraUsuario($this->getUser());

        $soluciones = $stockAdvisorRepo->getSoluciones();
        $recomendados = $stockAdvisorRepo->getRecomendados(8);

        $codigos = array_map(fn($a) => $a->getCodigoCalipso(), $recomendados);
        $stockMap = $stockAdvisorRepo->getStockMap($codigos);
        $tagsMap = $stockAdvisorRepo->getTagsMap($codigos);

        return $this->render('secure/external/catalogo/index.html.twig', [
            'soluciones' => $soluciones,
            'recomendados' => $recomendados,
            'stockMap' => $stockMap,
            'tagsMap' => $tagsMap,
        ]);
    }

    #[Route('/buscar-empresa', name: 'app_catalogo_buscar_empresa', methods: ['GET'])]
    public function buscarEmpresa(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $q = trim($request->query->get('q', ''));
        if (strlen($q) < 2) {
            return $this->json([]);
        }

        $resultados = $this->clientesRepo->searchForSelector($q, 10);

        return $this->json(array_map(fn($c) => [
            'codigo' => $c['codigoCalipso'],
            'nombre' => $c['razonSocial'],
        ], $resultados));
    }

    #[Route('/productos', name: 'app_catalogo_lista')]
    public function lista(Request $request): Response
    {
        $rawQchips = $request->query->all('qchips');
        $qchips = array_values(array_filter(array_map('trim', is_array($rawQchips) ? $rawQchips : [])));
        if (empty($qchips) && $request->query->get('q')) {
            // Compatibilidad con links viejos (?q=...) o primera carga sin chips: un solo chip.
            $qchips = [trim($request->query->get('q'))];
        }
        $q = implode(' ', $qchips) ?: null;
        $categoria = $request->query->get('categoria');
        $subcategoria = $request->query->get('subcategoria');
        $marca = $request->query->get('marca');
        $solucion = $request->query->get('solucion');
        $rawTags = $request->query->all('tag');
        $tags = array_values(array_filter(is_array($rawTags) ? $rawTags : []));
        $ordenar = in_array($request->query->get('ordenar'), ['az', 'za']) ? $request->query->get('ordenar') : 'az';
        $pagina = max(1, (int)$request->query->get('pagina', 1));
        $porPagina = in_array((int)$request->query->get('por_pagina', 24), [24, 48, 72])
            ? (int)$request->query->get('por_pagina', 24)
            : 24;
        $vista = $request->query->get('vista', 'grid');

        $user = $this->getUser();
        $stockAdvisorRepo = $this->stockResolver->paraUsuario($user);

        $marcasDisponibles = $stockAdvisorRepo->getMarcas($categoria, $subcategoria);
        if ($marca && !in_array($marca, $marcasDisponibles, true)) {
            // La marca seleccionada no tiene productos en la categoría/subcategoría actual: se ignora.
            $marca = null;
        }

        $resultado = $stockAdvisorRepo->buscarConFiltros(
            $q, $categoria, $subcategoria, $marca, $pagina, $porPagina, $ordenar, $tags, $solucion
        );

        $totalPaginas = (int)ceil($resultado['total'] / $porPagina);

        $proyectos = $user
            ? $this->proyectoRepo->findByUser($user, $user->getActiveClienteCodigo())
            : [];

        $codigos = array_map(fn($a) => $a->getCodigoCalipso(), $resultado['items']);
        $stockMap = $stockAdvisorRepo->getStockMap($codigos);
        $tagsMap = $stockAdvisorRepo->getTagsMap($codigos);

        return $this->render('secure/external/catalogo/lista.html.twig', [
            'articulos' => $resultado['items'],
            'total' => $resultado['total'],
            'pagina' => $pagina,
            'totalPaginas' => $totalPaginas,
            'porPagina' => $porPagina,
            'vista' => $vista,
            'stockMap' => $stockMap,
            'tagsMap' => $tagsMap,
            'filtros' => [
                'q' => $q,
                'qchips' => $qchips,
                'categoria' => $categoria,
                'subcategoria' => $subcategoria,
                'marca' => $marca,
                'tags' => $tags,
                'ordenar' => $ordenar,
                'solucion' => $solucion,
            ],
            'opcionesFiltros' => [
                'soluciones' => $stockAdvisorRepo->getSoluciones(),
                'categorias' => $stockAdvisorRepo->getCategorias($solucion),
                'subcategorias' => $stockAdvisorRepo->getSubcategorias($categoria, $solucion),
                'marcas' => $marcasDisponibles,
                'tags' => $stockAdvisorRepo->getTagsDisponibles(),
            ],
            'proyectos' => $proyectos,
        ]);
    }

    #[Route('/productos/{codigo}/similares', name: 'app_catalogo_similares', methods: ['GET'])]
    public function similares(string $codigo): JsonResponse
    {
        $stockAdvisorRepo = $this->stockResolver->paraUsuario($this->getUser());

        $articulo = $stockAdvisorRepo->find($codigo);
        if (!$articulo || !$articulo->getCategoriaAdvisor()) {
            return $this->json([]);
        }

        $items = array_values(array_filter(
            $stockAdvisorRepo->buscarConFiltros(null, $articulo->getCategoriaAdvisor(), null, null, 1, 6)['items'],
            fn($a) => $a->getCodigoCalipso() !== $codigo
        ));

        return $this->json(array_map(fn($a) => [
            'codigo'      => $a->getCodigoCalipso(),
            'nombre'      => $a->getNombreDisplay(),
            'imagen'      => $a->getImagen(),
            'descripcion' => $a->getDescripcion(),
        ], array_slice($items, 0, 4)));
    }

    #[Route('/productos/{codigo}/plazos', name: 'app_catalogo_plazos', methods: ['GET'])]
    public function plazos(string $codigo, Request $request): JsonResponse
    {
        $puedeVerStock = $this->isGranted('ROLE_COMPRADOR') ||
            $this->isGranted('ROLE_ADMIN') ||
            $this->isGranted('ROLE_ADMINISTRACION') ||
            $this->isGranted('ROLE_INGENIERO_N1') ||
            $this->isGranted('ROLE_INGENIERO_N2');

        if (!$puedeVerStock) {
            return $this->json(['error' => 'No autorizado'], 403);
        }

        $articulo = $this->stockResolver->paraUsuario($this->getUser())->find($codigo);
        if (!$articulo) {
            return $this->json(['error' => 'Producto no encontrado'], 404);
        }

        $cantidad = max(1, (int) $request->query->get('cantidad', 1));
        $deposito = $this->leadtimeService->resolverDeposito($codigo);

        if ($deposito === null) {
            return $this->json(['consultarPlazos' => true, 'cantidadSolicitada' => $cantidad, 'items' => []]);
        }

        $resultado = $this->leadtimeService->consultarLeadtime($codigo, $cantidad, $deposito);

        return $this->json([
            'consultarPlazos'    => $resultado['consultarPlazos'],
            'cantidadSolicitada' => $cantidad,
            'items' => array_map(static fn(array $ltItem): array => [
                'cantidad'       => $ltItem['cantidad'],
                'disponible'     => $ltItem['disponible'],
                'fechaEntrega'   => $ltItem['fechaEntrega'] instanceof \DateTimeImmutable
                    ? $ltItem['fechaEntrega']->format('d/m/Y')
                    : $ltItem['fechaEntrega'],
                'deposito'       => $ltItem['deposito'] ?? '',
                'depositoNombre' => CalypsoLeadtimeService::getNombreDeposito($ltItem['deposito'] ?? ''),
            ], $resultado['items']),
        ]);
    }

    #[Route('/productos/{codigo}', name: 'app_catalogo_detalle')]
    public function detalle(string $codigo): Response
    {
        $user = $this->getUser();
        $stockAdvisorRepo = $this->stockResolver->paraUsuario($user);

        $articulo = $stockAdvisorRepo->find($codigo);
        if (!$articulo) {
            throw $this->createNotFoundException('Producto no encontrado');
        }

        $proyectos = $user
            ? $this->proyectoRepo->findByUser($user, $user->getActiveClienteCodigo())
            : [];

        $relacionados = array_values(array_filter(
            $stockAdvisorRepo->buscarConFiltros(null, $articulo->getCategoriaAdvisor(), null, null, 1, 5)['items'],
            fn($a) => $a->getCodigoCalipso() !== $articulo->getCodigoCalipso()
        ));

        $precio = null;
        $puedeVerPrecio = $user && (
            $this->isGranted('ROLE_COMPRADOR') ||
            $this->isGranted('ROLE_ADMIN') ||
            $this->isGranted('ROLE_ADMINISTRACION') ||
            $this->isGranted('ROLE_INGENIERO_N2')
        );
        if ($puedeVerPrecio) {
            $codigoCliente = $user->getActiveClienteCodigo() ?? 'DEMO';
            try {
                $precio = $this->preciosService->consultarPrecio(
                    $codigoCliente,
                    $articulo->getCodigoCalipso()
                );
            } catch (\RuntimeException) {
                // Sin precio disponible: se muestra sin precio
            }
        }

        $stock = $stockAdvisorRepo->getStock($articulo->getCodigoCalipso());

        $relacionados = array_slice($relacionados, 0, 4);
        $codigosRelacionados = array_map(fn($a) => $a->getCodigoCalipso(), $relacionados);
        $tagsMap = $stockAdvisorRepo->getTagsMap($codigosRelacionados);

        return $this->render('secure/external/catalogo/detalle.html.twig', [
            'articulo' => $articulo,
            'proyectos' => $proyectos,
            'relacionados' => $relacionados,
            'tagsMap' => $tagsMap,
            'precio' => $precio,
            'stockAdvisor' => $articulo,
            'stock' => $stock,
        ]);
    }
}
