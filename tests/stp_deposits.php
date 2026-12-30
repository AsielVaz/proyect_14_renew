<?php

declare(strict_types=1);

use App\StpDepositService;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = db();
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Las tablas temporales ocultan los originales en esta conexión, incluso al confirmar transacciones.
foreach (['stp_operaciones', 'pagos', 'captura', 'captura_edo_cta', 'facturas', 'detalle_factura', 'bitacora',
          's14_movimiento_auditoria', 's14_movimiento_comision_links', 's14_traspaso_links'] as $table) {
    $ddl = $pdo->query("SHOW CREATE TABLE {$table}")->fetchColumn(1);
    $check(str_starts_with($ddl, 'CREATE TABLE ') && str_contains($ddl, 'ENGINE=InnoDB'), "Revisar esquema de {$table}");
    $pdo->exec('CREATE TEMPORARY TABLE ' . substr($ddl, strlen('CREATE TABLE ')));
}
foreach ([
    'bancos' => 'id INT PRIMARY KEY, razon INT, status_banco VARCHAR(2), banco VARCHAR(20), nombre_corto VARCHAR(30),
        numero_cuenta VARCHAR(30), clabe_interbancaria VARCHAR(20), moneda VARCHAR(10)',
    'usuarios' => 'id INT PRIMARY KEY',
    'configuracion' => 'id INT PRIMARY KEY, iva INT',
    'clientes' => 'id INT PRIMARY KEY, nombre VARCHAR(30), empresa INT, comision DOUBLE, esquema_comision VARCHAR(20),
        1_subcomision INT, 2_subcomision INT, 3_subcomision INT, 4_subcomision INT, porc_1_subcomision DOUBLE,
        porc_2_subcomision DOUBLE, porc_3_subcomision DOUBLE, porc_4_subcomision DOUBLE',
    'claves_cortas' => 'id INT PRIMARY KEY, id_cliente INT, clave_corta VARCHAR(24), facturacion_automatica VARCHAR(5)',
    'conceptos' => 'id INT PRIMARY KEY, razon INT, concepto VARCHAR(40), precio_min DOUBLE, precio_max DOUBLE,
        unidades_max INT, aplica_iva VARCHAR(3), impuesto INT, facturable_auto VARCHAR(3)',
] as $table => $fields) {
    $pdo->exec("CREATE TEMPORARY TABLE {$table} ({$fields}) ENGINE=InnoDB");
}

