<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\CaptureAnalysisService;

$parser = new ReflectionClass(CaptureAnalysisService::class);
$service = $parser->newInstanceWithoutConstructor();
$detect = $parser->getMethod('detectColumns');
$parse = $parser->getMethod('movementFromRow');

$headings = ['CUENTA', 'FECHA DE OPERACIÓN', 'FECHA', 'REFERENCIA', 'DESCRIPCIÓN',
    'COD. TRANSAC', 'SUCURSAL', 'DEPÓSITOS', 'RETIROS', 'SALDO', 'MONEDA',
    'MOVIMIENTO', 'DESCRIPCIÓN DETALLADA', 'CHEQUE'];
$detailedDescription = '=REFERENCIA CTA/CLABE: 659000000000000001, BEM SPEI, BCO:659 BENEF:RECEPTOR, FC4FAP, CVE RASTREO: 8846APR1202611300000000000';
$rows = [
    ["'0000000001", '30/11/2026', '30/11/2026', '1', 'COMPRA ORDEN DE PAGO SPEI',
        '511', '8846', '-', '$47,753.97', '$15,023.89', 'MXP', '10618', $detailedDescription, '-'],
    ["'0000000001", '30/11/2026', '30/11/2026', '-', 'I.V.A. ORDEN DE PAGO SPEI',
        '517', '8846', '-', '$0.80', '$15,018.09', 'MXP', '10620', 'REFERENCIA: 0000001', '-'],
];

[$header, $columns] = $detect->invoke($service, [$headings, ...$rows]);
$payment = $parse->invoke($service, $rows[0], $columns);
$fee = $parse->invoke($service, $rows[1], $columns);
if ($header !== 0 || $payment['description'] !== 'COMPRA ORDEN DE PAGO SPEI'
    || $payment['detail'] !== $detailedDescription || $payment['reference'] !== '1'
    || $payment['type'] !== 'Retiro' || $payment['amount'] !== 47753.97
    || $fee['detail'] !== 'REFERENCIA: 0000001') {
    throw new RuntimeException('Banorte debe conservar cada descripción, el importe y el detalle de su propia fila.');
}

[$header, $columns] = $detect->invoke($service, [
    ['Fecha', 'Descripción detallada', 'Descripción', 'Detalle', 'Depósitos'],
    ['30/11/2026', 'Referencia FC4FAP', 'SPEI RECIBIDO', 'Operación bancaria', '$50.00'],
]);
$deposit = $parse->invoke($service, ['30/11/2026', 'Referencia FC4FAP', 'SPEI RECIBIDO', 'Operación bancaria', '$50.00'], $columns);
if ($header !== 0 || $deposit['description'] !== 'SPEI RECIBIDO'
    || $deposit['detail'] !== 'Operación bancaria · Referencia FC4FAP' || $deposit['type'] !== 'Deposito') {
    throw new RuntimeException('La descripción detallada debe conservarse junto al detalle aunque cambie el orden de las columnas.');
}

echo "banorte_capture_detail: ok\n";
