# Contrato — Búsqueda de catálogo (`buscarConFiltros`)

**Sensibilidad**: 🟢 interno / técnico — sin datos de clientes ni credenciales. Se puede compartir con el equipo sin restricciones.

**Fuente de verdad**: código en `develop`, commit `578b35f` (2026-12-01). No hay otra implementación de búsqueda de catálogo en el repo.

**Motivo**: ticket de soporte ("Busqueda Tienda", prioridad Media, tag Soporte Tickets) reporta que buscar `powerflex 525` trae la unión de "todo lo powerflex" + "todo lo 525" en vez de solo productos que combinen ambos términos.

---

## Endpoint

`GET /catalogo/productos` → `app_catalogo_lista`
Archivo: `src/Controller/Secure/External/Catalogo/CatalogoController.php:123-190`

- **Sesión**: NO exige autenticación (ruta pública dentro del catálogo). `$this->getUser()` puede ser `null`; en ese caso `$proyectos = []` y el resolver de stock (`CatalogoStockResolver::paraUsuario`) decide la tabla por defecto para anónimos.
- **Query params reales** (nombres exactos, `request->query`):
  - `q` (string|null) — texto libre de búsqueda.
  - `categoria`, `subcategoria`, `marca`, `solucion` (string|null) — igualdad exacta, no LIKE.
  - `tag[]` (array, vía `request->query->all('tag')`) — multi-select de etiquetas.
  - `ordenar` — solo acepta `'az'|'za'`; cualquier otro valor cae a `'az'` (línea 133).
  - `pagina` — `max(1, ...)`, sin tope superior.
  - `por_pagina` — solo acepta `24|48|72`; cualquier otro valor cae a `24` (línea 135-137).
  - `vista` — pasa sin validar (`'grid'` por defecto), no se usa en la query.

- **Rareza de `marca`**: si la marca pedida no está entre `getMarcas($categoria, $subcategoria)`, se descarta silenciosamente (`$marca = null`, línea 143-147) — no hay error ni aviso al usuario, el filtro simplemente no se aplica.

---

## Query real: `StockAdvisorQueryTrait::buscarConFiltros`

Archivo: `src/Repository/StockAdvisorQueryTrait.php:15-73`. Compartido por `StockAdvisorRepository` (tabla `Advisor_Stock`, AR) y `StockAdvisorUyRepository` (tabla `Advisor_Stock_Uy`, UY) — mismo esquema, tabla resuelta por metadata Doctrine, nunca hardcodeada.

Filtro base, siempre aplicado: `s.visibleAdvisor IS NOT NULL AND s.visibleAdvisor != '0'` (línea 27-28).

### Búsqueda por texto (`q`) — líneas 30-36

```php
foreach (array_filter(array_map('trim', preg_split('/\s+/', $q))) as $i => $palabra) {
    $param = 'q' . $i;
    $qb->andWhere("s.descripcion LIKE :$param OR s.descripcionAdvisor LIKE :$param OR s.codigoCalipso LIKE :$param OR s.codigoRockwell LIKE :$param")
       ->setParameter($param, '%' . $palabra . '%');
}
```

- `$q` se parte por espacios (`preg_split('/\s+/', ...)`), se descartan vacíos.
- Entre palabras: **AND** (cada palabra agrega su propio `andWhere`). Esto ya es intersección, no unión — contradice la lectura literal del ticket.
- **Dentro de cada palabra**: OR contra 4 columnas distintas — `Descripcion` (500), `Descripcion_Advisor` (500), `Codigo_Calipso` (PK, 50, string, prefijo `01`=AR/`02`=UY), `Codigo_Rockwell` (100, nullable).
- **Causa real del síntoma reportado**: como el OR es entre columnas distintas, "powerflex" puede matchear en `Descripcion` de un producto y "525" matchear en `Codigo_Rockwell`/`Codigo_Calipso` de ese mismo producto sin que las dos coincidencias tengan relación semántica real (ej. "525" es una subcadena de un código interno numérico). El AND es técnicamente correcto pero el matching cross-columna produce falsos positivos que el usuario percibe como "unión de resultados".
- No hay normalización de acentos/mayúsculas explícita en PHP — depende del collation de MySQL de las columnas (no verificado en este contrato, no hay acceso a DB desde este entorno de lectura).

