<?php
declare(strict_types=1);

namespace App;

use RuntimeException;
use ZipArchive;

if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/src/bootstrap.php';

// Simula el proveedor de XML sin hacer peticiones ni timbrar documentos.
function exampleUuid(int $id): string { return sprintf('9560DCA5-C650-42D3-BEF4-%012d', $id); }
function exampleXml(?int $id): string
{
    return '<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4">'
        . ($id === null ? '' : '<cfdi:Complemento><tfd:TimbreFiscalDigital xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" UUID="'
            . exampleUuid($id) . '"/></cfdi:Complemento>') . '</cfdi:Comprobante>';
}
function curl_init(string $url): object { return (object) ['url' => $url]; }
function curl_setopt_array(object $handle, array $options): void {}
function curl_multi_init(): object { return new \stdClass(); }
function curl_multi_add_handle(object $batch, object $handle): void {}
function curl_multi_exec(object $batch, &$running): int { $running = 0; return CURLM_OK; }
function curl_multi_remove_handle(object $batch, object $handle): void {}
function curl_getinfo(object $handle, int $option): int { return 200; }
function curl_exec(object $handle): string
{
    if (!str_ends_with($handle->url, '/prueba.png')) throw new RuntimeException('Solicitud no prevista.');
    $GLOBALS['logoRequests']++;
    return file_get_contents(APP_ROOT . '/assets/favicon-32.png');
}
function curl_multi_getcontent(object $handle): string
{
    return match (true) {
        str_ends_with($handle->url, 'sinfirma/XML-factura-727.xml') => exampleXml(null),
        str_ends_with($handle->url, 'gateWayFactura.php?factura=728') => exampleXml(728),
        str_ends_with($handle->url, 'gateWayFactura.php?factura=703') => exampleXml(701),
        default => '<html>Sin documento</html>',
    };
}

