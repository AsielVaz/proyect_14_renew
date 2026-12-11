<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\CatalogRepository;

$pdo = db();
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

try {
    $pdo->exec('CREATE TEMPORARY TABLE log_general (
        id INT AUTO_INCREMENT PRIMARY KEY, id_usuario INT,
        modulo VARCHAR(100), accion VARCHAR(512), CHECK (id_usuario <> 101)
    ) ENGINE=InnoDB');
    $pdo->exec('CREATE TEMPORARY TABLE bancos (id INT AUTO_INCREMENT PRIMARY KEY, nombre_corto VARCHAR(60)) ENGINE=InnoDB');
    $pdo->exec('CREATE TEMPORARY TABLE usuarios (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(100) NULL
    )');
    $pdo->exec('CREATE TEMPORARY TABLE empresas (
        id INT NOT NULL PRIMARY KEY,
        razon VARCHAR(150) NULL,
        rfc VARCHAR(50) NOT NULL DEFAULT ""
    )');
    $pdo->exec('CREATE TEMPORARY TABLE cliente_empresa (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        id_usuario INT NOT NULL,
        id_empresa INT NOT NULL,
        tipo_rel INT NULL,
        usuario_crea INT NULL,
        fecha_crea DATETIME NULL,
        UNIQUE KEY uq_usuario_empresa (id_usuario, id_empresa)
    )');
    $pdo->exec("INSERT INTO empresas (id, razon, rfc) VALUES
        (1, 'Empresa Uno', 'EUNO010101AA1'),
        (2, 'Empresa Dos', 'EDOS010101AA2'),
        (3, 'Empresa Tres', 'ETRE010101AA3')");

    $catalog = [
        'table' => 'usuarios',
        'fields' => ['nombre' => ['type' => 'text', 'label' => 'Nombre', 'required' => true]],
    ];
    $repository = new CatalogRepository($pdo);
    $userId = $repository->saveUserWithCompanies($catalog, ['nombre' => 'Usuario'], null, [], [1 => '1', 2 => '1', 3 => '0'], 99);

    $relations = $pdo->query("SELECT id_empresa, tipo_rel, usuario_crea FROM cliente_empresa WHERE id_usuario = {$userId} ORDER BY id_empresa")->fetchAll();
    $assert(array_column($relations, 'id_empresa') === [1, 2], 'Debe guardar todas las empresas seleccionadas.');
    $assert(array_column($relations, 'tipo_rel') === [1, 1], 'Las empresas marcadas se guardan con tipo_rel = 1.');
    $assert(array_unique(array_column($relations, 'usuario_crea')) === [99], 'Debe registrar al operador que creó la relación.');

    $companyTwoRelation = (int) $pdo->query(
        "SELECT id FROM cliente_empresa WHERE id_usuario = {$userId} AND id_empresa = 2"
    )->fetchColumn();
    $pdo->exec("UPDATE cliente_empresa SET tipo_rel = 2 WHERE id = {$companyTwoRelation}");
    $assert(array_column($repository->userCompanyOptions($userId), 'linked', 'id')[2] === true,
        'Una relación previa de tipo 2 debe aparecer marcada.');
    $repository->saveUserWithCompanies($catalog, ['nombre' => 'Usuario actualizado'], $userId, [], [1 => '0', 2 => '1', 3 => '1'], 100);
    $relations = $pdo->query("SELECT id, id_empresa, tipo_rel, usuario_crea FROM cliente_empresa WHERE id_usuario = {$userId} ORDER BY id_empresa")->fetchAll();
    $assert(array_column($relations, 'id_empresa') === [2, 3], 'Debe agregar y retirar relaciones según la nueva selección.');
    $assert(array_column($relations, 'tipo_rel') === [1, 1] && (int) $relations[0]['id'] === $companyTwoRelation
        && (int) $relations[0]['usuario_crea'] === 99, 'Normalizar el tipo debe conservar la relación y su creador.');

    $pdo->exec("UPDATE cliente_empresa SET tipo_rel = NULL WHERE id_usuario = {$userId} AND id_empresa = 2");
    $options = $repository->userCompanyOptions($userId);
    $assert(array_column($options, 'linked', 'id') === [2 => true, 3 => true, 1 => false],
        'La edición refleja las relaciones existentes incluso con una bandera histórica nula.');
    $repository->saveUserWithCompanies($catalog, ['nombre' => 'Usuario actualizado'], $userId, [], [2 => '1'], 100);
    $assert((int) $pdo->query("SELECT tipo_rel FROM cliente_empresa WHERE id = {$companyTwoRelation}")->fetchColumn() === 1
        && array_column($repository->userCompanyOptions($userId), 'linked', 'id')[3] === true,
        'Guardar una relación histórica asigna el tipo 1 y preserva las empresas omitidas.');

    try {
        $repository->saveUserWithCompanies($catalog, ['nombre' => 'Cambio inválido'], $userId, [], [999 => '1'], 100);
        throw new RuntimeException('Una empresa inexistente debió rechazarse.');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'ya no existen'), 'Debe explicar la selección inválida.');
    }
    try {
        $repository->saveUserWithCompanies($catalog, ['nombre' => 'Cambio inválido'], $userId, [], [2 => '2'], 100);
        throw new RuntimeException('El tipo de relación inválido debió rechazarse.');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'selección de empresas no es válida'), 'Debe rechazar el valor antiguo 2 al guardar.');
    }
    $name = $pdo->query("SELECT nombre FROM usuarios WHERE id = {$userId}")->fetchColumn();
    $assert($name === 'Usuario actualizado', 'Un error de empresas debe revertir también la edición del usuario.');
    $bankCatalog = ['table' => 'bancos', 'label' => 'Bancos', 'fields' => [
        'nombre_corto' => ['type' => 'text', 'label' => 'Banco', 'required' => true],
    ]];
    $bankId = $repository->save($bankCatalog, ['nombre_corto' => 'Banco de prueba'], null, 99);
    $repository->save($bankCatalog, ['nombre_corto' => 'Banco actualizado'], $bankId, 100);
    $repository->save($bankCatalog, ['nombre_corto' => 'Banco actualizado'], $bankId, 100);
    try {
        $repository->delete($bankCatalog, $bankId, 101);
        throw new RuntimeException('Una baja sin auditoría no debe confirmarse.');
    } catch (PDOException) {
        $assert($repository->find($bankCatalog, $bankId) !== null, 'El fallo del log revierte la baja del banco.');
    }
    $repository->delete($bankCatalog, $bankId, 100);
    $entries = $pdo->query('SELECT id_usuario, modulo, accion FROM log_general ORDER BY id')->fetchAll();
    $assert(array_column($entries, 'id_usuario') === [99, 100, 100, 99, 100, 100]
        && array_column(array_slice($entries, 3), 'modulo') === array_fill(0, 3, 'Catálogos / Bancos')
        && array_column(array_slice($entries, 3), 'accion') === [
            "Creó el registro #{$bankId}.", "Modificó el registro #{$bankId}.", "Eliminó el registro #{$bankId}.",
        ], 'El log registra altas, cambios de permisos y de catálogo, y bajas efectivas con su operador.');

    $view = file_get_contents(dirname(__DIR__) . '/index.php');
    $script = file_get_contents(dirname(__DIR__) . '/assets/user-editor.js');
    $assert(is_string($view) && str_contains($view, 'Características de facturación')
        && str_contains($view, 'type="checkbox" name="company_relations['),
        'La edición debe mostrar la pestaña y la casilla por empresa.');
    $assert(is_string($script) && str_contains($script, "[data-user-tab]")
        && str_contains($script, "[data-user-company-search]"), 'La interfaz debe controlar pestañas y búsqueda de empresas.');
} finally {
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS log_general, bancos');
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS cliente_empresa');
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS empresas');
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS usuarios');
}

echo "user_company_access: ok\n";
