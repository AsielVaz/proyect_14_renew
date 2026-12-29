<?php
declare(strict_types=1);

use App\ClientPortalAccess;
use App\InvoiceRepository;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = db();
foreach (['facturas', 'detalle_factura'] as $table) {
    $ddl = $pdo->query("SHOW CREATE TABLE {$table}")->fetchColumn(1);
    if (!str_starts_with($ddl, 'CREATE TABLE ')) throw new RuntimeException('Esquema inesperado.');
    $pdo->exec('CREATE TEMPORARY TABLE ' . substr($ddl, strlen('CREATE TABLE ')));
}
foreach ([
    'usuarios' => 'id INT PRIMARY KEY, nombre VARCHAR(40)',
    'clientes' => 'id INT PRIMARY KEY, nombre VARCHAR(80), correo VARCHAR(80), activo INT DEFAULT 1',
    'empresas' => 'id INT PRIMARY KEY, razon VARCHAR(80), rfc VARCHAR(15)',
    'cliente_empresa' => 'id_usuario INT, id_empresa INT',
    'claves_cortas' => 'id INT PRIMARY KEY, id_cliente INT, clave_corta VARCHAR(20), rfc VARCHAR(20),
        razon_social VARCHAR(90), cp VARCHAR(10), regimen_fiscal INT',
    'metodos_pago' => 'id INT PRIMARY KEY, clave VARCHAR(3), metodo_pago VARCHAR(50)',
    'formas_pago' => 'id INT PRIMARY KEY, clave VARCHAR(3), forma_pago VARCHAR(50)',
    'catalogo_usos_cfdi' => 'id INT PRIMARY KEY, cod_sat VARCHAR(3), uso_cfdi VARCHAR(50)',
    'catalogo_monedas' => 'id INT PRIMARY KEY, clave_moneda VARCHAR(3), moneda VARCHAR(50)',
    'conceptos' => 'id INT PRIMARY KEY, razon INT, concepto VARCHAR(100), clave_sat VARCHAR(10),
        clave_unidad_medida VARCHAR(6), aplica_iva VARCHAR(3), impuesto INT',
    'pagos' => 'id INT PRIMARY KEY, nombre INT, id_factura INT',
    'relacion_factura_pago' => 'id_factura INT, id_pago INT',
    'facturar_rel_complementos' => 'id_factura INT, id_complemento INT, monto DOUBLE',
    'facturas_complementos' => 'id INT, status VARCHAR(30)',
] as $table => $fields) $pdo->exec("CREATE TEMPORARY TABLE {$table} ({$fields}) ENGINE=InnoDB");
$pdo->exec("INSERT INTO empresas VALUES (11,'Comercial del Centro','CCE210101AB1'), (12,'Grupo Horizonte','GHO200101AB1')");
$pdo->exec("INSERT INTO usuarios VALUES (44,'Operaciones')");
$pdo->exec("INSERT INTO clientes (id,nombre) VALUES (13,'Distribuidora del Norte'), (20,'Comercial del Valle')");
$pdo->exec("INSERT INTO cliente_empresa VALUES (44,11)");
$pdo->exec("INSERT INTO claves_cortas VALUES (81,13,'DNORTE','DNO200101AB1','Distribuidora del Norte','44100',601),
    (82,20,'VALLE','CVA201201AB1','Comercial del Valle','45100',601)");
$pdo->exec("INSERT INTO metodos_pago VALUES (1,'PUE','Pago en una sola exhibición'),(2,'PPD','Pago en parcialidades o diferido')");
$pdo->exec("INSERT INTO formas_pago VALUES (3,'03','Transferencia electrónica de fondos'), (99,'99','Por definir')");
$pdo->exec("INSERT INTO catalogo_usos_cfdi VALUES (3,'G03','Gastos en general'), (1,'G01','Adquisición de mercancías')");
$pdo->exec("INSERT INTO catalogo_monedas VALUES (1,'MXN','Peso mexicano'),(2,'USD','Dólar estadounidense')");
$pdo->exec("INSERT INTO conceptos VALUES (1,11,'Servicio de mantenimiento','72101507','E48','Si',16),
    (2,11,'Inspección técnica','81141805','E48','Si',16), (3,12,'Material eléctrico','39121001','H87','Si',16)");
$pdo->exec("INSERT INTO facturas (id,nombre,razon,id_clave_corta,serie,folio,uuid,token,fecha,metodo_pago,forma_pago,
    moneda,uso_cfdi,tipo_comprobante,status_pago,status,retencion_transporte,total_iva,id_pago,id_captura,usuario_crea) VALUES
    (507,13,11,81,'AC',10234,NULL,'original',CURRENT_DATE,1,3,1,3,'I','Pagado','Pendiente','No',2900,721,54,44),
    (506,13,11,81,'AC',10233,'14047682-26D6-49B7-9BEA-4172387EBF1B','otro',CURRENT_DATE,1,3,1,3,'I','Pagado','Timbrado','No',1392,0,0,44),
    (505,20,12,82,'BC',10232,'  ','tercero',CURRENT_DATE,2,99,1,1,'I','No Pagado','Error','No',1160,0,0,44)");
$pdo->exec("INSERT INTO pagos VALUES (721,13,507)");
$pdo->exec("INSERT INTO detalle_factura (id_factura,id_producto,cantidad,precio_con_iva,precio_neto_iva,concepto,iva)
    VALUES (507,1,2,1160,2320,'Mantenimiento preventivo de equipos',16),
           (507,2,1,580,580,'Inspección técnica de instalaciones',16),
           (505,3,1,1160,1160,'Material eléctrico',16)");

$repo = new InvoiceRepository($pdo);
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$reject = static function (callable $call, string $reason): void {
    try { $call(); } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), $reason)) return;
        throw $e;
    }
    throw new RuntimeException("Se esperaba un rechazo por {$reason}.");
};
$draft = $repo->pendingForEdit(507);
$check(count($draft['lines']) === 2 && $draft['lines'][0]['quantity'] == 2, 'Precarga de partidas.');
$check($repo->pendingForEdit(505)['method_id'] == 2, 'UUID con espacios.');
$reject(fn () => $repo->pendingForEdit(506), 'UUID');
$portal = new InvoiceRepository($pdo, new ClientPortalAccess($pdo, 44, 13));
$check($portal->pendingForEdit(507)['id'] == 507, 'Acceso autorizado.');
$reject(fn () => $portal->pendingForEdit(505), 'disponible');
$reject(fn () => (new InvoiceRepository($pdo, new ClientPortalAccess($pdo, 47, 13)))->pendingForEdit(507), 'autorizada');
$input = array_replace($draft, ['line_count' => 1, 'concept_id' => [2], 'quantity' => [2.5],
    'unit_price' => [116], 'description' => ['Detalle corregido'], 'tax_rate' => [16],
    'retention' => 'Si', 'payment_id' => 999, 'use_id' => 1]);