$pdo = db();
foreach (['empresas', 'clientes', 'claves_cortas', 'facturas', 'detalle_factura', 'metodos_pago', 'formas_pago',
    'pagos', 'relacion_factura_pago', 'facturar_rel_complementos', 'facturas_complementos', 'cliente_empresa',
    'conceptos', 'catalogo_monedas', 'catalogo_usos_cfdi'] as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE prueba_$table LIKE $table");
    $pdo->exec("ALTER TABLE prueba_$table RENAME TO $table");
}
$pdo->exec('CREATE TEMPORARY TABLE usuarios (id INT PRIMARY KEY, nombre VARCHAR(50), tipo VARCHAR(20), cliente INT, empresa_asignada INT)');
$pdo->exec("INSERT INTO usuarios VALUES (44, 'Ana López', 'administrador', NULL, NULL), (45, 'Juan Reyes', 'cliente', 13, 11)");
$pdo->exec("INSERT INTO empresas (id, razon, rfc, calle, numero, colonia, cp, estado, logo) VALUES
    (11, 'Comercial Álamo', 'AAA010101AAA', '', '', '', '00000', '', ''),
    (12, 'Grupo Horizonte', 'BBB010101BBB', '', '', '', '00000', '', ''),
    (132, 'Excluida', 'CCC010101CCC', '', '', '', '00000', '', '')");
$pdo->exec("INSERT INTO clientes (id, nombre) VALUES (13, 'Servicios del Centro'), (14, 'Distribuciones del Norte')");
$pdo->exec("INSERT INTO claves_cortas (id, id_cliente, clave_corta, razon_social, rfc, domicilio, facturacion_automatica)
    VALUES (31, 13, 'REC', 'Servicios del Centro', 'DDD010101DDD', 'Centro', 'Si'),
           (32, 14, 'DIS', 'Distribuciones del Norte', 'EEE010101EEE', 'Norte', 'No')");
$pdo->exec("INSERT INTO metodos_pago (id, clave, metodo_pago) VALUES (1, 'PUE', 'Pago en una sola exhibición'), (2, 'PPD', 'Pago en parcialidades o diferido')");
$pdo->exec("INSERT INTO formas_pago (id, clave, forma_pago) VALUES (1, 3, 'Transferencia electrónica')");
$insert = $pdo->prepare("INSERT INTO facturas (id, nombre, razon, fecha, serie, folio, total_iva, id_clave_corta,
    usuario_crea, metodo_pago, forma_pago, uuid, sello_sat, xml_firmado)
    VALUES (?, ?, ?, '2026-12-15 10:00:00', 'F', ?, ?, ?, ?, ?, 1, ?, ?, ?)");
for ($id = 701; $id <= 730; $id++) {
    $issuer = match ($id) { 729 => 12, 730 => 132, default => 11 };
    $pending = in_array($id, [727, 729], true);
    $insert->execute([$id, $id === 729 ? 14 : 13, $issuer, $id - 400, ($id - 700) * 1250.50, $id === 729 ? 32 : 31,
        $id === 701 ? 10051 : 44, 1 + $id % 2, $pending ? null : exampleUuid($id), $pending ? null : 'SELLO',
        $pending || in_array($id, [703, 728], true) ? null : exampleXml($id)]);
}

// Verificaciones
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$reject = static function (callable $operation, string $reason) use ($check): void {
    try {
        $operation();
    } catch (RuntimeException $error) {
        $check(str_contains($error->getMessage(), $reason), $error->getMessage());
        return;
    }
    throw new RuntimeException("Se esperaba un rechazo por {$reason}.");
};
$repo = new InvoiceRepository($pdo);
$portal = new InvoiceRepository($pdo, ClientPortalAccess::load($pdo, 45));
$ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));
$check($ids($repo->issuers()) === [11, 12] && $ids($portal->issuers()) === [11], 'Emisores por cartera.');
$check($ids($repo->page('', 1, companyId: 12)['rows']) === [729], 'Filtro de empresa.');
$check($ids($repo->page('', 2, companyId: 11)['rows']) === [703, 702, 701], 'Paginación por empresa.');
$check($repo->countPendingStamp('', '', '', companyId: 11) === 1, 'Contador por empresa.');
$check(count($repo->exportRows('', companyId: 11)) === 28, 'Exportación por empresa.');
$check($ids($portal->archiveRows([701], 45, null, 11)) === [701], 'Factura del cliente.');
$reject(fn () => $portal->archiveRows([701, 729], 45, null, null), 'disponible');
$reject(fn () => $repo->archiveRows([729], 45, null, null), 'disponible');
$reject(fn () => $repo->archiveRows([729], 44, null, 11), 'disponible');
$reject(fn () => $repo->archiveRows([701, 702], 44, 10051, null), 'disponible');
$reject(fn () => $repo->archiveRows([730], 44, null, null), 'disponible');
$archive = new InvoiceArchiveService($repo, pdf_document_service());
$path = tempnam(sys_get_temp_dir(), 'test-facturas-');
try {
    $reject(fn () => $archive->write($path, [], 44), 'Selecciona');
    $reject(fn () => $archive->write($path, range(1, 101), 44), 'Selecciona');
    $reject(fn () => $archive->write($path, ['2x'], 44), 'válida');
    $reject(fn () => $archive->write($path, [701, 703], 44), '#703');
    $reject(fn () => $archive->write($path, [729], 44), '#729');
    $archive->write($path, [701, 702, 704, 705, 726, 727, 728, '728'], 44, companyId: 11);
    $zip = new ZipArchive();
    $check($zip->open($path, ZipArchive::CHECKCONS) === true && $zip->numFiles === 14, 'ZIP completo sin duplicados.');
    foreach ([701, 702, 704, 705, 726, 727, 728] as $id) {
        $name = "Factura-{$id}-F" . ($id - 400) . ($id === 727 ? '-PREVIO' : '');
        $check($zip->getFromName("{$name}.xml") === exampleXml($id === 727 ? null : $id), "XML de {$name}");
        $check(str_starts_with($zip->getFromName("{$name}.pdf"), '%PDF-'), "PDF de {$name}");
    }
    $zip->close();

    $logoRequests = 0;
    $pdo->exec("UPDATE empresas SET logo = 'prueba.png' WHERE id = 11");
    $batch = range(731, 830);
    foreach ($batch as $id) {
        $insert->execute([$id, 13, 11, $id, 1250, 31, 44, 1, exampleUuid($id), 'SELLO', exampleXml($id)]);
    }
    $archive->write($path, $batch, 44);
    $check($zip->open($path, ZipArchive::CHECKCONS) === true && $zip->numFiles === 200, 'Lote de 100 facturas.');
    $check($logoRequests === 1, 'El logo se debe obtener solo una vez por emisor.');
    $zip->close();
} finally {
    if (is_file($path)) unlink($path);
}
echo "invoice_archive: ok\n";