$pdo->exec("INSERT INTO bancos (id, razon, status_banco, banco, nombre_corto, moneda)
    VALUES (166, 106, 'AC', 'STP', 'UMBRELLA STP', 'Pesos')");
$pdo->exec('INSERT INTO usuarios VALUES (9999)');
$pdo->exec('INSERT INTO configuracion VALUES (1, 16)');
$pdo->exec("INSERT INTO clientes (id, nombre, comision) VALUES (1, 'Comisiones', 0), (13, 'Interno', 2), (24, 'Otra', 0)");
$pdo->exec("INSERT INTO claves_cortas VALUES (1, 24, 'UM1', 'Si'), (2, 13, 'UM123', 'Si'), (3, 13, 'OFF13', 'No')");
$pdo->exec("INSERT INTO conceptos VALUES (11, 106, 'Prueba', 1, 2000, 10, 'Si', 16, 'Si'),
    (12, 141, 'Prueba REDTRADE', 1, 2000, 10, 'Si', 16, 'Si')");
$pdo->exec("INSERT INTO stp_operaciones
    (id, empresa, monto, conceptoPago, nombreOrdenante, referenciaNumerica, claveRastreo, fechaOperacion, ingresado) VALUES
    (1, 'AC_UMBRELLA', 100.50, 'pago um123 fin', 'Ordenante', 123, 'RASTREO-1', '2026-12-05', 0),
    (2, 'AC_UMBRELLA', 100.50, 'sin clave', 'UM123', 234, 'UM123', '2026-12-05', 0),
    (3, 'AC_UMBRELLA', 300, 'UM1', NULL, NULL, NULL, '2026-12-05', 0),
    (4, 'AC_UMBRELLA', 400, 'OFF13', NULL, NULL, NULL, '2026-12-05', 0),
    (5, 'AC_UMBRELLA', 500, NULL, NULL, NULL, NULL, '2026-12-05', NULL),
    (6, 'REDTRADE', 600, 'sin clave', NULL, NULL, NULL, '2026-12-05', 0),
    (13, 'REDTRADE', 120, 'PAGO UM123', NULL, NULL, 'RASTREO-13', '2026-12-05', 0),
    (7, 'UMBRELLA', 700, 'UM123', NULL, NULL, NULL, '2026-12-05', 0),
    (8, 'REDTRADE', 800, NULL, NULL, NULL, NULL, '2026-12-05', 1),
    (9, 'AC_UMBRELLA', -1, NULL, NULL, NULL, NULL, '2026-12-05', 0),
    (10, 'AC_UMBRELLA', 0, NULL, NULL, NULL, NULL, '2026-12-05', 0)");
$service = new StpDepositService($pdo);
$first = $service->run();
$check(!$first['ok'] && $first['errors'] === [['account' => 174, 'reason' => 'cuenta_no_disponible']]
    && $first['processed'] === 5 && $first['assigned'] === 1 && $first['unassigned'] === 4 && $first['invoices'] === 1,
    'La ausencia de la cuenta 174 no debe impedir los depósitos de la 166.');
$count = static fn (string $from): int => (int) $pdo->query("SELECT COUNT(*) FROM {$from}")->fetchColumn();
$check($count("pagos p JOIN captura_edo_cta c ON p.id_captura_edo_cta = c.id
    JOIN captura ca ON ca.id = p.id_captura AND c.id_captura = ca.id
    JOIN facturas f ON f.id_pago = p.id AND f.id = p.id_factura AND f.id_captura = ca.id
    JOIN detalle_factura d ON d.id_factura = f.id
    WHERE ca.nombre_corto = '166' AND ca.razon = 106 AND c.cuenta = 166 AND p.empresa = 106 AND p.banco = 'STP'
    AND c.referencia_interb = 'RASTREO-1' AND c.referencia = '123' AND c.descrip_det = 'Ordenante'
    AND c.descripcion = 'pago um123 fin' AND p.fecha_banco = '2026-12-05' AND p.usuario_registra = 9999
    AND p.nombre = 13 AND p.status = 'asignado' AND c.cliente_asignado = 13 AND c.asignado = 'si'
    AND p.factura = 'Facturado' AND f.nombre = 13 AND f.id_clave_corta = 2 AND f.razon = 106 AND f.status = 'Pendiente'
    AND p.monto = 100.50 AND c.deposito = p.monto AND c.retiro = 0 AND d.precio_neto_iva = p.monto
    AND f.total_iva = p.monto AND p.saldo_acreditable = 98.49") === 1, 'Revisar depósito, comisión y factura.');
$check($count("pagos WHERE tipo_movimiento = 'Abono por comisión' AND saldo_acreditable = 2.01") === 1
    && $count('s14_movimiento_comision_links') === 1 && $count('s14_movimiento_auditoria') === 1,
    'Debe aplicar una vez la comisión de la captura.');
$pdo->exec("INSERT INTO bancos (id, razon, status_banco, banco, nombre_corto) VALUES (174, 141, 'AC', 'STP', 'REDTRADE STP')");
$next = $service->run();
$check($next['ok'] && $next['processed'] === 2 && $next['unassigned'] === 1 && $next['invoices'] === 1
    && $count("captura_edo_cta WHERE cuenta = 174 AND deposito = 600 AND asignado = 'no'") === 1
    && $count("captura_edo_cta c JOIN pagos p ON p.id_captura_edo_cta = c.id
        JOIN facturas f ON f.id = p.id_factura JOIN detalle_factura d ON d.id_factura = f.id
        WHERE c.cuenta = 174 AND c.deposito = 120 AND p.nombre = 13 AND f.nombre = 13
        AND f.razon = 141 AND f.id_clave_corta = 2 AND d.id_producto = 12") === 1, 'Reintento de REDTRADE.');
$check($count("pagos p JOIN captura_edo_cta c ON p.id_captura_edo_cta = c.id
    WHERE p.nombre IS NULL AND p.status = 'sin asignar' AND p.factura = 'Sin Facturar' AND p.id_factura = 0
        AND c.cliente_asignado IS NULL AND c.asignado = 'no'") === 5, 'Solo se busca en conceptoPago.');
$check($service->run()['processed'] === 0 && $count('captura') === 7 && $count('captura_edo_cta') === 7
    && $count('pagos') === 9 && $count('facturas') === 2 && $count('bitacora') === 7
    && $count('stp_operaciones WHERE id IN (7,9,10) AND ingresado = 0') === 3, 'No repetir ni tomar otras empresas o retiros.');

// La falla al insertar partidas ocurre después del abono, la comisión y el encabezado de factura.
$pdo->exec("ALTER TABLE detalle_factura ADD CONSTRAINT prueba_fallo CHECK (precio_neto_iva < 200)");
$pdo->exec("INSERT INTO stp_operaciones (id, empresa, monto, conceptoPago, fechaOperacion)
    VALUES (11, 'AC_UMBRELLA', 250, 'UM123', '2026-12-06'), (12, 'AC_UMBRELLA', 90, NULL, '2026-12-06')");
$retry = $service->run();
$check(!$retry['ok'] && $retry['processed'] === 1 && $count('stp_operaciones WHERE id = 11 AND ingresado = 0') === 1
    && $count('pagos') === 10 && $count('captura') === 8 && $count('captura_edo_cta') === 8
    && $count('facturas') === 2 && $count('s14_movimiento_comision_links') === 2 && $count('s14_movimiento_auditoria') === 2,
    'Un fallo debe revertir solo la operación afectada.');
$pdo->exec('ALTER TABLE detalle_factura DROP CONSTRAINT prueba_fallo');
$check($service->run()['invoices'] === 1 && $service->run()['processed'] === 0 && $count('facturas') === 3,
    'El reintento debe generar exactamente una factura.');

// La clave más larga apunta a una cartera inexistente. No debe usarse UM123 ni UM1 en su lugar.
$pdo->exec("INSERT INTO claves_cortas VALUES (4, 16, 'UM123X', 'Si')");
$preview = movement_repository()->previewCaptureAssignments([
    ['sourceIndex' => 0, 'clientId' => 16, 'amount' => 70, 'type' => 'Deposito'],
    ['sourceIndex' => 1, 'clientId' => 13, 'amount' => 100, 'type' => 'Deposito'],
]);
$check(array_column($preview['rows'], 'sourceIndex') === [1] && $preview['commissionTotal'] === 2.0,
    'Si una cartera deja de existir, la vista previa debe conservar las demás comisiones.');

$html = '<table><tr><th>Fecha</th><th>Concepto</th><th>Abono</th></tr>
    <tr><td>2026-12-07</td><td>Pago um123x</td><td>70.00</td></tr>
    <tr><td>2026-12-07</td><td>UM1</td><td>80.00</td></tr>
    <tr><td>2026-12-07</td><td>Desconocida</td><td>90.00</td></tr></table>';
$capture = capture_analysis_service();
$analysis = $capture->analyze(106, 166, $html, 9999);
$check($analysis['summary']['with_key'] === 1 && $analysis['summary']['without_key'] === 2
    && $analysis['movements'][0]['short_key'] === $analysis['movements'][2]['short_key']
    && array_column($analysis['commission_preview']['rows'], 'sourceIndex') === [1]
    && $analysis['invoice_preview']['total'] === 1,
    'La vista previa debe ignorar la clave sin cartera al calcular asignaciones, comisiones y facturas.');
$loaded = $capture->load(106, 166, $html, 9999, $analysis['invoice_preview']['signature']);
$check($loaded['loaded'] === 3 && $loaded['assigned'] === 1 && $loaded['unassigned'] === 2
    && $loaded['commissions'] === 0 && $loaded['automaticInvoices'] === 1
    && $count('facturas WHERE nombre = 24 AND id_clave_corta = 1') === 1,
    'La captura normal debe mantener sus reglas.');
$check($count("pagos p JOIN captura_edo_cta c ON c.id = p.id_captura_edo_cta
    WHERE p.id_captura = {$loaded['captureId']} AND c.descripcion IN ('Pago um123x', 'Desconocida')
    AND p.nombre IS NULL AND p.status = 'sin asignar' AND p.id_factura = 0 AND p.saldo_acreditable = 0
    AND c.asignado = 'no' AND c.cliente_asignado IS NULL") === 2,
    'Ambos movimientos sin cartera deben quedar guardados y disponibles para asignar.');

$manual = $capture->createManual([
    'company_id' => 106, 'account_id' => 166, 'movement_type' => 'Retiro',
    'amount' => '25.00', 'balance' => '100.00', 'bank_date' => '2026-12-07', 'detail' => 'UM123X',
], 9999);
$check($manual['assignedClientId'] === 0 && $manual['commissions'] === 0 && $manual['automaticInvoiceId'] === null
    && $count("pagos WHERE id = {$manual['paymentId']} AND nombre IS NULL AND status = 'sin asignar'") === 1,
    'La captura manual tampoco debe asignarse a una cartera inexistente.');
echo "stp_deposits: ok\n";
