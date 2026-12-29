# Facturación

## Alcance integrado

El menú **Facturación** contiene la consulta paginada y la creación de facturas. Ambas pantallas trabajan directamente con las tablas fiscales de `iohanes_14`.

La consulta combina `facturas` con `clientes`, `empresas`, `claves_cortas`, `formas_pago`, `metodos_pago` y `usuarios`. Permite buscar por ID, folio, serie, UUID, cliente, emisor, receptor o RFC.

## Catálogos del formulario

- Emisor: `empresas`.
- Cliente: `clientes` activos.
- Razón social receptora: `claves_cortas`, limitada al cliente elegido.
- Conceptos: `conceptos`, limitados a la empresa emisora.
- Método y forma de pago: `metodos_pago` y `formas_pago`.
- Uso CFDI y moneda: `catalogo_usos_cfdi` y `catalogo_monedas`.

Las razones sociales y los conceptos se solicitan bajo demanda para evitar enviar miles de registros en el HTML inicial.

## Guardado

El backend vuelve a validar todas las relaciones, cantidades e IVA. En facturación manual, el importe capturado representa el total con IVA de la partida y el precio unitario se calcula según la cantidad. Para cada partida se calcula el unitario sin IVA, neto y total con IVA.

`facturas`, `detalle_factura` y la relación opcional con `pagos` se guardan dentro de una sola transacción. Se utiliza `PDO::lastInsertId()` en lugar de `MAX(id)`, eliminando el riesgo de asociar conceptos a la factura de otro proceso concurrente. Cualquier error revierte todo el conjunto.

Antes de enviar, un modal muestra el número de conceptos, subtotal, IVA, total y desglose de cada partida.

## Editar una factura sin UUID

En **Facturación → Facturas**, haz clic derecho sobre la fila o usa el botón de tres puntos y elige **Editar factura**. El formulario carga los datos fiscales y las partidas actuales. Si una partida ya no pertenece al catálogo de la emisora, selecciona un concepto vigente o quita esa partida. Cambiar de emisora solicita confirmación antes de retirar las partidas.

**Guardar cambios** muestra el resumen para confirmar. Se actualiza la factura original y se conservan el ID, serie, folio, usuario creador y vínculos con la captura y el pago. La factura queda pendiente de timbrado. **Cancelar** vuelve al listado con los filtros de origen.

La edición requiere una factura sin UUID tanto al abrir como al guardar. En el portal de clientes se comprueban la cartera y las emisoras autorizadas. Si otro proceso modifica la factura durante la edición, el servidor rechaza el guardado y se debe abrir la versión actual. La prueba `php tests/invoice_edit.php` usa tablas temporales y comprueba también la reversión de cambios al fallar una partida.

## Desahogo facturas

**Facturación → Desahogo facturas** (`?invoice=desahogo`) está disponible para operadores internos. Permite elegir una emisora autorizada y una razón social de la cartera 13 con RFC diferente. La vista previa distribuye el monto en facturas de $40,000 a $400,000 MXN con IVA incluido, hasta 10,000 por lote. Se puede recalcular antes de confirmar.

Cada factura se guarda en una transacción con una partida provisional del concepto 3752, cantidad 1 e IVA del 16 %. Este concepto es común a todas las emisoras solo en este módulo. Se conserva el estado de pago «Pagado» del sistema anterior, sin asociar movimientos ni pagos. La sesión conserva las últimas cinco distribuciones y los identificadores ya guardados para reintentar filas pendientes.

El proceso externo `dameFacturaSinCuadrarEsp()` reconoce las facturas por `nombre = 13`, `usuario_crea = 10051` y `cuadrado` nulo o cero. El operador real queda registrado en el log del servidor. El listado muestra «Desahogo pendiente» y el sistema bloquea el timbrado mientras la factura siga en ese estado. Este módulo no invoca al proceso externo, al servicio de timbrado ni al envío de correo.

## Timbrado fiscal

El alta conserva el estado `Pendiente` y no emite automáticamente. Desde el listado, el botón **Timbrar** solicita confirmación explícita y envía la factura al servicio fiscal. El servidor vuelve a comprobar que la factura exista y no tenga UUID antes de llamar al servicio.

Cada fila ofrece un menú contextual con clic derecho y un botón visible de acciones. Para pendientes contiene edición, timbrado, PDF previo, PRE XML y eliminación. Para timbradas contiene PDF, XML y reenvío por correo. Todas las escrituras usan sesión, CSRF y confirmación.

El envío automático y los reenvíos de facturas y complementos muestran la razón social de la emisora (`empresas.razon`) y usan `empresas.correo_conta`. Si el correo está vacío o es inválido, se conserva la razón social y se usa `no-reply@sistema14.org`. Si falta la razón social, se muestra «Facturación». La dirección utilizada queda en `facturas_correo.correo_origen`. La copia del PDF para correo usa la emisora como autora y omite la marca de la plataforma. El XML se adjunta sin cambios.

Los correos de facturación y complementos comparten el catálogo y los encabezados de las 17 plantillas de presupuestos. La plantilla se identifica por la razón social o el nombre comercial de la emisora. Si no coinciden, se busca el dominio exacto de `correo_ventas` y después el de `correo_conta`. Una empresa sin coincidencias usa la presentación neutra. La dirección comercial solo ayuda a seleccionar la plantilla.

El contenido de facturación incluye el folio, la emisora, el receptor, el importe y el UUID. Los complementos también indican la fecha de pago cuando está disponible. Las facturas sin timbrar llevan la leyenda «Vista previa sin timbrar» y únicamente el PDF.

Las facturas PPD incluyen la acción **Hacer complemento de pago**. La acción abre el alta de complementos con empresa, cliente y clave corta precargados y bloqueados, y relaciona la factura con su saldo pendiente vigente.

La acción **Ver complementos asociados** muestra únicamente los complementos aplicados a la factura, su cantidad, los importes pagados y el saldo restante vigente.

Las pruebas automáticas nunca invocan el timbrado o el reenvío, ya que producirían efectos fiscales o comunicaciones reales.
