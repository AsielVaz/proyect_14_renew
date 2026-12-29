<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\ClientPortalAccess;
use App\GlobalSearchRepository;
use App\InvoiceRepository;
use App\MovementRepository;
use App\Movements;
use App\PaymentComplementRepository;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$denies = static function (callable $operation, string $message): void {
    try {
        $operation();
    } catch (PDOException $exception) {
        throw $exception;
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException($message);
};
$ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));

$assert(ClientPortalAccess::allowsRoute(['movement' => 'asignados'], 'GET'), 'Debe conservarse la consulta de movimientos.');
$assert(ClientPortalAccess::allowsRoute(['movement' => 'asignados', 'export' => 'xlsx'], 'GET')
    && !ClientPortalAccess::allowsRoute(['movement' => 'cartera', 'export' => 'xlsx'], 'GET'),
    'La ruta de descarga de movimientos debe limitarse al listado de asignados.');
$assert(!ClientPortalAccess::allowsRoute(['movement' => 'asignados'], 'POST'), 'Los movimientos solo admiten lectura.');
$assert(!ClientPortalAccess::allowsRoute(['catalog' => 'usuarios'], 'GET'), 'Catálogos queda fuera del portal.');
$assert(ClientPortalAccess::allowsRoute(['invoice' => 'create', 'payment_id' => '301'], 'POST'), 'Debe admitirse facturar un movimiento.');
$assert(ClientPortalAccess::allowsRoute(['complement' => 'create', 'payment_id' => '301'], 'POST'), 'Debe admitirse complementar un movimiento.');
$assert(!ClientPortalAccess::allowsRoute(['invoice' => 'list', 'catalog' => 'usuarios'], 'GET'), 'Cada solicitud debe apuntar a un solo módulo.');
$assert(array_keys(ClientPortalAccess::movementModules()) === ['asignados', 'cartera']
    && !isset(ClientPortalAccess::movementModules()['asignados']['action']), 'El menú de movimientos del cliente es de consulta.');
$assert(Movements::allowedFor('administrador')['asignados']['action'] === 'unassign', 'El administrador conserva sus operaciones.');

