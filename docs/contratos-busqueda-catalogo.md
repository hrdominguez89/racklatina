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

---

## Hallazgo post-fix (2026-12-04) — tokens de 1-2 caracteres no discriminan

**Estado del fix de arriba**: implementado y en `origin/develop` (commit `8a885a1`). Confirmado con `git fetch` — no es un problema de deploy pendiente.

**Reporte nuevo en Test** (María Dolores Ferreiro, vía comentario, captura adjunta): buscar `CONTACTOR 9 A` devuelve **251 resultados**, no un listado acotado.

**Causa — distinta a la ya corregida, no cross-columna:**

El fix de same-column sigue usando `LIKE '%token%'` (substring) por cada palabra. Para tokens de 1-2 caracteres esto no filtra casi nada:

- `A` como substring: la palabra "Contactor" ya contiene la letra "a" (c-o-n-t-a-c-t-o-r). Cualquier descripción que matchee `CONTACTOR` matchea `A` automáticamente — el token "A" no aporta ninguna restricción adicional.
- `9` como substring: matchea cualquier código o descripción que tenga un "9" en cualquier posición (rating, fragmento de código interno, voltaje, etc.), sin relación con lo que el usuario probablemente buscaba (ej. "tamaño/size 9" en la nomenclatura Rockwell de contactores).

Con esos dos tokens efectivamente inertes, la búsqueda real queda reducida a `CONTACTOR AND 9` en la misma columna — todavía demasiado amplio porque "9" aparece en decenas de códigos de producto no relacionados.

**Esto no es un bug del fix de arriba** — es una limitación estructural de buscar por substring (`LIKE '%x%'`) en vez de por coincidencia de palabra completa o un motor de búsqueda real. El fix de same-column sigue siendo necesario y correcto para el caso que motivó el ticket original; este es un hallazgo aparte.

**Sensibilidad**: ✅ transferible — es una limitación técnica de diseño, sin datos sensibles.

### Decisión tomada: opción 2 — word-boundary para todos los tokens

Implementado en `StockAdvisorQueryTrait.php:30-46` reemplazando `LIKE '%palabra%'` por `REGEXP_LIKE(s.columna, :patron) = 1`, con `:patron = '\b' . preg_quote($palabra) . '\b'`. Mantiene AND-de-palabras dentro de la misma columna (fix anterior), pero ahora cada palabra debe aparecer como **palabra completa** (delimitada por un carácter no alfanumérico o inicio/fin de string), no como subcadena.

**Piezas nuevas:**

- `src/Doctrine/RegexpLikeFunction.php` — función DQL custom que traduce `REGEXP_LIKE(col, patron)` a la función nativa de MySQL 8 (`REGEXP_LIKE`, motor de regex ICU, soporta `\b`).
- `config/packages/doctrine.yaml` — registro `orm.dql.string_functions.REGEXP_LIKE` para que el DQL de toda la app reconozca la función.
- `preg_quote($palabra)` escapa metacaracteres de regex en lo que el usuario tipeó, para que `.`, `(`, `*`, etc. no rompan el patrón ni generen matches inesperados.

**Verificado contra MySQL real** (no solo el test con sqlite+UDF): la DB de desarrollo (181.372 filas reales sincronizadas de Calypso, misma instancia MySQL 8.0.46 que test/prod según `.env`) confirma:

- `powerflex 525` → 45 resultados, todos `PowerFlex 525 ...` genuinos.
- `CONTACTOR 9 A` → 81 resultados, todos `IEC 9 A Contactor` / `9 A Miniature Contactor` — bajó de los 251 reportados y ahora son semánticamente correctos.
- Collation existente (`utf8mb4_0900_ai_ci` por defecto) ya hace que `REGEXP_LIKE` sea case-insensitive, igual que el `LIKE` anterior — no se perdió ese comportamiento.
- Tiempo de respuesta (4 búsquedas contra 181k filas): ~0.6s cada una — mismo orden de magnitud que antes (ni `LIKE '%x%'` ni `REGEXP_LIKE` pueden usar índice, no hay regresión de performance relativa).

**Trade-off aceptado conscientemente**: si el catálogo real tiene un código como "0525" (con cero a la izquierda) y el usuario busca "525", ya no matchea por substring — debe escribir el token exacto delimitado por separadores. Se consideró preferible a los falsos positivos masivos del comportamiento anterior; no se detectó este patrón de códigos con ceros a la izquierda en los ejemplos reales relevados.

**Pendiente de verificación real** (fuera del alcance de este contrato, ver `/cerrar-entrega`): confirmar en el entorno de Test real (no solo dev) con las búsquedas exactas que reportó María Dolores Ferreiro, antes de dar el ticket por cerrado.

---

## Hallazgo post-fix (2026-12-14) — la búsqueda no incluía nombre de categoría/subcategoría

**Reporte nuevo** (captura adjunta): con el filtro de categoría "Arranques Suaves" marcado en el sidebar, el usuario buscó `arranques` en el buscador de texto y obtuvo 0 resultados ("No se encontraron productos con los filtros aplicados").

**Causa**: `$columnas` en `buscarConFiltros` (línea 32 original) solo incluía `descripcion`, `descripcionAdvisor`, `codigoCalipso`, `codigoRockwell`. El nombre de la categoría/subcategoría (`s.categoriaAdvisor` / `s.subcategoriaAdvisor`, columnas `Categoria_Advisor` / `SubCategoria_Advisor` en `Advisor_Stock`) no entraba en el OR-por-columna de la búsqueda de texto — son filtros aparte (`categoria`, `subcategoria` como igualdad exacta), nunca se cruzaban con `q`.

**Fix**: se agregó `categoriaAdvisor` y `subcategoriaAdvisor` al array `$columnas` en `StockAdvisorQueryTrait.php`. Mismo mecanismo de word-boundary (`REGEXP_LIKE` + `\b`) que las demás columnas, sin piezas nuevas. Ahora buscar `arranques` matchea cualquier producto cuya categoría o subcategoría contenga esa palabra, sin necesidad de tener el filtro de categoría aplicado.

**Test**: `testBusquedaPorNombreDeCategoriaONombreDeSubcategoria` en `StockAdvisorQueryTraitTest.php`.

**Alcance no tocado**: `marca` y `soluciones` quedan fuera de la búsqueda de texto (solo como filtro exacto) — el ticket y la captura solo mencionan categoría; si se pide lo mismo para marca, es un hallazgo aparte.

**Sensibilidad**: 🟢 interno/técnico, sin datos de clientes.
