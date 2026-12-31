<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;
use Throwable;

final class InvoiceRepository
{
    public const PAYMENT_METHODS = ['PPD' => 2, 'PUE' => 1];

    private const PENDING_STAMP_START_DATE = '2026-11-01';
    private const SETTLEMENT_TOLERANCE = 10;

    public function __construct(private readonly PDO $pdo, private readonly ?ClientPortalAccess $portal = null)
    {
    }

    public static function catalogJoins(): string
    {
        return 'INNER JOIN clientes c ON c.id = f.nombre
            INNER JOIN empresas e ON e.id = f.razon
            INNER JOIN claves_cortas cc ON cc.id = f.id_clave_corta';
    }

    public function issuers(): array
    {
        // En el portal también se consultan facturas de emisoras históricas de la cartera.
        $scope = $this->portal === null ? '' : ' AND EXISTS (SELECT 1 FROM facturas f
            WHERE f.razon = e.id' . $this->portal->scope('f.nombre') . ')';
        return $this->pdo->query("SELECT e.id, e.razon, e.rfc FROM empresas e
            WHERE e.id <> 132 {$scope} ORDER BY e.razon, e.id")->fetchAll();
    }

    private function listConditions(
        string $search,
        string $dateFrom,
        string $dateTo,
        bool $pendingStampOnly,
        bool $automaticOnly,
        string $paymentStatus = '',
        string $paymentMethod = '',
        ?int $createdBy = null,
        ?int $companyId = null
    ): array {
        $where = 'WHERE f.razon <> 132';
        $where .= $this->portal?->scope('f.nombre') ?? '';
        if ($pendingStampOnly) {
            $where .= " AND f.sello_sat IS NULL AND LOWER(COALESCE(f.uuid, '')) NOT LIKE '%error%'";
            if ($dateFrom < self::PENDING_STAMP_START_DATE) {
                $dateFrom = self::PENDING_STAMP_START_DATE;
            }
        }
        if ($automaticOnly) {
            $where .= ' AND f.usuario_crea IS NULL';
        }
        [$paymentJoins, $paymentState, $pendingBalance] = $this->paymentBalanceSql();
        $params = [];
        if ($companyId !== null) {
            $where .= ' AND f.razon = :company_id';
            $params['company_id'] = $companyId;
        }
        if ($createdBy !== null) {
            $where .= ' AND f.usuario_crea = :created_by';
            $params['created_by'] = $createdBy;
        }
        if (isset(self::PAYMENT_METHODS[$paymentMethod])) {
            $where .= ' AND f.metodo_pago = :payment_method';
            $params['payment_method'] = self::PAYMENT_METHODS[$paymentMethod];
        }
        if ($paymentStatus !== '') {
            $where .= " AND ({$paymentState}) = :payment_status";
            $params['payment_status'] = $paymentStatus;
            if ($paymentStatus === 'no_payments') {
                $where .= " AND f.nombre <> '13'";
            }
        }
        if ($search !== '') {
            $textCondition = "CONCAT_WS(' ', CAST(f.id AS CHAR), CAST(f.folio AS CHAR), f.serie,
                f.uuid, c.nombre, e.razon, cc.rfc, cc.razon_social, CAST(f.total_iva AS CHAR)) LIKE :search";
            $amount = self::numericSearchValue($search);
            $where .= $amount !== null
                ? " AND (f.total_iva = :search_amount OR {$textCondition})"
                : " AND {$textCondition}";
            $params['search'] = '%' . $search . '%';
            if ($amount !== null) {
                $params['search_amount'] = $amount;
            }
        }
        if ($dateFrom !== '') {
            $where .= ' AND f.fecha >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== '') {
            $where .= ' AND f.fecha < :date_to';
            $params['date_to'] = (new \DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        }
        return [$where, $params, $paymentJoins, $paymentState, $pendingBalance];
    }

