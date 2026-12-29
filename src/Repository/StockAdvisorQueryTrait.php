<?php

namespace App\Repository;

/**
 * Queries de catálogo compartidas entre Advisor_Stock (AR) y Advisor_Stock_Uy (UY).
 * Ambas tablas tienen el mismo esquema de columnas; el nombre de tabla real
 * se resuelve vía metadata de Doctrine, nunca hardcodeado.
 *
 * @see StockAdvisorRepository
 * @see StockAdvisorUyRepository
 */
trait StockAdvisorQueryTrait
{
    public function buscarConFiltros(
        ?string $q,
        ?string $categoria,
        ?string $subcategoria,
        ?string $marca,
        int $pagina = 1,
        int $porPagina = 24,
        string $ordenar = 'az',
        array $tags = [],
        ?string $solucion = null,
    ): array {
        $qb = $this->createQueryBuilder('s')
            ->where('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('cero', '0');

        if ($q) {
            $palabras = array_filter(array_map('trim', preg_split('/\s+/', $q)));
            if (!empty($palabras)) {
                // Columnas de texto libre: word-boundary (\b) evita que tokens cortos
                // ("A", "9") matcheen como parte de otra palabra (ver
                // docs/contratos-busqueda-catalogo.md, hallazgo 2026-12-04).
                $columnasTexto = ['descripcion', 'descripcionAdvisor', 'categoriaAdvisor', 'subcategoriaAdvisor'];
                // Columnas de código: subcadena, porque los clientes buscan por
                // prefijo/fragmento de código (ej. "1756-L9" para encontrar toda la
                // familia 1756-L902TS/L905TS/L908TS) y el código no tiene separadores
                // internos donde aplicar un límite de palabra (ver hallazgo 2026-12-29).
                $columnasCodigo = ['codigoCalipso', 'codigoRockwell'];

                $orPorColumna = [];
                foreach ($columnasTexto as $col) {
                    $condicionesColumna = [];
                    foreach (array_values($palabras) as $i => $palabra) {
                        $param = $col . '_q' . $i;
                        $condicionesColumna[] = "REGEXP_LIKE(s.$col, :$param) = 1";
                        $qb->setParameter($param, '\\b' . preg_quote($palabra) . '\\b');
                    }
                    $orPorColumna[] = '(' . implode(' AND ', $condicionesColumna) . ')';
                }
                foreach ($columnasCodigo as $col) {
                    $condicionesColumna = [];
                    foreach (array_values($palabras) as $i => $palabra) {
                        $param = $col . '_q' . $i;
                        // El mismo código de fabricante aparece con y sin guión según
                        // cómo se cargó en Calypso (ej. "5034L9004TS" vs
                        // "5034-L9004TSXT") — se ignora el guión de ambos lados antes
                        // de comparar (ver docs/contratos-busqueda-catalogo.md, hallazgo 2026-12-29).
                        $condicionesColumna[] = "REPLACE(s.$col, '-', '') LIKE :$param";
                        $qb->setParameter($param, '%' . str_replace('-', '', $palabra) . '%');
                    }
                    $orPorColumna[] = '(' . implode(' AND ', $condicionesColumna) . ')';
                }
                $qb->andWhere(implode(' OR ', $orPorColumna));
            }
        }
        if ($solucion) {
            $qb->andWhere('s.soluciones = :solucion')->setParameter('solucion', $solucion);
        }
        if ($categoria) {
            $qb->andWhere('s.categoriaAdvisor = :cat')->setParameter('cat', $categoria);
        }
        if ($subcategoria) {
            $qb->andWhere('s.subcategoriaAdvisor = :sub')->setParameter('sub', $subcategoria);
        }
        if ($marca) {
            $qb->andWhere('s.marca = :marca')->setParameter('marca', $marca);
        }
        if (!empty($tags)) {
            $orParts = [];
            foreach ($tags as $i => $tag) {
                $orParts[] = "s.tags LIKE :tag$i";
                $qb->setParameter("tag$i", '%' . $tag . '%');
            }
            $qb->andWhere(implode(' OR ', $orParts));
        }

        $total = (clone $qb)->select('COUNT(s.codigoCalipso)')->getQuery()->getSingleScalarResult();

        $direction = $ordenar === 'za' ? 'DESC' : 'ASC';

        $items = $qb
            ->select('s')
            ->addSelect('CASE WHEN s.stock > 0 THEN 0 ELSE 1 END AS HIDDEN tiene_stock_orden')
            ->orderBy('tiene_stock_orden', 'ASC')
            ->addOrderBy('s.descripcionAdvisor', $direction)
            ->setFirstResult(($pagina - 1) * $porPagina)
            ->setMaxResults($porPagina)
            ->getQuery()
            ->getResult();

        return ['items' => $items, 'total' => (int)$total];
    }

    public function getSoluciones(): array
    {
        return $this->createQueryBuilder('s')
            ->select('DISTINCT s.soluciones')
            ->where('s.soluciones IS NOT NULL')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('cero', '0')
            ->orderBy('s.soluciones', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();
    }

    public function getCategorias(?string $solucion = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('DISTINCT s.categoriaAdvisor')
            ->where('s.categoriaAdvisor IS NOT NULL')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('cero', '0');

        if ($solucion) {
            $qb->andWhere('s.soluciones = :solucion')->setParameter('solucion', $solucion);
        }

        return $qb->orderBy('s.categoriaAdvisor', 'ASC')->getQuery()->getSingleColumnResult();
    }

    public function getSubcategorias(?string $categoria = null, ?string $solucion = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('DISTINCT s.subcategoriaAdvisor')
            ->where('s.subcategoriaAdvisor IS NOT NULL')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('cero', '0');

        if ($solucion) {
            $qb->andWhere('s.soluciones = :solucion')->setParameter('solucion', $solucion);
        }

        if ($categoria) {
            $qb->andWhere('s.categoriaAdvisor = :cat')->setParameter('cat', $categoria);
        }

        return $qb->orderBy('s.subcategoriaAdvisor', 'ASC')->getQuery()->getSingleColumnResult();
    }

    public function getMarcas(?string $categoria = null, ?string $subcategoria = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('DISTINCT s.marca')
            ->where('s.marca IS NOT NULL AND s.marca != :empty')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('empty', '')
            ->setParameter('cero', '0');

        if ($categoria) {
            $qb->andWhere('s.categoriaAdvisor = :cat')->setParameter('cat', $categoria);
        }

        if ($subcategoria) {
            $qb->andWhere('s.subcategoriaAdvisor = :subcat')->setParameter('subcat', $subcategoria);
        }

        return $qb->orderBy('s.marca', 'ASC')->getQuery()->getSingleColumnResult();
    }

    public function getRecomendados(int $limit = 8): array
    {
        $tabla = $this->getClassMetadata()->getTableName();

        $codigos = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT Codigo_Calipso FROM $tabla
             WHERE Imagen IS NOT NULL AND Stock > 0
               AND Visible_Advisor IS NOT NULL AND Visible_Advisor != 0
             ORDER BY RAND() LIMIT :limit",
            ['limit' => $limit],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]
        );

        if (empty($codigos)) {
            return [];
        }

        return $this->createQueryBuilder('s')
            ->where('s.codigoCalipso IN (:codigos)')
            ->setParameter('codigos', $codigos)
            ->getQuery()
            ->getResult();
    }

