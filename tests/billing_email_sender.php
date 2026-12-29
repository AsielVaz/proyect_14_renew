<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

// Intercepta en este proceso tanto la consulta del XML como el envío a Mandrill.
function curl_init(string $url): object { return (object) ['url' => $url]; }
function curl_setopt_array(object $handle, array $options): void { $handle->options = $options; }
function curl_getinfo(object $handle, int $option): int { return 200; }
function curl_error(object $handle): string { return ''; }
function curl_exec(object $handle): string
{
    if (!isset($handle->options[CURLOPT_POSTFIELDS])) return '';
    $payload = json_decode($handle->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
    $GLOBALS['sentMessages'][] = $payload['message'];
    return '[{"status":"sent","_id":"prueba"}]';
}

putenv('MANDRILL_API_KEY=prueba-local');
require dirname(__DIR__) . '/src/bootstrap.php';

$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$fallback = 'no-reply@sistema14.org';
foreach ([null, '', '  ', 'sin-correo', 'a@example.test, b@example.test', "a@example.test\r\nBcc: otro@example.test"] as $invalid) {
    $check(BillingEmailSender::address($invalid) === $fallback, 'Debe usarse el correo de respaldo.');
}
$check(BillingEmailSender::name("  \r\n") === 'Facturación', 'Respaldo de nombre sin marca.');
foreach (['skipped', 'rejected', 'invalid'] as $status) {
    try {
        BillingEmailSender::resendMessage(['status' => $status, 'message' => 'Envío no realizado']);
        throw new RuntimeException('No debe confirmarse un reenvío fallido.');
    } catch (RuntimeException $e) {
        $check($e->getMessage() === 'Envío no realizado', 'Debe conservarse el motivo del fallo.');
    }
}

$pdo = db();
foreach (['empresas', 'clientes', 'claves_cortas', 'facturas', 'facturas_complementos', 'facturas_correo',
    'complementos_folio', 'facturar_rel_complementos', 'detalle_factura'] as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE prueba_$table LIKE $table");
    $pdo->exec("ALTER TABLE prueba_$table RENAME TO $table");
}
$pdo->exec("INSERT INTO empresas (id, razon, rfc, correo_conta, calle, numero, colonia, cp, estado, logo) VALUES
    (11, 'Comercial Álamo & Asociados', 'AAA010101AAA', '  conta+ventas@alamo.example  ', '', '', '', '00000', '', ''),
    (12, 'Grupo Horizonte', 'BBB010101BBB', 'sin-correo', '', '', '', '00000', '', '')");
$pdo->exec("INSERT INTO clientes (id, nombre, correo, correo2, correo2_2_f)
    VALUES (13, 'Cliente de prueba', 'cliente@example.test', 'cliente@example.test', 'copia@example.test')");
$pdo->exec("INSERT INTO claves_cortas (id, id_cliente, clave_corta, razon_social, rfc, domicilio, facturacion_automatica)
    VALUES (31, 13, 'REC', 'Servicios del Centro', 'CCC010101CCC', 'Centro', 'Si')");
$uuid = '9560DCA5-C650-42D3-BEF4-80D91A6DBE92';
$xml = '<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" UUID="' . $uuid . '"/>';
foreach ([11, 12] as $companyId) {
    $pdo->prepare("INSERT INTO facturas (id, nombre, razon, fecha, serie, folio, total_iva, id_clave_corta, uuid, xml_firmado)
        VALUES (?, 13, ?, NOW(), 'F', 301, 1250.50, 31, ?, ?)")->execute([$companyId, $companyId, $uuid, $xml]);
    $pdo->prepare("INSERT INTO facturas_complementos (id, nombre, razon, fecha_pago, serie, folio, total_factura, id_clave_corta, uuid, xml_firmado)
        VALUES (?, 13, ?, NOW(), 'P', 401, 1250.50, 31, ?, ?)")->execute([$companyId, $companyId, $uuid, $xml]);
}

$sentMessages = [];
$invoices = new InvoiceEmailService($pdo, pdf_document_service());
$complements = new ComplementEmailService($pdo, pdf_document_service());
foreach ([11 => 'conta+ventas@alamo.example', 12 => $fallback] as $id => $sender) {
    $company = $id === 11 ? 'Comercial Álamo & Asociados' : 'Grupo Horizonte';
    foreach ([$id => $invoices->sendToInvoiceContact($id, 1, true, true),
        -$id => $complements->sendToComplementContact($id, 1, true, true)] as $documentId => $result) {
        $message = array_shift($sentMessages);
        $check($message['from_email'] === $sender && $result['from'] === $sender, 'El remitente debe ser el de la emisora o el respaldo.');
        $check($message['from_name'] === $company && $result['fromName'] === $company, 'El nombre debe ser la razón social.');
        $check(str_contains($message['html'], htmlspecialchars($company)) && str_contains($message['text'], $company)
            && str_contains($message['subject'], $company), 'Falta la razón social en el mensaje.');
        $check(!preg_match('/sistema\s*14/i', $message['html'] . $message['text'] . $message['subject']), 'Marca en el correo.');
        $check(array_column($message['to'], 'type') === ['to', 'bcc'], 'Se deben conservar el destinatario y la copia oculta.');
        $check(count($message['attachments']) === 2 && base64_decode($message['attachments'][1]['content']) === $xml, 'XML incorrecto.');
        $pdf = base64_decode($message['attachments'][0]['content']);
        $check(str_starts_with($pdf, '%PDF-') && !preg_match('/sistema\s*14/i', $pdf), 'Metadatos del PDF incorrectos.');
        $origin = $pdo->query("SELECT correo_origen FROM facturas_correo WHERE id_factura = $documentId")->fetchColumn();
        $check($origin === $sender, 'El historial debe coincidir con el remitente enviado.');
    }
}

// La misma empresa cambia de datos después del envío original. El reenvío
// al cliente y el envío a otro destinatario deben leer los valores vigentes.
$pdo->exec("UPDATE empresas SET razon = 'Nueva Emisora', correo_conta = 'nuevo@empresa.example',
    correo_ventas = 'ofertas@redtrade.mx' WHERE id = 11");
foreach ([$invoices->sendToInvoiceContact(11, 1, true, true), $complements->sendToComplementContact(11, 1, true, true),
    $invoices->send(11, 'alterno@example.test', 1), $complements->send(11, 'alterno@example.test', 1)] as $result) {
    $message = array_shift($sentMessages);
    $check($message['from_name'] === 'Nueva Emisora' && $message['from_email'] === 'nuevo@empresa.example',
        'El reenvío debe usar la empresa actual del documento.');
    $check(str_contains($message['html'], 'brand-redtrade'), 'El reenvío debe usar la plantilla de la emisora.');
    $check(str_contains(BillingEmailSender::resendMessage($result), 'Nueva Emisora <nuevo@empresa.example>'),
        'La confirmación debe mostrar el remitente realmente utilizado.');
}
$pdo->exec('UPDATE empresas SET correo_conta = NULL WHERE id = 11');
$invoices->send(11, 'otro@example.test', 1);
$complements->send(11, 'otro@example.test', 1);
$check(array_column($sentMessages, 'from_email') === [$fallback, $fallback], 'El reenvío debe consultar el correo vigente.');
echo "billing_email_sender: ok\n";
