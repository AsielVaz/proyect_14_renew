<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\ClientPortalAccess;
use App\MovementRepository;

final class TransferRetryStatement extends PDOStatement
{
    public static int $failuresRemaining = 0;
    public static int $driverError = 1213;
    public static int $attempts = 0;

    public function execute(?array $params = null): bool
    {
        $executed = parent::execute($params);
        if (str_starts_with($this->queryString, 'INSERT INTO s14_movimiento_auditoria')) {
            self::$attempts++;
            if (self::$failuresRemaining > 0) {
                self::$failuresRemaining--;
                $error = new PDOException('Fallo simulado después de escribir el par y su auditoría.');
                $error->errorInfo = ['40001', self::$driverError, $error->getMessage()];
                throw $error;
            }
        }
        return $executed;
    }
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$pdo = db();
foreach (['pagos', 's14_traspaso_links', 's14_movimiento_auditoria'] as $table) {
    $definition = $pdo->query("SHOW CREATE TABLE {$table}")->fetch(PDO::FETCH_NUM)[1];
    $pdo->exec(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $definition));
}
$pdo->exec('CREATE TEMPORARY TABLE clientes (id INT PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE usuarios (id INT PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('INSERT INTO clientes VALUES (1), (2)');
$pdo->exec('INSERT INTO usuarios VALUES (1)');
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TransferRetryStatement::class]);
$repository = new MovementRepository($pdo, new ClientPortalAccess($pdo, 1, 1));

TransferRetryStatement::$failuresRemaining = 1;
$pair = $repository->createTransfer(1, 2, 50.25, 'Traspaso de prueba', 1);
$assert(TransferRetryStatement::$attempts === 2, 'Un interbloqueo en el alta debe reintentar la operación.');
$assert((int) $pdo->query('SELECT COUNT(*) FROM pagos')->fetchColumn() === 2
    && $pdo->query('SELECT monto FROM pagos ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [50.25, -50.25],
    'El reintento debe guardar exactamente un depósito y un retiro por el importe original.');
$link = $pdo->query('SELECT pago_entrada_id, pago_salida_id FROM s14_traspaso_links')->fetch();
$assert($link === ['pago_entrada_id' => $pair['entryId'], 'pago_salida_id' => $pair['exitId']]
    && (int) $pdo->query('SELECT COUNT(*) FROM s14_movimiento_auditoria')->fetchColumn() === 1,
    'El vínculo y la auditoría solo deben guardarse una vez.');

TransferRetryStatement::$attempts = 0;
TransferRetryStatement::$failuresRemaining = 1;
$assert($repository->deleteTransfer($pair['entryId'], 1) === $pair
    && TransferRetryStatement::$attempts === 2
    && (int) $pdo->query('SELECT COUNT(*) FROM pagos')->fetchColumn() === 0
    && (int) $pdo->query('SELECT COUNT(*) FROM s14_movimiento_auditoria')->fetchColumn() === 2,
    'La eliminación debe reintentar el par completo y guardar una sola baja en la auditoría.');

foreach ([1213 => 3, 1205 => 1] as $driverError => $attempts) {
    TransferRetryStatement::$attempts = 0;
    TransferRetryStatement::$driverError = $driverError;
    TransferRetryStatement::$failuresRemaining = 4;
    try {
        $repository->createTransfer(1, 2, 50.25, 'Traspaso de prueba', 1);
        throw new RuntimeException('Se esperaba que el fallo se propagara.');
    } catch (PDOException $exception) {
        $assert($exception->errorInfo[1] === $driverError && TransferRetryStatement::$attempts === $attempts,
            'El límite de intentos debe aplicar exclusivamente al error 1213.');
    }
    $assert(!$pdo->inTransaction() && (int) $pdo->query('SELECT COUNT(*) FROM pagos')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM s14_traspaso_links')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM s14_movimiento_auditoria')->fetchColumn() === 2,
        'Un fallo definitivo no debe dejar ningún movimiento ni registro parcial.');
}

echo "Reintentos de traspaso, integridad del par y auditoría verificados.\n";