$pdo = db();
$tables = [
    'usuarios' => 'id INT PRIMARY KEY, cliente INT, nombre VARCHAR(50)',
    'clientes' => 'id INT PRIMARY KEY, nombre VARCHAR(50), correo VARCHAR(80), correo2 VARCHAR(80)',
    'empresas' => 'id INT PRIMARY KEY, razon VARCHAR(50), rfc VARCHAR(20), comodin INT DEFAULT 0, correo_conta VARCHAR(100)',
    'cliente_empresa' => 'id_usuario INT, id_empresa INT',
    'formas_pago' => 'id INT PRIMARY KEY, forma_pago VARCHAR(40)',
    'metodos_pago' => 'id INT PRIMARY KEY, metodo_pago VARCHAR(40)',
    'claves_cortas' => 'id INT PRIMARY KEY, id_cliente INT, clave_corta VARCHAR(20), rfc VARCHAR(20),
        razon_social VARCHAR(50), cp VARCHAR(10), regimen_fiscal INT, documentos_vivos INT',
    'facturas' => 'id INT AUTO_INCREMENT PRIMARY KEY, nombre VARCHAR(20), razon INT, fecha DATETIME, serie VARCHAR(10), folio VARCHAR(30),
        uuid VARCHAR(50), total_iva DECIMAL(12,2), id_clave_corta INT, forma_pago INT, metodo_pago INT, sello_sat TEXT,
        status VARCHAR(30), status_error TEXT, status_pago VARCHAR(20), id_pago INT, usuario_crea INT, token VARCHAR(40),
        moneda INT, tipo_comprobante VARCHAR(3), uso_cfdi INT, id_captura INT, factura_manual INT, cuadrado INT,
        xml_firmado TEXT, retencion_transporte VARCHAR(3), xml_total DECIMAL(12,2), xml_subtotal DECIMAL(12,2), fecha_timbrado DATETIME',
    'facturas_complementos' => 'id INT AUTO_INCREMENT PRIMARY KEY, nombre VARCHAR(20), razon INT, serie VARCHAR(10), folio VARCHAR(30), uuid VARCHAR(50),
        total_factura DECIMAL(12,2), id_clave_corta INT, forma_pago INT, id_pago INT, fecha_timbrado DATETIME,
        metodo_pago INT, moneda INT, status_pago VARCHAR(20), tipo_factura VARCHAR(3), uso_cfdi INT, token VARCHAR(40), factura_manual INT,
        fecha_pago DATETIME, status VARCHAR(30), status_error TEXT, cadena VARCHAR(20)',
    'facturar_rel_complementos' => 'id INT AUTO_INCREMENT PRIMARY KEY, id_factura INT, id_complemento INT, uuid_rel VARCHAR(50), folio INT, serie VARCHAR(10),
        monto DECIMAL(12,2), fecha_pago DATETIME, num_pago INT, saldo DECIMAL(12,2), restante DECIMAL(12,2)',
    'complementos_folio' => 'id INT PRIMARY KEY, id_factura INT, folio VARCHAR(20)',
    'captura' => 'id INT PRIMARY KEY, razon INT, nombre_corto INT',
    'bancos' => 'id INT PRIMARY KEY, nombre_corto VARCHAR(30)',
    'catalogo_usos_cfdi' => 'id INT PRIMARY KEY',
    'catalogo_monedas' => 'id INT PRIMARY KEY',
    'conceptos' => 'id INT PRIMARY KEY, razon INT, aplica_iva VARCHAR(3), impuesto INT, concepto VARCHAR(50)',
    'detalle_factura' => 'id_factura INT, id_producto INT, iva INT, concepto VARCHAR(50), cantidad DECIMAL(12,2),
        precio_unitario DECIMAL(12,6), precio_con_iva DECIMAL(12,2), precio_neto DECIMAL(12,2), precio_neto_iva DECIMAL(12,2)',
    'pagos' => 'id INT PRIMARY KEY, nombre VARCHAR(20), monto DECIMAL(12,2), saldo_acreditable DECIMAL(12,2),
        tipo_movimiento VARCHAR(30), empresa INT, id_captura INT, status VARCHAR(30), id_factura INT, id_factura_res VARCHAR(20),
        banco VARCHAR(20), nombre_corto VARCHAR(30), usuario_asigna_fac INT, cliente_origen_comision INT,
        detalle TEXT, descripcion TEXT, descripcion_detallada TEXT, factura TEXT,
        fecha_banco DATE, fecha_operacion DATE, fecha_asignacion DATE, fecha_captura DATE',
];
foreach ($tables as $table => $columns) {
    $pdo->exec("CREATE TEMPORARY TABLE {$table} ({$columns})");
}

