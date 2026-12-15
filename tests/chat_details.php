<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\ChatAccess;
use App\ChatException;
use App\ChatQueries;

$pdo = db();
$fixtures = [
    'usuarios' => 'id INT PRIMARY KEY, tipo VARCHAR(30), cliente INT, empresa_asignada INT',
    'cliente_empresa' => 'id_usuario INT, id_empresa INT',
    'empresas' => 'id INT PRIMARY KEY, razon VARCHAR(50)',
    'clientes' => 'id INT PRIMARY KEY, nombre VARCHAR(50)',
    'claves_cortas' => 'id INT PRIMARY KEY, id_cliente INT, clave_corta VARCHAR(24), razon_social VARCHAR(50), rfc VARCHAR(20)',
    'metodos_pago' => 'id INT PRIMARY KEY, clave VARCHAR(3)',
    'catalogo_monedas' => 'id INT PRIMARY KEY, clave_moneda VARCHAR(5)',
    'facturas' => 'id INT PRIMARY KEY, razon INT, nombre INT, id_clave_corta VARCHAR(20), serie VARCHAR(10), folio INT, uuid VARCHAR(36),
        fecha DATE, total_iva DECIMAL(12,2), moneda INT, metodo_pago INT, status VARCHAR(40), status_pago VARCHAR(40), cancelado INT,
        desactivado INT, id_pago INT, xml_firmado TEXT, xml_total DECIMAL(12,2), xml_subtotal DECIMAL(12,2),
        retencion_transporte VARCHAR(10), retencion_iva_tasa DECIMAL(8,6)',
    'facturas_complementos' => 'id INT PRIMARY KEY, razon INT, nombre INT, serie VARCHAR(10), folio INT, uuid VARCHAR(36),
        fecha_pago DATETIME, total_factura DECIMAL(12,2), moneda INT, status VARCHAR(40), id_pago INT, xml_firmado TEXT',
    'facturar_rel_complementos' => 'id INT PRIMARY KEY, id_factura INT, id_complemento INT, monto DECIMAL(12,2), num_pago INT,
        saldo DECIMAL(12,2), restante DECIMAL(12,2), fecha_pago DATETIME',
    'conceptos' => 'id INT PRIMARY KEY, razon VARCHAR(24), concepto VARCHAR(100), aplica_iva VARCHAR(10)',
    'detalle_factura' => 'id INT PRIMARY KEY, id_factura INT, id_producto INT, cantidad DECIMAL(10,2), concepto TEXT, iva INT,
        precio_unitario DECIMAL(10,2), precio_con_iva DECIMAL(10,2), precio_neto DECIMAL(10,2), precio_neto_iva DECIMAL(10,2)',
    'pagos' => 'id INT PRIMARY KEY, nombre VARCHAR(20), monto DECIMAL(12,2), saldo_acreditable DECIMAL(12,2), status VARCHAR(20),
        id_factura INT, id_factura_res VARCHAR(100), empresa VARCHAR(20), id_captura INT, nombre_corto VARCHAR(20),
        id_captura_edo_cta INT, fecha_banco VARCHAR(20), fecha_operacion DATE, fecha_asignacion DATE, fecha_captura DATE,
        tipo_movimiento VARCHAR(50), descripcion TEXT, descripcion_detallada TEXT, detalle TEXT',
    'captura' => 'id INT PRIMARY KEY, razon INT, nombre_corto INT',
    'bancos' => 'id INT PRIMARY KEY, razon INT, banco VARCHAR(30), moneda VARCHAR(8), numero_cuenta VARCHAR(25), clabe_interbancaria VARCHAR(30)',
    'captura_edo_cta' => 'id INT PRIMARY KEY, id_captura INT, cuenta INT, cliente_asignado VARCHAR(30), referencia VARCHAR(100),
        descripcion TEXT, descrip_det TEXT, deposito DECIMAL(12,2), retiro DECIMAL(12,2), saldo DECIMAL(12,2),
        fecha DATE, fecha_operacion DATE, fecha_sistema DATE, tipo_movimiento VARCHAR(30)',
    'relacion_factura_pago' => 'id INT PRIMARY KEY, id_pago INT, id_factura INT, id_factura_com INT',
    'pre_ejecuta_plantilla' => 'id INT PRIMARY KEY, cliente INT, folio VARCHAR(30), monto DECIMAL(12,2), fecha_creacion DATETIME,
        fecha_ejecucion DATETIME, status VARCHAR(30), estado VARCHAR(30), status_banxico VARCHAR(30), id_pago INT, id_captura_edo INT, causa_devolucion TEXT, status_pre TEXT',
];
foreach ($fixtures as $table => $fields) {
    $pdo->exec("CREATE TEMPORARY TABLE {$table} ({$fields})");
}

