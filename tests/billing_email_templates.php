<?php

declare(strict_types=1);

use App\BillingEmailTemplate;
use App\CompanyEmailTemplates;

require dirname(__DIR__) . '/src/bootstrap.php';

$check = static function (bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
};
$document = [
    'receptor' => 'Cliente & Asociados <prueba>',
    'total_iva' => 1490.86,
    'total_factura' => 300,
    'fecha_pago' => '2026-12-18 09:35:00',
    'uuid' => '9560DCA5-C650-42D3-BEF4-80D91A6DBE92',
];
$manual = manual_email_service();
foreach ($manual->companies() as $key => $company) {
    $check($company['available'], "No se encontró la plantilla de $key.");
    $check(CompanyEmailTemplates::forIssuer(['empresa' => $company['name']]) === $key, "Nombre de $key.");
    $domain = strrchr($company['email'], '@');
    $issuer = ['empresa' => 'Empresa de prueba', 'correo_conta' => 'contabilidad' . strtoupper($domain)];
    $check(CompanyEmailTemplates::forIssuer($issuer) === $key, "Dominio de $key.");
    $budget = $manual->generate(['company' => $key, 'message' => 'Presupuesto de prueba']);
    $check(str_contains($budget['html'], 'Presupuesto de prueba'), "Falta el contenido comercial de $key.");
    $header = $company['template']('', soloEncabezado: true);
    $invoice = BillingEmailTemplate::invoice($issuer + $document, 'F104');
    $payment = BillingEmailTemplate::complement($issuer + $document, 'P951');
    foreach ([$invoice, $payment] as $mail) {
        $check(trim($header) !== '' && str_contains($mail['html'], $header), "Falta el encabezado de $key.");
        $check(!preg_match('/sistema\s*14|presupuest|cotiza|cancelar suscripci/i', $mail['html'] . $mail['text']),
            "Contenido ajeno a facturación en $key.");
        $check(str_contains($mail['html'], 'Cliente &amp; Asociados &lt;prueba&gt;')
            && str_contains($mail['text'], $document['receptor']), "Receptor incorrecto en $key.");
        foreach (['html', 'text'] as $format) {
            $check(str_contains($mail[$format], $document['uuid']) && str_contains($mail[$format], 'XML'),
                "Falta información del comprobante en $key.");
        }
    }
    $check(str_contains($invoice['html'], '$1,490.86') && !str_contains($invoice['html'], 'Fecha de pago'), "Total de $key.");
    $check(str_contains($payment['html'], '$300.00') && str_contains($payment['text'], '18/12/2026'), "Pago de $key.");
}

$check(CompanyEmailTemplates::forIssuer(['empresa' => 'Asesoría Comercial Umbrella']) === 'umbrella', 'Razón social de Umbrella.');
$check(CompanyEmailTemplates::forIssuer(['empresa' => 'REDTRADE COMERCIO PROFESIONAL', 'correo_conta' => '']) === 'redtrade',
    'La marca sigue presente al usar el remitente de respaldo.');
$check(CompanyEmailTemplates::forIssuer(['correo_ventas' => 'ofertas@redtrade.mx']) === 'redtrade', 'Correo de ventas.');
$check(CompanyEmailTemplates::forIssuer(['correo_conta' => 'ventas@otro-redtrade.mx']) === null, 'El dominio debe coincidir por completo.');
$preview = BillingEmailTemplate::invoice(['uuid' => null, 'empresa' => 'Otra empresa'] + $document, 'F<7>');
$check(str_contains($preview['html'], 'Vista previa sin timbrar') && str_contains($preview['html'], 'F&lt;7&gt;')
    && !str_contains($preview['html'], 'class="brand ') && !str_contains($preview['text'], 'XML'), 'Vista previa neutra sin XML.');
$undated = BillingEmailTemplate::complement(['fecha_pago' => '0000-00-00', 'empresa' => 'Otra empresa'] + $document, 'P2');
$check(!str_contains($undated['html'], 'Fecha de pago'), 'No se debe inventar una fecha de pago.');
echo count($manual->companies()) . " plantillas de presupuestos, facturas y complementos comprobadas.\n";
