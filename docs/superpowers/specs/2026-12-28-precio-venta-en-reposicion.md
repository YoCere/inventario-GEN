# Spec R2 — Precio de venta opcional en el botón + (reposición)

Fecha: 2026-12-28 · Estado: **propuestas en curso**

## Problema
El panel + (Productos → "Llegó mercadería") permite cambiar el precio de compra (opcional, con
"¿Cambió? Editar"), pero no el de venta. Si la mercadería nueva llega más cara, el dueño quiere
venderla más cara y hoy tiene que ir aparte a editar el producto.

## Lo que pidió el dueño
- Poder poner el **precio de venta** desde el mismo panel.
- **Opcional, nunca forzado.** Vista limpia que no confunda al que registra.

## Estado actual (main 81ebde1)
- `resources/views/livewire/products/quick-restock.blade.php`: resumen "Precio de compra por unidad"
  + botón "¿Cambió? Editar"; al editar muestra "Antes: X" y "Usar el anterior".
- `App\Livewire\Products\QuickRestock` → `PurchaseService::quickRestock(product, qty, unitCostCents, userId, supplierId)`.
- La compra rápida actualiza `purchase_price` vía el flujo de recepción (registra `priceChanges`).
- `<x-currency-input>` + `window.MoneyInput` (coma o punto) para montos.

## Requisitos
1. Precio de venta **opcional**: si no se toca, no cambia nada.
2. Mismo patrón visual que el de compra (resumen + "Editar"), sin agregar ruido. Considerar agrupar
   ambos precios en un solo bloque "Precios" para no alargar el panel en celular.
3. Ayuda útil sin abrumar: margen resultante (Bs y %) cuando cambia compra o venta; aviso suave si la
   venta queda por debajo del costo (no bloquear, confirmar).
4. Cambio de precio de venta **auditado** igual que hoy (AuditService / historial de precios), con
   referencia a la compra REP-…
5. Servidor valida: entero en centavos ≥ 1 si se envía; null = no tocar. Permiso: el cambio de precio
   de venta exige el mismo permiso que editar productos (definir cuál: `products.edit`?). Si el usuario
   tiene `purchases.manage` pero no permiso de precios → no ve la opción.
6. Atómico: compra + cambio de precio en la misma transacción.
7. No rompe: tests actuales de QuickRestock, flujo de compras normal, venta (usa `selling_price`).

## Fuera de alcance
- Precios por lote / FIFO de costos. Listas de precios.

## Implementado (rama feat/reposicion-precio-venta)
- Panel +: enlace discreto «Venta: X · Cambiar venta ›» (o «Sin precio de venta · Poner venta ›») bajo la
  tarjeta de compra; abre una tarjeta propia con «Antes», «Usar el anterior»/«Cancelar», margen (Bs y %,
  mismo cálculo que la columna Margen), sugerido opcional que mantiene el margen si cambió el costo, y aviso
  ámbar si la venta queda bajo el costo (el primer toque cambia el botón a «Confirmar igual»; no bloquea).
- Permiso: `products.manage`. Sin él no se renderiza el enlace y el servidor responde 403 si llega un precio.
- `PurchaseService::quickRestock(..., ?int $supplierId = null, ?int $sellingPriceCents = null)`: null = no
  tocar; < 1 → PurchaseException. Lo aplica y audita `receiveItems` (`producto.precio_actualizado_por_compra`
  con `purchase_invoice` REP-…) dentro de la misma transacción.

## Fuera de alcance (conocido)
- Cancelar una compra REP **no revierte** los precios de compra ni de venta que actualizó (ya pasaba con el
  costo). El precio anterior queda en la auditoría si hace falta restaurarlo a mano.
