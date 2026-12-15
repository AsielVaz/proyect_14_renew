<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\CatalogRepository;
use App\Catalogs;

$pdo = db();
foreach (['clientes', 'log_general'] as $table) {
    $definition = $pdo->query("SHOW CREATE TABLE {$table}")->fetch(PDO::FETCH_NUM)[1];
    $pdo->exec(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $definition));
}

$catalog = Catalogs::get('carteras');
if (!isset($catalog['fields']['notificacion_movimientos'])) {
    throw new RuntimeException('No se configuró el selector de notificación.');
}

$repository = new CatalogRepository($pdo);
$input = ['nombre' => 'Cartera de prueba', 'activo' => '1', 'correo' => 'saldos@example.test',
    'correo2' => 'facturas@example.test', 'porcentajeCom' => '2.25', 'fact_auto' => 'si'];
foreach (['no', 'movimiento', 'fin_dia'] as $value) {
    $clientId = $repository->save($catalog, $input + ['notificacion_movimientos' => $value], null, 42);
    $client = $repository->find($catalog, $clientId);
    if ($clientId <= 0 || $client['info_3'] !== $value || (int) $client['activo'] !== 1
        || $client['correo'] !== $input['correo'] || $client['correo2'] !== $input['correo2']
        || (float) $client['comision'] !== 2.25 || $client['facturacion_automatica'] !== 'Si'
        || $client['color'] !== '000000' || $client['texto'] !== '000') {
        throw new RuntimeException('El alta no guardó correctamente la cartera con la opción ' . $value . '.');
    }
    $audit = $pdo->prepare('SELECT COUNT(*) FROM log_general WHERE id_usuario = 42 AND modulo = :modulo AND accion = :accion');
    $audit->execute(['modulo' => 'Catálogos / Carteras / clientes', 'accion' => 'Creó el registro #' . $clientId . '.']);
    if ((int) $audit->fetchColumn() !== 1) {
        throw new RuntimeException('El alta no se registró en el Log General.');
    }
}

$legacyColors = $pdo->prepare("UPDATE clientes SET color = 'FFEB84', texto = 'fff' WHERE id = :id");
$legacyColors->execute(['id' => $clientId]);
$repository->save($catalog, $input + ['notificacion_movimientos' => 'movimiento'], $clientId, 42);
$client = $repository->find($catalog, $clientId);
if ($client['info_3'] !== 'movimiento' || $client['color'] !== 'FFEB84' || $client['texto'] !== 'fff') {
    throw new RuntimeException('La edición debe guardar la notificación y conservar los colores previos.');
}
try {
    $repository->save($catalog, $input + ['notificacion_movimientos' => 'valor_invalido'], null, 42);
    throw new RuntimeException('El catálogo permitió un valor de notificación no autorizado.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Selecciona un valor válido')) {
        throw $exception;
    }
}
if ((int) $pdo->query('SELECT COUNT(*) FROM clientes')->fetchColumn() !== 3) {
    throw new RuntimeException('El intento inválido modificó los registros.');
}

echo "OK: alta de carteras, opciones de notificación, edición y Log General verificados.\n";