    public function getStock(string $codigoCalipso): ?float
    {
        $row = $this->createQueryBuilder('s')
            ->select('s.stock')
            ->where('s.codigoCalipso = :codigo')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('codigo', $codigoCalipso)
            ->setParameter('cero', '0')
            ->getQuery()
            ->getOneOrNullResult();

        return $row !== null ? (float)($row['stock'] ?? 0) : null;
    }

    public function getTagsDisponibles(): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('DISTINCT s.tags')
            ->where('s.tags IS NOT NULL AND s.tags != :vacio AND s.tags != :header')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('vacio', '')
            ->setParameter('header', 'Tags')
            ->setParameter('cero', '0')
            ->getQuery()
            ->getSingleColumnResult();

        $tags = [];
        foreach ($rows as $row) {
            foreach (array_map('trim', explode(',', $row)) as $tag) {
                if ($tag !== '') {
                    $tags[$tag] = true;
                }
            }
        }

        $tags = array_keys($tags);
        sort($tags);

        return $tags;
    }

    public function getTagsMap(array $codigos): array
    {
        if (empty($codigos)) return [];

        $rows = $this->createQueryBuilder('s')
            ->select('s.codigoCalipso', 's.tags')
            ->where('s.codigoCalipso IN (:codigos)')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('codigos', $codigos)
            ->setParameter('cero', '0')
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $map[$row['codigoCalipso']] = $row['tags'] ?: null;
        }

        return $map;
    }

    public function getStockMap(array $codigos): array
    {
        if (empty($codigos)) return [];

        $rows = $this->createQueryBuilder('s')
            ->select('s.codigoCalipso', 's.stock')
            ->where('s.codigoCalipso IN (:codigos)')
            ->andWhere('s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != :cero')
            ->setParameter('codigos', $codigos)
            ->setParameter('cero', '0')
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $map[$row['codigoCalipso']] = (float)($row['stock'] ?? 0);
        }

        return $map;
    }
}
