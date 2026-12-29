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

---

## Hallazgo post-fix (2026-12-29) — búsqueda por código parcial daba 0 resultados

**Reporte nuevo** (tarjeta Trello "Busqueda", dos ejemplos):

1. Buscar `1756-L9` (prefijo de familia ControlLogix 5590) → "No se encontraron productos con los filtros aplicados". Buscar `5590` (el nombre de la familia) sí traía los 11 productos de esa familia.
2. Buscar `5034-L9004TS` esperando encontrar "CompactLogix 5390" → 0 resultados.

**Causa del caso 1**: el código real es `1756-L902TS` (`Codigo_Rockwell`) — sin separador entre "L9" y "02TS", por lo que no hay límite de palabra (`\b`) ahí. El word-boundary introducido en el hallazgo de 2026-12-04 exige coincidencia de **palabra completa**, y "1756-L9" no es una palabra completa dentro de "1756-L902TS". Es exactamente el trade-off que ese hallazgo ya daba por aceptado ("un código no matchea por substring si no está delimitado") — pero acá se confirma que los clientes sí buscan códigos por prefijo/fragmento en la práctica, no solo por palabra completa.

**Causa del caso 2**: no es un bug de búsqueda. `5034-L9004TS` no existe en `Advisor_Stock` bajo ningún código, y "CompactLogix 5390" tampoco existe como descripción/código en el catálogo (verificado contra la DB real de dev, 181k filas) — Racklatina no tiene ese producto cargado. Nada que corregir en la query; si el cliente insiste en que debería existir, es un hallazgo de catálogo/datos, no de búsqueda, a escalar aparte.

**Fix (caso 1)**: separar el tratamiento por tipo de columna en vez de aplicar word-boundary a las 6 por igual:

- `descripcion`, `descripcionAdvisor`, `categoriaAdvisor`, `subcategoriaAdvisor` (texto libre): se mantiene `REGEXP_LIKE` con `\b` — necesario para no reabrir el hallazgo de 2026-12-04 (tokens cortos tipo "9"/"A" matcheando como subcadena de palabras).
- `codigoCalipso`, `codigoRockwell` (código de producto): vuelve a `LIKE '%palabra%'` (subcadena) — los códigos no tienen separadores internos consistentes para aplicar límite de palabra, y el uso real es buscar por prefijo/fragmento (ej. familia "1756-L9", o un SKU parcial).

**Por qué no reabre el bug original (cross-columna / "CONTACTOR 9 A")**: el AND-por-palabra-dentro-de-la-misma-columna (fix de 2026-12-01) no se tocó — cada columna sigue exigiendo que TODAS las palabras de la búsqueda aparezcan en ELLA. Una búsqueda de texto como "CONTACTOR 9 A" casi nunca matchea en `codigoCalipso`/`codigoRockwell` como subcadena (los códigos no contienen la palabra "CONTACTOR" deletreada), así que la rama de columnas-código no aporta falsos positivos a búsquedas de texto. Verificado contra la DB real de dev: "CONTACTOR 9 A" sigue dando 81 resultados y "powerflex 525" sigue dando 45 (mismos números que el hallazgo de 2026-12-04), y "1756-L9" ahora trae las 7 variantes reales de esa familia (antes 0).

**Trade-off que se reintroduce conscientemente**: una búsqueda de un solo token muy corto que coincida con un código (ej. buscar literalmente "9") vuelve a ser ancha en las columnas de código (~53k filas con "9" como subcadena en `Codigo_Rockwell`, medido en dev). Se acepta porque es el comportamiento que un cliente espera al tipear un fragmento de código, y la paginación limita el impacto visual; no afecta a búsquedas de texto libre (que siguen con word-boundary).

**Test**: `testBusquedaPorCodigoParcialEncuentraLaFamiliaDeProductos` en `StockAdvisorQueryTraitTest.php`.

**Sensibilidad**: 🟢 interno/técnico, sin datos de clientes.

---

## Corrección al hallazgo anterior (2026-12-29) — "CompactLogix 5390" sí existe, en prod

El usuario pidió verificar contra prod antes de cerrar (no asumir por dev). Resultado de la verificación por SQL contra prod:

- El producto **sí existe**: `Codigo_Calipso=015034L9004TS`, `Codigo_Rockwell=5034L9004TS`, visible (`Visible_Advisor=1`), stock 0. **Dev no lo tiene** — hallazgo aparte de sync incompleto dev/prod, no tocado acá (dev sirve para verificar lógica de query, no como fuente de verdad de qué productos existen).
- **Causa real del 0-resultados**: el cliente buscó `5034-L9004TS` (con guión), pero el código real en Calypso está cargado **sin guión** (`5034L9004TS`). La variante XT del mismo producto sí tiene guión (`5034-L9004TSXT`, confirmado en la misma query) — es decir, el dato de origen es inconsistente en el uso del guión para el mismo código de fabricante, no es un patrón que se pueda asumir fijo.
- **Alcance del problema**: medido en dev (181k filas, mismo esquema/collation que prod), `Codigo_Rockwell` tiene guión en ~31.600 filas y no lo tiene en ~149.800 — no es un caso aislado de esta familia, es un patrón recurrente en todo el catálogo.

**Fix**: normalizar el guión en ambos lados de la comparación para las columnas de código (`codigoCalipso`, `codigoRockwell`), en vez de comparar el texto tal cual:

```php
$condicionesColumna[] = "REPLACE(s.$col, '-', '') LIKE :$param";
$qb->setParameter($param, '%' . str_replace('-', '', $palabra) . '%');
```

Esto hace que buscar `5034-L9004TS` o `5034L9004TS` encuentre el mismo producto sin importar si la búsqueda o el dato cargado tienen el guión.

**Pieza nueva**: `src/Doctrine/ReplaceFunction.php` — función DQL custom para `REPLACE(col, buscar, reemplazo)` (MySQL nativo), registrada en `config/packages/doctrine.yaml` → `orm.dql.string_functions.REPLACE`. Mismo patrón que `RegexpLikeFunction`. SQLite (usado en el test) ya trae `REPLACE` nativo, solo hace falta registrar la función a nivel DQL para que el parser la reconozca.

**Por qué no afecta lo demás**: verificado contra prod/dev reales que `CONTACTOR 9 A` sigue en 81 y `powerflex 525` sigue en 45 (sin cambios) — el `REPLACE` solo corre sobre las columnas de código, que ya no participaban en esos matches.

**Test**: `testBusquedaPorCodigoIgnoraGuionAunqueLaBaseNoLoTenga` en `StockAdvisorQueryTraitTest.php` (ejercita ambas direcciones: buscar con guión y sin guión contra un dato cargado de la forma contraria).

**Pendiente de verificación real**: confirmar en Test (no solo dev/prod por SQL directo) las búsquedas exactas del ticket (`1756-L9`, `5590`, `5034-L9004TS`) antes de cerrar la tarjeta. El hallazgo de sync dev/prod incompleto (falta toda la familia CompactLogix 5390 en dev) queda para comunicar aparte — no se tocó en este fix.

**Sensibilidad**: 🟢 interno/técnico, sin datos de clientes.
