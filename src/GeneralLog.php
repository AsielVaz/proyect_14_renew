<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class GeneralLog
{
    public static function record(PDO $pdo, int $operatorId, string $module, string $action): void
    {
        if ($operatorId <= 0) {
            throw new RuntimeException('No fue posible identificar al usuario responsable de la acción.');
        }

        $query = $pdo->prepare('INSERT INTO log_general (id_usuario, modulo, accion)
            VALUES (:operator, :module, :action)');
        $query->execute(['operator' => $operatorId, 'module' => $module, 'action' => $action]);
    }
}
