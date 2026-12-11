<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\MovementRepository;
use App\Movements;

$pdo = db();
$repository = new MovementRepository($pdo);

$pdo->exec('CREATE TEMPORARY TABLE pagos (
    id INT NOT NULL PRIMARY KEY, nombre VARCHAR(30), status VARCHAR(40),
    id_factura INT, id_factura_res VARCHAR(30), empresa INT, banco VARCHAR(40),
    monto DOUBLE, saldo_acreditable DECIMAL(18,2), tipo_movimiento VARCHAR(40),
    detalle TEXT, descripcion TEXT, descripcion_detallada TEXT,
    fecha_banco DATE, fecha_operacion DATE, fecha_captura DATE, fecha_asignacion DATETIME,
    usuario_asigna_fac INT, id_captura INT, nombre_corto VARCHAR(80), id_captura_edo_cta INT
)');
$pdo->exec('CREATE TEMPORARY TABLE captura (id INT PRIMARY KEY, razon INT, nombre_corto INT)');
$pdo->exec('CREATE TEMPORARY TABLE captura_edo_cta (id INT PRIMARY KEY, referencia VARCHAR(32))');
$pdo->exec('CREATE TEMPORARY TABLE bancos (id INT PRIMARY KEY, nombre_corto VARCHAR(80))');
$pdo->exec('CREATE TEMPORARY TABLE empresas (id INT PRIMARY KEY, razon VARCHAR(180))');
$pdo->exec('CREATE TEMPORARY TABLE clientes (id INT PRIMARY KEY, nombre VARCHAR(180))');
$pdo->exec('CREATE TEMPORARY TABLE usuarios (id INT PRIMARY KEY, nombre VARCHAR(180))');
$pdo->exec('CREATE TEMPORARY TABLE claves_cortas (id_cliente INT, documentos_vivos INT)');

