<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\InvoiceRepository;

$pdo = db();
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

try {
    $pdo->exec('CREATE TEMPORARY TABLE clientes (id INT PRIMARY KEY, nombre VARCHAR(100), correo VARCHAR(100))');
    $pdo->exec('CREATE TEMPORARY TABLE empresas (id INT PRIMARY KEY, razon VARCHAR(150), correo_conta VARCHAR(100))');
    $pdo->exec('CREATE TEMPORARY TABLE claves_cortas (id INT PRIMARY KEY, rfc VARCHAR(50), razon_social VARCHAR(150))');
    $pdo->exec('CREATE TEMPORARY TABLE formas_pago (id INT PRIMARY KEY, forma_pago VARCHAR(100))');
    $pdo->exec('CREATE TEMPORARY TABLE metodos_pago (id INT PRIMARY KEY, metodo_pago VARCHAR(100))');
    $pdo->exec('CREATE TEMPORARY TABLE usuarios (id INT PRIMARY KEY, nombre VARCHAR(100))');
    $pdo->exec('CREATE TEMPORARY TABLE facturar_rel_complementos (id_factura INT, id_complemento INT, monto DECIMAL(18,2))');
    $pdo->exec('CREATE TEMPORARY TABLE facturas_complementos (id INT PRIMARY KEY, status VARCHAR(30))');
    $pdo->exec('CREATE TEMPORARY TABLE relacion_factura_pago (id_factura INT, id_pago INT)');
    $pdo->exec('CREATE TEMPORARY TABLE pagos (id INT PRIMARY KEY)');
    $pdo->exec('CREATE TEMPORARY TABLE facturas (
        id INT PRIMARY KEY, fecha DATETIME, serie VARCHAR(20), folio VARCHAR(50),
        total_iva DECIMAL(18,2), uuid VARCHAR(100), token VARCHAR(100), status VARCHAR(50),
        status_error TEXT, status_pago VARCHAR(50), id_pago INT, metodo_pago INT,
        forma_pago INT, nombre INT, razon INT, id_clave_corta INT, usuario_crea INT, sello_sat TEXT NULL, cuadrado INT
    )');

    $pdo->exec("INSERT INTO clientes VALUES (1, 'Cliente de prueba', 'cliente@example.test')");
    $pdo->exec("INSERT INTO empresas VALUES (1, 'Empresa de prueba', 'conta@example.test')");
    $pdo->exec("INSERT INTO claves_cortas VALUES (1, 'RFC010101AA1', 'Receptor de prueba')");
    $pdo->exec("INSERT INTO formas_pago VALUES (1, 'Transferencia')");
    $pdo->exec("INSERT INTO metodos_pago VALUES (1, 'PUE')");
    $pdo->exec("INSERT INTO usuarios VALUES (1, 'Operador')");
    $pdo->exec("INSERT INTO facturas VALUES
        (700001, '2026-11-20 10:00:00', 'A', 'F-100', 456321.34, 'UUID-PRUEBA', '', '', '', 'Pagado', 0, 1, 1, 1, 1, 1, 1, 'SELLO', NULL)");

    $repository = new InvoiceRepository($pdo);
    foreach (['456321.34', '456,321.34', '$456,321.34'] as $search) {
        $rows = $repository->page($search, 1)['rows'];
        $assert(count($rows) === 1 && (int) $rows[0]['id'] === 700001,
            "El monto {$search} debe encontrar la factura por total_iva.");
    }
    $assert(count($repository->page('Cliente de prueba', 1)['rows']) === 1,
        'La búsqueda textual existente debe conservarse.');

    $pdo->exec("INSERT INTO facturas VALUES
        (700002, '2026-11-01 00:00:00', 'A', 'F-101', 100.00, NULL, '', '', '', '', 0, 1, 1, 1, 1, 1, 1, NULL, NULL),
        (700003, '2026-12-02 10:00:00', 'A', 'F-102', 100.00, NULL, '', '', '', '', 0, 1, 1, 1, 1, 1, 1, '', NULL),
        (700008, '2026-10-31 23:59:59', 'A', 'F-107', 100.00, NULL, '', '', '', '', 0, 1, 1, 1, 1, 1, NULL, NULL, NULL)");
    $ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));
    $assert($ids($repository->page('', 1, pendingStampOnly: true)['rows']) === [700002],
        'Pendientes debe exigir sello SAT NULL desde el 1 de noviembre inclusive.');
    $assert($ids($repository->page('', 1, dateFrom: '2026-10-01', pendingStampOnly: true)['rows']) === [700002],
        'Elegir una fecha anterior no debe incluir las facturas pendientes de octubre.');
    $assert($repository->page('', 1, dateFrom: '2026-12-02', pendingStampOnly: true)['rows'] === [],
        'El filtro de pendientes debe respetar el rango de fechas.');
    $assert($ids($repository->exportRows('', pendingStampOnly: true)) === [700002],
        'El filtro de pendientes debe conservarse al exportar, incluso fuera de los últimos diez días.');

    $pdo->exec("INSERT INTO facturas VALUES
        (700004, '2026-11-30 10:00:00', 'A', 'F-103', 100.00, NULL, '', '', '', '', 0, 1, 1, 1, 1, 1, NULL, NULL, NULL),
        (700005, '2026-12-04 10:00:00', 'A', 'F-104', 100.00, 'UUID-AUTO', '', '', '', '', 0, 1, 1, 1, 1, 1, NULL, 'SELLO', NULL),
        (700006, '2026-12-03 10:00:00', 'A', 'F-105', 100.00, NULL, '', '', '', '', 0, 1, 1, 1, 1, 1, 0, NULL, NULL),
        (700007, '2026-12-05 10:00:00', 'A', 'F-106', 101.00, NULL, '', '', '', '', 0, 1, 1, 1, 1, 1, NULL, NULL, NULL)");
    $assert($ids($repository->page('', 1, automaticOnly: true)['rows']) === [700008, 700007, 700005, 700004],
        'Automáticas debe aceptar solo usuario_crea NULL y conservar el historial al quitar Pendientes.');
    $assert($ids($repository->exportRows('', pendingStampOnly: true, automaticOnly: true)) === [700007, 700004],
        'La exportación debe conservar ambos filtros.');
    $assert($repository->countPendingStamp('', '', '') === 4, 'El conteo general debe incluir todos los pendientes.');
    $assert($repository->countPendingStamp('', '', '', automaticOnly: true) === 2
        && count($repository->page('', 1, 1, pendingStampOnly: true, automaticOnly: true)['rows']) === 1,
        'El contador exacto debe ser independiente de la paginación.');
    $assert($repository->countPendingStamp('F-103', '2026-11-30', '2026-11-30', automaticOnly: true) === 1,
        'El contador debe conservar la búsqueda y el rango de fechas.');

    $pdo->exec("UPDATE facturas SET uuid = 'Error El valor del atributo ClaveUnidad [BAG] no corresponde',
        sello_sat = NULL WHERE id = 700003");
    $pdo->exec("UPDATE facturas SET uuid = 'error del proveedor', sello_sat = 'SIN SELLO' WHERE id = 700008");
    $assert($ids($repository->page('', 1, pendingStampOnly: true)['rows']) === [700007, 700006, 700004, 700002],
        'Pendientes debe excluir los UUID con error incluso cuando sello_sat es NULL.');
    $assert($repository->exportRows('F-102', pendingStampOnly: true) === []
        && $repository->countPendingStamp('F-102', '', '') === 0,
        'El Excel de pendientes y el contador deben excluir los UUID con error.');
    $assert($ids($repository->page('F-102', 1)['rows']) === [700003],
        'El listado general debe seguir mostrando las facturas con un error en el UUID.');
    $assert($repository->countPendingStamp('F-107', '', '') === 0,
        'Un UUID con error de octubre debe quedar fuera del contador.');

    $pdo->exec('UPDATE facturas SET metodo_pago = 2 WHERE id IN (700001, 700004, 700007)');
    $assert($ids($repository->page('', 1, paymentMethod: 'PPD')['rows']) === [700007, 700004, 700001]
        && $ids($repository->page('', 1, dateFrom: '2026-12-01', pendingStampOnly: true, paymentMethod: 'PUE')['rows']) === [700006],
        'El listado debe distinguir PPD y PUE y combinar el selector con fecha y timbrado pendiente.');
    $assert($repository->countPendingStamp('', '', '', automaticOnly: true, paymentMethod: 'PPD') === 2
        && $ids($repository->exportRows('', paymentMethod: 'PPD')) === [700007, 700004, 700001],
        'El contador y el Excel deben aplicar el método incluso sin búsqueda ni fecha.');
} finally {
    foreach (['facturas', 'facturar_rel_complementos', 'facturas_complementos', 'relacion_factura_pago', 'pagos', 'usuarios', 'metodos_pago', 'formas_pago', 'claves_cortas', 'empresas', 'clientes'] as $table) {
        $pdo->exec("DROP TEMPORARY TABLE IF EXISTS `{$table}`");
    }
}

echo "invoice_amount_search: ok\n";
