<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\MovementRepository;
use App\Movements;

putenv('MOVEMENT_WITHOUT_DOCUMENT_USER_IDS=[1,32,82]');

$pdo = db();
$pdo->exec('CREATE TEMPORARY TABLE usuarios (
    id INT NOT NULL PRIMARY KEY,
    tipo VARCHAR(40) NOT NULL
)');
$pdo->exec('CREATE TEMPORARY TABLE pagos (
    id INT NOT NULL PRIMARY KEY,
    nombre VARCHAR(30) NULL,
    status VARCHAR(40) NULL,
    id_factura INT NULL,
    id_factura_res VARCHAR(30) NULL,
    fecha_asig_factura DATETIME NULL,
    usuario_asigna_fac INT NULL
)');
$pdo->exec('CREATE TEMPORARY TABLE s14_movimiento_auditoria (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    accion VARCHAR(40) NOT NULL,
    usuario_id INT NOT NULL,
    pago_id INT NULL,
    datos LONGTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TEMPORARY TABLE log_general (
    id INT AUTO_INCREMENT PRIMARY KEY, id_usuario INT, modulo VARCHAR(100), accion VARCHAR(512),
    fecha DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB');

$pdo->exec("INSERT INTO usuarios (id, tipo) VALUES (1, 'administrador'), (2, 'operador'), (3, 'administrador_b'),
    (4, 'administrador'), (32, 'administrador'), (82, 'administrador')");
$pdo->exec('ALTER TABLE pagos ADD tipo_movimiento VARCHAR(40) NULL');
$pdo->exec("INSERT INTO pagos (id, nombre, status, id_factura, id_factura_res, tipo_movimiento)
    VALUES (101, '74', 'asignado', 0, NULL, 'Deposito'),
           (102, '74', 'asignado', 0, NULL, 'Deposito'),
           (103, NULL, 'sin asignar', 0, NULL, 'Deposito'),
           (104, '74', 'asignado', 0, NULL, 'Deposito'),
           (105, '74', 'asignado', 0, NULL, 'Deposito'),
           (106, '74', 'asignado', 0, NULL, 'Deposito'),
           (107, '74', 'asignado', 0, NULL, 'Deposito')");

$repository = new MovementRepository($pdo);
$result = $repository->markWithoutDocument(101, 1);
if (($result['paymentId'] ?? 0) !== 101) {
    throw new RuntimeException('La acción no devolvió el movimiento marcado.');
}
$marked = $pdo->query('SELECT id_factura, usuario_asigna_fac FROM pagos WHERE id = 101')->fetch();
if ((int) ($marked['id_factura'] ?? 0) !== 2 || (int) ($marked['usuario_asigna_fac'] ?? 0) !== 1) {
    throw new RuntimeException('El movimiento no quedó marcado con id_factura = 2 y el administrador responsable.');
}
$audit = $pdo->query("SELECT accion FROM s14_movimiento_auditoria WHERE pago_id = 101")->fetchColumn();
if ($audit !== 'without_document') {
    throw new RuntimeException('La marca sin documento no quedó auditada.');
}

try {
    $repository->markWithoutDocument(102, 2);
    throw new RuntimeException('Un usuario no administrador pudo marcar un movimiento.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Solo un administrador')) {
        throw $exception;
    }
}
if ((int) $pdo->query('SELECT COALESCE(id_factura, 0) FROM pagos WHERE id = 102')->fetchColumn() !== 0) {
    throw new RuntimeException('Se modificó un movimiento después de rechazar a un usuario sin permiso.');
}

try {
    $repository->markWithoutDocument(103, 1);
    throw new RuntimeException('La acción se aplicó incorrectamente en Movimientos sin asignar.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'continúan asignados')) {
        throw $exception;
    }
}

try {
    $repository->markWithoutDocument(104, 3);
    throw new RuntimeException('Un administrador_b pudo marcar un movimiento sin documento.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Solo un administrador')) {
        throw $exception;
    }
}
if ((int) $pdo->query('SELECT COALESCE(id_factura, 0) FROM pagos WHERE id = 104')->fetchColumn() !== 0) {
    throw new RuntimeException('Se modificó un movimiento después de rechazar al administrador_b.');
}

try {
    $repository->markWithoutDocument(105, 4);
    throw new RuntimeException('Un administrador que no figura en el .env pudo marcar un movimiento.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Tu usuario no está autorizado')) {
        throw $exception;
    }
}
if ((int) $pdo->query('SELECT id_factura FROM pagos WHERE id = 105')->fetchColumn() !== 0
    || Movements::allowsNoDocumentOperator(4)) {
    throw new RuntimeException('El administrador fuera de la lista no debe tener acceso.');
}

$entries = $pdo->query('SELECT id_usuario, modulo, accion, fecha FROM log_general')->fetchAll();
if (count($entries) !== 1 || (int) $entries[0]['id_usuario'] !== 1 || $entries[0]['modulo'] !== 'Movimientos asignados'
    || !str_contains($entries[0]['accion'], '#101') || empty($entries[0]['fecha'])) {
    throw new RuntimeException('El log general solo debe registrar la marca exitosa con su operador y fecha.');
}

foreach ([106 => 32, 107 => 82] as $paymentId => $operatorId) {
    $repository->markWithoutDocument($paymentId, $operatorId);
}
if ($pdo->query('SELECT usuario_asigna_fac FROM pagos WHERE id IN (106,107) AND id_factura = 2 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) !== [32, 82]) {
    throw new RuntimeException('Los otros administradores configurados también deben poder marcar movimientos.');
}

foreach (['[]', '[1,', '{"id":1}', '["1"]'] as $value) {
    putenv('MOVEMENT_WITHOUT_DOCUMENT_USER_IDS=' . $value);
    if (Movements::allowsNoDocumentOperator(1)) {
        throw new RuntimeException('Una configuración vacía o inválida no debe otorgar permisos.');
    }
}

echo "Permisos, marcado y auditoría de movimientos sin documento verificados.\n";