$pdo->exec("INSERT INTO usuarios VALUES (41, 101, 'Portal A'), (42, 102, 'Portal B'), (43, 0, 'Sin cartera')");
$pdo->exec("INSERT INTO clientes (id, nombre) VALUES (101, 'Cartera A'), (102, 'Cartera B')");
$pdo->exec("INSERT INTO empresas (id, razon, rfc) VALUES (11, 'Emisora autorizada', 'AAA010101AAA'), (12, 'Segunda emisora', 'BBB010101BBB')");
$pdo->exec('INSERT INTO cliente_empresa VALUES (41, 11), (42, 12)');
$pdo->exec("INSERT INTO formas_pago VALUES (1, 'Transferencia')");
$pdo->exec("INSERT INTO metodos_pago VALUES (1, 'PUE')");
$pdo->exec('INSERT INTO catalogo_usos_cfdi VALUES (1)');
$pdo->exec('INSERT INTO catalogo_monedas VALUES (1)');
$pdo->exec("INSERT INTO conceptos VALUES (1, 11, 'No', 0, 'Servicio de prueba')");
$pdo->exec("INSERT INTO claves_cortas VALUES (51, 101, 'CORTA-A', 'CCC010101CCC', 'Receptor A', '00000', 601, 1),
    (52, 102, 'CORTA-B', 'CCC010101CCC', 'Receptor B', '00000', 601, 1)");
$pdo->exec("INSERT INTO facturas (id, nombre, razon, fecha, uuid, total_iva, id_clave_corta, metodo_pago, sello_sat, fecha_timbrado)
    VALUES (201,101,11,'2026-11-10','PPD-A',100,51,2,'SELLO','2026-11-10'),
           (202,102,11,'2026-11-10','PPD-B',100,52,2,'SELLO','2026-11-10'),
           (203,101,12,'2026-11-10',NULL,100,51,1,NULL,NULL),
           (204,102,11,'2026-11-10',NULL,100,52,1,NULL,NULL)");
$pdo->exec("INSERT INTO facturas_complementos (id, nombre, razon, folio, uuid, total_factura, fecha_pago)
    VALUES (401,101,11,'PRUEBA-A','COMP-A',10,'2026-11-11'), (402,102,11,'PRUEBA-B','COMP-B',20,'2026-11-11')");
$pdo->exec('INSERT INTO facturar_rel_complementos (id, id_factura, id_complemento, monto) VALUES (1,201,401,10), (2,201,402,20)');
$pdo->exec('CREATE TEMPORARY TABLE relacion_factura_pago (id_factura INT, id_pago INT)');
$pdo->exec("INSERT INTO pagos (id, nombre, monto, tipo_movimiento, empresa, status, banco, fecha_banco) VALUES
    (301,101,100,'Deposito',11,'asignado','BANCO','2026-11-11'), (302,102,100,'Deposito',11,'asignado','BANCO','2026-11-11')");

$portal = ClientPortalAccess::load($pdo, 41);
$invoice = new InvoiceRepository($pdo, $portal);
$complement = new PaymentComplementRepository($pdo, $portal);
$search = new GlobalSearchRepository($pdo, $portal);
$movements = new MovementRepository($pdo, $portal);
$assert($portal->walletId === 101 && $ids($portal->companies()) === [11], 'La cartera y los emisores deben provenir de las relaciones del usuario.');
$assert(!$portal->canIssue(12), 'La segunda emisora carece de permiso, aunque tenga facturas previas de la cartera.');
$assert($ids($invoice->page('', 1)['rows']) === [203, 201], 'El listado incluye solo facturas de la cartera.');
$assigned = $movements->page('asignados', ClientPortalAccess::movementModules()['asignados'], '', 1);
$assert($ids($assigned['rows']) === [301] && $assigned['total'] === 1, 'El listado y conteo de movimientos se limitan a la cartera del usuario.');
$denies(static fn () => $movements->unassign(301, 41), 'El cliente no puede desasignar su movimiento.');
$assert($invoice->countPendingStamp('', '', '') === 1 && $ids($invoice->exportRows('', pendingStampOnly: true)) === [203],
    'El contador y el Excel de pendientes usan el mismo alcance.');
$assert($ids($complement->paginate('', 1)['rows']) === [401] && $ids($complement->exportRows('')) === [401], 'Listado y Excel de complementos quedan acotados.');
$assert($invoice->paymentPrefill(301)['client_id'] === 101 && $complement->paymentPrefill(301)['client_id'] === 101,
    'Los dos formularios reciben el movimiento autorizado.');
$denies(static fn () => $invoice->paymentPrefill(302), 'Factura no debe precargar pagos de otra cartera.');
$denies(static fn () => $complement->paymentPrefill(302), 'Complemento no debe precargar pagos de otra cartera.');
$assert($ids($complement->pendingInvoicesForPayment(301, 11, 51)['invoices']) === [201],
    'Compartir RFC no permite consultar la factura de otra cartera.');
$assert($complement->invoiceByUuid('PPD-B', 11) === null && $complement->find(402) === null, 'Las búsquedas por UUID e ID deben aislar la cartera.');
$assert(array_column($invoice->associatedComplements(201)['complements'], 'id_complemento') === [401], 'Solo se exponen los complementos propios de una factura.');
$assert($invoice->associatedComplements(201)['balance'] === 70.0, 'El saldo real conserva abonos de relaciones históricas.');
$assert($ids($search->search('100', 41)['payments']) === [301]
    && $ids($search->search('100', 41)['invoices']) === [203, 201], 'La búsqueda general usa el alcance de la cartera.');
$assert($search->search('PRUEBA', 41)['captures'] === [] && $ids($search->search('PRUEBA', 41)['complements']) === [401],
    'La búsqueda general no muestra capturas ni complementos de otra cartera.');
$denies(static fn () => $invoice->create(['company_id' => 12, 'client_id' => 101], 41), 'Guardar una factura exige permiso de emisión.');
$denies(static fn () => $complement->create(['company_id' => 11, 'client_id' => 102]), 'Guardar un complemento exige la cartera propia.');
$denies(static fn () => $portal->assertDocument('factura', 203, true), 'Timbrar una factura previa exige permiso de emisión.');
$portal->assertDocument('factura', 203);
$denies(static fn () => $portal->assertDocument('factura', 202), 'La descarga y el envío requieren la cartera propia.');
$denies(static fn () => $invoice->deletePending(204), 'No puede eliminar una factura pendiente de otra cartera.');
$assert((new InvoiceRepository($pdo, ClientPortalAccess::load($pdo, 43)))->page('', 1)['rows'] === [],
    'Un usuario sin cartera carece de acceso a registros.');

$pdo->exec("INSERT INTO pagos (id, nombre, monto, tipo_movimiento, empresa, status, banco, id_factura)
    VALUES (303,101,70,'Deposito',11,'asignado','BANCO',201)");
$invoiceInput = [
    'company_id' => 11, 'client_id' => 101, 'receiver_id' => 51, 'payment_id' => 301,
    'method_id' => 1, 'form_id' => 1, 'use_id' => 1, 'currency_id' => 1,
    'concept_id' => [1], 'quantity' => [1], 'unit_price' => [100], 'tax_rate' => [0],
];
$denies(static fn () => $invoice->create(array_replace($invoiceInput, ['payment_id' => 302]), 41), 'No puede guardar sobre un pago de otra cartera.');
$complementInput = [
    'company_id' => 11, 'client_id' => 101, 'receiver_id' => 51, 'form_id' => 1,
    'payment_id' => 303, 'payment_date' => '2026-11-11', 'invoice_uuid' => ['PPD-A'], 'amount' => [70],
];
$assert(array_keys($complement->linkedPpdInvoiceIssuers([201, 202, 203, 2])) === [201],
    'Solo se permite iniciar el complemento desde una factura PPD de la cartera.');
$assert($complement->paymentPrefill(303)['source_invoice_id'] === 201,
    'El formulario conserva la factura PPD asociada al movimiento.');
foreach ([203, 2] as $blockedInvoiceId) {
    $pdo->exec("UPDATE pagos SET id_factura = $blockedInvoiceId WHERE id = 303");
    $denies(static fn () => $complement->paymentPrefill(303), 'Una factura PUE o la bandera 2 impiden abrir el formulario.');
    $denies(static fn () => $complement->create($complementInput), 'La validación al guardar también respeta la factura PUE y la bandera 2.');
}
$pdo->exec('UPDATE pagos SET id_factura = 201 WHERE id = 303');
$denies(static fn () => $complement->create(array_replace($complementInput, ['invoice_uuid' => ['PPD-B']])), 'No puede guardar un complemento para una factura ajena aunque comparta RFC.');
$pdo->exec("INSERT INTO facturas (id, nombre, razon, uuid, total_iva, id_clave_corta, metodo_pago)
    VALUES (205,101,11,'PPD-ALTERNA',100,51,2)");
$denies(static fn () => $complement->create(array_replace($complementInput, [
    'invoice_uuid' => ['PPD-ALTERNA'], 'source_invoice_id' => 205,
])), 'El complemento debe incluir la factura PPD vinculada al movimiento.');
$pdo->exec('DELETE FROM facturas WHERE id = 205');
$invoiceId = $invoice->create($invoiceInput, 41);
$complementId = $complement->create($complementInput);
$portal->assertDocument('factura', $invoiceId, true);
$portal->assertDocument('complemento', $complementId, true);
$assert((int) $pdo->query('SELECT id_factura FROM pagos WHERE id = 301')->fetchColumn() === $invoiceId
    && (int) $pdo->query('SELECT id_factura FROM pagos WHERE id = 303')->fetchColumn() === 201
    && (int) $pdo->query('SELECT id_factura_res FROM pagos WHERE id = 303')->fetchColumn() === $complementId,
    'El movimiento conserva su factura PPD y registra el nuevo complemento.');
$denies(static fn () => $complement->create($complementInput), 'El movimiento solo puede tener un complemento vinculado.');
$assert($pdo->query('SELECT id_factura FROM pagos WHERE id = 302')->fetchColumn() === null,
    'La validación de cartera deja intactos los movimientos ajenos.');
$pdo->exec('INSERT INTO facturar_rel_complementos (id_factura, id_complemento, monto) VALUES (202,401,10)');
$assert($complement->find(401) !== null, 'El complemento histórico propio sigue visible con sus relaciones autorizadas.');
$denies(static fn () => $portal->assertDocument('complemento', 401), 'Los archivos completos no deben exponer las relaciones de otra cartera.');

$pdo->exec("INSERT INTO clientes (id, nombre) VALUES (13, 'Interno')");
$pdo->exec("INSERT INTO facturas (id, nombre, razon, fecha, id_clave_corta, metodo_pago, total_iva)
    VALUES (299, 13, 11, '2026-11-10', 51, 1, 100)");
$pdo->exec('INSERT INTO relacion_factura_pago VALUES (204, 302), (NULL, 303)');
$staffInvoiceRepository = new InvoiceRepository($pdo);
$assert($ids($staffInvoiceRepository->page('', 1, paymentStatus: 'no_payments')['rows']) === [203],
    'Sin pagos excluye la cartera 13, los pagos directos, las relaciones bancarias y los abonos parciales PPD.');
$assert($ids($invoice->exportRows('', paymentStatus: 'no_payments')) === [203]
    && $invoice->countPendingStamp('', '', '', paymentStatus: 'no_payments') === 1,
    'El Excel y el contador de pendientes deben respetar el filtro sin pago asociado.');
$staffBalances = array_column($staffInvoiceRepository->page('', 1)['rows'], null, 'id');
$assert($staffBalances[$invoiceId]['payment_state'] === 'settled' && $staffBalances[204]['payment_state'] === 'settled'
    && $staffBalances[203]['payment_state'] === 'no_payments' && (float) $staffBalances[203]['saldo_pendiente'] === 100.0,
    'Las PUE con pago directo o vinculado se liquidan y las demás muestran el total.');
$assert($staffBalances[201]['payment_state'] === 'settled'
    && $staffBalances[202]['payment_state'] === 'pending' && (float) $staffBalances[202]['saldo_pendiente'] === 90.0,
    'Las PPD suman sus abonos y muestran el saldo pendiente.');

$pdo->exec("INSERT INTO facturas (id, nombre, razon, fecha, id_clave_corta, metodo_pago, total_iva)
    VALUES (210,101,11,'2026-11-10',51,2,100), (211,101,11,'2026-11-10',51,2,100),
           (212,101,11,'2026-11-10',51,2,100), (213,101,11,'2026-11-10',51,2,100),
           (214,101,11,'2026-11-10',51,2,100)");
$pdo->exec("INSERT INTO facturas_complementos (id, nombre, razon, status) VALUES (499,101,11,'Cancelado')");
$pdo->exec("INSERT INTO facturar_rel_complementos (id_factura, id_complemento, monto)
    VALUES (210,401,90), (211,401,110), (212,401,40), (212,401,10), (212,402,39.99),
           (212,499,0), (213,401,110.01), (214,499,100)");
$assert($ids($invoice->page('', 1, paymentStatus: 'pending')['rows']) === [213, 212],
    'El filtro Pendientes conserva las diferencias fuera de la tolerancia.');
$balances = array_column($invoice->page('', 1)['rows'], null, 'id');
$assert($balances[210]['payment_state'] === 'settled' && $balances[211]['payment_state'] === 'settled'
    && (float) $balances[212]['saldo_pendiente'] === 10.01 && (float) $balances[213]['saldo_pendiente'] === -10.01
    && $balances[214]['payment_state'] === 'no_payments',
    'La tolerancia incluye ±10 pesos y los complementos cancelados no abonan.');
$assert((int) $balances[210]['cantidad_pagos'] === 1 && (int) $balances[212]['cantidad_pagos'] === 2
    && (int) $balances[214]['cantidad_pagos'] === 0 && (int) $staffBalances[$invoiceId]['cantidad_pagos'] === 0,
    'El listado cuenta los complementos distintos sin cancelar de las PPD pendientes y liquidadas.');

echo "client_portal_access: ok\n";
