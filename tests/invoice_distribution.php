<?php
declare(strict_types=1);

use App\ClientPortalAccess;
use App\FiscalDocumentService;
use App\InvoiceDistributionService as Distribution;

require dirname(__DIR__) . '/src/bootstrap.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$reject = static function (callable $operation, string $expected): void {
    try {
        $operation();
    } catch (RuntimeException $exception) {
        if (str_contains($exception->getMessage(), $expected)) return;
        throw $exception;
    }
    throw new RuntimeException("Faltó rechazar la operación: {$expected}");
};

foreach (['GET', 'POST'] as $method) {
    $check(!ClientPortalAccess::allowsRoute(['invoice' => 'desahogo'], $method), 'Ruta interna expuesta al portal');
}
$check(Distribution::amountInCents('1,250,003.07') === 125000307, 'Monto con separadores');
$check(Distribution::amountInCents('40000.1') === 4000010, 'Décimas de peso');
foreach (['-40000', '4e4', '40,00', '40000.001', ''] as $bad) {
    $reject(fn () => Distribution::amountInCents($bad), 'monto');
}
$reject(fn () => Distribution::distribute(3999999), 'mínimo');
$reject(fn () => Distribution::distribute(400000000001), '10,000');
foreach ([4000000, 4000001, 7999999, 8000000, 40000000, 40000001, 120000001, 400000000000] as $total) {
    $amounts = Distribution::distribute($total);
    $check(array_sum($amounts) === $total && min($amounts) >= 4000000 && max($amounts) <= 40000000, 'Límites o suma');
}
for ($i = 0; $i < 300; $i++) {
    $total = random_int(4000000, 900000000);
    $amounts = Distribution::distribute($total);
    $check(array_sum($amounts) === $total && min($amounts) >= 4000000 && max($amounts) <= 40000000, 'Distribución aleatoria');
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE clientes (id INTEGER PRIMARY KEY);
    INSERT INTO clientes VALUES (13), (14);
    CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon TEXT, rfc TEXT);
    INSERT INTO empresas VALUES (7, 'Alameda', 'AAA010101AAA'), (132, 'Restringida', 'RRR010101RRR');
    CREATE TABLE claves_cortas (id INTEGER PRIMARY KEY, id_cliente INTEGER, razon_social TEXT, rfc TEXT);
    INSERT INTO claves_cortas VALUES (7, 13, 'Mirador', 'BBB010101BBB'), (8, 13, 'Alameda', ' aaa010101aaa '), (9, 14, 'Otra', 'CCC010101CCC');
    CREATE TABLE conceptos (id INTEGER PRIMARY KEY, razon INTEGER, concepto TEXT);
    INSERT INTO conceptos VALUES (3752, 128, 'Analizadores y monitores de gas');
    CREATE TABLE facturas (id INTEGER PRIMARY KEY, nombre INTEGER, metodo_pago INTEGER, moneda INTEGER, forma_pago INTEGER,
        status_pago TEXT, razon INTEGER, total_iva REAL, token TEXT, tipo_comprobante TEXT, uso_cfdi INTEGER, id_clave_corta INTEGER,
        id_captura INTEGER, folio INTEGER, usuario_crea INTEGER, serie TEXT, retencion_transporte TEXT, xml_total REAL,
        xml_subtotal REAL, factura_manual INTEGER, id_pago INTEGER, cuadrado INTEGER, uuid TEXT);
    CREATE TABLE detalle_factura (id_factura INTEGER, id_producto INTEGER, cantidad INTEGER, precio_unitario REAL,
        precio_con_iva REAL, precio_neto REAL, precio_neto_iva REAL, concepto TEXT, iva INTEGER)");
$service = new Distribution($pdo, 75);
$batches = [];
$check(count($service->companies()) === 1 && count((new Distribution($pdo, 1))->companies()) === 2, 'Permisos de la emisora');
$reject(fn () => $service->preview(132, 7, '50000', $batches), 'autorizada');
$reject(fn () => $service->preview(7, 8, '50000', $batches), 'distintas');
$reject(fn () => $service->preview(7, 9, '50000', $batches), 'interna');
$batch = $service->preview(7, 7, '850,000.55', $batches);
$token = $batch['token'];
$check(!$pdo->query('SELECT COUNT(*) FROM facturas')->fetchColumn(), 'La vista previa no debe guardar');
$reject(fn () => (new Distribution($pdo, 52))->saveItem($token, 0, $batches), 'no está disponible');
$reject(fn () => $service->saveItem($token, -1, $batches), 'no está disponible');
$reject(fn () => $service->saveItem('inexistente', 0, $batches), 'no está disponible');
$pdo->exec("CREATE TRIGGER fail_detail BEFORE INSERT ON detalle_factura BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");
$reject(fn () => $service->saveItem($token, 0, $batches), 'fallo simulado');
$check(!$pdo->query('SELECT COUNT(*) FROM facturas')->fetchColumn(), 'Falló la reversión de la cabecera');
$pdo->exec('DROP TRIGGER fail_detail');
foreach ($batch['amounts'] as $index => $amount) {
    $id = $service->saveItem($token, $index, $batches);
    $check($id === $service->saveItem($token, $index, $batches), 'Reintento duplicado');
    $row = $pdo->query("SELECT f.*, f.nombre AS client_id, d.* FROM facturas f JOIN detalle_factura d
        ON d.id_factura = f.id WHERE f.id = {$id}")->fetch();
    $check(Distribution::pending($row) && $row['usuario_crea'] === 10051 && $row['nombre'] === 13, 'Identificadores de procesamiento');
    $check($row['id_producto'] === 3752 && $row['cantidad'] === 1 && $row['iva'] === 16, 'Concepto provisional');
    $check($row['status_pago'] === 'Pagado' && $row['id_pago'] === 0 && $row['factura_manual'] === 1, 'Condiciones de guardado');
    $check((int) round($row['total_iva'] * 100) === $amount && $row['precio_neto'] === round($amount / 116, 2), 'Importe y desglose de IVA');
    $row['cuadrado'] = 1;
    $check(!Distribution::pending($row), 'La factura procesada debe salir de desahogo pendiente');
}
$check((int) $pdo->query('SELECT COUNT(*) FROM facturas')->fetchColumn() === count($batch['amounts']), 'Registros duplicados');

// Comprobar solo la validación local, sin llamar al servicio de timbrado.
$fiscal = new FiscalDocumentService($pdo);
$validate = new ReflectionMethod($fiscal, 'assertInvoice');
$reject(fn () => $validate->invoke($fiscal, $id, false), 'desahogo sigue pendiente');
$pdo->exec("UPDATE facturas SET cuadrado = 0 WHERE id = {$id}");
$reject(fn () => $validate->invoke($fiscal, $id, false), 'desahogo sigue pendiente');
$pdo->exec("UPDATE facturas SET cuadrado = 1 WHERE id = {$id}");
$validate->invoke($fiscal, $id, false);
echo "invoice_distribution: ok\n";
