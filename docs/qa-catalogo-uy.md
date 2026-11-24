# QA — Catálogo UY (tarjeta Trello "Artículos UY")

**Precondición de entorno (una sola vez):**
- `.env` → `DATABASE_URL` debe apuntar a la base `racklatina` (no `racklatina_prod`, que no tiene `Advisor_Stock_Uy`).
- Esa base le faltaban las tablas `Clientes` y `Vendedores` en mayúscula (solo tenía `clientes`/`vendedores` en minúscula) — se agregaron como VIEW (`CREATE OR REPLACE VIEW Clientes AS SELECT * FROM clientes`, ídem Vendedores). Si alguien recrea la base desde cero, hay que volver a crear esas 2 vistas o el portal entero rompe con "Table 'racklatina.Clientes' doesn't exist".
- Usuario de prueba UY ya creado: `test.comprador.uy@racklatina.com.ar` / `Comprador123!` (empresa `02000092`, LANAS TRINIDAD S.A., cliente real de Uruguay). Si no existe, correr `php bin/console app:create-test-users`.
- Usuario de prueba AR para comparar: `test.comprador@racklatina.com.ar` / `Comprador123!` (empresa `01000225`, YPF).

## ⚠️ Dato importante antes de probar

**Hoy todos los artículos de `Advisor_Stock_Uy` (172.289 filas) tienen `Visible_Advisor = 0`.** Eso significa que el listado del catálogo le va a aparecer **vacío** a cualquier cliente UY — es esperado, es un estado de los datos (Calypso todavía no marcó nada como visible), **no un bug del código**. La ficha de producto individual SÍ funciona igual (no filtra por `Visible_Advisor`), así que se puede validar con un código puntual. Si Calypso habilita `Visible_Advisor=1` en algunas filas, el listado debería empezar a mostrarlas automáticamente sin tocar código.

## Checklist

- [ ] **Login como `test.comprador.uy@racklatina.com.ar`** → entra sin error (puede pedir cambio de contraseña la primera vez, es la política de contraseñas del ticket 7, no relacionado a esto).
- [ ] **`/catalogo`** (home) → carga sin error 500. Hoy no debería mostrar "recomendados" (mismo motivo: `Visible_Advisor=0`).
- [ ] **`/catalogo/productos`** (listado) → carga sin error 500. Hoy debería decir "No se encontraron productos" (esperado, ver nota arriba).
- [ ] **`/catalogo/productos/02800FAF6CU706`** (ficha de un artículo UY real) → debe mostrar "800F BUTTON CAP" con código, imagen/fallback, categoría. Si da 404, algo rompió la resolución de país.
- [ ] **Mismo código UY (`02800FAF6CU706`) logueado como `test.comprador@racklatina.com.ar` (AR)** → debe dar **404** "Producto no encontrado". Si lo encuentra, la separación entre tablas falló.
- [ ] **Un código AR real (ej. `01800TNX2KF4`) logueado como el usuario UY** → debe dar **404** también (prueba cruzada inversa).
- [ ] **Catálogo normal con `test.comprador@racklatina.com.ar` (AR)** → debe seguir mostrando productos como siempre (regresión — no se rompió nada del flujo existente).
- [ ] **Endpoints JSON** `/catalogo/productos/{codigoUY}/similares` y `/catalogo/productos/{codigoUY}/plazos` → responden 200 sin excepción (plazos puede devolver `"consultarPlazos": true` porque el depósito UY todavía no está mapeado en `CalypsoLeadtimeService` — esperado, no es parte de este ticket).
- [ ] **(Opcional, con un usuario ROLE_ADMIN real)** usar el selector de cliente (`/catalogo/switch-empresa`) para cambiar a un cliente UY cualquiera (ej. `02000092`, `02000030`, `02000556`) y repetir los puntos de arriba — confirma que el selector de empresa de un admin también dispara la lógica UY.

## Fuera de alcance de esta tarjeta (no probar, está documentado como hallazgo)

No probar "agregar artículo UY a un proyecto/cotización" ni "importar Excel con códigos UY" — ver `docs/hallazgo-catalogo-uy-proyectos.md`. Esos 3 puntos (`StockAdvisorService`, `ProyectoController::agregarArticulo`, `ProyectoExcelImporter`) todavía solo conocen `Advisor_Stock` (AR) y van a fallar si se les pasa un código `02...`. Es un ticket aparte.