$reject(fn () => $repo->updatePending(506, $input, 44), 'UUID');
$reject(fn () => $repo->updatePending(507, ['concept_id' => [3]] + $input, 44), 'empresa');
$reject(fn () => $repo->updatePending(507, ['line_count' => 2] + $input, 44), 'incompletas');
$reject(fn () => $repo->updatePending(507, ['receiver_id' => 82] + $input, 44), 'cliente');
$pdo->exec("UPDATE facturas SET uuid='TIMBRADA' WHERE id=507");
$reject(fn () => $repo->updatePending(507, $input, 44), 'UUID');
$pdo->exec("UPDATE facturas SET uuid=NULL WHERE id=507");
$pdo->exec('ALTER TABLE detalle_factura ADD CONSTRAINT simular_error CHECK (precio_neto_iva <> 290)');
$reject(fn () => $repo->updatePending(507, $input, 44), 'simular_error');
$check($repo->pendingForEdit(507) === $draft, 'La reversión debe restaurar el encabezado y las partidas.');
$pdo->exec('ALTER TABLE detalle_factura DROP CONSTRAINT simular_error');
$check($repo->updatePending(507, $input, 44) === 507, 'Mismo ID.');
$row = $pdo->query('SELECT * FROM facturas WHERE id=507')->fetch();
$check($row['serie'] === 'AC' && $row['folio'] == 10234 && $row['token'] === 'original' && $row['id_pago'] == 721
    && $row['id_captura'] == 54 && $row['uso_cfdi'] == 1 && $row['uuid'] === null && $row['xml_total'] == 280
    && $row['xml_subtotal'] == 250 && $row['total_iva'] == 280 && $row['status'] === 'Pendiente'
    && $pdo->query('SELECT id_factura FROM pagos WHERE id=721')->fetchColumn() == 507
    && $pdo->query('SELECT COUNT(*) FROM facturas')->fetchColumn() == 3, 'Importes, identidad o vínculos incorrectos.');
$saved = $repo->pendingForEdit(507);
$check(count($saved['lines']) === 1 && $saved['lines'][0]['description'] === 'Detalle corregido', 'Partidas actualizadas.');
$reject(fn () => $repo->updatePending(507, $input, 44), 'cambió');
echo "invoice_edit: ok\n";