### Otros filtros (todos AND entre sí, líneas 37-56)

- `solucion`, `categoria`, `subcategoria`, `marca`: igualdad exacta (`=`), no LIKE.
- `tags` (array): cada tag es `s.tags LIKE '%tag%'`, combinados entre sí con **OR** (línea 49-55) — a diferencia de las palabras de `q`, acá sí es unión intencional (filtro multi-select tipo checkbox). `s.tags` es un campo `text` con valores CSV libres del ERP (ver memoria `catalogo_tags_vs_stock`).

### Orden y paginación (líneas 58-70)

- `COUNT` se calcula clonando el QueryBuilder **antes** de aplicar `select/orderBy/paginación` (correcto, evita que el `SELECT s` interfiera).
- Orden fijo primero por disponibilidad de stock (`CASE WHEN s.stock > 0 THEN 0 ELSE 1 END`, siempre ASC — productos con stock primero), y como segundo criterio `descripcionAdvisor` ASC/DESC según `ordenar`.
- No hay límite superior de `pagina`; pedir una página fuera de rango simplemente devuelve `items: []` con `total` correcto.

---

## Front-end (confirmado, no es la causa del bug)

`templates/secure/external/catalogo/lista.html.twig`:

- Input oculto único `name="q"` (línea 505) es lo único que viaja al backend.
- El JS inline (líneas 751-817) tokeniza el texto solo para render visual de chips removibles (`#q-chips`, línea 542), pero siempre hace `palabras.join(' ')` antes de `submit()` — el form GET manda `q=powerflex+525` como una sola cadena, exactamente lo que el backend espera.
- `tag[]` (checkboxes del sidebar, línea 467) es un array totalmente independiente de las palabras de `q`; no se mezclan.
- `filtrosActivosCount` (línea 345, la tarjeta amarilla "N filtros" de la captura del ticket) **no cuenta** las palabras de `q`, solo `solucion + categoria + subcategoria + marca + tags.length`.

---

## Errores del sistema actual que NO hay que replicar

- El cross-columna del `LIKE` por palabra (línea 33) es el defecto a corregir — no es una "feature" a preservar.
- El descarte silencioso de `marca` inválida (controller línea 144-147) sin feedback al usuario es un comportamiento preexistente separado; no tocar en este fix salvo que se abra como hallazgo aparte.

## Hallazgos de seguridad (internos)

Ninguno relevante a este endpoint: es de solo lectura, sin datos sensibles de cliente (precios no se muestran, catálogo es público), sin acciones transaccionales.

---

## Conclusión para `/implementar`

El fix debe exigir que, para cada palabra de `q`, el match ocurra **dentro de la misma columna** en vez de permitir columnas distintas por palabra. Ej. reemplazar el OR-entre-columnas-por-palabra por un OR-entre-columnas-de-la-frase-completa-por-columna:

```php
$orPorColumna = [];
foreach (['descripcion', 'descripcionAdvisor', 'codigoCalipso', 'codigoRockwell'] as $col) {
    $condiciones = [];
    foreach ($palabras as $i => $palabra) {
        $param = $col . '_q' . $i;
        $condiciones[] = "s.$col LIKE :$param";
        $qb->setParameter($param, '%' . $palabra . '%');
    }
    $orPorColumna[] = '(' . implode(' AND ', $condiciones) . ')';
}
$qb->andWhere(implode(' OR ', $orPorColumna));
```

Esto preserva: match multi-palabra (todas las palabras deben aparecer), pero ahora todas dentro de la **misma** columna — eliminando el falso positivo cross-columna.