$pdo->exec("INSERT INTO usuarios VALUES (42,'cliente',101,0),(43,'esclavo',102,0),(44,'administrador',0,24),(45,'capturista',0,0),(46,'administrador',0,0),(47,'administrador_b',0,24),(82,'administrador_b',0,132),(1,'administrador',0,24)");
$pdo->exec('INSERT INTO cliente_empresa VALUES (42,23),(45,24),(46,24)');
$pdo->exec("INSERT INTO empresas VALUES (23,'Emisora QA'),(24,'Otra emisora'),(132,'Restringida')");
$pdo->exec("INSERT INTO clientes VALUES (101,'Cartera A'),(102,'Cartera B')");
$pdo->exec("INSERT INTO claves_cortas VALUES (1,101,'QA','Receptor A',' rfcqa123 '),(2,102,'QB','Receptor B','RFCQA123'),(3,101,'QC','Receptor C','RFCQA321')");
$pdo->exec("INSERT INTO metodos_pago VALUES (1,'PUE'),(2,'PPD')");
$pdo->exec("INSERT INTO catalogo_monedas VALUES (1,'MXN')");
$pdo->exec("INSERT INTO facturas
    (id,razon,nombre,id_clave_corta,serie,folio,uuid,fecha,total_iva,moneda,metodo_pago,status,status_pago,cancelado,desactivado,id_pago) VALUES
    (2,23,101,'1','Z',2,NULL,'2026-05-01',600,1,1,'Vigente','Pagado',0,0,NULL),
    (10,23,101,'1','A',105,'QA-10','2026-05-01',200,1,2,'Vigente','Pendiente',0,0,32),
    (11,23,101,'3','A',105,'QA-11','2026-05-02',300,1,1,'Vigente','Pagado',0,0,NULL),
    (12,23,102,'2','A',106,'QA-12','2026-05-01',500,1,2,'Vigente','Pendiente',0,0,33),
    (13,23,101,'1','A',107,'QA-13','2026-05-02',800,1,2,'Vigente','Pendiente',0,0,NULL),
    (14,23,101,'1','A',108,'QA-14','2026-05-02',600,1,2,'Cancelado','Pendiente',1,0,NULL),
    (15,23,101,'1','A',109,'QA-15','2026-05-03',700,1,2,'Vigente','Pagado',0,0,NULL),
    (16,132,101,'1','A',110,'QA-16','2026-05-03',700,1,2,'Vigente','Pendiente',0,0,NULL),
    (17,24,101,'1','A',111,'QA-17','2026-05-03',700,1,2,'Vigente','Pendiente',0,0,NULL)");
$statement = $pdo->prepare('UPDATE facturas SET xml_firmado = ? WHERE id = 10');
$statement->execute(['<Comprobante><Concepto><Traslado Impuesto="002" TasaOCuota="0.160000"/></Concepto></Comprobante>']);
$pdo->exec("INSERT INTO facturas_complementos VALUES
    (21,23,101,'P',21,'QA-21','2026-05-02',60,1,'Timbrado',32,'<Comprobante/>'),
    (22,23,101,'P',22,'QA-22','2026-05-03',30,1,'Timbrado',NULL,'<Comprobante/>'),
    (23,23,102,'P',23,'QA-23','2026-05-04',40,1,'Timbrado',NULL,'<Comprobante/>'),
    (24,23,101,'P',24,'QA-24','2026-05-04',700,1,'Timbrado',NULL,'<Comprobante/>')");
$pdo->exec("INSERT INTO facturar_rel_complementos VALUES
    (1,10,21,20,1,200,180,'2026-05-02'),(2,12,21,40,1,500,460,'2026-05-02'),
    (3,10,22,30,2,180,150,'2026-05-03'),(4,13,23,40,1,800,760,'2026-05-04'),
    (5,15,24,700,1,700,0,'2026-05-04')");
$pdo->exec("INSERT INTO conceptos VALUES (1,'23','Servicio QA','Si')");
$pdo->exec("INSERT INTO detalle_factura VALUES (1,10,1,2,'Servicio QA',16,100,116,200,232)");
$pdo->exec("INSERT INTO bancos VALUES (41,23,'Banco QA','MXN','123456789012','123456789012345678')");
$pdo->exec('INSERT INTO captura VALUES (40,23,41)');
$pdo->exec("INSERT INTO captura_edo_cta VALUES
    (51,40,41,'101','REF-QA','Línea QA','Detalle QA',20,0,1234,'2026-05-02','2026-05-01','2026-05-03','Deposito'),
    (52,40,41,'102','REF-OCULTA','Línea oculta','Otro',10,0,7000,'2026-05-02','2026-05-02','2026-05-04','Deposito')");
$pdo->exec("INSERT INTO pagos VALUES
    (31,'101',456321.34,450000,'asignado',2,NULL,'23',NULL,NULL,NULL,'2026-05-02','2026-05-01','2026-05-03','2026-05-04','Deposito','Sin captura','CLABE 123456789012345678','Detalle QA'),
    (32,'101',20,18,'asignado',10,' 000000000000021 ','23',40,'41',51,'2026-05-02','2026-05-01','2026-05-03','2026-05-04','Retiro','Pago ligado','Detalle autorizado','Movimiento QA'),
    (33,'102',10,10,'asignado',12,'23x','23',40,'41',52,'2026-05-02','2026-05-01','2026-05-03','2026-05-04','Deposito','Otro cliente','Oculto','Otro'),
    (34,'101',456321.34,1500,'asignado',NULL,NULL,'23',40,'41',NULL,'2026-05-03','2026-05-01','2026-05-03','2026-05-04','Abono por comisión','Comisión QA','Comisión','Detalle'),
    (456321,'101',1,1,'asignado',NULL,NULL,'23',40,'41',NULL,'2026-05-03','2026-05-01','2026-05-03','2026-05-04','Deposito','ID QA','ID','Detalle')");
$pdo->exec("ALTER TABLE pagos ADD COLUMN banco VARCHAR(15) NOT NULL DEFAULT 'Banco QA'");
$pdo->exec('INSERT INTO relacion_factura_pago VALUES (1,32,10,21),(2,32,10,21)');
$pdo->exec("INSERT INTO pre_ejecuta_plantilla VALUES
    (61,101,'REF-QA',20,'2026-05-01 10:00','2026-05-02 10:00','1','LQ','Liquidado',32,51,NULL,NULL)");

$pdo->exec('ALTER TABLE facturas ADD COLUMN usuario_crea INT');
$pdo->exec('ALTER TABLE usuarios ADD COLUMN nombre VARCHAR(50), ADD COLUMN appat VARCHAR(50), ADD COLUMN apmat VARCHAR(50)');
$pdo->exec("UPDATE usuarios SET nombre='Ana',appat='Pérez',apmat='Ruiz' WHERE id=44");
$pdo->exec('UPDATE facturas SET usuario_crea=44 WHERE id=10');

$queries = new ChatQueries($pdo);
$client = ChatAccess::load($pdo, 42);
$staff = ChatAccess::load($pdo, 44);
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$run = static function (string $tool, array $args, ChatAccess $access) use ($queries): array {
    return $queries->run($tool, $queries->filters($tool, $args, $access), $access);
};
$ids = static fn (array $result): array => array_map('intval', array_column($result['filas'], 'id'));

$check($run('detalle_factura', ['id' => 12], $client)['mensaje'] === ChatQueries::NOT_FOUND, 'Factura de otra cartera.');
$check($ids($run('detalle_factura', ['id' => 16], $client)) === [16], 'La empresa 132 está disponible dentro de la cartera del cliente.');
$check($run('detalle_movimiento', ['id' => 33], $client)['filas'] === [], 'Movimiento de otra cartera.');
$check($run('consultar_banco', ['id' => 52], $client)['filas'] === [], 'Línea de otra cartera.');
$check($ids($run('detalle_factura', ['id' => 10], ChatAccess::load($pdo, 45))) === [10], 'El capturista consulta facturas de cualquier empresa.');
$noCapture = $run('detalle_movimiento', ['id' => 31], $client);
$check($ids($noCapture) === [31] && $noCapture['filas'][0]['linea_bancaria_id'] === null, 'Debe aparecer el movimiento sin captura.');
$check((bool) $noCapture['filas'][0]['sin_documento'] && $noCapture['secciones']['facturas']['filas'] === [], 'La bandera 2 no es una factura.');
$check(!str_contains($noCapture['filas'][0]['descripcion_detallada'], '123456789012345678'), 'Se filtró un número de cuenta.');
$check($run('consultar_pagos', ['factura_id' => 2], $client)['filas'] === [], 'No debe asociarse el pago por la bandera 2.');
$check($ids($run('consultar_pagos', ['monto' => 456321.34], $client)) === [34,31], 'El importe decimal no es un ID.');
$check($ids($run('consultar_pagos', ['texto' => 'REF-QA'], $client)) === [32], 'Se puede buscar por referencia bancaria.');
$check($ids($run('consultar_pagos', ['monto' => 456321.34, 'tipo' => 'comision'], $client)) === [34], 'El tipo comisión debe ser distinguible.');
$ambiguous = $run('buscar_facturas', ['folio' => 'A-105'], $client);
$check($ids($ambiguous) === [11,10] && $ambiguous['varias_coincidencias'], 'Los folios ambiguos conservan sus candidatos.');

$invoice = $run('detalle_factura', ['id' => 10], $client);
$check($invoice['filas'][0]['tratamiento_fiscal'] === 'Típico · IVA 16%', 'El tratamiento debe provenir del CFDI timbrado.');
$check((float) $invoice['filas'][0]['aplicado_ppd'] === 50.0 && (float) $invoice['filas'][0]['saldo_ppd_registrado'] === 150.0, 'Saldo con varios complementos.');
$check($ids($invoice['secciones']['complementos']) === [21,22], 'Deben mostrarse varios complementos.');
$check((float) $invoice['secciones']['complementos']['filas'][0]['monto_aplicado'] === 20.0, 'Usa el importe aplicado a la factura.');
$check($ids($invoice['secciones']['movimientos']) === [32], 'Un pago encontrado por varios vínculos aparece una vez.');
$check((float) $invoice['secciones']['conceptos']['filas'][0]['precio_unitario_con_iva'] === 116.0, 'Los conceptos conservan precios guardados.');
$check($run('detalle_factura', ['id' => 13], $client)['filas'][0]['saldo_ppd_registrado'] === null, 'No se calcula un saldo con relaciones ocultas.');
$pending = ['empresa_id' => 23, 'clave_corta_id' => 1];
$check($ids($run('pendientes_ppd', $pending, $client)) === [10], 'PPD por RFC para la cartera propia.');
$staffPending = $ids($run('pendientes_ppd', $pending, $staff));
sort($staffPending);
$check($staffPending === [10,12,13], 'PPD por RFC puede incluir dos carteras autorizadas del mismo emisor.');

$complement = $run('detalle_complemento', ['id' => 21], $client);
$check($ids($complement['secciones']['facturas']) === [10] && !isset($complement['filas'][0]['pdf']), 'Oculta factura relacionada y evita descargar el complemento completo.');
try {
    $queries->assertDocument('complemento', 21, $client);
    throw new RuntimeException('El acceso directo a la descarga debía denegarse.');
} catch (ChatException $expected) {
    $check($expected->status === 404, 'La descarga denegada debe manejarse igual que un registro inexistente.');
}
$queries->assertDocument('complemento', 21, $staff);
$check($queries->invoiceXml(10, $client)['filename'] === 'Factura-10.xml', 'Descarga protegida del XML de la factura.');
$bank = $run('consultar_banco', ['pago_id' => 32], $client);
$check($ids($bank) === [51] && $bank['filas'][0]['pagos_asociados'] === '32', 'Distingue línea bancaria y pago.');
$check($bank['filas'][0]['saldo_bancario'] === null && $bank['filas'][0]['fecha_sistema'] === '2026-05-03', 'Protege saldo de cuenta y distingue fechas.');
$stp = $run('consultar_stp', ['folio' => 'REF-QA'], $client);
$check($ids($stp) === [61] && (int) $stp['filas'][0]['pago_id'] === 32 && $stp['filas'][0]['status_banxico'] === 'Liquidado', 'Distingue orden STP y pago.');
foreach (['s14_chat_conversaciones', 's14_chat_mensajes', 's14_chat_consultas'] as $table) {
    $ddl = $pdo->query("SHOW CREATE TABLE {$table}")->fetch(PDO::FETCH_NUM)[1];
    $ddl = str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $ddl);
    $pdo->exec(preg_replace('/,\R\s+CONSTRAINT [^\r\n]+/', '', $ddl));
}
$chatRepository = new App\ChatRepository($pdo);
$chat = new App\ChatService($pdo, $chatRepository, $queries, static function (): never {
    throw new RuntimeException('La pregunta sobre la última transacción no debe depender del modelo.');
});
$conversation = $chatRepository->create(42, $client->signature(), bin2hex(random_bytes(16)));
$embedOrigin = 'https://clientes.example.test';
$embedKey = str_repeat('a', 64);
$now = time();
$ticket = 'Bearer ' . App\ChatIframeTicket::issue($embedKey, $embedOrigin, 42, 101, $now);
$claims = App\ChatIframeTicket::verify($ticket, $embedKey, $now);
foreach ([
    [$ticket, str_repeat('b', 64), $now],
    [$ticket, $embedKey, $now + 300],
    [$ticket, $embedKey, $now - 1],
    [$ticket . '0', $embedKey, $now],
    ['Bearer ' . $embedKey, $embedKey, $now],
    ['Bearer ' . App\ChatIframeTicket::issue($embedKey, 'https://ejemplo.test/ruta', 42, 101, $now), $embedKey, $now],
] as [$invalid, $verificationKey, $at]) {
    try {
        App\ChatIframeTicket::verify($invalid, $verificationKey, $at);
        throw new RuntimeException('El ticket inválido se aceptó.');
    } catch (ChatException $error) {
        $check($error->status === 401, 'Un ticket inválido debe devolver 401.');
    }
}
$embedAccess = ChatAccess::load($pdo, $claims['user_id'], $claims['origin']);
$otherEmbed = ChatAccess::load($pdo, 42, 'https://otro.example.test');
$check($embedAccess->ownsWallet($claims['wallet_id']) && !$embedAccess->ownsWallet(102)
    && $embedAccess->signature() !== $client->signature() && $embedAccess->signature() !== $otherEmbed->signature()
    && $embedAccess->previousSignatures() === [] && !$embedAccess->allows('consultar_banco')
    && !$embedAccess->allows('consultar_stp') && !$embedAccess->allows('consultar_traspasos')
    && !$embedAccess->allows('consultar_saldos_carteras')
    && !$embedAccess->allows('consultar_catalogos') && !$embedAccess->allows('generar_reporte'),
    'El iframe limita módulos y separa los historiales del panel y de otros portales.');
require_once dirname(__DIR__) . '/src/chat-iframe.php';
$methodBeforeTicket = $_SERVER['REQUEST_METHOD'] ?? null;
$postBeforeTicket = $_POST;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['user_id' => '42', 'origin' => $embedOrigin, 'wallet_id' => '102'];
$exchange = chat_iframe_issue_ticket('Bearer ' . $embedKey, $embedKey);
$issued = App\ChatIframeTicket::verify('Bearer ' . $exchange['ticket'], $embedKey, time());
$check($issued['wallet_id'] === 101 && $issued['origin'] === $embedOrigin,
    'El intercambio usa la cartera asignada en usuarios aunque la solicitud incluya otra.');
try {
    chat_iframe_issue_ticket('Bearer incorrecta', $embedKey);
    throw new RuntimeException('El intercambio aceptó una clave incorrecta.');
} catch (ChatException $error) {
    $check($error->status === 401, 'El intercambio requiere la clave de integración.');
}
$_POST = $postBeforeTicket;
if ($methodBeforeTicket === null) {
    unset($_SERVER['REQUEST_METHOD']);
} else {
    $_SERVER['REQUEST_METHOD'] = $methodBeforeTicket;
}
try {
    ChatAccess::load($pdo, 44, $embedOrigin);
    throw new RuntimeException('El iframe aceptó a un administrador.');
} catch (ChatException $error) {
    $check($error->status === 403, 'El iframe exige el rol cliente.');
}
$check($chatRepository->conversations(42, $embedAccess->signature(), 0)['conversaciones'] === [],
    'El historial del panel no aparece en el iframe.');
$oldEmbedScope = hash('sha256', json_encode(['chat_iframe_v1', $embedOrigin, 42, 101], JSON_THROW_ON_ERROR));
$chatRepository->create(42, $oldEmbedScope, bin2hex(random_bytes(16)));
$check($chatRepository->conversations(42, $embedAccess->signature(), 0)['conversaciones'] === [],
    'Los hilos del iframe anteriores a la restricción no se recuperan.');
$pdo->exec("INSERT INTO pagos (id,nombre,monto,empresa,id_factura,id_factura_res,tipo_movimiento,banco,fecha_banco) VALUES
    (981001,'101',55,'23',10,NULL,'Deposito','Banco QA','2026-04-30'),
    (981002,'101',55,'23',10,NULL,'Deposito','STP','2026-04-30'),
    (981003,'101',55,'23',2,NULL,'Deposito','Banco QA','2026-04-30'),
    (981004,'101',55,'23',12,NULL,'Deposito','Banco QA','2026-04-30'),
    (981005,'101',55,'23',NULL,'24','Deposito','Banco QA','2026-04-30')");
$check($ids($run('consultar_pagos', ['monto'=>55], $embedAccess)) === [981005, 981001]
    && $run('consultar_pagos', ['monto'=>55, 'contar'=>true], $embedAccess)['totales']['registros'] === 2,
    'El iframe busca y cuenta únicamente pagos asociados a facturas propias, también mediante complemento.');
$check($ids($run('consultar_pagos', ['factura_id'=>10], $embedAccess)) === [981001]
    && $run('detalle_movimiento', ['id'=>32], $embedAccess)['filas'] === []
    && $run('detalle_complemento', ['id'=>21], $embedAccess)['filas'] === [],
    'Excluye el pago con orden vinculada y los complementos que mezclan carteras.');
$embedThread = $chatRepository->create(42, $embedAccess->signature(), bin2hex(random_bytes(16)));
$embedResponse = $chat->ask(42, $embedThread, bin2hex(random_bytes(16)), '¿Cuál es la factura más reciente?', $embedAccess);
$embedMovement = $queries->record('movimiento', 981001, $embedAccess);
$check(str_contains(end($embedResponse['mensajes'])['contenido'], 'Factura #17')
    && !isset($embedMovement['secciones']['lineas_bancarias']) && !isset($embedMovement['secciones']['ordenes_stp'])
    && !array_key_exists('linea_bancaria_id', $embedMovement['filas'][0])
    && $ids($run('detalle_factura', ['id'=>10], $embedAccess)['secciones']['movimientos']) === [981001],
    'El iframe usa el motor y la cartera autorizada, sin revelar líneas bancarias ni órdenes en el detalle.');
$embedDenied = $chat->ask(42, $embedThread, bin2hex(random_bytes(16)), '¿Se concretó la última transacción STP?', $embedAccess);
$check(end($embedDenied['mensajes'])['contenido'] === ChatAccess::IFRAME_SCOPE_MESSAGE,
    'El iframe explica su alcance sin pedir un folio de la orden.');
$pdo->exec('DELETE FROM pagos WHERE id BETWEEN 981001 AND 981005');
try {
    $queries->assertDocument('factura', 12, $embedAccess);
    throw new RuntimeException('El iframe autorizó un documento de otra cartera.');
} catch (ChatException $error) {
    $check($error->status === 404, 'Los documentos de otra cartera no se pueden abrir.');
}
$pdo->exec("INSERT INTO pre_ejecuta_plantilla VALUES
    (62,102,'AJENA',10,'2026-05-04 10:00',NULL,'1','CONFIRMADO','Liquidado',33,NULL,NULL,NULL)");
$update = $pdo->prepare('UPDATE pre_ejecuta_plantilla SET estado = ?, causa_devolucion = ?, status_pre = ? WHERE id = 61');
foreach ([
    ['LQ', null, null, 'Sí. La última transacción STP se liquidó.', false, false],
    [' CONFIRMADO ', null, 'Revisar confirmación', 'Se envió el comprobante.', true, true],
    [null, null, ' ', 'Aún no. La última transacción STP está en espera.', false, false],
    ['D', 'Cuenta de destino inválida', null, 'No. La última transacción STP fue devuelta.', true, false],
    ['C', null, null, 'No. La última transacción STP fue cancelada.', false, false],
    ['?', null, null, 'El estado registrado no se reconoce.', false, false],
] as [$code, $cause, $preStatus, $line, $alert, $receipt]) {
    $update->execute([$code, $cause, $preStatus]);
    $thread = $chat->ask(42, $conversation, bin2hex(random_bytes(16)), "1. se concreto la ultima transaccion de stp?\n2.");
    $answer = end($thread['mensajes'])['contenido'];
    $check(str_contains($answer, $line) && str_contains($answer, 'REF-QA') && !str_contains($answer, 'AJENA'),
        'Debe interpretar el campo estado de la última orden STP autorizada.');
    $check(str_contains($answer, 'Hay una posible incidencia registrada.') === $alert, 'La incidencia depende de causa_devolucion y status_pre.');
    $check(str_contains($answer, 'Se envió el comprobante.') === $receipt, 'El comprobante se informa cuando el estado es CONFIRMADO.');
    $result = $chat->ask(42, $conversation, bin2hex(random_bytes(16)), '1. La ultima transaccion de STP salio bien ?');
    $outcome = end($result['mensajes'])['contenido'];
    $check(str_contains($outcome, 'REF-QA') && !str_contains($outcome, 'AJENA'), 'Salió bien consulta la última orden autorizada.');
    $check(str_contains($outcome, 'Hay una posible incidencia registrada.') === $alert, 'Salió bien avisa si hubo posibles incidencias.');
    if (trim((string) $code) === 'CONFIRMADO' && $alert) {
        $check(str_starts_with($outcome, 'La última transacción STP se liquidó.') && str_contains($outcome, 'Se envió el comprobante.'),
            'Una liquidación con avisos no debe presentarse como un éxito sin incidencias.');
    } else {
        $check(str_contains($outcome, $line), 'Salió bien interpreta el estado de la orden.');
    }
    $result = $chat->ask(42, $conversation, bin2hex(random_bytes(16)), '¿se hizo el último pago?');
    $short = end($result['mensajes'])['contenido'];
    $check(str_contains($short, $line) && str_contains($short, 'REF-QA'), 'El último pago usa el contexto STP.');
    $result = $chat->ask(42, $conversation, bin2hex(random_bytes(16)), '¿hubo algún problema con la última transferencia?');
    $problem = end($result['mensajes'])['contenido'];
    $expectedProblem = match (trim((string) $code)) {
        'D' => 'Sí. La última transferencia STP fue devuelta.',
        'C' => 'La última transferencia STP fue cancelada.',
        default => $alert ? 'Sí. La última transferencia STP tiene un aviso' : 'No encontré devoluciones ni avisos',
    };
    $check(str_starts_with($problem, $expectedProblem) && str_contains($problem, 'REF-QA'),
        'La pregunta por problemas revisa la última orden, sin saltar a una orden anterior.');
}
$check(App\ChatCollection::request('¿Cuál es el estado de la última transferencia STP?', [])['modo'] === 'estado_stp',
    'Las preguntas directas por el estado STP usan la consulta de la última orden.');

$separateChat = $chatRepository->create(42, $client->signature(), bin2hex(random_bytes(16)));
$before = (int) $pdo->query('SELECT COUNT(*) FROM s14_chat_consultas')->fetchColumn();
$thread = $chat->ask(42, $separateChat, bin2hex(random_bytes(16)), '¿se hizo el último pago?');
$check(str_contains(end($thread['mensajes'])['contenido'], '¿Te refieres a una operación STP')
    && (int) $pdo->query('SELECT COUNT(*) FROM s14_chat_consultas')->fetchColumn() === $before,
    'En una conversación nueva el pago ambiguo se aclara antes de consultar.');
$thread = $chat->ask(42, $separateChat, bin2hex(random_bytes(16)), 'Sí, STP');
$check(str_contains(end($thread['mensajes'])['contenido'], 'REF-QA')
    && (int) $pdo->query('SELECT COUNT(*) FROM s14_chat_consultas')->fetchColumn() === $before + 1,
    'Confirmar STP retoma la intención de la pregunta original.');

$pdo->exec("UPDATE pre_ejecuta_plantilla SET fecha_creacion = '2000-01-01' WHERE id IN (61,62)");
$today = new DateTimeImmutable('today');
$insertStp = $pdo->prepare('INSERT INTO pre_ejecuta_plantilla
    (id,cliente,folio,monto,fecha_creacion,estado,id_pago,causa_devolucion,status_pre) VALUES (?,?,?,?,?,?,?,?,?)');
foreach ([
    [71, 'LQ', 0, 8, 101, 32, null, null],
    [72, 'D', 0, 9, 101, 32, null, null],
    [73, 'C', 0, 10, 101, 32, null, null],
    [74, null, 0, 11, 101, 32, null, ' '],
    [75, 'CONFIRMADO', 0, 12, 101, 32, null, 'Revisar confirmación'],
    [76, 'C', 1, 12, 101, 32, 'Aviso de prueba de ayer', null],
    [77, 'D', 8, 12, 101, 32, 'Fuera del periodo reciente', null],
    [78, 'D', 0, 13, 102, 33, 'Otra cartera', null],
] as [$id, $state, $days, $hour, $owner, $payment, $cause, $pre]) {
    $date = $today->modify("-{$days} days")->setTime($hour, 0)->format('Y-m-d H:i:s');
    $insertStp->execute([$id, $owner, "QA-STP-{$id}", $owner === 101 ? 20 : 10, $date, $state, $payment, $cause, $pre]);
}
$stpAsk = static function (string $prompt) use ($chat, $conversation): string {
    $thread = $chat->ask(42, $conversation, bin2hex(random_bytes(16)), $prompt);
    return end($thread['mensajes'])['contenido'];
};
$listStp = $stpAsk('Enumera las últimas 5 transacciones de STP con su estado, comprobante e incidencias');
$check(preg_match_all('/^[1-5]\. Orden STP #(\d+)/m', $listStp, $listed) === 5
    && $listed[1] === ['75','74','73','72','71'], 'Lista realmente las últimas cinco órdenes autorizadas.');
$check(substr_count($listStp, 'Comprobante:') === 5 && substr_count($listStp, 'Incidencias:') === 5
    && substr_count($listStp, 'Comprobante: enviado') === 1
    && str_contains($listStp, 'Estado previo: Revisar confirmación'), 'Cada orden muestra comprobante e incidencias y el motivo cuando existe.');

$todayStates = $stpAsk('¿Cuántas se liquidaron, se devolvieron, se cancelaron o siguen en espera hoy?');
foreach (['Liquidadas: 2', 'Devueltas: 1', 'Canceladas: 1', 'En espera: 1', $today->format('Y-m-d')] as $expected) {
    $check(str_contains($todayStates, $expected), 'Resumen de hoy respeta estados, fecha y permisos.');
}
$check(str_contains($stpAsk('¿Cuántas transacciones de STP se liquidaron hoy?'), 'Liquidadas: 2'), 'Cuenta un solo estado.');
$check(str_contains($stpAsk('¿Hubo errores recientemente?'), 'avisos de incidencias del ' . $today->modify('-6 days')->format('Y-m-d'))
    && str_contains($stpAsk('¿Hubo errores en STP recientemente?'), ': 3.'), 'Recientemente cubre siete días y usa la conversación STP.');
$problemList = $stpAsk('Muestra los errores de STP hoy');
$check(str_contains($problemList, '#72') && str_contains($problemList, '#75') && !str_contains($problemList, '#73')
    && !str_contains($problemList, '#76') && !str_contains($problemList, '#78'), 'Lista devoluciones y avisos del periodo, con alcance aplicado.');
$zero = $run('consultar_stp', ['resumir_estados' => true, 'desde' => '1999-01-01', 'hasta' => '1999-01-01'], $client);
$check($zero['totales']['registros'] === 0 && $zero['totales']['por_estado']['liquidado'] === 0, 'Todas las categorías tienen conteo cero cuando no hay órdenes.');
$check(App\ChatCollection::request('¿Hubo errores en las facturas hoy?', [], 'consultar_stp') === null,
    'El contexto STP no convierte una consulta de facturas en una consulta de STP.');

$insertStp->execute([119312, 101, '10HUM119312MQ', 20, '1999-01-01 09:00:00', 'CONFIRMADO', 32, null, null]);
$lookupChat = $chatRepository->create(42, $client->signature(), bin2hex(random_bytes(16)));
$lookupAsk = static function (string $prompt, int $user, int $thread) use ($chat): string {
    $result = $chat->ask($user, $thread, bin2hex(random_bytes(16)), $prompt);
    return end($result['mensajes'])['contenido'];
};
$prompt = $lookupAsk('Consultar una orden STP por folio', 42, $lookupChat);
$check(str_contains($prompt, 'Compárteme el folio STP'), 'La sugerencia inicia una búsqueda y conserva el contexto STP.');
foreach (['10HUM119312MQ', ' 10hum119312mq ', '119312', 'Consulta una orden STP con folio 10HUM119312MQ'] as $prompt) {
    $found = $lookupAsk($prompt, 42, $lookupChat);
    $check(str_contains($found, 'Orden STP encontrada') && str_contains($found, '#119312')
        && str_contains($found, 'Comprobante: enviado'), 'El folio y el ID interno encuentran la misma orden autorizada sin filtro de fecha.');
}

$insertStp->execute([119313, 101, '119312', 20, '1999-01-01 09:00:00', 'LQ', 32, null, null]);
$ambiguousStp = $lookupAsk('119312', 42, $lookupChat);
$check(str_contains($ambiguousStp, 'varias órdenes') && str_contains($ambiguousStp, '#119312')
    && str_contains($ambiguousStp, '#119313'), 'Un folio numérico que también sea otro ID interno se desambigua.');
$check(str_contains($lookupAsk('ID interno 119312', 42, $lookupChat), '#119312'), 'La etiqueta ID selecciona el ID interno.');
$check(str_contains($lookupAsk('folio 119312', 42, $lookupChat), '#119313'), 'La etiqueta folio selecciona el folio numérico.');

$other = ChatAccess::load($pdo, 43);
$otherChat = $chatRepository->create(43, $other->signature(), bin2hex(random_bytes(16)));
$lookupAsk('Consultar una orden STP por folio', 43, $otherChat);
foreach (['10HUM119312MQ', '119312'] as $prompt) {
    $check($lookupAsk($prompt, 43, $otherChat) === ChatQueries::NOT_FOUND, 'El folio y el ID no revelan órdenes de otra cartera.');
}
$lookupAsk('Consultar una orden STP por folio', 42, $lookupChat);
$check($lookupAsk('NOEXISTE99999', 42, $lookupChat) === ChatQueries::NOT_FOUND
    && str_contains($lookupAsk('10HUM119312MQ', 42, $lookupChat), '#119312'), 'Tras una búsqueda vacía se conserva el contexto STP.');

$pdo->exec("INSERT INTO pagos (id,nombre,monto,empresa,fecha_banco,tipo_movimiento)
    VALUES (98,'101',20,'132','2026-05-05','Retiro')");
$insertStp->execute([119314, 101, 'QA-EMPRESA132', 20, '2026-05-05 09:00:00', 'LQ', 98, null, null]);

$previousAdminScope = hash('sha256', json_encode(['administrador', 44, null, [24], false], JSON_THROW_ON_ERROR));
$previousAllCompanies = hash('sha256', json_encode(['administrador', 44, null, [], false], JSON_THROW_ON_ERROR));
$check($staff->previousSignatures() === [$previousAllCompanies, $previousAdminScope]
    && $staff->signature() !== $previousAdminScope,
    'El administrador conserva compatibilidad con el alcance anterior.');
foreach ([44, 46] as $operator) {
    $admin = ChatAccess::load($pdo, $operator);
    $check($ids($run('consultar_stp', ['id' => 119312], $admin)) === [119312]
        && $ids($run('detalle_factura', ['id' => 12], $admin)) === [12]
        && $ids($run('detalle_complemento', ['id' => 23], $admin)) === [23]
        && $ids($run('detalle_movimiento', ['id' => 33], $admin)) === [33]
        && $ids($run('consultar_banco', ['id' => 52], $admin)) === [52]
        && $admin->allows('generar_reporte'), 'Administración consulta datos de otras empresas y carteras.');
}
$limitedAdmin = ChatAccess::load($pdo, 47);
$check($limitedAdmin->previousSignatures() !== [] && $ids($run('consultar_stp', ['id' => 119312], $limitedAdmin)) === [119312],
    'La administración delegada consulta movimientos de empresas no vinculadas.');
$companyFilters = ['empresa_id' => 132];
$check($ids($run('buscar_facturas', $companyFilters, $staff)) === [16]
    && $ids($run('consultar_stp', $companyFilters, $staff)) === [119314],
    'Un administrador fuera de la lista antigua puede consultar la empresa 132 por ID.');
$queries->assertDocument('factura', 16, $staff);
$check($ids($run('detalle_factura', ['id' => 16], ChatAccess::load($pdo, 1))) === [16],
    'Un administrador autorizado anteriormente conserva el acceso.');
$delegated132 = ChatAccess::load($pdo, 82);
$check($ids($run('buscar_facturas', $companyFilters, $delegated132)) === [16]
    && $ids($run('consultar_stp', $companyFilters, $delegated132)) === [119314],
    'La empresa 132 está disponible para la administración delegada.');
$queries->assertDocument('factura', 16, $delegated132);
$delegatedOldScope = hash('sha256', json_encode(['administrador_b', 82, null, [132], true], JSON_THROW_ON_ERROR));
$delegatedOldThread = $chatRepository->create(82, $delegatedOldScope, bin2hex(random_bytes(16)));
$check($chatRepository->conversations(82, $delegated132->signature(), 0, $delegated132->previousSignatures())['conversaciones'] === [],
    'Un alcance histórico incompatible no se usa para migrar conversaciones.');

$oldThread = $chatRepository->create(44, $previousAdminScope, bin2hex(random_bytes(16)));
$oldConversation = $chatRepository->conversation($oldThread, 44, $previousAdminScope);
$oldContext = json_decode($oldConversation['contexto_json'], true, 512, JSON_THROW_ON_ERROR);
$chatRepository->startTurn($oldThread, 'Consultar una orden STP por folio', bin2hex(random_bytes(16)), $oldConversation, $oldContext);
$oldContext['herramienta_reciente'] = 'consultar_stp';
$chatRepository->finishTurn($oldThread, 'Compárteme el folio STP o el ID interno de la orden.', $oldContext);
$oldBroadThread = $chatRepository->create(44, $previousAllCompanies, bin2hex(random_bytes(16)));
$visible = $chatRepository->conversations(44, $staff->signature(), 0, $staff->previousSignatures());
$check(count(array_intersect([$oldThread, $oldBroadThread], array_column($visible['conversaciones'], 'id'))) === 2, 'La conversación anterior sigue visible.');
$answer = $lookupAsk('10HUM119312MQ', 44, $oldThread);
$check(str_contains($answer, '#119312'), 'Se retoma la conversación anterior con el alcance ampliado.');
$companyAnswer = $lookupAsk('Enumera las últimas 5 facturas de la empresa 132', 44, $oldThread);
$check(str_contains($companyAnswer, 'Factura #16') && !str_contains($companyAnswer, 'Factura #17'),
    'El chat interpreta el número como ID de empresa y conserva el filtro.');
$stpCompanyAnswer = $lookupAsk('Enumera las últimas 5 transacciones de STP de la empresa 132', 44, $oldThread);
$check(str_contains($stpCompanyAnswer, 'Orden STP #119314') && !str_contains($stpCompanyAnswer, 'Orden STP #119312'),
    'La lista STP usa el filtro de empresa con permisos de administrador.');
$migrated = $chatRepository->conversation($oldThread, 44, $staff->signature());
$check(json_decode($migrated['contexto_json'], true, 512, JSON_THROW_ON_ERROR)['alcance'] === $staff->signature(),
    'La conversación registra el alcance ampliado cuando se vuelve a usar.');
$pdo->exec("UPDATE usuarios SET tipo='administrador_b' WHERE id=44");
$lowerAccess = ChatAccess::load($pdo, 44);
try {
    $chatRepository->conversation($oldThread, 44, $lowerAccess->signature(), $lowerAccess->previousSignatures());
    throw new RuntimeException('La conversación con alcance de administrador pleno no debe quedar expuesta.');
} catch (ChatException $error) {
    $check($error->status === 404, 'Una reducción de permisos protege el historial ampliado.');
}
$pdo->exec("UPDATE usuarios SET tipo='administrador' WHERE id=44");

$totals = $run('consultar_pagos', ['monto' => 456321.34, 'totalizar' => true], $client);
$check($totals['totales']['registros'] === 2 && count($totals['totales']['por_moneda']) === 2, 'El total usa el conjunto filtrado y mantiene los tipos.');
$extra = $pdo->prepare("INSERT INTO pagos (id,nombre,monto,empresa,nombre_corto,fecha_banco,tipo_movimiento,descripcion)
    VALUES (?, '101', 10, '23', '41', '2026-05-02', 'Deposito', 'Serie de totales')");
for ($index = 0; $index < 12; $index++) {
    $extra->execute([1000 + $index]);
}
$sample = $run('consultar_pagos', ['texto' => 'Serie de totales'], $client);
$aggregate = $run('consultar_pagos', ['texto' => 'Serie de totales', 'totalizar' => true], $client);
$check(count($sample['filas']) === 10 && $sample['hay_mas'] && $aggregate['totales']['registros'] === 12
    && (float) $aggregate['totales']['por_moneda'][0]['monto'] === 120.0, 'Los totales no se calculan sobre la muestra.');

$tax = new App\PaymentComplementRepository($pdo);
$xml = static fn (string $taxes): array => ['uuid' => 'QA', 'xml_firmado' => "<Comprobante>{$taxes}</Comprobante>"];
$check($tax->taxTreatmentLabel($xml('<Traslado Impuesto="002" TasaOCuota="0.000000"/>')) === 'Tasa 0%', 'Tasa cero en XML.');
$check($tax->taxTreatmentLabel($xml('<Traslado Impuesto="002" TipoFactor="Exento"/>')) === 'Sin IVA', 'Exento en XML.');
$check($tax->taxTreatmentLabel($xml('<Retencion Impuesto="002" Base="100" Importe="4" TasaOCuota="0.040000"/>')) === 'Retención 4%',
    'Retención del 4% en XML.');
$check($tax->taxTreatmentLabel(['id' => 2]) === null, 'Datos fiscales insuficientes no se convierten en Sin IVA.');

$pdo->exec("INSERT INTO pagos
    (id,nombre,monto,saldo_acreditable,empresa,status,id_factura,id_factura_res,tipo_movimiento,fecha_banco,fecha_asignacion)
    VALUES (990,'101',88,0,'23','asignado',2,NULL,'Deposito','2026-01-02','2026-01-03'),
    (991,'0',90,0,'23',NULL,NULL,NULL,'Deposito','2026-01-02',NULL),
    (992,'101',91,0,'23','asignado',NULL,NULL,'Deposito','2026-01-02','2026-01-03'),
    (993,'101',92,70,'23','asignado',NULL,NULL,'Deposito','2026-01-02','2026-01-04'),
    (994,'101',93,0,'23','asignado',NULL,'000000022','Deposito','2026-01-02','2026-01-03'),
    (995,'101',94,0,'23','asignado',NULL,NULL,'Retiro','2026-01-02','2026-01-03')");
$pdo->exec('INSERT INTO relacion_factura_pago VALUES (3,992,10,NULL)');
$pendingArgs = ['pendientes_documento'=>true,'desde'=>'2026-01-02','hasta'=>'2026-01-02'];
$check($ids($run('consultar_pagos', $pendingArgs, $staff)) === [993,991],
    'Conciliación lista depósitos sin documento y excluye la bandera 2, los retiros y las relaciones existentes.');
$check($ids($run('consultar_pagos', $pendingArgs + ['vista'=>'sin-asignar'], $staff)) === [991], 'Vista Sin asignar.');
$check($ids($run('consultar_pagos', $pendingArgs + ['vista'=>'asignados'], $staff)) === [993], 'Vista Asignados.');
$markedAssigned = $run('consultar_pagos', ['vista'=>'asignados','monto'=>88], $client);
$check($ids($markedAssigned) === [990] && (bool) $markedAssigned['filas'][0]['sin_documento'],
    'La búsqueda de asignados incluye movimientos que no requieren documento.');
$check(str_contains($lookupAsk('¿Qué depósitos siguen pendientes de conciliar?', 42, $lookupChat), 'Depósitos pendientes de documentar en Movimientos:'),
    'La pregunta dirige al módulo de Movimientos.');
$wallet = ['vista'=>'cartera','cliente_id'=>101,'desde'=>'2026-01-04','hasta'=>'2026-01-04'];
$check($ids($run('consultar_pagos', $wallet, $staff)) === [993]
    && (float) $run('consultar_pagos', $wallet + ['totalizar'=>true], $staff)['totales']['por_moneda'][0]['saldo_acreditable'] === 70.0,
    'Cartera usa la fecha de asignación y totaliza el importe acreditado.');

$pdo->exec("CREATE TEMPORARY TABLE facturas_correo (id INT, id_factura INT, empresa_origen INT, empresa_destino INT,
    estado INT, fecha_envia DATETIME, fecha_recibe DATETIME, fecha_inserta DATETIME)");
$pdo->exec("INSERT INTO facturas_correo VALUES
    (801,10,23,101,1,'2026-01-04 10:00:00',NULL,'2026-01-04 09:58:00'),
    (802,10,23,101,2,'2026-01-04 11:00:00',NULL,'2026-01-04 10:58:00'),
    (803,-10,23,101,1,'2026-01-04 12:00:00',NULL,'2026-01-04 11:58:00')");
$pdo->exec("CREATE TEMPORARY TABLE contexto_correo (id INT,id_factura INT,id_proveedor INT,id_empresa INT,
    estado INT,fecha_entrega DATETIME,fecha_respuesta DATETIME)");
$pdo->exec("INSERT INTO contexto_correo VALUES (901,10,23,1,0,'2026-01-04 10:00:00','2026-01-05 10:00:00')");
$log = $run('consultar_correos', ['tipo_correo'=>'factura','factura_id'=>10], $staff);
$check($ids($log) === [802,801] && $log['filas'][0]['estado'] === 'Aceptado o en cola'
    && $log['filas'][1]['estado'] === 'Envío registrado', 'Un complemento no se confunde con la factura y se distingue cola de envío.');
$contextMail = $run('consultar_correos', ['tipo_correo'=>'contextual','factura_id'=>10], $staff);
$check($ids($contextMail) === [901] && $contextMail['filas'][0]['estado'] === 'Pendiente de envío'
    && isset($contextMail['filas'][0]['fecha_programada']), 'Una fecha programada del correo contextual no prueba un envío.');
$check($ids($run('consultar_correos', ['tipo_correo'=>'factura','factura_id'=>10], $limitedAdmin)) === [802,801],
    'El log de correo incluye las empresas no vinculadas para los roles con acceso al módulo.');
$check(str_contains($lookupAsk('¿Se envió el correo de la factura #10?', 44, $oldThread), 'Aceptado o en cola'),
    'La pregunta por correo usa el registro más reciente de Dev.');

$pdo->exec("ALTER TABLE empresas ADD COLUMN rfc VARCHAR(30), ADD COLUMN comodin INT DEFAULT 0");
$pdo->exec("UPDATE empresas SET rfc='BANKING-QA' WHERE id=24");
$pdo->exec("INSERT INTO empresas (id,razon,rfc) VALUES (26,'Proveedor QA','PROV-QA')");
$pdo->exec("INSERT INTO claves_cortas VALUES (20,101,'BANK','Receptor Banking','BANKING-QA')");
$pdo->exec("CREATE TEMPORARY TABLE proveedores_14 (id_empresa INT,id_proveedor INT,porcentaje_sugerido DECIMAL(8,2))");
$pdo->exec("INSERT INTO proveedores_14 VALUES (20,23,50),(20,26,50)");
$pdo->exec("INSERT INTO facturas
    (id,razon,nombre,id_clave_corta,serie,folio,fecha,total_iva,moneda,metodo_pago,status)
    VALUES (90,23,101,'20','B',1,'2026-01-04',75,1,1,'Vigente'),
           (91,26,101,'20','B',2,'2026-01-04',25,1,1,'Vigente')");
$bankingArgs = ['reporte'=>'banking','empresa_id'=>24,'desde'=>'2026-01-04','hasta'=>'2026-01-04'];
$banking = $run('generar_reporte', $bankingArgs, $staff);
$check(array_map('floatval', array_column($banking['filas'], 'porcentaje_real')) === [75.0,25.0],
    'Banking devuelve las desviaciones calculadas por el reporte original.');
$check($run('generar_reporte', $bankingArgs, $limitedAdmin)['filas'] === $banking['filas'],
    'Banking incluye las empresas de origen y proveedor para ambos roles administrativos.');

$pdo->exec("UPDATE facturas SET uuid='a1234567-abcd-1234-ab12-123456789abc' WHERE id=10");
$check($ids($run('buscar_facturas', ['uuid'=>'A1234567-ABCD-1234-AB12-123456789ABC'], $staff)) === [10]
    && $ids($run('buscar_facturas', ['folio'=>'2'], $staff)) === [2,91]
    && $ids($run('buscar_facturas', ['id'=>2], $staff)) === [2],
    'UUID, folio e ID interno tienen filtros distintos.');

$pdo->exec('ALTER TABLE pagos ADD COLUMN origen_traspaso INT, ADD COLUMN destino_traspaso INT');
$pdo->exec('CREATE TEMPORARY TABLE s14_traspaso_links (pago_entrada_id INT PRIMARY KEY, pago_salida_id INT NOT NULL UNIQUE)');
$pdo->exec("INSERT INTO pagos (id,nombre,monto,saldo_acreditable,empresa,banco,fecha_asignacion,origen_traspaso,destino_traspaso,detalle)
    VALUES (2100,'102',10,10,'99','99','2026-05-05',101,102,'Traspaso adyacente'),
           (2101,'101',-10,-10,'99','99','2026-05-05',101,102,'Traspaso adyacente'),
           (2110,'101',-30,-30,'23','99','2026-05-05',101,102,'Traspaso intercalado'),
           (2111,'102',30,30,'23','23','2026-05-05',101,102,'Traspaso intercalado'),
           (2112,'102',30,30,'23','99','2026-05-05',101,102,'Traspaso intercalado'),
           (2120,'102',50,50,'99','99','2026-05-06',101,102,'Traspaso vinculado'),
           (2180,'101',-50,-50,'99','99','2026-05-06',101,102,'Traspaso vinculado'),
           (2130,'101',-60,-60,'99','99','2026-05-04',101,102,'Coincidencia ambigua'),
           (2131,'102',60,60,'99','99','2026-05-04',101,102,'Coincidencia ambigua'),
           (2132,'101',-60,-60,'99','99','2026-05-04',101,102,'Coincidencia ambigua')");
$pdo->exec('INSERT INTO s14_traspaso_links VALUES (2120,2180)');
foreach ([[2101, 2100, 10.0], [2110, 2112, 30.0], [2180, 2120, 50.0]] as [$origin, $destination, $amount]) {
    foreach ([$origin, $destination] as $movementId) {
        $transfer = $run('consultar_traspasos', ['id' => $movementId], $staff)['filas'][0];
        $check((int) $transfer['origen_id'] === $origin && (int) $transfer['destino_id'] === $destination
            && (float) $transfer['saldo_origen'] === -$amount && (float) $transfer['saldo_destino'] === $amount,
            'Ambas referencias resuelven a la misma pareja, por proximidad o vínculo explícito.');
    }
}
$totals = $run('consultar_traspasos', ['contar' => true], $staff)['totales'];
$check($totals['registros'] === 3 && $totals['sin_contrapartida'] === 3 && $totals['monto'] === 90.0,
    'Cada par cuenta una vez y los movimientos ambiguos quedan sin pareja.');
$scopedTransfer = $run('consultar_traspasos', ['id' => 2110], $client)['filas'][0];
$check($scopedTransfer['destino_id'] === null && $scopedTransfer['destino'] === null
    && $run('consultar_traspasos', ['id' => 2112], $client)['filas'] === [],
    'El chat protege la contrapartida fuera de la cartera autorizada.');
$transferAnswer = $lookupAsk('¿De dónde a dónde fue el último traspaso?', 44, $oldThread);
$check(str_contains($transferAnswer, 'Origen: Cartera A (cartera #101) · movimiento #2180 · saldo acreditable -50.00 MXN')
    && str_contains($transferAnswer, 'Destino: Cartera B (cartera #102) · movimiento #2120 · saldo acreditable +50.00 MXN'),
    'El chat muestra las dos carteras, los IDs y los signos.');
$scopedAnswer = $lookupAsk('Consulta el traspaso #2110', 42, $lookupChat);
$check(str_contains($scopedAnswer, 'Destino: sin contrapartida verificable en tu alcance.') && !str_contains($scopedAnswer, '2112'),
    'La respuesta por ID omite los datos de una cartera fuera del alcance.');

$pdo->exec('ALTER TABLE clientes ADD COLUMN activo INT NOT NULL DEFAULT 1, ADD COLUMN grupo INT, ADD COLUMN empresa INT');
$pdo->exec('CREATE TEMPORARY TABLE grupo (id INT PRIMARY KEY, nombre VARCHAR(100))');
$pdo->exec("INSERT INTO grupo VALUES (2,'Calle Ley'),(3,'Calle Norte'),(4,'Calle Ley 2024')");
$pdo->exec("UPDATE clientes SET grupo=2, nombre=CONCAT('JiMMy ',nombre) WHERE id IN (101,102)");
$pdo->exec("INSERT INTO clientes (id,nombre,activo,grupo,empresa)
    VALUES (146,'Jimmy restringido',1,2,23),(222,'Jimmy inactivo',0,2,23),
           (223,'Jimmy saldo cero',1,2,23),(224,'Cartera Norte',1,3,23),(225,'Calle Ley futura',1,4,23),
           (226,'Jimmy empresa reservada',1,2,132)");
$pdo->exec("INSERT INTO pagos (id,nombre,saldo_acreditable,empresa)
    VALUES (2200,'146',800000,'23'), (2201,'222',700000,'23'), (2202,'224',500000,'23'),
           (2203,'101',91000,'132'), (2204,'226',92000,'132')");
$walletTool = 'consultar_saldos_carteras';
$walletGroup = $run($walletTool, ['grupo_id'=>2,'grupo_nombre'=>'calle ley'], $staff)['totales'];
$walletName = $run($walletTool, ['cartera_nombre'=>'JIMMY'], $staff)['totales'];
$check($walletGroup === $walletName && $walletGroup['registros'] === 4,
    'Incluye las mismas carteras activas que coinciden por grupo y nombre, incluso si no tienen movimientos.');
$groupCandidates = $run($walletTool, ['grupo_nombre'=>'Calle'], $staff);
$check(count($groupCandidates['grupos']) === 3 && !isset($groupCandidates['totales'])
    && $run($walletTool, ['grupo_nombre'=>'Calle Ley'], $staff)['grupo']['id'] === 2,
    'Una coincidencia exacta prevalece y un nombre parcial ambiguo solo devuelve candidatos.');
$check($run($walletTool, ['cartera_nombre'=>'JYMMY'], $staff)['filas'] === []
    && !isset($run($walletTool, ['cartera_nombre'=>'%'], $staff)['totales'])
    && !isset($run($walletTool, ['grupo_id'=>2,'grupo_nombre'=>'Calle Norte'], $staff)['totales']),
    'Busca texto literal y valida que el nombre corresponda al ID del grupo.');
$walletCompany = $run($walletTool, ['grupo_id'=>2], $client)['totales'];
$walletUser = $run($walletTool, ['cartera_nombre'=>'JIMMY'], $client)['totales'];
$check($walletCompany === $walletUser && $walletCompany['registros'] === 1
    && $walletCompany['saldo_acreditable'] === (float) $pdo->query(
        "SELECT SUM(saldo_acreditable) FROM pagos WHERE nombre='101'"
    )->fetchColumn(), 'La suma de un cliente incluye todas las empresas de su propia cartera.');
$check(str_contains($lookupAsk('cuando saldo tiene el grupo de calle ley (2)', 44, $oldThread), 'Grupo Calle Ley (#2)')
    && str_contains($lookupAsk('Saldo del grupo Calle Ley 2024', 44, $oldThread), 'Grupo Calle Ley 2024 (#4)')
    && str_contains($lookupAsk('suma todas las carteas que tengan JYMMY en su nombre', 44, $oldThread), '«JYMMY»')
    && str_contains($lookupAsk('Suma todas las carteras que tengan «JIMMY» en su nombre', 44, $oldThread), '4 carteras activas'),
    'El chat resuelve las frases del usuario, conserva el texto literal y reconoce nombres con números.');

$pdo->exec('ALTER TABLE facturas ADD COLUMN sello_cfd TEXT');
$pdo->exec("UPDATE empresas SET rfc='DUBE800923E41' WHERE id=23");
$pdo->exec("UPDATE claves_cortas SET rfc='MOAF580320PJ1' WHERE id=3");
$pdo->exec("UPDATE facturas SET uuid='856CAF56-E0B9-4A96-B0E8-7C7C2EC5C534', sello_cfd='rH8/bw==',
    xml_total=100.25, xml_firmado=NULL WHERE id IN (11,16)");
$pdo->exec('UPDATE facturas SET nombre=102 WHERE id=16');
$stamp = '<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" Total="999.250000" Sello="aBcD+/==">'
    . '<cfdi:Emisor Rfc="DUBE800923E41"/><cfdi:Receptor Rfc="MOAF580320PJ1"/>'
    . '<cfdi:Complemento><tfd:TimbreFiscalDigital UUID="a1234567-abcd-1234-ab12-123456789abc"/></cfdi:Complemento></cfdi:Comprobante>';
$pdo->prepare('UPDATE facturas SET xml_firmado=? WHERE id=10')->execute([$stamp]);
$soap = static fn (string $code, string $state): string => '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
    . '<ConsultaResponse xmlns="http://tempuri.org/"><ConsultaResult xmlns:a="http://schemas.datacontract.org/2004/07/Sat.Cfdi.Negocio.ConsultaCfdi.Servicio">'
    . '<a:CodigoEstatus>' . $code . '</a:CodigoEstatus><a:Estado>' . $state . '</a:Estado></ConsultaResult></ConsultaResponse></s:Body></s:Envelope>';
$sent = [];
$statusReplies = [
    10 => $soap('S - Comprobante obtenido satisfactoriamente.', 'Vigente'),
    11 => $soap('S - Comprobante obtenido satisfactoriamente.', 'Cancelado'),
];
$satQueries = new ChatQueries($pdo, new App\SatCfdiStatus(static function (array $requests) use (&$sent, &$statusReplies): array {
    $sent = $requests;
    return array_intersect_key($statusReplies, $requests);
}));
$satChat = new App\ChatService($pdo, $chatRepository, $satQueries, static function (): never {
    throw new RuntimeException('La pregunta de estatus debe resolverse con el SAT.');
});
$satAsk = static function (string $text) use ($satChat, $lookupChat): string {
    $turn = $satChat->ask(42, $lookupChat, bin2hex(random_bytes(16)), $text);
    return end($turn['mensajes'])['contenido'];
};
$result = $satAsk('¿Cuál es el estatus de las facturas #10, #11 y #16?');
$check(array_keys($sent) === [10,11] && str_contains($sent[10], '&amp;tt=999.250000&amp;fe=aBcD%2B%2F%3D%3D')
    && str_contains($sent[11], '&amp;tt=100.25&amp;fe=rH8%2Fbw%3D%3D'),
    'SOAP usa el XML timbrado o los datos fiscales guardados y solo envía facturas autorizadas.');
$check(str_contains($result, 'SAT: Vigente') && str_contains($result, 'SAT: Cancelado') && str_contains($result, 'ID #16: no encontré'),
    'El chat muestra un estado por CFDI y limita los datos fuera de alcance.');
$sent = [];
$check(str_contains($satAsk('¿Factura folio A105 está activa?'), 'varias coincidencias') && $sent === [],
    'Un folio ambiguo se resuelve antes de consultar al SAT.');
$statusReplies[11] = $soap('N - 602: Comprobante no encontrado.', 'No Encontrado');
$check(str_contains($satAsk('¿Está activa la factura UUID 856CAF56-E0B9-4A96-B0E8-7C7C2EC5C534?'), 'SAT: No encontrado'),
    'No encontrado se distingue de Cancelado.');
$statusReplies[11] = '<html>Servicio no disponible</html>';
$check(str_contains($satAsk('Estado fiscal de la factura #11'), 'SAT: Sin verificar'),
    'La falla del servicio conserva el estado como sin verificar.');
$sent = [];
$check(str_contains($satAsk('¿Está vigente la factura #13?'), 'Faltan datos fiscales') && $sent === [],
    'Un CFDI con datos incompletos queda sin verificar sin enviar una petición.');

$pdo->exec('ALTER TABLE clientes ADD COLUMN rfc VARCHAR(20), ADD COLUMN info_3 VARCHAR(20), ADD COLUMN lidera INT DEFAULT 0');
$pdo->exec('ALTER TABLE grupo ADD COLUMN cliente_padre INT, ADD COLUMN cuenta_salida INT');
$pdo->exec('ALTER TABLE empresas ADD COLUMN regimen VARCHAR(30), ADD COLUMN cp VARCHAR(8)');
$pdo->exec('ALTER TABLE claves_cortas ADD COLUMN cp VARCHAR(8), ADD COLUMN regimen_fiscal INT,
    ADD COLUMN facturacion_automatica VARCHAR(4), ADD COLUMN documentos_vivos INT');
$pdo->exec('ALTER TABLE bancos ADD COLUMN nombre_corto VARCHAR(30), ADD COLUMN status_banco CHAR(2)');
$pdo->exec("UPDATE bancos SET nombre_corto='Cuenta QA',status_banco='AC' WHERE id=41");
$pdo->exec("UPDATE clientes SET rfc='QA123456XX',info_3='fin_dia',lidera=1 WHERE id=101");
$pdo->exec("UPDATE grupo SET cliente_padre=101,cuenta_salida=41 WHERE id=2");
$pdo->exec("UPDATE claves_cortas SET cp='01000',regimen_fiscal=601,facturacion_automatica='Si',documentos_vivos=7 WHERE id=1");
$pdo->exec('CREATE TEMPORARY TABLE formas_pago (id INT PRIMARY KEY, clave INT, forma_pago VARCHAR(40))');
$pdo->exec("INSERT INTO formas_pago VALUES (71,3,'Transferencia electrónica'),(3,1,'Efectivo')");
$pdo->exec('CREATE TEMPORARY TABLE fondeadora_ejec (id INT PRIMARY KEY,id_empresa INT,minuto_ejecucion INT,pass_coreo VARCHAR(40))');
$pdo->exec("INSERT INTO fondeadora_ejec VALUES (400,41,25,'credencial-prueba')");
$catalogTool = 'consultar_catalogos';
$catalogRun = static fn (array $filters): array => $run($catalogTool, $filters, $staff);
$listed = $catalogRun(['catalogo'=>'carteras','estado'=>'activo','limite'=>1]);
$total = $catalogRun(['catalogo'=>'carteras','estado'=>'activo','contar'=>true,'limite'=>1,'pagina'=>4]);
$panel = $catalogRun(['catalogo'=>'carteras','estado'=>'activo','contar'=>true,'panel'=>true]);
$check(count($listed['filas']) === 1 && $listed['hay_mas'] && $total['totales']['registros'] === $panel['totales']['registros'] + 1,
    'El total de carteras ignora tamaño y página. El panel excluye la cartera reservada.');
$check($ids($catalogRun(['catalogo'=>'claves','cartera_id'=>101])) === [1,20,3]
    && count($catalogRun(['catalogo'=>'claves','rfc'=>'RFCQA123'])['filas']) === 2,
    'Cartera y RFC son filtros distintos. Se conservan coincidencias de carteras distintas.');
$check($ids($catalogRun(['catalogo'=>'formas','codigo'=>'03'])) === [71]
    && $ids($catalogRun(['catalogo'=>'formas','id'=>3])) === [3],
    'La clave SAT 03 no es el ID interno 3.');
$catalogBank = $catalogRun(['catalogo'=>'bancos','empresa_id'=>23,'estado'=>'activo','moneda'=>'MXN'])['filas'][0];
$catalogFunding = $catalogRun(['catalogo'=>'fondeadoras','id'=>400])['filas'][0];
$check($catalogBank['cuenta'] === '•••• 9012' && $catalogBank['clabe'] === '•••• 5678'
    && $catalogFunding['banco_id'] === 41 && $catalogFunding['minuto_ejecucion'] === 25
    && !array_key_exists('pass_coreo',$catalogFunding), 'Enmascara en origen y no selecciona contraseñas.');
$check($ids($catalogRun(['catalogo'=>'empresas','id'=>132])) === [132]
    && !$client->allows($catalogTool) && !$limitedAdmin->allows($catalogTool),
    'El administrador conserva acceso a la empresa 132. Los demás roles quedan sujetos al módulo.');
$check(str_contains($lookupAsk('¿Cuántas carteras activas aparecen en el panel?',44,$oldThread),'visibles en el panel')
    && str_contains($lookupAsk('Cartera #101',44,$oldThread),'Al final del día')
    && str_contains($lookupAsk('¿Qué claves cortas tiene esta cartera?',44,$oldThread),'Documentos vivos 7'),
    'El chat aplica el filtro de panel y resuelve esta cartera con su ID guardado.');
$lookupAsk('Enumera 1 clave corta de la cartera #101',44,$oldThread);
$check(str_contains($lookupAsk('¿Cuántas hay?',44,$oldThread),'en tu alcance: 3.')
    && str_contains($lookupAsk('¿Qué carteras pertenecen al grupo Calle Ley (2)?',44,$oldThread),'Grupo Calle Ley')
    && str_contains($lookupAsk('¿Cuántas carteras activas hay?',42,$lookupChat),'no tiene permiso'),
    'Conserva filtros para contar toda la colección y deniega el catálogo a no administradores.');

$walletReport = $catalogRun(['catalogo'=>'carteras','nombre'=>'jimmy','limite'=>2]);
$walletRows = $catalogRun(['catalogo'=>'carteras','nombre'=>'jimmy','limite'=>10])['filas'];
$inactive = array_values(array_filter($walletRows, static fn (array $row): bool => $row['estado'] === 'Inactiva'));
$check($walletReport['hay_mas'] && $walletReport['resumen_carteras']['registros'] === count($walletRows)
    && $inactive[0]['id'] === 222 && (float) $inactive[0]['saldo_acreditable'] === 700000.0
    && $walletReport['resumen_carteras']['saldo_acreditable'] - $walletReport['resumen_carteras']['saldo_activas'] === 700000.0,
    'El estado viene de clientes.activo y el consolidado incluye las coincidencias de todas las páginas.');
$namedWallet = $lookupAsk('¿Cuál es el estado de la cartera Jimmy?',44,$oldThread);
$check(str_contains($namedWallet, 'Jimmy inactivo (#222) · Estado Inactiva')
    && str_contains($namedWallet, 'Saldo conjunto de carteras activas')
    && str_contains($namedWallet, 'Saldo conjunto de todas las coincidencias'),
    'El chat reporta las carteras por separado y muestra los saldos consolidados.');

$pdo->exec('ALTER TABLE clientes ADD COLUMN telefono VARCHAR(30)');
$pdo->exec("INSERT INTO clientes (id,nombre,activo,telefono)
    VALUES (301,'10H',1,'5551234567'),(302,'10H-Histórica',0,'5552345678'),(303,'Sin número',0,' ')");
$phoneRows = $catalogRun(['catalogo'=>'carteras','nombre'=>'10h','telefono'=>true]);
$check($ids($phoneRows) === [301] && $phoneRows['filas'][0]['telefono'] === '5551234567',
    'El teléfono se obtiene de la coincidencia exacta sin mezclar las carteras de nombre parecido.');
$wallet = $catalogRun(['catalogo'=>'carteras','id'=>301])['filas'][0];
$check(!array_key_exists('telefono', $wallet) && str_contains(
    $lookupAsk('¿Cuál es el teléfono asignado a la cartera 10H?',44,$oldThread),'Teléfono registrado · 5551234567'
), 'El teléfono solo aparece ante una consulta expresa.');
$check(str_contains($lookupAsk('¿Qué teléfono tiene la cartera #302?',44,$oldThread),'Inactiva')
    && str_contains($lookupAsk('Teléfono de la cartera #303',44,$oldThread),'Sin configurar')
    && str_contains($lookupAsk('Teléfono de la cartera 10H',42,$lookupChat),'no tiene permiso'),
    'Se incluyen inactivas, se identifica un teléfono vacío y se aplican permisos de Catálogos.');
$lookupAsk('Teléfono registrado de la cartera 10H',44,$oldThread);
$privacyChat = new App\ChatService($pdo, $chatRepository, $queries, static function (array $messages) use ($check): array {
    $context = implode("\n", array_column($messages, 'content'));
    $check(!str_contains($context, '5551234567') && str_contains($context, 'Teléfono registrado · [dato omitido]'),
        'El historial enviado al modelo omite el teléfono consultado.');
    return ['content'=>'Entendido.'];
});
$privacyChat->ask(44,$oldThread,bin2hex(random_bytes(16)),'Gracias por la orientación');

$pdo->exec('ALTER TABLE clientes ADD COLUMN correo VARCHAR(100), ADD COLUMN correo_2_s VARCHAR(100),
    ADD COLUMN correo_3_s VARCHAR(100), ADD COLUMN correo2 VARCHAR(100), ADD COLUMN correo2_2_f VARCHAR(100),
    ADD COLUMN correo2_3_f VARCHAR(100), ADD COLUMN facturacion_automatica VARCHAR(10), ADD COLUMN razon_social VARCHAR(100),
    ADD COLUMN comision DECIMAL(7,2), ADD COLUMN esquema_comision VARCHAR(40),
    ADD COLUMN 1_subcomision INT, ADD COLUMN 2_subcomision INT, ADD COLUMN 3_subcomision INT,
    ADD COLUMN porc_1_subcomision DECIMAL(7,2), ADD COLUMN porc_2_subcomision DECIMAL(7,2), ADD COLUMN porc_3_subcomision DECIMAL(7,2)');
$pdo->exec("UPDATE clientes SET correo='saldos@fixture.test',correo_2_s='saldos-alt@fixture.test',correo2='facturacion@fixture.test',
    correo2_2_f='copia@fixture.test', info_3='movimiento', facturacion_automatica='No',
    comision=2.5, esquema_comision='Total', 1_subcomision=102, porc_1_subcomision=0.75 WHERE id=101");
$pdo->exec('ALTER TABLE facturas_correo ADD COLUMN correo_destino VARCHAR(100)');
$pdo->exec("UPDATE facturas_correo SET correo_destino='historico@fixture.test' WHERE id=802");
$lookupAsk('Cartera #101',44,$oldThread);
$check(str_contains($lookupAsk('¿Cuál es el correo de la cartera?',44,$oldThread),'saldos@fixture.test')
    && str_contains($lookupAsk('¿A qué correos se mandan los movimientos y saldos?',44,$oldThread),'saldos-alt@fixture.test')
    && str_contains($lookupAsk('¿Cuál es el correo de facturación?',44,$oldThread),'facturacion@fixture.test')
    && str_contains($lookupAsk('¿Quién recibe copia de las facturas?',44,$oldThread),'copia@fixture.test'),
    'Cada pregunta de correo usa exclusivamente los campos previstos para ese flujo.');
$check(str_contains($lookupAsk('¿A qué correo se mandó la factura #10?',44,$oldThread),'historico@fixture.test')
    && !str_contains($lookupAsk('¿A qué correo se mandó la factura #10?',44,$oldThread),'facturacion@fixture.test'),
    'El destinatario de una factura sale del log de envío y no de la configuración actual.');
$check(str_contains($lookupAsk('¿Cómo se notifica esta cartera?',44,$oldThread),'Aviso por movimiento y resumen de fin de día')
    && str_contains($lookupAsk('Comisiones adicionales de la cartera #101',44,$oldThread),'#102')
    && str_contains($lookupAsk('¿Cuál es la cartera padre del grupo #2?',44,$oldThread),'#101'),
    'Notificaciones, subcomisiones y cartera padre se leen de sus campos específicos.');
$lookupAsk('Clave corta #1',44,$oldThread);
$automatic = $lookupAsk('¿Esta clave factura automáticamente?',44,$oldThread);
$check(str_contains($automatic,'Facturación automática de la clave Si')
    && str_contains($automatic,'Facturación automática de la cartera No')
    && str_contains($lookupAsk('¿Cuántos documentos vivos tiene esta clave?',44,$oldThread),'Documentos vivos 7'),
    'La automatización de la clave y de la cartera se muestra por separado y documentos vivos conserva el conteo del cron.');
$pdo->exec("UPDATE facturas SET metodo_pago=2 WHERE id=11");
$pdo->exec("INSERT INTO claves_cortas (id,id_cliente,clave_corta,razon_social,rfc)
    VALUES (92,102,'QA92','Otra cartera del mismo RFC','MOAF580320PJ1')");
$pdo->exec("INSERT INTO facturas (id,razon,nombre,id_clave_corta,uuid,metodo_pago,total_iva,status)
    VALUES (930,23,102,'92','QA-930',2,100,'Vigente')");
$check(str_contains($lookupAsk('¿Cuántas facturas PPD para el RFC MOAF580320PJ1 de la empresa 23?',44,$oldThread),'indicados · 2.'),
    'El conteo contextual de PPD usa el RFC del receptor y la empresa emisora.');

$check(str_contains($lookupAsk('IVA de la factura #10',44,$oldThread),'IVA según el XML timbrado')
    && str_contains($lookupAsk('IVA de la factura #11',44,$oldThread),'IVA sin verificar en el XML timbrado')
    && str_contains($lookupAsk('Saldo bancario actual de la cuenta #41',44,$oldThread),'7,000.00 MXN'),
    'IVA se verifica exclusivamente en el XML timbrado y saldo bancario sale de la última línea de la cuenta.');

$pdo->exec("UPDATE clientes SET correo='exacto@fixture.test' WHERE id=301");
$pdo->exec("UPDATE clientes SET correo='otra@fixture.test' WHERE id=302");
foreach (['cual es el correo del cliente 10H','dame solo el correo del cliente 10H'] as $prompt) {
    $check($lookupAsk($prompt,44,$oldThread) === 'exacto@fixture.test',
        'La coincidencia exacta entrega solo el correo de saldos, incluso con subcarteras de nombre parecido.');
}
$ambiguousEmail = $lookupAsk('Dame solo el correo del cliente Jimmy',44,$oldThread);
$check(str_contains($ambiguousEmail,'Indica el ID') && !str_contains($ambiguousEmail,'saldos@fixture.test')
    && str_contains($lookupAsk('Cartera 10H',44,$oldThread),'Saldo conjunto de todas las coincidencias'),
    'Un correo ambiguo pide un ID. El reporte general de cartera conserva todas las coincidencias.');

$pdo->exec("UPDATE clientes SET correo_3_s='  BUSQUEDA@fixture.test ', correo2_3_f='busqueda@fixture.test' WHERE id=101");
$pdo->exec("UPDATE clientes SET correo2_3_f='busqueda@fixture.test' WHERE id=102");
$pdo->exec("UPDATE clientes SET correo_3_s='otra-busqueda@fixture.test' WHERE id=302");
$check($lookupAsk('¿En cuáles carteras está registrado el correo busqueda@fixture.test?',44,$oldThread)
    === "JiMMy Cartera A (#101)\nJiMMy Cartera B (#102)",
    'La búsqueda inversa muestra solo carteras con coincidencia exacta en sus correos configurados y elimina duplicados.');
$check($lookupAsk('¿En qué clientes está registrado historico@fixture.test?',44,$oldThread)
    === 'No encontré carteras con ese correo registrado.',
    'Una dirección que solo aparece en el log no identifica una cartera.');
$check(str_contains($lookupAsk('Carteras con correo busqueda@fixture.test',42,$lookupChat),'no tiene permiso'),
    'La búsqueda inversa conserva el permiso del catálogo de carteras.');

$check(str_contains($lookupAsk('¿Quién hizo la factura #10?',44,$oldThread), 'Creada por Ana Pérez Ruiz (usuario #44)')
    && str_contains($lookupAsk('¿Y quién la hizo?',44,$oldThread), 'Ana Pérez Ruiz')
    && str_contains($lookupAsk('¿Quién creó la factura UUID a1234567-abcd-1234-ab12-123456789abc?',44,$oldThread), 'Ana Pérez Ruiz'),
    'El chat resuelve el usuario creador por ID, UUID o referencia de conversación.');
$check(str_contains($lookupAsk('¿Quién registró la factura folio A105?',44,$oldThread), 'Encontré varias facturas.')
    && str_contains($lookupAsk('¿Quién hizo la factura #11?',44,$oldThread), 'Sin usuario creador registrado')
    && $lookupAsk('¿Quién hizo la factura #12?',42,$lookupChat) === ChatQueries::NOT_FOUND,
    'La consulta de creador respeta el alcance y distingue folios ambiguos y registros sin creador.');

$pdo->exec("INSERT INTO pagos (id,nombre,monto,saldo_acreditable,empresa,banco,tipo_movimiento,fecha_asignacion)
    VALUES (9301,'101',40,-40,'23','Banco QA','Retiro','2026-09-12'),
           (9302,'101',25,-25,'23','STP','Retiro','2026-09-12'),
           (9303,'101',15,-15,'23','99','Deposito','2026-09-12'),
           (9304,'101',15,15,'23','99','Deposito','2026-09-12'),
           (9305,'101',12,0,'23','STP','Retiro','2026-09-12'),
           (9306,'101',20,-20,'23','STP','Deposito','2026-09-12'),
           (9307,'101',30,-30,'23','STP','Retiro STP','2026-09-12'),
           (9308,'102',50,-50,'23','STP','Retiro','2026-09-12')");
$withdrawals = ['vista'=>'cartera','tipo'=>'retiro','cliente_id'=>101,'desde'=>'2026-09-12','hasta'=>'2026-09-12'];
$withdrawalResult = $run('consultar_pagos', $withdrawals, $staff);
$check($ids($withdrawalResult) === [9307,9303,9302,9301]
    && array_column($withdrawalResult['filas'],'tipo_movimiento') === ['Retiro STP','Traspaso de salida','Retiro STP','Retiro'],
    'Retiros de cartera lee salidas ordinarias, STP y traspasos, sin entradas, depósitos STP ni movimientos con saldo cero.');
$totals = $run('consultar_pagos', $withdrawals + ['totalizar'=>true], $staff)['totales'];
$check($totals['registros'] === 4 && array_sum(array_column($totals['por_moneda'],'saldo_acreditable')) === -110.0
    && $run('consultar_pagos', $withdrawals + ['contar'=>true], $client)['totales']['registros'] === 4,
    'El conteo y el total por cartera usan el saldo acreditable y conservan el alcance.');
$check($ids($run('consultar_pagos', ['tipo'=>'retiro','cliente_id'=>101,'id'=>9302], $staff)) === []
    && $ids($run('consultar_pagos', ['vista'=>'cartera','cliente_id'=>101,'id'=>9304], $staff)) === [9304],
    'El filtro especial solo se aplica a retiros de cartera. Consultar otros movimientos conserva sus entradas.');
$withdrawalChat = $lookupAsk('Enumera los últimos 5 retiros de la cartera #101',44,$oldThread);
$check(str_contains($withdrawalChat,'Traspaso de salida · Movimiento #9303')
    && str_contains($withdrawalChat,'Retiro STP · Movimiento #9307'),
    'El chat dirige una pregunta de retiros de cartera al listado con los tipos correctos.');

$pdo->exec("INSERT INTO usuarios (id,tipo,cliente,empresa_asignada) VALUES (85,'supercapturista',0,24)");
$pdo->exec("INSERT INTO pagos (id,nombre,monto,saldo_acreditable,empresa,banco,tipo_movimiento,fecha_banco)
    VALUES (99001,'102',80,80,'24','Banco QA','Deposito','2026-09-15')");
$limitedTools = ['facturacion_mensual','buscar_facturas','detalle_factura','consultar_estatus_sat','buscar_complementos','detalle_complemento',
    'consultar_pagos','detalle_movimiento','consultar_banco','consultar_stp','consultar_traspasos','pendientes_ppd'];
foreach ([45 => 'capturista', 85 => 'supercapturista'] as $operator => $role) {
    $scoped = ChatAccess::load($pdo, $operator);
    $tools = array_column(array_column(ChatQueries::tools($scoped),'function'),'name');
    $check(array_diff($tools,$limitedTools) === [] && array_diff($limitedTools,$tools) === [],
        'Capturista y supercapturista disponen únicamente de Facturación y Movimientos.');
    $check($ids($run('buscar_facturas',['id'=>17],$scoped)) === [17]
        && $ids($run('buscar_facturas',['id'=>16],$scoped)) === [16],
        'Los capturistas consultan facturas de todas las empresas, incluida la 132.');
    $oldScope = hash('sha256',json_encode([$role,$operator,null,[24],false],JSON_THROW_ON_ERROR));
    $oldCapture = $chatRepository->create($operator,$oldScope,bin2hex(random_bytes(16)));
    $check($scoped->signature() !== $oldScope && $scoped->previousSignatures() !== []
        && !in_array($oldScope,$scoped->previousSignatures(),true)
        && $chatRepository->conversations($operator,$scoped->signature(),0,$scoped->previousSignatures())['conversaciones'] === [],
        'El nuevo alcance protege conversaciones que podían contener datos ya restringidos.');
    try {
        $chatRepository->thread($oldCapture,$operator,$scoped->signature(),0);
        throw new RuntimeException('El historial del alcance anterior no debe abrirse.');
    } catch (ChatException $error) {
        $check($error->status === 404,'El historial anterior tampoco se puede abrir directamente.');
    }
    $previousCaptureScope = hash('sha256',json_encode([$role,$operator,null,[24],false,'facturas_movimientos'],JSON_THROW_ON_ERROR));
    $previousCapture = $chatRepository->create($operator,$previousCaptureScope,bin2hex(random_bytes(16)));
    $check($chatRepository->conversation($previousCapture,$operator,$scoped->signature(),$scoped->previousSignatures())['id'] === $previousCapture,
        'La ampliación por empresa permite retomar conversaciones con los mismos módulos autorizados.');
    $newCapture = $chatRepository->create($operator,$scoped->signature(),bin2hex(random_bytes(16)));
    foreach (['¿Cuántas carteras activas hay?','¿Qué proveedores quedaron fuera de rango?',
              '¿Se envió el correo de la factura #17?','Saldo del grupo #2'] as $prompt) {
        $check(str_contains($lookupAsk($prompt,$operator,$newCapture),'no tiene permiso'),
            'Las rutas directas rechazan catálogos, reportes, logs y saldos de grupos para capturistas.');
    }
    $check(str_contains($lookupAsk('Enumera las últimas 5 facturas',$operator,$newCapture),'Factura #17')
        && str_contains($lookupAsk('Enumera los últimos 5 movimientos contables',$operator,$newCapture),'Movimiento contable #99001'),
        'Las rutas directas de facturas y movimientos permanecen accesibles.');
}
$check(!$limitedAdmin->allows('consultar_catalogos') && $limitedAdmin->allows('generar_reporte')
    && $limitedAdmin->allows('consultar_pagos') && $staff->allows('consultar_catalogos'),
    'administrador_b mantiene sus herramientas autorizadas salvo catálogos.');
$params = [];
$check($staff->conditions('empresa','cartera',$params,false) === '1=1' && $params === [],
    'El administrador pleno no filtra por empresa, cartera o ausencia de empresa.');

$pdo->exec("INSERT INTO grupo (id,nombre) VALUES (200,'Prueba Mensual'),(201,'Otro grupo mensual')");
$pdo->exec("INSERT INTO clientes (id,nombre,activo,grupo)
    VALUES (4101,'Prueba Mensual',1,200),(4102,'Prueba Mensual Secundaria',1,200),
           (4103,'Prueba Mensual Inactiva',0,200),(4104,'Prueba Mensual Externa',1,201)");
$pdo->exec("INSERT INTO catalogo_monedas VALUES (2,'USD')");
$pdo->exec("INSERT INTO facturas (id,razon,nombre,fecha,total_iva,moneda,uuid,status,cancelado,desactivado)
    VALUES (99401,23,4101,'2026-01-15',100.25,1,'QA-401','Vigente',0,0),
           (99402,132,4101,'2026-03-15',30,2,'QA-402','Vigente',0,0),
           (99403,24,4102,'2026-01-20',20.75,1,'QA-403','Vigente',0,0),
           (99404,24,4103,'2026-01-20',50,1,'QA-404','Vigente',0,0),
           (99405,24,4104,'2026-01-20',600,1,'QA-405','Vigente',0,0),
           (99406,23,4101,'2026-01-15',700,1,'QA-406','Cancelado',1,0),
           (99407,23,4101,'2026-01-15',800,1,NULL,'Borrador',0,0)");
$monthly = $lookupAsk('suma mensualmente todo lo que ha facturado la cartera Prueba Mensual',44,$oldThread);
$check(str_contains($monthly,'Cartera Prueba Mensual (#4101)')
    && str_contains($monthly,'2026-01 · 100.25 MXN (1 factura)')
    && str_contains($monthly,'2026-03 · 30.00 USD (1 factura)')
    && !str_contains($monthly,'Saldo acreditable'),
    'La coincidencia exacta usa sus facturas timbradas y separa los totales por moneda.');
$check(str_contains($lookupAsk('esto de que mes es?',44,$oldThread),'de 2026-01 a 2026-03'),
    'El chat conserva el periodo del desglose anterior.');
$yearFollowUp = App\ChatCollection::request('quiero la facturacion y la suma de las 3 carteras de cada mes del año.',
    [], 'facturacion_mensual', null, null, [], ['grupo_id'=>200,'filtros'=>['cliente_id'=>4101]]);
$check($yearFollowUp['filtros']['desde'] === date('Y') . '-01-01'
    && $yearFollowUp['filtros']['hasta'] === date('Y') . '-12-31', 'El seguimiento «del año» usa el año del sistema.');
$groupMonthly = $lookupAsk('quiero la facturacion, no los saldos. y quiero la suma de las 3 carteras de cada mes de 2026.',44,$oldThread);
$check(str_contains($groupMonthly,'Grupo Prueba Mensual (#200) · 3 carteras')
    && str_contains($groupMonthly,'2026-01 · 171.00 MXN (3 facturas)')
    && str_contains($groupMonthly,'2026-02 · 0 facturas'),
    'La suma por grupo sigue la membresía, excluye nombres similares fuera del grupo y muestra meses sin facturas.');
$onlyActive = $lookupAsk('solo las activas',44,$oldThread);
$check(str_contains($onlyActive,'2 carteras activas') && str_contains($onlyActive,'2026-01 · 121.00 MXN (2 facturas)')
    && str_contains($onlyActive,'2026-12 · 0 facturas'),
    'El seguimiento conserva el grupo y el año y excluye las carteras inactivas.');
$check($run('facturacion_mensual',['cliente_id'=>4101],$client)['filas'] === [],
    'La facturación mensual respeta el alcance de cartera.');
$check(str_contains($lookupAsk('¿Y cuántas carteras hay?',44,$oldThread),'carteras activas del grupo Prueba Mensual (#200): 2.')
    && str_contains($lookupAsk('¿Cuántos clientes hay en ese grupo en total?',44,$oldThread),'carteras del grupo Prueba Mensual (#200): 3.')
    && str_contains($lookupAsk('¿Cuántas carteras del grupo Prueba Mensual están inactivas?',44,$oldThread),'carteras inactivas del grupo Prueba Mensual (#200): 1.'),
    'El conteo usa miembros del grupo, conserva el filtro activo cuando aplica y permite pedir el total explícito.');
$check(str_contains($lookupAsk('Conteo de carteras/clientes del grupo mensual',44,$oldThread),'Encontré varios grupos')
    && str_contains($lookupAsk('¿Cuántas carteras hay en el grupo #200?',42,$lookupChat),'no tiene permiso'),
    'El conteo solicita precisión para grupos ambiguos y respeta los permisos de Catálogos.');
$malformed = new App\ChatService($pdo, $chatRepository, $queries,
    static fn (): array => ['content'=>'<｜｜DSML｜｜ calls>']);
try {
    $malformed->ask(44, $oldThread, bin2hex(random_bytes(16)), 'Necesito conocer otras opciones de consulta');
    throw new RuntimeException('La respuesta interna debía rechazarse.');
} catch (ChatException $error) {
    $check($error->status === 502 && !str_contains($error->getMessage(), 'DSML'),
        'Las llamadas incompletas del proveedor se traducen en un error legible.');
}

$pdo->exec("INSERT INTO facturas (id, razon, nombre, id_clave_corta, fecha, total_iva, moneda) VALUES
    (90001,23,101,'1','2026-05-01',1234.50,1),(90002,23,101,'1','2026-05-02',1233.50,1),
    (90003,23,101,'1','2026-05-03',1235.50,1),(90004,23,101,'1','2026-05-04',1235.51,1),
    (90005,23,102,'2','2026-05-05',1234.51,1)");
$pdo->exec("INSERT INTO pagos (id, nombre, empresa, fecha_banco, monto, status, banco, tipo_movimiento) VALUES
    (90001,'101','23','2026-05-01',1234.45,'asignado','BBVA','Deposito'),
    (90002,'101','23','2026-05-02',1234.55,'asignado','BBVA','Deposito'),
    (90003,'101','23','2026-05-03',1234.44,'asignado','BBVA','Deposito'),
    (90004,'102','23','2026-05-04',1234.50,'asignado','BBVA','Deposito'),
    (90005,'101','23','2026-05-05',1234.50,'asignado','BBVA','Deposito'),
    (90006,'101','23','2026-05-06',1234.56,'asignado','BBVA','Deposito')");
$invoiceMatches = $run('buscar_facturas', ['monto'=>1234.50, 'limite'=>2], $client);
$check($ids($invoiceMatches) === [90001,90003] && $invoiceMatches['hay_mas']
    && $ids($run('buscar_facturas', ['monto'=>1234.50, 'limite'=>2, 'pagina'=>2], $client)) === [90002],
    'La búsqueda de facturas ordena por cercanía antes de paginar y limita los resultados a un peso y a la cartera.');
$check($run('buscar_facturas', ['monto'=>1234.50, 'contar'=>true], $client)['totales']['registros'] === 1,
    'El conteo por monto conserva el importe exacto.');
$amountAsk = static function (string $question) use ($chat, $conversation): string {
    $thread = $chat->ask(42, $conversation, bin2hex(random_bytes(16)), $question);
    return end($thread['mensajes'])['contenido'];
};
$invoiceAnswer = $amountAsk('Busca una factura por $1,234.50');
$paymentAnswer = $amountAsk('Busca un movimiento con importe de 1234.50');
$assignedPaymentAnswer = $amountAsk('Busca un movimiento asignado por $1,234.50');
$assignedMatches = $run('consultar_pagos', ['vista'=>'asignados', 'monto'=>1234.50], $client);
$check($ids($assignedMatches) === [90005,90002,90001]
    && array_column($assignedMatches['filas'], 'coincidencia_monto_exacta') === [true,false,false],
    'La búsqueda de asignados prioriza el monto exacto e incluye ambos límites de cinco centavos.');
$check(str_contains($invoiceAnswer, 'Coincidencia exacta · Factura #90001')
    && str_contains($invoiceAnswer, 'Quizá te refieres a esta factura · Factura #90003')
    && !str_contains($invoiceAnswer, '#90005'), 'El chat separa facturas exactas y sugeridas, incluso con separador de miles.');
foreach ([$paymentAnswer, $assignedPaymentAnswer] as $answer) {
    $check(str_contains($answer, 'Coincidencia exacta · Movimiento contable #90005')
        && str_contains($answer, 'Quizá te refieres a este movimiento · Movimiento contable #90001')
        && str_contains($answer, 'Quizá te refieres a este movimiento · Movimiento contable #90002')
        && !str_contains($answer, '#90003') && !str_contains($answer, '#90004') && !str_contains($answer, '#90006'),
        'El chat sugiere movimientos en ambos límites y excluye el centavo adicional y la otra cartera.');
}

echo "chat_details: permisos, búsquedas por monto, cruces fiscales y bancarios, totales y descargas verificados\n";

