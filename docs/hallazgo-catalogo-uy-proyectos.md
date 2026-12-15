# Hallazgo — Catálogo UY queda aislado de Proyectos/Cotizaciones/Import Excel

**Fecha:** 2026-11-24
**Origen:** tarjeta Trello "Artículos UY" (lista Soporte Tickets, etiqueta MEDIA)
**Clasificación:** 🟡 Sanitizar antes de compartir fuera del equipo+cliente (menciona un gap de validación, no un secreto ni una vulnerabilidad vigente en producción)

## Qué pedía la tarjeta

> Armar lógica para resolver que si un cliente es de UY, muestre artículos de UY solamente. Vamos a crear la tabla Advisor_Stock_Uy para esto en desarrollo y validarlo.

## Qué se implementó (dentro del alcance pedido)

- `App\Enum\PaisCliente::fromCodigoCalipso()` — resuelve país por el prefijo del `Codigo_Calipso` del cliente activo ("01"=AR, "02"=UY), siguiendo la misma convención ya confirmada por Calypso que usa `CalypsoLeadtimeService::resolverDeposito()` (comentario línea ~205-215, confirmado 22/07/2026).
- `App\Entity\StockAdvisorUy` + `StockAdvisorUyRepository` — espejo de `StockAdvisor`/`StockAdvisorRepository`, mapeado a la tabla nueva `Advisor_Stock_Uy` (misma lógica de queries, extraída a `StockAdvisorQueryTrait` para no duplicar código).
- `App\Services\CatalogoStockResolver` — dado el usuario logueado (o anónimo), devuelve el repositorio correcto (`StockAdvisorRepository` o `StockAdvisorUyRepository`) según el país de su empresa activa (`User::getActiveClienteCodigo()`). Sin empresa activa → AR (comportamiento actual, sin cambios).
- `CatalogoController` (index, lista, detalle, similares, plazos) ahora resuelve el repositorio vía ese servicio en vez de tener `StockAdvisorRepository` fijo.
- `doctrine.yaml`: `advisor_stock_uy` agregado al `schema_filter` (tabla propiedad de Calypso, read-only, Doctrine no debe migrarla).

**Pendiente de validar:** la tabla `Advisor_Stock_Uy` todavía no existe en la base de desarrollo local (`racklatina_prod`, verificado con `information_schema.TABLES`). El código está listo; falta que el equipo de Calypso la cree y cargue datos para probar el flujo real end-to-end, como dice la tarjeta ("vamos a crear la tabla... y validarlo").

## Lo que quedó fuera de alcance (el hallazgo)

`StockAdvisorRepository` (la tabla AR) se usa en **3 lugares más** que no tocamos porque la tarjeta solo pedía navegación/listado del catálogo:

| Archivo | Uso |
|---|---|
| `src/Services/StockAdvisorService.php` | `validarStock()` — valida stock disponible antes de agregar un artículo a un proyecto |
| `src/Controller/Secure/External/Catalogo/ProyectoController.php` | `agregarArticulo()` — busca el artículo por `Codigo_Calipso` en `Advisor_Stock` antes de crear el `ProyectoItem` |
| `src/Services/ProyectoExcelImporter.php` | importación masiva de artículos a un proyecto vía Excel |

**Consecuencia concreta:** un cliente de Uruguay ya puede navegar el catálogo y ver correctamente sus artículos (desde `Advisor_Stock_Uy`). Pero si ese mismo cliente intenta **agregar un artículo UY a un proyecto/cotización**, o importarlo por Excel, el código lo busca únicamente en `Advisor_Stock` (AR) y no lo encuentra:
- `StockAdvisorService::validarStock()` lo trataría como "sin stock" (no tira error, pero bloquea la cantidad).
- `ProyectoController::agregarArticulo()` lo trataría como "artículo no encontrado".

Es decir: **el catálogo queda bien, pero el flujo de compra/cotización para UY se rompe en silencio** si no se extiende el mismo `CatalogoStockResolver` a esos tres puntos.

## Propuesta

No se absorbió como parte de esta tarjeta para no reestimar alcance por cuenta propia. Si se quiere habilitar el flujo completo (proyectos/cotizaciones/import Excel) para clientes UY, es un ticket aparte, acotado: inyectar `CatalogoStockResolver` en `StockAdvisorService`, `ProyectoController` y `ProyectoExcelImporter` en los 3 puntos señalados arriba, reemplazando el repositorio fijo por el que corresponde al cliente del proyecto. El diseño ya soporta esto sin refactor adicional (ambos repositorios comparten la misma interfaz vía `StockAdvisorQueryTrait`).