    private function paymentBalanceSql(): array
    {
        $scope = $this->portal?->scope('p.nombre') ?? '';
        $directPayment = $this->directPaymentIdExpression();
        $joins = " LEFT JOIN (
                SELECT DISTINCT r.id_factura FROM relacion_factura_pago r
                INNER JOIN pagos p ON p.id = r.id_pago WHERE r.id_factura > 0{$scope}
            ) linked_payment ON linked_payment.id_factura = f.id
            LEFT JOIN (
                SELECT r.id_factura, SUM(r.monto) AS total_pagado,
                    COUNT(DISTINCT r.id_complemento) AS cantidad_pagos
                FROM facturar_rel_complementos r
                INNER JOIN facturas_complementos fc ON fc.id = r.id_complemento
                WHERE COALESCE(fc.status, '') <> 'Cancelado'
                GROUP BY r.id_factura
            ) pagos_factura ON pagos_factura.id_factura = f.id ";
        $difference = 'ROUND(COALESCE(f.total_iva, 0) - COALESCE(pagos_factura.total_pagado, 0), 2)';
        $hasPuePayment = "(COALESCE({$directPayment}, 0) > 0 OR linked_payment.id_factura IS NOT NULL)";
        $settled = "CASE WHEN f.metodo_pago = 2 THEN ABS({$difference}) <= " . self::SETTLEMENT_TOLERANCE
            . " ELSE {$hasPuePayment} END";
        $state = "CASE WHEN {$settled} THEN 'settled'
            WHEN f.metodo_pago = 2 AND COALESCE(pagos_factura.total_pagado, 0) > 0 THEN 'pending'
            ELSE 'no_payments' END";
        $balance = "CASE WHEN {$settled} THEN 0 WHEN f.metodo_pago = 2 THEN {$difference}
            ELSE COALESCE(f.total_iva, 0) END";
        return [$joins, $state, $balance];
    }

    public function countPendingStamp(
        string $search,
        string $dateFrom,
        string $dateTo,
        bool $automaticOnly = false,
        string $paymentStatus = '',
        string $paymentMethod = '',
        ?int $createdBy = null,
        ?int $companyId = null
    ): int {
        [$where, $params, $paymentJoins] = $this->listConditions($search, $dateFrom, $dateTo, true, $automaticOnly, $paymentStatus, $paymentMethod, $createdBy, $companyId);
        $query = $this->pdo->prepare('SELECT COUNT(*) FROM facturas f ' . self::catalogJoins()
            . ($paymentStatus !== '' ? $paymentJoins : '') . ' ' . $where);
        $query->execute($params);
        return (int) $query->fetchColumn();
    }

    public function page(
        string $search,
        int $page,
        int $perPage = 25,
        string $dateFrom = '',
        string $dateTo = '',
        bool $pendingStampOnly = false,
        bool $automaticOnly = false,
        string $paymentStatus = '',
        string $paymentMethod = '',
        ?int $createdBy = null,
        ?int $companyId = null
    ): array {
        [$where, $params, $paymentJoins, $paymentState, $pendingBalance] =
            $this->listConditions($search, $dateFrom, $dateTo, $pendingStampOnly, $automaticOnly, $paymentStatus, $paymentMethod, $createdBy, $companyId);
        $joins = ' FROM facturas f ' . self::catalogJoins() . '
            LEFT JOIN formas_pago fp ON fp.id = f.forma_pago
            LEFT JOIN metodos_pago mp ON mp.id = f.metodo_pago
            LEFT JOIN usuarios u ON u.id = f.usuario_crea ' . $paymentJoins;
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $fetchLimit = $perPage + 1;
        $paymentId = $this->directPaymentIdExpression();
        $query = $this->pdo->prepare('SELECT f.id, f.fecha, f.serie, f.folio, f.total_iva, f.uuid, f.token,
            (f.sello_sat IS NULL) AS sin_sello_sat, f.status, f.status_error, f.status_pago,
            ' . $paymentId . ' AS id_pago, f.metodo_pago AS method_id,
            f.nombre AS client_id, f.razon AS company_id, f.id_clave_corta AS receiver_id, f.usuario_crea, f.cuadrado,
            ' . $pendingBalance . ' AS saldo_pendiente, ' . $paymentState . ' AS payment_state,
            CASE WHEN f.metodo_pago = 2 THEN COALESCE(pagos_factura.cantidad_pagos, 0) ELSE 0 END AS cantidad_pagos,
            c.nombre AS cliente, c.correo AS cliente_correo,
            e.razon AS empresa, e.correo_conta, cc.razon_social AS receptor, cc.rfc,
            fp.forma_pago, mp.metodo_pago, COALESCE(u.nombre, "AUTO") AS usuario' .
            $joins . $where . " ORDER BY f.id DESC LIMIT {$fetchLimit} OFFSET {$offset}");
        $query->execute($params);
        $rows = $query->fetchAll();
        $hasNext = count($rows) > $perPage;
        if ($hasNext) {
            array_pop($rows);
        }
        return [
            'rows' => $rows, 'total' => count($rows), 'page' => $page,
            'lastPage' => $page + ($hasNext ? 1 : 0), 'hasNext' => $hasNext, 'totalExact' => false,
        ];
    }

    private function directPaymentIdExpression(): string
    {
        return $this->portal === null ? 'f.id_pago' :
            '(SELECT p.id FROM pagos p WHERE p.id = f.id_pago' . $this->portal->scope('p.nombre') . ')';
    }

    public function exportRows(
        string $search,
        string $dateFrom = '',
        string $dateTo = '',
        bool $pendingStampOnly = false,
        bool $automaticOnly = false,
        string $paymentStatus = '',
        string $paymentMethod = '',
        ?int $createdBy = null,
        ?int $companyId = null
    ): array
    {
        if ($createdBy === null && $companyId === null && !$pendingStampOnly && !$automaticOnly && $paymentStatus === '' && !isset(self::PAYMENT_METHODS[$paymentMethod])
            && $search === '' && $dateFrom === '' && $dateTo === '') {
            $today = new \DateTimeImmutable('today');
            $dateFrom = $today->modify('-9 days')->format('Y-m-d');
            $dateTo = $today->format('Y-m-d');
        }

        return $this->page($search, 1, 10000, $dateFrom, $dateTo, $pendingStampOnly, $automaticOnly, $paymentStatus, $paymentMethod, $createdBy, $companyId)['rows'];
    }

    public function archiveRows(array $ids, int $operatorId, ?int $createdBy, ?int $companyId): array
    {
        [$where, $params] = $this->listConditions('', '', '', false, false, createdBy: $createdBy, companyId: $companyId);
        if ($this->portal === null) {
            $access = ChatAccess::load($this->pdo, $operatorId);
            $where .= ' AND ' . $access->conditions('f.razon', 'f.nombre', $params, false);
        }
        $keys = [];
        foreach ($ids as $id) {
            $keys[] = ChatAccess::bind($params, $id);
        }
        $query = $this->pdo->prepare('SELECT f.id, f.serie, f.folio, f.uuid, f.xml_firmado FROM facturas f '
            . self::catalogJoins() . ' ' . $where . ' AND f.id IN (' . implode(',', $keys) . ') ORDER BY f.id');
        $query->execute($params);
        $rows = $query->fetchAll();
        if (count($rows) !== count($ids)) {
            throw new RuntimeException('Alguna factura ya no está disponible en este listado. Actualiza la selección.');
        }
        return $rows;
    }

    private static function numericSearchValue(string $value): ?float
    {
        $normalized = str_replace([',', '$', ' '], '', trim($value));
        return $normalized !== '' && is_numeric($normalized) ? (float) $normalized : null;
    }

    public function formData(): array
    {
        return [
            'companies' => $this->portal?->companies() ?? $this->pdo->query('SELECT id, razon, rfc FROM empresas ORDER BY razon')->fetchAll(),
            'clients' => $this->portal?->walletOptions() ?? $this->pdo->query('SELECT id, nombre FROM clientes WHERE COALESCE(activo, 1) = 1 ORDER BY nombre')->fetchAll(),
            'methods' => $this->pdo->query('SELECT id, clave, metodo_pago FROM metodos_pago ORDER BY id')->fetchAll(),
            'forms' => $this->pdo->query('SELECT id, clave, forma_pago FROM formas_pago ORDER BY clave')->fetchAll(),
            'uses' => $this->pdo->query('SELECT id, cod_sat, uso_cfdi FROM catalogo_usos_cfdi ORDER BY cod_sat')->fetchAll(),
            'currencies' => $this->pdo->query('SELECT id, clave_moneda, moneda FROM catalogo_monedas ORDER BY id')->fetchAll(),
        ];
    }

    public function manualReconciliation(string $day, ?int $paymentId = null): array
    {
        if ($this->portal !== null) {
            throw new RuntimeException('Tu usuario no tiene acceso al conciliador manual.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if (!$date || $date->format('Y-m-d') !== $day) {
            throw new RuntimeException('Selecciona una fecha válida para conciliar.');
        }

        $sql = "SELECT p.id, p.monto, p.empresa, p.banco, p.id_factura_res,
                       COALESCE(NULLIF(p.descripcion_detallada, ''), NULLIF(p.descripcion, ''), p.detalle) AS detalle,
                       e.id AS company_id, e.razon AS emisor
                FROM pagos p
                LEFT JOIN captura ca ON ca.id = p.id_captura
                LEFT JOIN empresas e ON e.id = COALESCE(ca.razon, p.empresa)
                WHERE p.nombre = '13' AND p.fecha_asignacion = ?
                  AND p.status = 'asignado' AND p.tipo_movimiento = 'Deposito'
                  AND COALESCE(p.id_factura, 0) <= 0";
        $params = [$day];
        if ($paymentId !== null) {
            $sql .= ' AND p.id = ?';
            $params[] = $paymentId;
        }
        $deposits = $this->pdo->prepare($sql . ' ORDER BY p.id DESC');
        $deposits->execute($params);
        $rows = $deposits->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return [];

        $placeholders = static fn (array $values): string => implode(',', array_fill(0, count($values), '?'));
        $amountKey = static fn (mixed $amount): string => number_format(abs((float) $amount), 2, '.', '');
        $ids = array_column($rows, 'id');
        $amounts = array_values(array_unique(array_map($amountKey, array_column($rows, 'monto'))));
        $idList = $placeholders($ids);
        $invoices = $this->pdo->prepare("SELECT f.id_pago, f.nombre, f.total_iva FROM facturas f
            WHERE f.id_pago IN ({$idList}) OR (f.nombre = 13 AND f.total_iva IN (" . $placeholders($amounts) . "))
            UNION ALL
            SELECT rel.id_pago, NULL, NULL FROM relacion_factura_pago rel
            INNER JOIN facturas f ON f.id = rel.id_factura WHERE rel.id_pago IN ({$idList})");
        $invoices->execute([...$ids, ...$amounts, ...$ids]);
        $invoicedIds = [];
        $invoicedAmounts = [];
        foreach ($invoices->fetchAll(PDO::FETCH_ASSOC) as $invoice) {
            $invoicedIds[(int) $invoice['id_pago']] = true;
            if ((int) $invoice['nombre'] === 13) {
                $invoicedAmounts[$amountKey((float) $invoice['total_iva'])] = true;
            }
        }
        $rows = array_values(array_filter($rows, static fn (array $row): bool =>
            !isset($invoicedIds[(int) $row['id']]) && !isset($invoicedAmounts[$amountKey((float) $row['monto'])])));
        if ($rows === []) return [];

        $amounts = array_values(array_unique(array_map($amountKey, array_column($rows, 'monto'))));
        $signedAmounts = [...$amounts, ...array_map(static fn (string $amount): string => '-' . $amount, $amounts)];
        $withdrawals = $this->pdo->prepare("SELECT r.id, r.monto, r.fecha_asignacion, r.nombre AS cartera,
                   CONCAT_WS(' ', r.detalle, r.descripcion, r.descripcion_detallada, ce.referencia) AS referencia
            FROM pagos r
            LEFT JOIN captura_edo_cta ce ON ce.id = r.id_captura_edo_cta
            WHERE r.tipo_movimiento = 'Retiro' AND r.monto IN (" . $placeholders($signedAmounts) . ")
            ORDER BY r.id DESC");
        $withdrawals->execute($signedAmounts);
        $byAmount = [];
        $walletIds = [13];
        foreach ($withdrawals->fetchAll(PDO::FETCH_ASSOC) as $withdrawal) {
            $byAmount[$amountKey((float) $withdrawal['monto'])][] = $withdrawal;
            $walletId = self::positiveIntegerReference($withdrawal['cartera']);
            if ($walletId > 0) $walletIds[] = $walletId;
        }
        $walletIds = array_values(array_unique($walletIds));
        $keys = $this->pdo->prepare("SELECT cc.id, cc.clave_corta, cc.id_cliente, cc.razon_social, cc.rfc
            FROM claves_cortas cc INNER JOIN clientes c ON c.id = cc.id_cliente
            WHERE COALESCE(c.activo, 1) = 1 AND cc.id_cliente IN (" . $placeholders($walletIds) . ")");
        $keys->execute($walletIds);
        $keysByCode = [];
        $keysByWallet = [];
        foreach ($keys->fetchAll(PDO::FETCH_ASSOC) as $key) {
            $keysByCode[strtoupper(trim((string) $key['clave_corta']))][] = $key;
            $keysByWallet[(int) $key['id_cliente']][] = $key;
        }

        foreach ($rows as &$row) {
            $matches = $byAmount[$amountKey((float) $row['monto'])] ?? [];
            $sameDay = array_filter($matches, static fn (array $withdrawal): bool => $withdrawal['fecha_asignacion'] === $day);
            $row['receiver'] = self::manualReconciliationReceiver($sameDay ?: $matches, $keysByCode, $keysByWallet);
            $row['reason'] = match (true) {
                $amountKey($row['monto']) === '0.00' => 'El depósito no tiene un importe válido.',
                self::positiveIntegerReference($row['id_factura_res']) > 0 => 'El depósito ya tiene un complemento asociado.',
                (int) $row['company_id'] <= 0 => 'El depósito no tiene una empresa emisora válida.',
                in_array(strtoupper((string) $row['banco']), ['STP', '99', ''], true) => 'Este tipo de movimiento no está disponible para facturación.',
                $matches === [] => 'No se encontró un retiro del mismo importe.',
                $row['receiver'] === null => 'El retiro no identifica un receptor único.',
                default => '',
            };
        }
        unset($row);
        return $rows;
    }

    private static function manualReconciliationReceiver(array $withdrawals, array $keysByCode, array $keysByWallet): ?array
    {
        $identified = [];
        foreach ($withdrawals as $withdrawal) {
            $wallet = (int) $withdrawal['cartera'];
            preg_match_all('/[A-Z0-9_-]+/', strtoupper((string) $withdrawal['referencia']), $tokens);
            foreach (array_unique($tokens[0]) as $token) {
                foreach ($keysByCode[$token] ?? [] as $key) {
                    if ((int) $key['id_cliente'] === $wallet || (int) $key['id_cliente'] === 13) {
                        $identified[(int) $key['id']] ??= $key + ['withdrawal_id' => (int) $withdrawal['id']];
                    }
                }
            }
        }
        // Un código explícito del retiro prevalece sobre la clave única de una cartera.
        if ($identified === []) {
            foreach ($withdrawals as $withdrawal) {
                $wallet = (int) $withdrawal['cartera'];
                $walletKeys = $keysByWallet[$wallet] ?? [];
                if ($wallet !== 13 && count($walletKeys) === 1) {
                    $key = $walletKeys[0];
                    $identified[(int) $key['id']] ??= $key + ['withdrawal_id' => (int) $withdrawal['id']];
                }
            }
        }
        return count($identified) === 1 ? reset($identified) : null;
    }

    public function manualReconciliationPrefill(int $paymentId, string $day): array
    {
        $row = $this->manualReconciliation($day, $paymentId)[0] ?? null;
        if ($row === null) {
            throw new RuntimeException('El depósito ya tiene una factura o no pertenece al día seleccionado.');
        }
        if ($row['reason'] !== '') throw new RuntimeException($row['reason']);

        return array_replace($this->paymentPrefill($paymentId), [
            'client_id' => (int) $row['receiver']['id_cliente'],
            'receiver_id' => (int) $row['receiver']['id'],
            'withdrawal_id' => $row['receiver']['withdrawal_id'],
            'reconciliation_day' => $day,
        ]);
    }

    public function paymentPrefill(int $paymentId): array
    {
        if ($paymentId <= 0) {
            throw new RuntimeException('El movimiento seleccionado no es válido.');
        }
        $scope = $this->portal?->scope('p.nombre') ?? '';
        $query = $this->pdo->prepare("SELECT p.id, p.monto, p.tipo_movimiento, p.id_factura, p.id_factura_res,
                CAST(p.nombre AS UNSIGNED) AS client_id,
                CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED) AS company_id,
                cl.nombre AS cliente, e.razon AS empresa
            FROM pagos p
            LEFT JOIN captura ca ON ca.id = p.id_captura
            LEFT JOIN clientes cl ON cl.id = CAST(p.nombre AS UNSIGNED)
            LEFT JOIN empresas e ON e.id = CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED)
            WHERE p.id = :id AND p.status = 'asignado'
              AND p.tipo_movimiento <> 'Abono por comisión'
              AND p.banco <> 'STP' AND p.banco <> '99'{$scope}
            LIMIT 1");
        $query->execute(['id' => $paymentId]);
        $payment = $query->fetch();
        if (!$payment) {
            throw new RuntimeException('El movimiento ya no está asignado o no está disponible para facturación.');
        }
        if (strcasecmp(trim((string) ($payment['tipo_movimiento'] ?? '')), 'Retiro') === 0) {
            throw new RuntimeException('Los retiros no se pueden relacionar con facturas.');
        }
        if ((int) ($payment['id_factura'] ?? 0) > 0) {
            throw new RuntimeException('El movimiento ya está relacionado con una factura.');
        }
        if (self::positiveIntegerReference($payment['id_factura_res'] ?? null) > 0) {
            throw new RuntimeException('El movimiento ya está relacionado con un complemento de pago.');
        }
        if ((int) $payment['client_id'] <= 0 || (int) $payment['company_id'] <= 0) {
            throw new RuntimeException('El movimiento no tiene empresa y cliente válidos para crear la factura.');
        }

        $receivers = $this->receivers((int) $payment['client_id']);
        return [
            'id' => (int) $payment['id'],
            'amount' => round(abs((float) $payment['monto']), 2),
            'client_id' => (int) $payment['client_id'],
            'company_id' => (int) $payment['company_id'],
            'receiver_id' => count($receivers) === 1 ? (int) $receivers[0]['id'] : 0,
            'cliente' => (string) ($payment['cliente'] ?? ''),
            'empresa' => (string) ($payment['empresa'] ?? ''),
        ];
    }

    public function receivers(int $clientId): array
    {
        $this->portal?->assertWallet($clientId);
        $query = $this->pdo->prepare('SELECT id, clave_corta, razon_social, rfc, cp, regimen_fiscal FROM claves_cortas WHERE id_cliente = :client ORDER BY razon_social');
        $query->execute(['client' => $clientId]);
        return $query->fetchAll();
    }

    public function concepts(int $companyId): array
    {
        $this->portal?->assertCompany($companyId);
        $query = $this->pdo->prepare('SELECT id, concepto, clave_sat, clave_unidad_medida, aplica_iva, impuesto FROM conceptos WHERE razon = :company ORDER BY concepto');
        $query->execute(['company' => $companyId]);
        return $query->fetchAll();
    }

    public function associatedComplements(int $invoiceId): ?array
    {
        if ($invoiceId <= 0) {
            return null;
        }
        $invoiceQuery = $this->pdo->prepare('SELECT f.id, f.fecha, f.serie, f.folio, f.uuid,
            f.total_iva, f.metodo_pago, c.nombre AS cliente, e.razon AS empresa,
            (SELECT COALESCE(SUM(r.monto), 0) FROM facturar_rel_complementos r
                INNER JOIN facturas_complementos cmp ON cmp.id = r.id_complemento WHERE r.id_factura = f.id) AS total_paid,
            cc.clave_corta, cc.razon_social AS receptor, cc.rfc
            FROM facturas f
            INNER JOIN clientes c ON c.id = f.nombre
            INNER JOIN empresas e ON e.id = f.razon
            INNER JOIN claves_cortas cc ON cc.id = f.id_clave_corta
            WHERE f.id = :id' . ($this->portal?->scope('f.nombre') ?? '') . ' LIMIT 1');
        $invoiceQuery->execute(['id' => $invoiceId]);
        $invoice = $invoiceQuery->fetch();
        if (!$invoice || (int) $invoice['metodo_pago'] !== 2) {
            return null;
        }

        $relationsQuery = $this->pdo->prepare('SELECT rel.id, rel.id_complemento, rel.monto,
            rel.num_pago, rel.saldo, rel.restante, rel.fecha_pago,
            fc.serie, fc.folio, fc.uuid, fc.status, fc.status_error
            FROM facturar_rel_complementos rel
            INNER JOIN facturas_complementos fc ON fc.id = rel.id_complemento
            WHERE rel.id_factura = :invoice' . ($this->portal?->scope('fc.nombre') ?? '') . '
            ORDER BY rel.num_pago ASC, rel.id ASC');
        $relationsQuery->execute(['invoice' => $invoiceId]);
        $relations = $relationsQuery->fetchAll();
        $paid = (float) $invoice['total_paid'];
        $invoice['paid'] = round($paid, 2);
        $invoice['balance'] = max(0, round((float) $invoice['total_iva'] - $paid, 2));
        $invoice['complement_count'] = count(array_unique(array_map(
            static fn (array $relation): int => (int) $relation['id_complemento'], $relations
        )));
        $invoice['complements'] = $relations;
        return $invoice;
    }

    public function pendingForEdit(int $id): array
    {
        return $this->editableInvoice($id, false);
    }

    private function editableInvoice(int $id, bool $lock): array
    {
        $query = $this->pdo->prepare('SELECT f.id, f.serie, f.folio, f.uuid, f.razon AS company_id,
            f.nombre AS client_id, f.id_clave_corta AS receiver_id, f.metodo_pago AS method_id,
            f.forma_pago AS form_id, f.uso_cfdi AS use_id, f.moneda AS currency_id,
            f.tipo_comprobante AS voucher_type, f.status_pago AS status_payment,
            f.retencion_transporte AS retention, f.id_pago AS payment_id, f.total_iva,
            f.usuario_crea, f.cuadrado, f.id_captura
            FROM facturas f WHERE f.id = ? AND f.razon <> 132'
            . ($this->portal?->scope('f.nombre') ?? '') . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$id]);
        $invoice = $query->fetch();
        if (!$invoice) throw new RuntimeException('La factura solicitada no está disponible.');
        $this->portal?->assertCompany((int) $invoice['company_id']);
        if (trim((string) $invoice['uuid']) !== '') {
            throw new RuntimeException('La factura ya tiene UUID y no se puede editar.');
        }
        if ($this->portal !== null && (int) $invoice['payment_id'] > 0) {
            $payment = $this->pdo->prepare('SELECT nombre FROM pagos WHERE id = ?');
            $payment->execute([$invoice['payment_id']]);
            $this->portal->assertWallet($payment->fetchColumn());
        }
        $lines = $this->pdo->prepare('SELECT id, id_producto AS concept_id, concepto AS description,
            cantidad AS quantity, precio_con_iva AS price, precio_neto_iva AS gross, iva AS tax
            FROM detalle_factura WHERE id_factura = ? ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
        $lines->execute([$id]);
        $invoice['lines'] = $lines->fetchAll();
        $invoice['revision'] = hash('sha256', serialize($invoice));
        return $invoice;
    }

    public function create(array $input, int $operatorId): int
    {
        return $this->save($input, $operatorId, null);
    }

    public function updatePending(int $id, array $input, int $operatorId): int
    {
        if ($id <= 0 || $operatorId <= 0) throw new RuntimeException('La solicitud de edición no es válida.');
        return $this->save($input, $operatorId, $id);
    }

    private function save(array $input, int $operatorId, ?int $editId): int
    {
        $companyId = (int) ($input['company_id'] ?? 0);
        $clientId = (int) ($input['client_id'] ?? 0);
        $this->portal?->assertWallet($clientId);
        $this->portal?->assertCompany($companyId);
        $receiverId = (int) ($input['receiver_id'] ?? 0);
        $methodId = (int) ($input['method_id'] ?? 0);
        $formId = (int) ($input['form_id'] ?? 0);
        $useId = (int) ($input['use_id'] ?? 0);
        $currencyId = (int) ($input['currency_id'] ?? 0);
        $paymentId = $editId === null ? (int) ($input['payment_id'] ?? 0) : 0;
        $statusPayment = (string) ($input['status_payment'] ?? 'Pagado');
        $voucherType = (string) ($input['voucher_type'] ?? 'I');
        $retention = (string) ($input['retention'] ?? 'No');
        if (!in_array($statusPayment, ['Pagado', 'No Pagado'], true) || !in_array($voucherType, ['I', 'E', 'T', 'N', 'P'], true) || !in_array($retention, ['No', 'Si'], true)) {
            throw new RuntimeException('La configuración fiscal contiene valores no permitidos.');
        }
        foreach (['empresa' => [$companyId, 'empresas'], 'cliente' => [$clientId, 'clientes'], 'razón social' => [$receiverId, 'claves_cortas'], 'método' => [$methodId, 'metodos_pago'], 'forma' => [$formId, 'formas_pago'], 'uso CFDI' => [$useId, 'catalogo_usos_cfdi'], 'moneda' => [$currencyId, 'catalogo_monedas']] as $label => [$id, $table]) {
            if ($id <= 0 || !$this->exists($table, $id)) {
                throw new RuntimeException('Selecciona un valor válido para ' . $label . '.');
            }
        }
        $receiver = $this->pdo->prepare('SELECT id FROM claves_cortas WHERE id = :id AND id_cliente = :client');
        $receiver->execute(['id' => $receiverId, 'client' => $clientId]);
        if (!$receiver->fetchColumn()) {
            throw new RuntimeException('La razón social no pertenece al cliente seleccionado.');
        }

        $conceptIds = (array) ($input['concept_id'] ?? []);
        $quantities = (array) ($input['quantity'] ?? []);
        $descriptions = (array) ($input['description'] ?? []);
        $prices = (array) ($input['unit_price'] ?? []);
        $taxRates = (array) ($input['tax_rate'] ?? []);
        if ($conceptIds === []) {
            throw new RuntimeException('Agrega al menos un concepto a la factura.');
        }
        if ($editId !== null && (array_keys($quantities) !== array_keys($conceptIds)
            || array_keys($prices) !== array_keys($conceptIds) || array_keys($descriptions) !== array_keys($conceptIds)
            || array_keys($taxRates) !== array_keys($conceptIds) || (int) ($input['line_count'] ?? -1) !== count($conceptIds))) {
            throw new RuntimeException('Se recibieron partidas incompletas. Revisa los conceptos antes de guardar.');
        }
        $conceptQuery = $this->pdo->prepare('SELECT * FROM conceptos WHERE id = :id AND razon = :company');
        $details = [];
        $total = 0.0;
        $subtotal = 0.0;
        $retainedTax = 0.0;
        foreach ($conceptIds as $index => $rawId) {
            $conceptQuery->execute(['id' => (int) $rawId, 'company' => $companyId]);
            $concept = $conceptQuery->fetch();
            if (!$concept) {
                throw new RuntimeException('Uno de los conceptos no pertenece a la empresa emisora.');
            }
            $quantity = (float) ($quantities[$index] ?? 0);
            $grossUnit = (float) ($prices[$index] ?? 0);
            $tax = (int) ($taxRates[$index] ?? $concept['impuesto'] ?? 16);
            if (!is_numeric($quantities[$index] ?? null) || !is_numeric($prices[$index] ?? null)
                || !is_finite($quantity * $grossUnit) || $quantity <= 0 || $grossUnit < 0 || !in_array($tax, [0, 16], true)) {
                throw new RuntimeException('Revisa cantidad, precio e IVA de los conceptos.');
            }
            $description = trim((string) ($descriptions[$index] ?? $concept['concepto']));
            if ($description === '') {
                throw new RuntimeException('La descripción del concepto es obligatoria.');
            }
            $appliesTax = $tax > 0 && strtolower((string) $concept['aplica_iva']) !== 'no';
            $netUnit = $appliesTax ? $grossUnit / (1 + ($tax / 100)) : $grossUnit;
            $net = round($netUnit * $quantity, 2);
            $gross = round($grossUnit * $quantity, 2);
            $subtotal += $net;
            $total += $gross;
            if ($retention === 'Si' && $appliesTax) {
                $retainedTax += round($net * 0.04, 6);
            }
            $details[] = compact('concept', 'quantity', 'grossUnit', 'tax', 'netUnit', 'net', 'gross', 'description');
        }
        $retainedTax = round($retainedTax, 2);
        $payableTotal = round($total - $retainedTax, 2);

        $this->pdo->beginTransaction();
        try {
            $params = ['client' => $clientId, 'method' => $methodId, 'currency' => $currencyId,
                'form' => $formId, 'payment_status' => $statusPayment, 'company' => $companyId,
                'total' => $payableTotal, 'voucher' => $voucherType, 'use_cfdi' => $useId,
                'receiver' => $receiverId, 'retention' => $retention,
                'xml_total' => $payableTotal, 'xml_subtotal' => round($subtotal, 2)];
            if ($editId !== null) {
                $current = $this->editableInvoice($editId, true);
                if (!is_string($input['revision'] ?? null) || !hash_equals($current['revision'], $input['revision'])) {
                    throw new RuntimeException('La factura cambió durante la edición. Vuelve a abrirla para revisar la versión actual.');
                }
                if ($companyId === 132) {
                    throw new RuntimeException('La empresa emisora no está disponible para esta factura.');
                }
                $update = $this->pdo->prepare("UPDATE facturas SET nombre = :client, metodo_pago = :method,
                    moneda = :currency, forma_pago = :form, status_pago = :payment_status, razon = :company,
                    total_iva = :total, total_sin_iva = :subtotal, tipo_comprobante = :voucher, uso_cfdi = :use_cfdi,
                    id_clave_corta = :receiver, retencion_transporte = :retention, xml_total = :xml_total,
                    xml_subtotal = :xml_subtotal, status = 'Pendiente', status_error = NULL
                    WHERE id = :id AND uuid <=> :original_uuid");
                $update->execute($params + ['id' => $editId, 'original_uuid' => $current['uuid'], 'subtotal' => round($subtotal, 2)]);
                $invoiceId = $editId;
                $this->pdo->prepare('DELETE FROM detalle_factura WHERE id_factura = ?')->execute([$invoiceId]);
            } else {
                $insert = $this->pdo->prepare('INSERT INTO facturas
                    (nombre, metodo_pago, moneda, forma_pago, status_pago, razon, total_iva, token,
                     tipo_comprobante, uso_cfdi, id_clave_corta, id_captura, folio, usuario_crea,
                     serie, retencion_transporte, xml_total, xml_subtotal, factura_manual, status)
                    VALUES (:client, :method, :currency, :form, :payment_status, :company, :total, :token,
                     :voucher, :use_cfdi, :receiver, 0, :folio, :operator, :series, :retention,
                     :xml_total, :xml_subtotal, 1, "Pendiente")');
                $insert->execute($params + ['token' => bin2hex(random_bytes(20)), 'folio' => random_int(100000, 900000),
                    'operator' => $operatorId, 'series' => chr(random_int(65, 90)) . chr(random_int(65, 90))]);
                $invoiceId = (int) $this->pdo->lastInsertId();
            }
            $detailInsert = $this->pdo->prepare('INSERT INTO detalle_factura
                (id_factura, id_producto, cantidad, precio_unitario, precio_con_iva, precio_neto, precio_neto_iva, concepto, iva)
                VALUES (:invoice, :product, :quantity, :unit_net, :unit_gross, :net, :gross, :description, :tax)');
            foreach ($details as $detail) {
                $detailInsert->execute(['invoice' => $invoiceId, 'product' => $detail['concept']['id'],
                    'quantity' => $detail['quantity'], 'unit_net' => round($detail['netUnit'], 6),
                    'unit_gross' => $detail['grossUnit'], 'net' => $detail['net'], 'gross' => $detail['gross'],
                    'description' => $detail['description'], 'tax' => $detail['tax']]);
            }
            if ($paymentId > 0) {
                $scope = $this->portal === null ? '' : " AND status = 'asignado'
                    AND tipo_movimiento <> 'Abono por comisión' AND banco NOT IN ('STP', '99')"
                    . $this->portal->scope('nombre');
                $payment = $this->pdo->prepare('SELECT id, tipo_movimiento, id_factura, id_factura_res FROM pagos WHERE id = :id' . $scope . ' FOR UPDATE');
                $payment->execute(['id' => $paymentId]);
                $row = $payment->fetch();
                if (!$row) {
                    throw new RuntimeException('El pago asociado no existe.');
                }
                if (strcasecmp(trim((string) ($row['tipo_movimiento'] ?? '')), 'Retiro') === 0) {
                    throw new RuntimeException('Los retiros no se pueden relacionar con facturas.');
                }
                if ((int) ($row['id_factura'] ?? 0) > 0) {
                    throw new RuntimeException('El pago seleccionado ya está relacionado con otra factura.');
                }
                if (self::positiveIntegerReference($row['id_factura_res'] ?? null) > 0) {
                    throw new RuntimeException('El pago seleccionado ya está relacionado con un complemento de pago.');
                }
                $this->pdo->prepare('UPDATE pagos SET id_factura = :invoice WHERE id = :payment')->execute(['invoice' => $invoiceId, 'payment' => $paymentId]);
                $this->pdo->prepare('UPDATE facturas SET id_pago = :payment WHERE id = :invoice')->execute(['payment' => $paymentId, 'invoice' => $invoiceId]);
            }
            $this->pdo->commit();
            if ($editId !== null) error_log("Edición de factura #{$editId} por operador #{$operatorId}");
            return $invoiceId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function reprocessPendingAi(int $id): void
    {
        $this->portal?->assertDocument('factura', $id, true);
        $where = " WHERE id = :id AND razon <> 132 AND fecha >= :start_date
            AND sello_sat IS NULL AND TRIM(COALESCE(uuid, '')) = ''"
            . ($this->portal?->scope('nombre') ?? '');
        $params = ['id' => $id, 'start_date' => self::PENDING_STAMP_START_DATE];
        $update = $this->pdo->prepare('UPDATE facturas SET cuadrado = 0' . $where . ' AND (cuadrado IS NULL OR cuadrado <> 0)');
        $update->execute($params);
        if ($update->rowCount() > 0) {
            return;
        }

        $pending = $this->pdo->prepare('SELECT 1 FROM facturas' . $where);
        $pending->execute($params);
        if ($pending->fetchColumn() === false) {
            throw new RuntimeException('La factura no está disponible para reprocesamiento en pendientes de timbrado.');
        }
    }

    public function deletePending(int $id): void
    {
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT id, uuid FROM facturas WHERE id = :id'
                . ($this->portal?->scope('nombre') ?? '') . ' FOR UPDATE');
            $query->execute(['id' => $id]);
            $invoice = $query->fetch();
            if (!$invoice) throw new RuntimeException('La factura solicitada no existe.');
            if (trim((string) ($invoice['uuid'] ?? '')) !== '') {
                throw new RuntimeException('Una factura timbrada no puede eliminarse desde este módulo.');
            }
            $relations = $this->pdo->prepare('SELECT COUNT(*) FROM facturar_rel_complementos WHERE id_factura = :id');
            $relations->execute(['id' => $id]);
            if ((int) $relations->fetchColumn() > 0) {
                throw new RuntimeException('La factura está relacionada con un complemento de pago y no puede eliminarse.');
            }
            if ($this->portal !== null) {
                $payments = $this->pdo->prepare('SELECT nombre FROM pagos WHERE id_factura = :id FOR UPDATE');
                $payments->execute(['id' => $id]);
                foreach ($payments->fetchAll(PDO::FETCH_COLUMN) as $walletId) {
                    $this->portal->assertWallet($walletId);
                }
            }
            $this->pdo->prepare('UPDATE pagos SET id_factura = NULL WHERE id_factura = :id'
                . ($this->portal?->scope('nombre') ?? ''))->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM detalle_factura WHERE id_factura = :id')->execute(['id' => $id]);
            $favoriteTable = $this->pdo->query("SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'facturas_fav'")->fetchColumn();
            if ((int) $favoriteTable > 0) {
                $this->pdo->prepare('DELETE FROM facturas_fav WHERE id_factura = :id')->execute(['id' => $id]);
            }
            $this->pdo->prepare('DELETE FROM facturas WHERE id = :id')->execute(['id' => $id]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function exists(string $table, int $id): bool
    {
        $allowed = ['empresas', 'clientes', 'claves_cortas', 'metodos_pago', 'formas_pago', 'catalogo_usos_cfdi', 'catalogo_monedas'];
        if (!in_array($table, $allowed, true)) {
            return false;
        }
        $query = $this->pdo->prepare("SELECT id FROM {$table} WHERE id = :id");
        $query->execute(['id' => $id]);
        return (bool) $query->fetchColumn();
    }

    private static function positiveIntegerReference(mixed $value): int
    {
        $value = trim((string) $value);
        return preg_match('/^[0-9]+$/D', $value) && (int) $value > 0 ? (int) $value : 0;
    }
}
