# Panel de empresas

El módulo `?companies=list` concentra la operación por empresa. Utiliza las tablas financieras de Sistema 14 y restringe el acceso a la empresa 132 a los operadores 1, 31 y 82.

## Rutas

| Función | Ruta |
| --- | --- |
| Directorio y selección de empresa | `?companies=list` |
| Resumen y cuentas bancarias | `?companies=detail&id={empresa}` |
| Capturas importadas | `?companies=captures&id={empresa}` |
| Contenido y desglose de una captura | `?companies=capture&id={empresa}&capture_id={captura}` |
| Movimientos de la empresa | `?companies=movements&id={empresa}` |
| Estado de una cuenta bancaria | `?companies=account&id={empresa}&account_id={cuenta}` |
| Análisis y carga de una captura | `?companies=analyze&id={empresa}&account_id={cuenta}` |

Las consultas están centralizadas en `src/CompanyPanelRepository.php`. Todas validan que la empresa sea visible y que la cuenta solicitada pertenezca a ella. Las listas aceptan búsqueda, rango de fechas, cuenta y paginación sin ejecutar conteos globales.

## Cálculos

- El saldo de cada cuenta es la suma de depósitos menos la suma de retiros de `captura_edo_cta`.
- Los movimientos y los importes sin facturar se calculan desde `pagos`.
- Cada captura se relaciona con su cuenta mediante `captura.nombre_corto` y con sus renglones mediante `captura_edo_cta.id_captura`.
- Los logotipos se obtienen desde la URL de recursos configurada para las empresas.
- El análisis previo se ejecuta sin escrituras mediante `CaptureAnalysisService`: reconoce tablas con encabezados de fecha, importe/cargo/abono, descripción, referencia y saldo. Después vuelve a comprobar cada descripción y referencia directamente contra `claves_cortas`. El resultado muestra explícitamente “Con clave corta” o “Sin clave corta”, junto con el cliente asociado.
- El análisis muestra el saldo registrado de la cuenta antes de la carga y proyecta el saldo posterior sumando los depósitos y restando los retiros nuevos pegados. Los duplicados no modifican la proyección porque tampoco se guardan durante la carga.

## Carga de capturas

Si no se encuentra una clave corta o la clave de mayor prioridad apunta a una cartera inexistente, el movimiento se guarda sin asignar, sin comisiones y sin factura automática. No se busca otra coincidencia de menor prioridad. Los demás movimientos se procesan normalmente.

La consulta, el análisis y la carga de capturas están integrados. El proceso valida duplicados, importes y claves cortas antes de guardar. Captura, movimientos, pagos, comisiones y facturas automáticas se insertan dentro de una sola transacción; cualquier error revierte la operación completa.

## Cron de depósitos STP

Para ejecutar el cron desde el navegador o un programador de tareas, sustituye `TU_CLAVE` por el valor de `STP_DEPOSITS_API_KEY` del archivo `.env` del servidor.

```text
http://localhost/proyec_14/proyect_14/script.php?key=TU_CLAVE
```

La llamada ejecuta el ingreso de depósitos sin iniciar sesión. Usa HTTPS en producción y evita guardar la URL completa en los registros de acceso o el historial. Para generar una clave independiente de 64 caracteres usa `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.

También se admite la ruta `?cron=ingresar-depositos-stp`. Ambas rutas aceptan GET y POST. Si se envía la cabecera `X-API-Key`, tiene prioridad sobre `key`. El siguiente ejemplo presupone que el programador de tareas recibe la clave como variable de entorno.

```sh
curl --fail-with-body --silent --show-error --request POST \
  --header "X-API-Key: $STP_DEPOSITS_API_KEY" \
  "http://localhost/proyec_14/proyect_14/?cron=ingresar-depositos-stp"
```

Cada llamada toma hasta 50 depósitos por empresa en orden de `stp_operaciones.id`, con monto positivo e `ingresado` en 0 o NULL. **La primera ejecución incluye los pendientes históricos.** Antes de activarlo, revisa si alguna operación ya se capturó manualmente. El control de repetición usa el ID y el indicador de STP.

| `stp_operaciones.empresa` | `captura_edo_cta.cuenta` |
| --- | --- |
| AC_UMBRELLA | 166 |
| REDTRADE | 174 |

La cuenta debe existir y estar activa en `bancos`. Su campo `razon` determina la emisora. Ambas cuentas usan el operador 9999 y las mismas reglas.

- Solo se busca en `conceptoPago`. La captura de saldos da prioridad a la clave más larga y, en caso de empate, al ID menor. La búsqueda ignora mayúsculas y minúsculas.
- Si la clave elegida pertenece al cliente 13 y tiene facturación automática activa, se acredita su cartera, se calculan las comisiones y se genera una factura en estado `Pendiente` con los conceptos de la emisora. El cron no timbra.
- Sin clave, con clave ajena o con facturación automática desactivada, se registra el depósito sin asignar y sin facturar.
- Cada operación crea una `captura` identificada por empresa e ID de STP, con su renglón en `captura_edo_cta` y su depósito en `pagos`. La referencia numérica y la clave de rastreo quedan en `referencia` y `referencia_interb`. La misma transacción marca `ingresado = 1`. Si falla, el depósito queda pendiente para reintento.

El JSON devuelve `processed`, `assigned`, `unassigned`, `invoices` y `errors`. Si hay otra ejecución en curso, devuelve `status: busy`. Un HTTP 500 puede indicar resultados parciales. En particular, `cuenta_no_disponible` indica que se debe verificar la cuenta correspondiente. Los depósitos ya confirmados se conservan. Una clave ausente o incorrecta recibe HTTP 403 y una configuración de clave incompleta recibe HTTP 503.

La prueba `php tests/stp_deposits.php` usa tablas temporales en MariaDB para verificar ambas cuentas, las comisiones, las facturas, los reintentos y la carga bancaria habitual.