$pdo->exec("INSERT INTO empresas VALUES (4, 'Empresa de prueba')");
$pdo->exec("INSERT INTO clientes VALUES (74, 'Cartera de prueba')");
$pdo->exec("INSERT INTO usuarios VALUES (1, 'Administrador')");
$pdo->exec("INSERT INTO pagos
    (id, nombre, status, id_factura, empresa, banco, monto, saldo_acreditable,
     tipo_movimiento, fecha_banco, fecha_asignacion, usuario_asigna_fac)
    VALUES
    (501, '74', 'asignado', 0, 4, 'BBVA', 100, 100, 'Deposito', '2026-11-30', '2026-11-10 09:30:00', 1),
    (502, '74', 'asignado', 0, 4, 'BBVA', 200, 200, 'Deposito', '2026-11-14', '2026-11-20 18:45:00', 1)");

$result = $repository->page(
    'asignados',
    Movements::get('asignados'),
    '',
    1,
    25,
    null,
    [],
    '',
    '2026-11-15',
    '2026-11-30',
    'assigned'
);

if ((int) ($result['total'] ?? 0) !== 1 || (int) ($result['rows'][0]['id'] ?? 0) !== 502) {
    throw new RuntimeException('El rango no filtró Movimientos asignados por fecha de asignación.');
}

$bankResult = $repository->page(
    'asignados',
    Movements::get('asignados'),
    '',
    1,
    dateFrom: '2026-11-15',
    dateTo: '2026-11-30',
    dateType: 'bank',
);
if ((int) $bankResult['total'] !== 1 || (int) $bankResult['rows'][0]['id'] !== 501) {
    throw new RuntimeException('El rango debe filtrar por fecha de banco e incluir el último día.');
}

$pdo->exec("INSERT INTO captura_edo_cta VALUES (5, '0000321')");
$pdo->exec("UPDATE pagos SET id_captura_edo_cta = 5, detalle = 'Detalle de prueba',
    descripcion = 'Descripción de prueba', descripcion_detallada = 'Referencia detallada de prueba' WHERE id = 501");
$export = iterator_to_array($repository->assignedExportRows('"Cartera de prueba"', dateFrom: '2026-11-15', dateType: 'bank'));
if (count($export) !== 1 || (int) $export[0]['id'] !== 501 || $export[0]['referencia'] !== '0000321'
    || $export[0]['__detalle'] !== 'Detalle de prueba' || $export[0]['__descripcion'] !== 'Descripción de prueba'
    || $export[0]['__descripcion_detallada'] !== 'Referencia detallada de prueba' || $export[0]['monto'] !== 100.0) {
    throw new RuntimeException('El Excel debe respetar los filtros y conservar las descripciones y la referencia bancaria.');
}
$pdo->exec("INSERT INTO clientes VALUES (75, 'Otra cartera')");
$pdo->exec("INSERT INTO pagos (id, nombre, status, id_factura, empresa, banco, monto, tipo_movimiento)
    VALUES (503, '75', 'asignado', 8, 4, 'BBVA', 200, 'Deposito')");
$withDocument = iterator_to_array($repository->assignedExportRows('', documentFilters: ['document']));
if (array_map('intval', array_column($withDocument, 'id')) !== [503]
    || iterator_to_array($repository->assignedExportRows('', excludedCompanyIds: [4])) !== []) {
    throw new RuntimeException('La exportación debe respetar los filtros de documento y empresa.');
}
$portal = new App\ClientPortalAccess($pdo, 1, 74);
$portalRows = iterator_to_array((new MovementRepository($pdo, $portal))->assignedExportRows('', clientId: 75));
if (count($portalRows) !== 2 || array_unique(array_map('intval', array_column($portalRows, 'client_id'))) !== [74]) {
    throw new RuntimeException('La exportación del cliente debe respetar el alcance de su cartera.');
}

$pdo->exec("INSERT INTO pagos (id, nombre, status, id_factura, empresa, banco, monto, tipo_movimiento)
    VALUES (504, '74', 'asignado', 0, 4, 'BBVA', 146585.520002, 'Deposito'),
           (505, '74', 'asignado', 0, 4, 'BBVA', 146585.53, 'Deposito')");
foreach (['146,585.52', '146585.52', '$146,585.52', '146.585,52'] as $search) {
    $result = $repository->page('asignados', Movements::get('asignados'), $search, 1);
    if ($result['total'] !== 1 || array_map('intval', array_column($result['rows'], 'id')) !== [504]) {
        throw new RuntimeException("La búsqueda {$search} debe coincidir con el importe visible a dos decimales.");
    }
}
$export = iterator_to_array($repository->assignedExportRows('146,585.52'));
if (array_map('intval', array_column($export, 'id')) !== [504]) {
    throw new RuntimeException('El Excel debe devolver el mismo movimiento que el listado.');
}

$pdo->exec("INSERT INTO pagos (id, nombre, status, id_factura, empresa, banco, monto, tipo_movimiento)
    VALUES (565315, '75', 'asignado', 2, 4, 'Banorte', 42376.80, 'Deposito'),
           (565316, '13', 'asignado', 2, 4, 'Banorte', 42376.81, 'Deposito')");
foreach (['' => 1, 'document' => 1, 'none' => 0] as $filter => $expected) {
    $result = $repository->page('asignados', Movements::get('asignados'), '42376.80', 1,
        documentFilters: $filter === '' ? [] : [$filter]);
    if ($result['total'] !== $expected || ($expected === 1 && (int) $result['rows'][0]['id'] !== 565315)) {
        throw new RuntimeException('La bandera 2 debe aparecer en el listado general y Con documento, y quedar fuera de Sin documento.');
    }
}
$internal = $repository->page('asignados', Movements::get('asignados'), '42376.81', 1, documentFilters: ['internal']);
if ($internal['total'] !== 1 || !empty($internal['rows'][0]['matched_invoice_id'])) {
    throw new RuntimeException('Un depósito interno con bandera 2 debe aparecer sin una factura vinculada.');
}
$export = iterator_to_array($repository->assignedExportRows('42376.80'));
if (count($export) !== 1 || (int) $export[0]['id'] !== 565315 || $export[0]['id_factura'] !== '') {
    throw new RuntimeException('El Excel debe incluir el movimiento sin confundir la bandera con un ID de factura.');
}

echo "Rangos de fecha, búsqueda por monto y bandera documental verificados.\n";
