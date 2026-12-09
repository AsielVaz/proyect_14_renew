<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\CaptureAnalysisService;

$parser = new ReflectionClass(CaptureAnalysisService::class);
$service = $parser->newInstanceWithoutConstructor();
$parse = $parser->getMethod('parseMovements');

$table = <<<'HTML'
<table><thead><tr><th>#</th><th>FECHA MOVIMIENTO</th><th>DESCRIPCIÓN</th><th>CARGOS</th><th>ABONOS</th><th>SALDO</th></tr></thead>
<tbody>
<tr><td>1</td><td>07-Dic-2026</td><td>Documento pagado en efectivo<br>Recibo # 123456</td><td>$ 14,500.00</td><td>&nbsp;</td><td>$7,247.15</td></tr>
<tr><td>2</td><td>01-Dic-2026</td><td>IVA Comisión<br>Número de Referencia: 5204-602<br>Número de Autorización: 123789</td><td>$ 80.00</td><td></td><td>$21,747.15</td></tr>
<tr><td>3</td><td>01-Dic-2026</td><td>Comisión de servicio<br>Recibo # 123780</td><td>$ 500.00</td><td></td><td>$21,827.15</td></tr>
</tbody></table>
HTML;
$layout = '<table><tr><td>Periodo de consulta</td></tr></table>';
$nested = '<table><tr><td>' . $table . '</td></tr></table>';
foreach ([$table, $nested, $layout . $nested . $layout] as $html) {
    $rows = $parse->invoke($service, $html, true);
    if (count($rows) !== 3 || array_column($rows, 'withdrawal') !== [14500.0, 80.0, 500.0]
        || array_column($rows, 'date') !== ['2026-12-07', '2026-12-01', '2026-12-01']
        || array_column($rows, 'balance') !== [7247.15, 21747.15, 21827.15]
        || $rows[0]['interbank_reference'] !== '123456' || $rows[1]['reference'] !== '5204-602'
        || !str_contains($rows[1]['description'], 'Comisión Número de Referencia:')) {
        throw new RuntimeException('Bajío debe leer sus tres retiros una sola vez y conservar las fechas, saldos y referencias.');
    }
}

$tabulated = "<pre>#\tFecha de movimiento\tDescripción\tCargos\tAbonos\tSaldo\n"
    . "1\t1-ENE-2026\tDepósito SPEI Hora: 09:27:12\t-\t$ 1,000.50\t$ 1,000.50\n"
    . "2\t31-Abr-2026\tFecha inválida\t$ 1.00\t-\t$999.50</pre>";
$rows = $parse->invoke($service, $tabulated, true);
if (count($rows) !== 1 || $rows[0]['type'] !== 'Deposito' || $rows[0]['deposit'] !== 1000.50
    || $rows[0]['date'] !== '2026-01-01' || $rows[0]['time'] !== '09:27:12') {
    throw new RuntimeException('El formato tabulado de Bajío debe leer los abonos y rechazar fechas inválidas.');
}

echo "bajio_capture: ok\n";
