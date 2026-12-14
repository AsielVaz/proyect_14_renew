<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\CatalogRepository;
use App\AuthService;
use App\Catalogs;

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
        nombre VARCHAR(100) NULL,
        email VARCHAR(100) NULL,
        password VARCHAR(250) NULL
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
    $userId = $repository->saveUserWithCompanies($catalog, ['nombre' => 'Usuario'], null, [], [1 => '1', 2 => '2', 3 => '0'], 99);

    $relations = $pdo->query("SELECT id_empresa, tipo_rel, usuario_crea FROM cliente_empresa WHERE id_usuario = {$userId} ORDER BY id_empresa")->fetchAll();
    $assert(array_column($relations, 'id_empresa') === [1, 2], 'Debe guardar todas las empresas seleccionadas.');
    $assert(array_column($relations, 'tipo_rel') === [1, 2], 'Guarda el tipo particular o proveedor y omite las empresas sin relación.');
    $assert(array_unique(array_column($relations, 'usuario_crea')) === [99], 'Debe registrar al operador que creó la relación.');

    $companyTwoRelation = (int) $pdo->query(
        "SELECT id FROM cliente_empresa WHERE id_usuario = {$userId} AND id_empresa = 2"
    )->fetchColumn();
    $repository->saveUserWithCompanies($catalog, ['nombre' => 'Usuario actualizado'], $userId, [], [1 => '0', 2 => '1', 3 => '2'], 100);
    $relations = $pdo->query("SELECT id, id_empresa, tipo_rel, usuario_crea FROM cliente_empresa WHERE id_usuario = {$userId} ORDER BY id_empresa")->fetchAll();
    $assert(array_column($relations, 'id_empresa') === [2, 3], 'Debe agregar y retirar relaciones según la nueva selección.');
    $assert(array_column($relations, 'tipo_rel') === [1, 2] && (int) $relations[0]['id'] === $companyTwoRelation
        && (int) $relations[0]['usuario_crea'] === 99, 'Cambiar el tipo debe conservar la relación y su creador.');

    $pdo->exec("UPDATE cliente_empresa SET tipo_rel = NULL WHERE id_usuario = {$userId} AND id_empresa = 2");
    $options = $repository->userCompanyOptions($userId);
    $assert(array_column($options, 'tipo_rel', 'id') === [2 => 1, 3 => 2, 1 => 0],
        'La edición recupera los tipos y muestra las relaciones históricas como facturación particular.');
    $repository->saveUserWithCompanies($catalog, ['nombre' => 'Usuario actualizado'], $userId, [], [2 => '1'], 100);
    $assert((int) $pdo->query("SELECT tipo_rel FROM cliente_empresa WHERE id = {$companyTwoRelation}")->fetchColumn() === 1
        && array_column($repository->userCompanyOptions($userId), 'tipo_rel', 'id')[3] === 2,
        'Guardar una relación histórica asigna el tipo elegido y preserva las empresas omitidas.');

    try {
        $repository->saveUserWithCompanies($catalog, ['nombre' => 'Cambio inválido'], $userId, [], [999 => '1'], 100);
        throw new RuntimeException('Una empresa inexistente debió rechazarse.');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'ya no existen'), 'Debe explicar la selección inválida.');
    }
    try {
        $repository->saveUserWithCompanies($catalog, ['nombre' => 'Cambio inválido'], $userId, [], [2 => '3'], 100);
        throw new RuntimeException('El tipo de relación inválido debió rechazarse.');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'tipo de relación no válido'), 'Debe rechazar un tipo fuera de las tres opciones.');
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
        && str_contains($view, 'name="company_relations[') && str_contains($view, 'Facturación proveedor'),
        'La edición debe mostrar la pestaña y el selector de tipo por empresa.');
    $assert(is_string($script) && str_contains($script, "[data-user-tab]")
        && str_contains($script, "[data-user-company-search]"), 'La interfaz debe controlar pestañas y búsqueda de empresas.');

    $credentialCatalog = $catalog;
    $userFields = Catalogs::get('usuarios')['fields'];
    $credentialCatalog['fields'] += array_intersect_key($userFields, ['email' => true, 'password' => true]);
    $auth = new AuthService($pdo);
    $email = 'Cuenta@example.test';
    $password = ' Espacios de prueba ';
    $repository->saveUserWithCompanies($credentialCatalog, [
        'nombre' => 'Usuario actualizado', 'email' => $email, 'password' => $password,
    ], $userId, [], [], 100);
    $user = $repository->find($credentialCatalog, $userId);
    $expectedHash = sha1(md5(sha1($email . $password)));
    $assert($user['password'] === $expectedHash && $auth->verifyPassword($user, $password)
        && !$auth->verifyPassword($user, trim($password)), 'El guardado debe conservar el formato antiguo y los caracteres de la contraseña.');

    $repository->saveUserWithCompanies($credentialCatalog, [
        'nombre' => 'Usuario actualizado', 'email' => $email, 'password' => '',
    ], $userId, [], [], 100);
    $assert($repository->find($credentialCatalog, $userId)['password'] === $expectedHash,
        'Dejar la contraseña vacía debe conservar el hash existente.');

    $newEmail = 'Nueva@example.test';
    try {
        $repository->saveUserWithCompanies($credentialCatalog, [
            'nombre' => 'Usuario actualizado', 'email' => $newEmail,
        ], $userId, [], [], 100);
        throw new RuntimeException('Se cambió el correo sin recalcular el hash antiguo.');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'Al cambiar el correo'), 'El cambio de correo requiere una contraseña compatible.');
    }
    $assert($repository->find($credentialCatalog, $userId)['email'] === $email, 'El correo no debe cambiar si la operación se rechaza.');
    $repository->saveUserWithCompanies($credentialCatalog, [
        'nombre' => 'Usuario actualizado', 'email' => $newEmail, 'password' => $password,
    ], $userId, [], [], 100);
    $user = $repository->find($credentialCatalog, $userId);
    $assert($user['email'] === $newEmail && $user['password'] === sha1(md5(sha1($newEmail . $password)))
        && $auth->verifyPassword($user, $password), 'El hash debe usar el correo guardado en la misma operación.');
    $assert($pdo->query("SELECT COUNT(*) FROM log_general WHERE accion LIKE '%Espacios de prueba%'")->fetchColumn() === 0,
        'La contraseña no debe quedar en el Log General.');
} finally {
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS log_general, bancos');
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS cliente_empresa');
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS empresas');
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS usuarios');
}

echo "user_company_access: ok\n";
