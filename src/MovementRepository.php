<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class MovementRepository
{
    public function __construct(private readonly PDO $pdo, private readonly ?ClientPortalAccess $portal = null)
    {
        if ($this->portal === null) {
            $this->ensureSupportTables();
        }
    }

    private function listingQuery(
        string $view,
        array $definition,
        string $search,
        ?int $clientId = null,
        array|string $documentFilters = [],
        string $movementTypeFilter = '',
        string $dateFrom = '',
        string $dateTo = '',
        string $dateType = 'assigned',
        array $excludedCompanyIds = [],
        bool $includeExportFields = false
    ): array
    {
        if ($this->portal !== null) {
            if (!in_array($view, ['asignados', 'cartera'], true)) {
                throw new RuntimeException('Tu usuario no tiene acceso a esta consulta de movimientos.');
            }
            $clientId = $this->portal->walletId;
            $this->portal->assertWallet($clientId);
        }
        $filterByClient = $clientId !== null && $clientId > 0 && in_array($view, ['asignados', 'reasignar', 'totales', 'cartera'], true);
        $documentFilters = is_array($documentFilters) ? $documentFilters : [$documentFilters];
        $documentFilters = $view === 'asignados'
            ? array_values(array_unique(array_intersect(
                array_map('strval', $documentFilters),
                ['internal', 'document', 'none']
            )))
            : [];
        if (in_array('document', $documentFilters, true)
            && in_array('none', $documentFilters, true)) {
            $documentFilters = array_values(array_filter(
                $documentFilters,
                static fn (string $filter): bool => $filter !== 'none'
            ));
        }
        $movementTypeFilter = $view === 'asignados'
            && in_array($movementTypeFilter, ['deposit', 'withdrawal'], true)
                ? $movementTypeFilter
                : '';
        if ($movementTypeFilter === 'withdrawal') {
            $documentFilters = array_values(array_filter(
                $documentFilters,
                static fn (string $filter): bool => !in_array($filter, ['document', 'none'], true)
            ));
        } elseif (array_intersect(['document', 'none'], $documentFilters) !== []) {
            $movementTypeFilter = 'deposit';
        }
        $excludedCompanyIds = $view === 'asignados'
            ? array_values(array_unique(array_filter(
                array_map('intval', $excludedCompanyIds),
                static fn (int $id): bool => $id > 0
            )))
            : [];
        $supportsDateRange = in_array($view, ['cartera', 'asignados'], true);
        $dateFrom = $supportsDateRange ? self::dateFilterValue($dateFrom) : '';
        $dateTo = $supportsDateRange ? self::dateFilterValue($dateTo) : '';
        $dateType = $supportsDateRange && in_array($dateType, ['bank', 'assigned'], true)
            ? $dateType
            : 'assigned';
        $dateColumn = $dateType === 'bank' ? 'fecha_banco' : 'fecha_asignacion';
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        $hasAppliedFilter = $filterByClient || $search !== '' || $documentFilters !== []
            || $movementTypeFilter !== '' || $dateFrom !== '' || $dateTo !== ''
            || $excludedCompanyIds !== [];
        [$source, $sort] = $this->source(
            $view,
            $view === 'asignados' || $hasAppliedFilter,
            $documentFilters,
            $movementTypeFilter,
            $includeExportFields
        );
        $columns = array_keys($definition['columns']);
        $searchableColumns = $columns;
        foreach ($definition['columns'] as $column) {
            if (!is_array($column)) {
                continue;
            }
            foreach ((array) ($column['secondary'] ?? []) as $key => $value) {
                $searchableColumns[] = is_int($key) ? (string) $value : (string) $key;
            }
        }
        if (in_array($view, ['sin-asignar', 'asignados'], true)) {
            $searchableColumns = array_merge($searchableColumns, [
                '__descripcion', '__detalle', '__descripcion_detallada', 'detalles',
            ]);
        }
        $searchableColumns = array_values(array_unique($searchableColumns));
        $params = [];
        $conditions = [];
        $amountComparison = null;
        if ($filterByClient) {
            $conditions[] = 'client_id = :client_id';
            $params['client_id'] = $clientId;
        }
        if ($excludedCompanyIds !== []) {
            $companyPlaceholders = [];
            foreach ($excludedCompanyIds as $index => $companyId) {
                $placeholder = 'excluded_company_' . $index;
                $companyPlaceholders[] = ':' . $placeholder;
                $params[$placeholder] = $companyId;
            }
            $conditions[] = 'company_id NOT IN (' . implode(', ', $companyPlaceholders) . ')';
        }
        if ($dateFrom !== '') {
            $conditions[] = $dateColumn . ' >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo !== '') {
            $conditions[] = $dateColumn . ' < DATE_ADD(:date_to, INTERVAL 1 DAY)';
            $params['date_to'] = $dateTo;
        }
        if ($view === 'asignados' && preg_match('/^"([^"]+)"$/D', $search, $quoted)
            && ($clientSearch = trim($quoted[1])) !== '') {
            $conditions[] = "cliente LIKE :client_search ESCAPE '!'";
            $params['client_search'] = '%' . strtr($clientSearch, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        } elseif ($search !== '') {
            $searchColumns = implode(', ', array_map([$this, 'identifier'], $searchableColumns));
            $textSearch = "CONCAT_WS(' ', {$searchColumns}) LIKE :search";
            $amount = self::moneySearchValue($search);
            if ($amount !== null && in_array('monto', $searchableColumns, true)) {
                // Los importes heredados se guardan como DOUBLE y se muestran con dos decimales.
                $amountComparison = $view === 'asignados' && round($amount, 2) === $amount
                    ? 'CAST(`monto` AS DECIMAL(24,2)) = CAST(%s AS DECIMAL(24,2))'
                    : '`monto` = %s';
                $conditions[] = '(' . sprintf($amountComparison, ':search_amount') . " OR {$textSearch})";
                $params['search_amount'] = $amount;
                $params['search_amount_sort'] = $amount;
            } else {
                $conditions[] = $textSearch;
            }
            $params['search'] = '%' . $search . '%';
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $order = $amountComparison !== null
            ? '(' . sprintf($amountComparison, ':search_amount_sort') . ") DESC, {$sort}"
            : $sort;
        return [$source, $where, $params, $order, $hasAppliedFilter];
    }

    public function page(
        string $view,
        array $definition,
        string $search,
        int $page,
        int $perPage = 25,
        ?int $clientId = null,
        array|string $documentFilters = [],
        string $movementTypeFilter = '',
        string $dateFrom = '',
        string $dateTo = '',
        string $dateType = 'assigned',
        array $excludedCompanyIds = []
    ): array {
        [$source, $where, $params, $order, $hasAppliedFilter] = $this->listingQuery(
            $view, $definition, $search, $clientId, $documentFilters,
            $movementTypeFilter, $dateFrom, $dateTo, $dateType, $excludedCompanyIds
        );
        $queryText = 'SELECT * FROM (' . $source . ') movement_data' . $where;
        $supportsFullPagination = in_array($view, ['cartera', 'asignados'], true);
        $showAll = $view === 'sin-asignar'
            || ($supportsFullPagination && $perPage <= 0 && $hasAppliedFilter);
        if (!$showAll) {
            $perPage = $perPage > 0 ? $perPage : 25;
        }
        $page = $showAll ? 1 : max(1, $page);
        $totalExact = false;
        $total = null;
        $lastPage = $page;
        if ($supportsFullPagination && !$showAll) {
            $countQueryText = 'SELECT COUNT(*) FROM (' . $source . ') movement_count' . $where;
            $countParams = $params;
            unset($countParams['search_amount_sort']);
            $countQuery = $this->pdo->prepare($countQueryText);
            $countQuery->execute($countParams);
            $total = (int) $countQuery->fetchColumn();
            $totalExact = true;
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min($page, $lastPage);
        }
        $pageClause = '';
        if (!$showAll) {
            $offset = ($page - 1) * $perPage;
            $fetchLimit = $perPage + 1;
            $pageClause = " LIMIT {$fetchLimit} OFFSET {$offset}";
        }
        $query = $this->pdo->prepare($queryText . " ORDER BY {$order}" . $pageClause);
        $query->execute($params);
        $rows = $query->fetchAll();
        $hasNext = !$showAll && count($rows) > $perPage;
        if ($hasNext) {
            array_pop($rows);
        }
        foreach ($rows as &$row) {
            if (array_key_exists('__detalle', $row)) {
                $row['detalles'] = in_array($view, ['asignados', 'sin-asignar'], true)
                    ? implode(' · ', Movements::uniqueDetailParts(
                        $row['__detalle'],
                        $row['__descripcion_detallada'],
                        $row['__descripcion'],
                    ))
                    : Movements::uniqueDetailText(
                        $row['__detalle'],
                        $row['__descripcion'],
                        $row['__descripcion_detallada'],
                    );
                unset($row['__detalle'], $row['__descripcion'], $row['__descripcion_detallada']);
            }
        }
        unset($row);
        if ($view === 'asignados') {
            $rows = $this->attachPortfolioThirteenInvoices($rows);
        }
        if ($showAll) {
            $total = count($rows);
            $totalExact = true;
            $lastPage = 1;
        } elseif (!$totalExact) {
            $total = count($rows);
            $lastPage = $page + ($hasNext ? 1 : 0);
        }
        return [
            'rows' => $rows, 'total' => $total, 'page' => $page,
            'lastPage' => $lastPage, 'hasNext' => $hasNext, 'totalExact' => $totalExact,
        ];
    }

    public function assignedExportRows(
        string $search,
        ?int $clientId = null,
        array|string $documentFilters = [],
        string $movementTypeFilter = '',
        string $dateFrom = '',
        string $dateTo = '',
        string $dateType = 'assigned',
        array $excludedCompanyIds = []
    ): iterable {
        [$source, $where, $params, $order] = $this->listingQuery(
            'asignados', Movements::get('asignados'), $search, $clientId, $documentFilters,
            $movementTypeFilter, $dateFrom, $dateTo, $dateType, $excludedCompanyIds, includeExportFields: true
        );
        $query = $this->pdo->prepare("SELECT id, client_id, cliente, empresa, monto, tipo_movimiento, banco, cuenta, referencia,
            fecha_banco, fecha_asignacion, fecha_captura, asigno, bank_capture_id, id_factura, id_factura_res,
            __detalle, __descripcion, __descripcion_detallada
            FROM ({$source}) movement_data{$where} ORDER BY {$order}");
        $bufferedOption = class_exists(\Pdo\Mysql::class)
            ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY
            : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        $buffered = $this->pdo->getAttribute($bufferedOption);
        $this->pdo->setAttribute($bufferedOption, false);
        try {
            $query->execute($params);
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $row['monto'] = (float) $row['monto'];
                $row['referencia'] = (string) ($row['referencia'] ?? '');
                $row['id_factura'] = Movements::invoiceDocumentId($row['id_factura']) ?: '';
                $complement = trim((string) $row['id_factura_res']);
                $row['id_factura_res'] = ctype_digit($complement) && (int) $complement > 0 ? (int) $complement : '';
                yield $row;
            }
        } finally {
            $query->closeCursor();
            $this->pdo->setAttribute($bufferedOption, $buffered);
        }
    }

    public function documentCandidates(int $paymentId): array
    {
        $payment = $this->documentAssignmentPayment($paymentId);
        $minimum = max(0, round((float) $payment['amount'] - 10, 2));
        $maximum = round((float) $payment['amount'] + 10, 2);

        $invoiceQuery = $this->pdo->prepare("SELECT f.id, f.fecha, f.fecha_timbrado, f.serie, f.folio,
                f.uuid, f.total_iva AS amount, f.status, f.status_error,
                c.nombre AS client, cc.razon_social AS receiver,
                ABS(f.total_iva - :target) AS difference
            FROM facturas f
            LEFT JOIN clientes c ON c.id = f.nombre
            LEFT JOIN claves_cortas cc ON cc.id = f.id_clave_corta
            WHERE f.razon = :company
              AND f.total_iva BETWEEN :minimum AND :maximum
              AND COALESCE(f.cancelado, 0) = 0
              AND COALESCE(f.desactivado, 0) = 0
              AND f.uuid IS NOT NULL
              AND (f.id_pago IS NULL OR f.id_pago = 0 OR f.id_pago = :payment_owner)
              AND NOT EXISTS (
                  SELECT 1 FROM pagos linked
                  WHERE linked.id <> :payment_link AND linked.id_factura = f.id
              )
            ORDER BY difference ASC, COALESCE(f.fecha_timbrado, f.fecha) DESC, f.id DESC");
        $invoiceQuery->execute([
            'target' => $payment['amount'], 'company' => $payment['company_id'],
            'minimum' => $minimum, 'maximum' => $maximum,
            'payment_owner' => $paymentId, 'payment_link' => $paymentId,
        ]);

        $complementQuery = $this->pdo->prepare("SELECT fc.id, fc.fecha, DATE(fc.fecha_pago) AS payment_date,
                fc.serie, fc.folio, fc.uuid, fc.total_factura AS amount,
                fc.status, fc.status_error, c.nombre AS client,
                cc.razon_social AS receiver,
                ABS(fc.total_factura - :target) AS difference
            FROM facturas_complementos fc
            LEFT JOIN clientes c ON c.id = fc.nombre
            LEFT JOIN claves_cortas cc ON cc.id = fc.id_clave_corta
            WHERE fc.razon = :company
              AND fc.total_factura BETWEEN :minimum AND :maximum
              AND UPPER(COALESCE(fc.status, '')) <> 'CANCELADO'
              AND (fc.id_pago IS NULL OR fc.id_pago = 0 OR fc.id_pago = :payment_owner)
              AND NOT EXISTS (
                  SELECT 1 FROM pagos linked
                  WHERE linked.id <> :payment_link
                    AND TRIM(COALESCE(linked.id_factura_res, '')) = CAST(fc.id AS CHAR)
              )
            ORDER BY difference ASC, COALESCE(DATE(fc.fecha_pago), fc.fecha) DESC, fc.id DESC");
        $complementQuery->execute([
            'target' => $payment['amount'], 'company' => $payment['company_id'],
            'minimum' => $minimum, 'maximum' => $maximum,
            'payment_owner' => $paymentId, 'payment_link' => $paymentId,
        ]);

        $invoices = $invoiceQuery->fetchAll();
        $complements = $complementQuery->fetchAll();
        foreach ([&$invoices, &$complements] as &$documents) {
            foreach ($documents as &$document) {
                $document['id'] = (int) $document['id'];
                $document['amount'] = round((float) $document['amount'], 2);
                $document['difference'] = round((float) $document['difference'], 2);
            }
            unset($document);
        }
        unset($documents);

        return [
            'payment' => $payment,
            'minimum' => $minimum,
            'maximum' => $maximum,
            'invoices' => $invoices,
            'complements' => $complements,
        ];
    }

    public function companiesForFilter(): array
    {
        $walletId = $this->portal?->walletId;
        $scope = $walletId === null ? '' : " AND EXISTS (
            SELECT 1 FROM pagos p LEFT JOIN captura c ON c.id = p.id_captura
            WHERE p.nombre = :wallet AND p.status = 'asignado' AND COALESCE(c.razon, p.empresa) = e.id
        )";
        $query = $this->pdo->prepare("SELECT e.id, e.razon FROM empresas e
            WHERE e.comodin = 0 AND e.id <> 99{$scope} ORDER BY e.razon ASC, e.id ASC");
        $query->execute($walletId === null ? [] : ['wallet' => $walletId]);
        return $query->fetchAll();
    }

    public static function markStpForReturn(PDO $pdo, int $orderId, int $operatorId): void
    {
        if ($orderId <= 0) {
            throw new RuntimeException('La orden STP seleccionada no es válida.');
        }

        self::assertAdministrator($pdo, $operatorId);
        $cepAllowsReturn = "LOWER(COALESCE(cep, '')) NOT LIKE '%banxico%'";
        $update = $pdo->prepare("UPDATE pre_ejecuta_plantilla
            SET estado = 'D', causa_devolucion = :cause WHERE id = :id AND {$cepAllowsReturn}");
        $update->execute([
            'id' => $orderId,
            'cause' => 'Saldo retornado por sistema (' . $operatorId . ')',
        ]);
        if ($update->rowCount() === 0) {
            $order = $pdo->prepare("SELECT ({$cepAllowsReturn}) FROM pre_ejecuta_plantilla WHERE id = :id");
            $order->execute(['id' => $orderId]);
            $allowsReturn = $order->fetchColumn();
            if ($allowsReturn === false) {
                throw new RuntimeException('La orden STP seleccionada ya no existe.');
            }
            if (!(bool) $allowsReturn) {
                throw new RuntimeException('No se puede tramitar la devolución de una orden con CEP de Banxico.');
            }
        }
    }

    public function markWithoutDocument(int $paymentId, int $operatorId): array
    {
        if ($paymentId <= 0) {
            throw new RuntimeException('El movimiento seleccionado no es válido.');
        }

        return $this->transaction(function () use ($paymentId, $operatorId): array {
            self::assertAdministrator($this->pdo, $operatorId);
            if (!Movements::allowsNoDocumentOperator($operatorId)) {
                throw new RuntimeException('Tu usuario no está autorizado para marcar movimientos sin documento.');
            }
            $payment = $this->paymentForUpdate($paymentId);
            if (in_array($payment['nombre'] ?? null, [null, '', '0', 0], true)
                || mb_strtolower(trim((string) ($payment['status'] ?? '')), 'UTF-8') !== 'asignado') {
                throw new RuntimeException('Solo se pueden marcar movimientos que continúan asignados.');
            }
            if (strcasecmp(trim((string) ($payment['tipo_movimiento'] ?? '')), 'Retiro') === 0) {
                throw new RuntimeException('Los retiros no admiten acciones de documentación.');
            }
            if ((int) ($payment['id_factura'] ?? 0) === 2) {
                throw new RuntimeException('El movimiento ya está marcado como que no requiere documento.');
            }
            if (Movements::invoiceDocumentId($payment['id_factura'] ?? null) > 0
                || self::positiveIntegerReference($payment['id_factura_res'] ?? null) > 0) {
                throw new RuntimeException('El movimiento ya tiene un documento relacionado.');
            }

            $update = $this->pdo->prepare("UPDATE pagos
                SET id_factura = 2, fecha_asig_factura = NOW(), usuario_asigna_fac = :operator
                WHERE id = :payment
                  AND nombre IS NOT NULL AND TRIM(CAST(nombre AS CHAR)) NOT IN ('', '0')
                  AND LOWER(TRIM(COALESCE(status, ''))) = 'asignado'
                  AND LOWER(TRIM(COALESCE(tipo_movimiento, ''))) <> 'retiro'
                  AND COALESCE(id_factura, 0) <= 0");
            $update->execute(['operator' => $operatorId, 'payment' => $paymentId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('El movimiento cambió mientras se procesaba. Actualiza el listado e inténtalo nuevamente.');
            }

            $this->audit('without_document', $operatorId, $paymentId, [
                'previousInvoiceId' => $payment['id_factura'] ?? null,
                'previousComplementId' => $payment['id_factura_res'] ?? null,
                'marker' => 2,
            ]);
            GeneralLog::record($this->pdo, $operatorId, 'Movimientos asignados',
                'Marcó el movimiento #' . $paymentId . ' como que no requiere documento.');

            return ['paymentId' => $paymentId];
        });
    }

    public function assignDocument(int $paymentId, string $documentType, int $documentId, int $operatorId): array
    {
        if (!in_array($documentType, ['invoice', 'complement'], true) || $documentId <= 0) {
            throw new RuntimeException('Selecciona una factura o complemento válido.');
        }

        return $this->transaction(function () use ($paymentId, $documentType, $documentId, $operatorId): array {
            $this->assertOperator($operatorId);
            $payment = $this->documentAssignmentPayment($paymentId, true);
            $table = $documentType === 'invoice' ? 'facturas' : 'facturas_complementos';
            $amountColumn = $documentType === 'invoice' ? 'total_iva' : 'total_factura';
            $cancellationCondition = $documentType === 'invoice'
                ? 'COALESCE(cancelado, 0) = 0 AND COALESCE(desactivado, 0) = 0 AND uuid IS NOT NULL'
                : "UPPER(COALESCE(status, '')) <> 'CANCELADO'";
            $documentQuery = $this->pdo->prepare("SELECT id, {$amountColumn} AS amount, razon, id_pago
                FROM {$table}
                WHERE id = :id AND {$cancellationCondition}
                FOR UPDATE");
            $documentQuery->execute(['id' => $documentId]);
            $document = $documentQuery->fetch();
            if (!$document) {
                throw new RuntimeException('El documento seleccionado ya no está disponible.');
            }
            if ((int) $document['razon'] !== (int) $payment['company_id']) {
                throw new RuntimeException('El documento no pertenece a la misma empresa del movimiento.');
            }
            $difference = round(abs((float) $document['amount'] - (float) $payment['amount']), 2);
            if ($difference > 10.00001) {
                throw new RuntimeException('El monto del documento está fuera de la tolerancia permitida de ±$10.00.');
            }
            if ((int) ($document['id_pago'] ?? 0) > 0 && (int) $document['id_pago'] !== $paymentId) {
                throw new RuntimeException('El documento ya está relacionado con otro movimiento.');
            }

            if ($documentType === 'invoice') {
                $used = $this->pdo->prepare('SELECT id FROM pagos WHERE id <> :payment AND id_factura = :document LIMIT 1 FOR UPDATE');
                $used->execute(['payment' => $paymentId, 'document' => $documentId]);
            } else {
                $used = $this->pdo->prepare("SELECT id FROM pagos
                    WHERE id <> :payment
                      AND TRIM(COALESCE(id_factura_res, '')) = :document
                    LIMIT 1 FOR UPDATE");
                $used->execute(['payment' => $paymentId, 'document' => (string) $documentId]);
            }
            if ($used->fetchColumn()) {
                throw new RuntimeException('El documento ya está asignado a otro movimiento.');
            }

            if ($documentType === 'invoice') {
                $update = $this->pdo->prepare('UPDATE pagos
                    SET id_factura = :document, id_factura_res = NULL,
                        fecha_asig_factura = NOW(), usuario_asigna_fac = :operator
                    WHERE id = :payment');
            } else {
                $update = $this->pdo->prepare('UPDATE pagos
                    SET id_factura = NULL, id_factura_res = :document,
                        fecha_asig_factura = NOW(), usuario_asigna_fac = :operator
                    WHERE id = :payment');
            }
            $update->execute(['document' => $documentId, 'operator' => $operatorId, 'payment' => $paymentId]);
            $this->pdo->prepare("UPDATE {$table} SET id_pago = :payment WHERE id = :document")
                ->execute(['payment' => $paymentId, 'document' => $documentId]);
            $this->audit('document_assign', $operatorId, $paymentId, [
                'type' => $documentType,
                'documentId' => $documentId,
                'paymentAmount' => $payment['amount'],
                'documentAmount' => round((float) $document['amount'], 2),
                'difference' => $difference,
                'companyId' => $payment['company_id'],
            ]);

            return [
                'paymentId' => $paymentId,
                'documentId' => $documentId,
                'documentType' => $documentType,
            ];
        });
    }

    private function documentAssignmentPayment(int $paymentId, bool $forUpdate = false): array
    {
        if ($paymentId <= 0) {
            throw new RuntimeException('El movimiento seleccionado no es válido.');
        }
        $query = $this->pdo->prepare("SELECT p.id, ABS(p.monto) AS amount, p.tipo_movimiento,
                p.id_factura, p.id_factura_res, p.status,
                CAST(p.nombre AS UNSIGNED) AS client_id,
                CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED) AS company_id,
                cl.nombre AS client, e.razon AS company,
                COALESCE(NULLIF(p.fecha_banco, ''), p.fecha_operacion, p.fecha_asignacion, p.fecha_captura) AS movement_date,
                p.detalle, p.descripcion
            FROM pagos p
            LEFT JOIN captura ca ON ca.id = p.id_captura
            LEFT JOIN clientes cl ON cl.id = CAST(p.nombre AS UNSIGNED)
            LEFT JOIN empresas e ON e.id = CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED)
            WHERE p.id = :id
              AND p.status = 'asignado'
              AND p.tipo_movimiento <> 'Abono por comisión'
              AND p.banco <> 'STP' AND p.banco <> '99'
            LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
        $query->execute(['id' => $paymentId]);
        $payment = $query->fetch();
        if (!$payment) {
            throw new RuntimeException('El movimiento ya no está asignado o no está disponible.');
        }
        if (strcasecmp(trim((string) $payment['tipo_movimiento']), 'Retiro') === 0) {
            throw new RuntimeException('Los retiros no se pueden relacionar con documentos.');
        }
        if ((int) ($payment['id_factura'] ?? 0) === 2) {
            throw new RuntimeException('El movimiento está marcado como que no requiere documento.');
        }
        if (Movements::invoiceDocumentId($payment['id_factura'] ?? null) > 0
            || self::positiveIntegerReference($payment['id_factura_res'] ?? null) > 0) {
            throw new RuntimeException('El movimiento ya tiene una factura o complemento relacionado.');
        }
        if ((int) $payment['company_id'] <= 0 || trim((string) ($payment['company'] ?? '')) === '') {
            throw new RuntimeException('El movimiento no tiene una empresa válida para buscar documentos.');
        }
        $payment['id'] = (int) $payment['id'];
        $payment['amount'] = round((float) $payment['amount'], 2);
        $payment['client_id'] = (int) $payment['client_id'];
        $payment['company_id'] = (int) $payment['company_id'];
        return $payment;
    }

    /**
     * Relaciona los movimientos visibles de la cartera 13 con facturas de esa
     * misma cartera y monto, sin ejecutar una consulta por cada movimiento.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function attachPortfolioThirteenInvoices(array $rows): array
    {
        $targetRows = [];
        foreach ($rows as &$row) {
            if ((int) ($row['client_id'] ?? 0) !== 13 || (int) ($row['id_factura'] ?? 0) === 2) {
                continue;
            }
            $linkedInvoiceId = (int) ($row['id_factura'] ?? 0);
            if ($linkedInvoiceId > 0) {
                $row['matched_invoice_id'] = $linkedInvoiceId;
                $row['matched_invoice_count'] = 1;
                continue;
            }
            if (abs((float) ($row['monto'] ?? 0)) > 0.005) {
                $targetRows[] = $row;
            }
        }
        unset($row);
        if ($targetRows === []) {
            return $rows;
        }

        $amounts = [];
        foreach ($targetRows as $row) {
            $key = number_format(round((float) $row['monto'], 2), 2, '.', '');
            $amounts[$key] = (float) $key;
        }
        $placeholders = implode(',', array_fill(0, count($amounts), '?'));
        $query = $this->pdo->prepare("SELECT f.id, f.id_pago, f.razon AS company_id,
                f.total_iva, f.serie, f.folio, f.uuid, f.metodo_pago, f.fecha
            FROM facturas f
            INNER JOIN (
                SELECT MAX(id) AS id
                FROM facturas
                WHERE nombre = 13 AND total_iva IN ({$placeholders})
                GROUP BY total_iva, razon
            ) latest ON latest.id = f.id
            ORDER BY f.id DESC");
        $query->execute(array_values($amounts));

        $byAmount = [];
        foreach ($query->fetchAll() as $invoice) {
            $key = number_format(round((float) $invoice['total_iva'], 2), 2, '.', '');
            $byAmount[$key][] = $invoice;
        }

        foreach ($rows as &$row) {
            if ((int) ($row['client_id'] ?? 0) !== 13 || (int) ($row['id_factura'] ?? 0) === 2) {
                continue;
            }
            $key = number_format(round((float) ($row['monto'] ?? 0), 2), 2, '.', '');
            $candidates = $byAmount[$key] ?? [];
            if ($candidates === []) {
                continue;
            }
            $linkedInvoiceId = (int) ($row['id_factura'] ?? 0);
            $paymentId = (int) ($row['id'] ?? 0);
            $companyId = (int) ($row['company_id'] ?? 0);
            $match = null;
            foreach ($candidates as $candidate) {
                if ($linkedInvoiceId > 0 && (int) $candidate['id'] === $linkedInvoiceId) {
                    $match = $candidate;
                    break;
                }
            }
            if ($match === null) {
                foreach ($candidates as $candidate) {
                    if ($paymentId > 0 && (int) ($candidate['id_pago'] ?? 0) === $paymentId) {
                        $match = $candidate;
                        break;
                    }
                }
            }
            if ($match === null && $companyId > 0) {
                foreach ($candidates as $candidate) {
                    if ((int) ($candidate['company_id'] ?? 0) === $companyId) {
                        $match = $candidate;
                        break;
                    }
                }
            }
            $match ??= $candidates[0];
            $row['matched_invoice_id'] = (int) $match['id'];
            $row['matched_invoice_folio'] = trim((string) ($match['serie'] ?? '') . (string) ($match['folio'] ?? ''));
            $row['matched_invoice_uuid'] = trim((string) ($match['uuid'] ?? ''));
            $row['matched_invoice_count'] = 1;
        }
        unset($row);

        return $rows;
    }

    public function clients(): array
    {
        return $this->pdo->query("SELECT id, nombre FROM clientes WHERE COALESCE(activo, 1) = 1 ORDER BY nombre")->fetchAll();
    }

    public function client(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT id, nombre FROM clientes WHERE id = :id');
        $query->execute(['id' => $id]);
        $client = $query->fetch();
        return $client ?: null;
    }

    public function assign(int $paymentId, int $clientId, int $operatorId): array
    {
        return $this->transaction(function () use ($paymentId, $clientId, $operatorId): array {
            return $this->assignInternal($paymentId, $clientId, $operatorId);
        });
    }

    public function assignWithinTransaction(int $paymentId, int $clientId, int $operatorId): array
    {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('La asignación de captura requiere una transacción activa.');
        }
        return $this->assignInternal($paymentId, $clientId, $operatorId);
    }

    public function previewCaptureAssignments(array $movements): array
    {
        if (count($movements) > 500) {
            throw new RuntimeException('No se pueden calcular más de 500 movimientos por captura.');
        }

        $iva = (float) ($this->pdo->query('SELECT iva FROM configuracion ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 16);
        $clientQuery = $this->pdo->prepare(
            'SELECT id, nombre, empresa, comision, esquema_comision,
                    1_subcomision AS sub_1, 2_subcomision AS sub_2, 3_subcomision AS sub_3, 4_subcomision AS sub_4,
                    porc_1_subcomision AS pct_1, porc_2_subcomision AS pct_2,
                    porc_3_subcomision AS pct_3, porc_4_subcomision AS pct_4
             FROM clientes WHERE id = :id'
        );

        $rows = [];
        $recipientIds = [1];
        foreach ($movements as $movement) {
            $clientId = (int) ($movement['clientId'] ?? 0);
            $amount = round((float) ($movement['amount'] ?? 0), 6);
            $movementType = (string) ($movement['type'] ?? '');
            if ($clientId <= 0 || $amount <= 0 || !in_array($movementType, ['Deposito', 'Retiro'], true)) {
                continue;
            }
            $clientQuery->execute(['id' => $clientId]);
            $client = $clientQuery->fetch();
            if (!$client) {
                throw new RuntimeException('La cartera #' . $clientId . ' asociada por clave corta no existe.');
            }

            $calculation = $this->calculate($amount, $movementType, $client, $iva);
            $commissions = [];
            foreach ($calculation['subcommissions'] as $commission) {
                $recipientIds[] = $commission['clientId'];
                $commissions[] = [
                    'recipientId' => $commission['clientId'],
                    'type' => 'Subcomisión',
                    'rate' => $commission['rate'],
                    'amount' => $commission['amount'],
                ];
            }
            if ($calculation['houseCommission'] > 0) {
                $commissions[] = [
                    'recipientId' => 1,
                    'type' => 'Comisión principal',
                    'rate' => (float) ($client['comision'] ?? 0),
                    'amount' => $calculation['houseCommission'],
                ];
            }

            $recipientIds[] = $clientId;
            $rows[] = [
                'sourceIndex' => (int) ($movement['sourceIndex'] ?? 0),
                'amount' => $amount,
                'movementType' => $movementType,
                'clientId' => $clientId,
                'clientName' => (string) $client['nombre'],
                'scheme' => $calculation['scheme'],
                'mainCredit' => $calculation['mainCredit'],
                'commissions' => $commissions,
                'commissionTotal' => round(array_sum(array_column($commissions, 'amount')), 6),
            ];
        }

        $names = [];
        $recipientIds = array_values(array_unique(array_filter(array_map('intval', $recipientIds))));
        if ($recipientIds !== []) {
            $query = $this->pdo->prepare('SELECT id, nombre FROM clientes WHERE id IN (' . implode(',', array_fill(0, count($recipientIds), '?')) . ')');
            $query->execute($recipientIds);
            foreach ($query->fetchAll() as $recipient) {
                $names[(int) $recipient['id']] = (string) $recipient['nombre'];
            }
        }

        $distributed = [];
        foreach ($rows as &$row) {
            foreach ($row['commissions'] as &$commission) {
                $recipientId = (int) $commission['recipientId'];
                $commission['recipientName'] = $names[$recipientId] ?? 'Cartera #' . $recipientId;
                if (!isset($distributed[$recipientId])) {
                    $distributed[$recipientId] = [
                        'recipientId' => $recipientId,
                        'recipientName' => $commission['recipientName'],
                        'amount' => 0.0,
                    ];
                }
                $distributed[$recipientId]['amount'] += (float) $commission['amount'];
            }
            unset($commission);
        }
        unset($row);
        foreach ($distributed as &$recipient) {
            $recipient['amount'] = round((float) $recipient['amount'], 6);
        }
        unset($recipient);

        return [
            'movementCount' => count($rows),
            'commissionCount' => array_sum(array_map(static fn (array $row): int => count($row['commissions']), $rows)),
            'commissionTotal' => round(array_sum(array_column($rows, 'commissionTotal')), 6),
            'rows' => $rows,
            'distributed' => array_values($distributed),
        ];
    }

    public function previewAssignments(array $assignments): array
    {
        $assignments = $this->normalizeAssignments($assignments);
        $iva = (float) ($this->pdo->query('SELECT iva FROM configuracion ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 16);
        $paymentQuery = $this->pdo->prepare('SELECT * FROM pagos WHERE id = :id');
        $clientQuery = $this->pdo->prepare(
            'SELECT id, nombre, empresa, comision, esquema_comision,
                    1_subcomision AS sub_1, 2_subcomision AS sub_2, 3_subcomision AS sub_3, 4_subcomision AS sub_4,
                    porc_1_subcomision AS pct_1, porc_2_subcomision AS pct_2,
                    porc_3_subcomision AS pct_3, porc_4_subcomision AS pct_4
             FROM clientes WHERE id = :id'
        );

        $rows = [];
        $recipientIds = [1];
        foreach ($assignments as $paymentId => $clientId) {
            $paymentQuery->execute(['id' => $paymentId]);
            $payment = $paymentQuery->fetch();
            if (!$payment) {
                throw new RuntimeException("El movimiento #{$paymentId} no existe.");
            }
            $this->assertAssignable($payment);

            $clientQuery->execute(['id' => $clientId]);
            $client = $clientQuery->fetch();
            if (!$client) {
                throw new RuntimeException("La cartera seleccionada para el movimiento #{$paymentId} no existe.");
            }

            $calculation = $this->calculate((float) $payment['monto'], (string) $payment['tipo_movimiento'], $client, $iva);
            $commissions = [];
            foreach ($calculation['subcommissions'] as $commission) {
                $recipientIds[] = $commission['clientId'];
                $commissions[] = [
                    'recipientId' => $commission['clientId'], 'type' => 'Subcomisión',
                    'rate' => $commission['rate'], 'amount' => $commission['amount'],
                ];
            }
            if ($calculation['houseCommission'] > 0) {
                $commissions[] = [
                    'recipientId' => 1, 'type' => 'Comisión principal',
                    'rate' => (float) ($client['comision'] ?? 0), 'amount' => $calculation['houseCommission'],
                ];
            }

            $recipientIds[] = $clientId;
            $rows[] = [
                'paymentId' => $paymentId,
                'amount' => (float) $payment['monto'],
                'movementType' => (string) $payment['tipo_movimiento'],
                'clientId' => $clientId,
                'clientName' => (string) $client['nombre'],
                'scheme' => $calculation['scheme'],
                'mainCredit' => $calculation['mainCredit'],
                'commissions' => $commissions,
                'commissionTotal' => round(array_sum(array_column($commissions, 'amount')), 6),
            ];
        }

        $names = [];
        $recipientIds = array_values(array_unique(array_map('intval', $recipientIds)));
        if ($recipientIds !== []) {
            $query = $this->pdo->prepare('SELECT id, nombre FROM clientes WHERE id IN (' . implode(',', array_fill(0, count($recipientIds), '?')) . ')');
            $query->execute($recipientIds);
            foreach ($query->fetchAll() as $recipient) {
                $names[(int) $recipient['id']] = (string) $recipient['nombre'];
            }
        }

        $distributed = [];
        foreach ($rows as &$row) {
            foreach ($row['commissions'] as &$commission) {
                $recipientId = (int) $commission['recipientId'];
                $commission['recipientName'] = $names[$recipientId] ?? "Cartera #{$recipientId}";
                if (!isset($distributed[$recipientId])) {
                    $distributed[$recipientId] = ['recipientId' => $recipientId, 'recipientName' => $commission['recipientName'], 'amount' => 0.0];
                }
                $distributed[$recipientId]['amount'] += (float) $commission['amount'];
            }
            unset($commission);
        }
        unset($row);
        foreach ($distributed as &$recipient) {
            $recipient['amount'] = round($recipient['amount'], 6);
        }
        unset($recipient);

        return [
            'movementCount' => count($rows),
            'commissionCount' => array_sum(array_map(static fn (array $row): int => count($row['commissions']), $rows)),
            'commissionTotal' => round(array_sum(array_column($rows, 'commissionTotal')), 6),
            'rows' => $rows,
            'distributed' => array_values($distributed),
        ];
    }

    public function assignBatch(array $assignments, int $operatorId): array
    {
        $assignments = $this->normalizeAssignments($assignments);

        return $this->transaction(function () use ($assignments, $operatorId): array {
            $this->assertOperator($operatorId);
            $results = [];
            foreach ($assignments as $paymentId => $clientId) {
                $results[] = $this->assignInternal($paymentId, $clientId, $operatorId);
            }

            return [
                'movements' => count($results),
                'commissions' => array_sum(array_column($results, 'commissions')),
            ];
        });
    }

    public function unassign(int $paymentId, int $operatorId): array
    {
        if ($this->portal !== null) {
            throw new RuntimeException('Tu usuario no puede desasignar movimientos.');
        }
        return $this->transaction(function () use ($paymentId, $operatorId): array {
            return $this->unassignInternal($paymentId, $operatorId);
        });
    }

    public function reassign(int $paymentId, int $clientId, int $operatorId): array
    {
        return $this->transaction(function () use ($paymentId, $clientId, $operatorId): array {
            $removed = $this->unassignInternal($paymentId, $operatorId);
            $assigned = $this->assignInternal($paymentId, $clientId, $operatorId);
            $assigned['removedCommissions'] = $removed['removedCommissions'];
            return $assigned;
        });
    }

    public function createTransfer(int $originId, int $destinationId, float $amount, string $detail, int $operatorId): array
    {
        if ($originId <= 0 || $destinationId <= 0 || $originId === $destinationId) {
            throw new RuntimeException('Selecciona dos carteras diferentes.');
        }
        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('El monto del traspaso debe ser mayor que cero.');
        }
        $detail = trim($detail);
        if ($detail === '') {
            throw new RuntimeException('El detalle del traspaso es obligatorio.');
        }

        return $this->transferTransaction(function () use ($originId, $destinationId, $amount, $detail, $operatorId): array {
            $this->lockClients([$originId, $destinationId]);
            $this->assertOperator($operatorId);
            $date = date('Y-m-d');
            $originBalance = $this->balance($originId) - $amount;
            $destinationBalance = $this->balance($destinationId) + $amount;

            $insert = $this->pdo->prepare(
                "INSERT INTO pagos
                (nombre, monto, factura, empresa, status, fecha_asignacion, fecha_captura,
                 tipo_movimiento, saldo_acreditable, banco, saldo, usuario_registra, fecha_banco,
                 detalle, nombre_corto, tipo_captura, descripcion, origen_traspaso,
                 destino_traspaso, cliente_origen_comision, usuario_asigna_fac)
                VALUES
                (:client, :amount, 'NA', '99', 'asignado', :assigned_at, :captured_at,
                 :movement_type, :credit, '99', :balance, :operator, :bank_date,
                 :detail, '99', 'Manual', 'Traspaso', :origin, :destination,
                 :commission_origin, :operator_assign)"
            );

            $insert->execute([
                'client' => $destinationId, 'amount' => $amount, 'assigned_at' => $date,
                'captured_at' => $date, 'movement_type' => 'Deposito', 'credit' => $amount,
                'balance' => $destinationBalance, 'operator' => $operatorId, 'bank_date' => $date,
                'detail' => $detail, 'origin' => $originId, 'destination' => $destinationId,
                'commission_origin' => $originId, 'operator_assign' => $operatorId,
            ]);
            $entryId = (int) $this->pdo->lastInsertId();

            $insert->execute([
                'client' => $originId, 'amount' => -$amount, 'assigned_at' => $date,
                'captured_at' => $date, 'movement_type' => 'Retiro', 'credit' => -$amount,
                'balance' => $originBalance, 'operator' => $operatorId, 'bank_date' => $date,
                'detail' => $detail, 'origin' => $originId, 'destination' => $destinationId,
                'commission_origin' => $destinationId, 'operator_assign' => $operatorId,
            ]);
            $exitId = (int) $this->pdo->lastInsertId();

            $link = $this->pdo->prepare('INSERT INTO s14_traspaso_links (pago_entrada_id, pago_salida_id) VALUES (:entry, :exit)');
            $link->execute(['entry' => $entryId, 'exit' => $exitId]);
            $this->audit('transfer_create', $operatorId, $entryId, ['exitId' => $exitId, 'amount' => $amount, 'origin' => $originId, 'destination' => $destinationId]);

            return ['entryId' => $entryId, 'exitId' => $exitId];
        });
    }

    public function deleteTransfer(int $entryId, int $operatorId): array
    {
        return $this->transferTransaction(function () use ($entryId, $operatorId): array {
            $this->assertOperator($operatorId);
            $entry = $this->paymentForUpdate($entryId);
            if (($entry['descripcion'] ?? '') !== 'Traspaso' || ($entry['tipo_movimiento'] ?? '') !== 'Deposito') {
                throw new RuntimeException('El movimiento seleccionado no es la entrada de un traspaso.');
            }

            $link = $this->pdo->prepare('SELECT pago_salida_id FROM s14_traspaso_links WHERE pago_entrada_id = :id FOR UPDATE');
            $link->execute(['id' => $entryId]);
            $exitId = (int) ($link->fetchColumn() ?: 0);
            if ($exitId === 0) {
                $fallback = $this->pdo->prepare(
                    "SELECT id FROM pagos
                     WHERE descripcion = 'Traspaso' AND tipo_movimiento = 'Retiro'
                       AND origen_traspaso <=> :origin AND destino_traspaso <=> :destination
                       AND fecha_asignacion <=> :assigned_at AND detalle <=> :detail
                       AND ABS(monto + :amount) < 0.00001
                     ORDER BY ABS(id - :entry_id) LIMIT 1 FOR UPDATE"
                );
                $fallback->execute([
                    'origin' => $entry['origen_traspaso'], 'destination' => $entry['destino_traspaso'],
                    'assigned_at' => $entry['fecha_asignacion'], 'detail' => $entry['detalle'],
                    'amount' => abs((float) $entry['monto']), 'entry_id' => $entryId,
                ]);
                $exitId = (int) ($fallback->fetchColumn() ?: 0);
            }
            if ($exitId === 0) {
                throw new RuntimeException('No se encontró la salida compensatoria; no se eliminó ningún movimiento.');
            }

            $delete = $this->pdo->prepare('DELETE FROM pagos WHERE id IN (:entry, :exit)');
            $delete->execute(['entry' => $entryId, 'exit' => $exitId]);
            $this->pdo->prepare('DELETE FROM s14_traspaso_links WHERE pago_entrada_id = :id')->execute(['id' => $entryId]);
            $this->audit('transfer_delete', $operatorId, $entryId, ['exitId' => $exitId, 'entry' => $entry]);

            return ['entryId' => $entryId, 'exitId' => $exitId];
        });
    }

    private function assignInternal(int $paymentId, int $clientId, int $operatorId): array
    {
        $payment = $this->paymentForUpdate($paymentId);
        $this->assertOperator($operatorId);
        $this->assertAssignable($payment);

        $clientQuery = $this->pdo->prepare(
            'SELECT id, nombre, empresa, comision, esquema_comision,
                    1_subcomision AS sub_1, 2_subcomision AS sub_2, 3_subcomision AS sub_3, 4_subcomision AS sub_4,
                    porc_1_subcomision AS pct_1, porc_2_subcomision AS pct_2,
                    porc_3_subcomision AS pct_3, porc_4_subcomision AS pct_4
             FROM clientes WHERE id = :id FOR UPDATE'
        );
        $clientQuery->execute(['id' => $clientId]);
        $client = $clientQuery->fetch();
        if (!$client) {
            throw new RuntimeException('La cartera seleccionada no existe.');
        }

        $iva = (float) ($this->pdo->query('SELECT iva FROM configuracion ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 16);
        $calculation = $this->calculate((float) $payment['monto'], (string) $payment['tipo_movimiento'], $client, $iva);
        $recipientIds = [$clientId, 1];
        foreach ($calculation['subcommissions'] as $commission) {
            $recipientIds[] = $commission['clientId'];
        }
        $this->lockClients($recipientIds);

        $date = date('Y-m-d');
        $newBalance = $this->balance($clientId) + $calculation['mainCredit'];
        $update = $this->pdo->prepare(
            "UPDATE pagos SET status = 'asignado', fecha_asignacion = :date,
             saldo_acreditable = :credit, saldo = :balance, nombre = :client,
             usuario_asigna_fac = :operator WHERE id = :id"
        );
        $update->execute([
            'date' => $date, 'credit' => $calculation['mainCredit'], 'balance' => $newBalance,
            'client' => $clientId, 'operator' => $operatorId, 'id' => $paymentId,
        ]);

        $commissionIds = [];
        foreach ($calculation['subcommissions'] as $commission) {
            $commissionIds[] = $this->insertCommission($payment, $clientId, $commission['clientId'], $commission['amount'], $operatorId, $date);
        }
        if ($calculation['houseCommission'] > 0) {
            $commissionIds[] = $this->insertCommission($payment, $clientId, 1, $calculation['houseCommission'], $operatorId, $date);
        }

        if ($commissionIds !== []) {
            $link = $this->pdo->prepare('INSERT INTO s14_movimiento_comision_links (pago_origen_id, pago_comision_id) VALUES (:origin, :commission)');
            foreach ($commissionIds as $commissionId) {
                $link->execute(['origin' => $paymentId, 'commission' => $commissionId]);
            }
        }
        $this->audit('assign', $operatorId, $paymentId, ['clientId' => $clientId, 'calculation' => $calculation, 'commissionIds' => $commissionIds]);

        return [
            'paymentId' => $paymentId,
            'clientId' => $clientId,
            'commissions' => count($commissionIds),
            'commissionTotal' => round((float) $calculation['houseCommission']
                + array_sum(array_column($calculation['subcommissions'], 'amount')), 6),
            'credit' => $calculation['mainCredit'],
        ];
    }

    private function normalizeAssignments(array $assignments): array
    {
        $normalized = [];
        foreach ($assignments as $paymentId => $clientId) {
            $paymentId = (int) $paymentId;
            $clientId = (int) $clientId;
            if ($paymentId > 0 && $clientId > 0) {
                $normalized[$paymentId] = $clientId;
            }
        }
        if ($normalized === []) {
            throw new RuntimeException('Selecciona una cartera para al menos un movimiento antes de continuar.');
        }
        if (count($normalized) > 100) {
            throw new RuntimeException('No se pueden asignar más de 100 movimientos en una sola operación.');
        }
        return $normalized;
    }

    private function assertAssignable(array $payment): void
    {
        if (!in_array($payment['nombre'], [null, '', '0', 0], true)) {
            throw new RuntimeException('El movimiento #' . (int) $payment['id'] . ' ya está asignado. Actualiza el listado e inténtalo nuevamente.');
        }
        if (($payment['descripcion'] ?? '') === 'Traspaso' || str_starts_with((string) $payment['tipo_movimiento'], 'Abono por comisi')) {
            throw new RuntimeException('El movimiento #' . (int) $payment['id'] . ' no admite asignación manual.');
        }
    }

    private function unassignInternal(int $paymentId, int $operatorId): array
    {
        $payment = $this->paymentForUpdate($paymentId);
        $this->assertOperator($operatorId);
        if (in_array($payment['nombre'], [null, '', '0', 0], true)) {
            throw new RuntimeException('El movimiento ya está sin asignar.');
        }
        if (($payment['descripcion'] ?? '') === 'Traspaso' || str_starts_with((string) $payment['tipo_movimiento'], 'Abono por comisi')) {
            throw new RuntimeException('Este movimiento debe revertirse desde su flujo de origen.');
        }

        $linked = $this->pdo->prepare('SELECT pago_comision_id FROM s14_movimiento_comision_links WHERE pago_origen_id = :id FOR UPDATE');
        $linked->execute(['id' => $paymentId]);
        $commissionIds = array_map('intval', $linked->fetchAll(PDO::FETCH_COLUMN));

        if ($commissionIds === []) {
            $fallback = $this->pdo->prepare(
                "SELECT id FROM pagos
                 WHERE monto = :amount AND fecha_asignacion <=> :assigned_at
                   AND tipo_movimiento LIKE 'Abono por comisi%'
                   AND id_captura <=> :capture_id
                   AND cliente_origen_comision <=> :origin_client
                   AND detalle = 'Abono de porcentaje por comision'
                 FOR UPDATE"
            );
            $fallback->execute([
                'amount' => $payment['monto'], 'assigned_at' => $payment['fecha_asignacion'],
                'capture_id' => $payment['id_captura'], 'origin_client' => $payment['nombre'],
            ]);
            $commissionIds = array_map('intval', $fallback->fetchAll(PDO::FETCH_COLUMN));
        }

        if ($commissionIds !== []) {
            $placeholders = implode(',', array_fill(0, count($commissionIds), '?'));
            $delete = $this->pdo->prepare("DELETE FROM pagos WHERE id IN ({$placeholders}) AND tipo_movimiento LIKE 'Abono por comisi%'");
            $delete->execute($commissionIds);
        }
        $this->pdo->prepare('DELETE FROM s14_movimiento_comision_links WHERE pago_origen_id = :id')->execute(['id' => $paymentId]);

        $update = $this->pdo->prepare(
            "UPDATE pagos SET nombre = NULL, status = 'sin asignar', fecha_asignacion = :date,
             saldo_acreditable = 0, saldo = 0, notificado = 'no', notificado_whats = 0
             WHERE id = :id"
        );
        $update->execute(['date' => date('Y-m-d'), 'id' => $paymentId]);
        $this->audit('unassign', $operatorId, $paymentId, ['previous' => $payment, 'removedCommissionIds' => $commissionIds]);

        return ['paymentId' => $paymentId, 'removedCommissions' => count($commissionIds)];
    }

    private function calculate(float $amount, string $movementType, array $client, float $iva): array
    {
        if ($movementType !== 'Deposito') {
            return ['mainCredit' => -abs($amount), 'houseCommission' => 0.0, 'subcommissions' => [], 'scheme' => 'Retiro'];
        }

        $commissionRate = (float) ($client['comision'] ?? 0);
        $subs = [];
        $subRateTotal = 0.0;
        for ($i = 1; $i <= 4; $i++) {
            $recipient = (int) ($client['sub_' . $i] ?? 0);
            $rate = (float) ($client['pct_' . $i] ?? 0);
            if ($recipient > 0) {
                $subs[] = ['clientId' => $recipient, 'rate' => $rate, 'amount' => 0.0];
                $subRateTotal += $rate;
            }
        }

        $scheme = trim((string) ($client['esquema_comision'] ?? ''));
        $house = 0.0;
        if ($scheme === 'Total Invertido') {
            $totalRate = $commissionRate + $subRateTotal;
            if ($totalRate <= 0) {
                return ['mainCredit' => $amount, 'houseCommission' => 0.0, 'subcommissions' => [], 'scheme' => $scheme];
            }
            $main = $amount / (1 + ($totalRate / 100));
            $commissionPool = $amount - $main;
            $house = $commissionPool * ($commissionRate / $totalRate);
            foreach ($subs as &$sub) {
                $sub['amount'] = $commissionPool * ($sub['rate'] / $totalRate);
            }
            unset($sub);
        } elseif ($scheme === 'Subtotal') {
            $subtotal = $amount / (1 + ($iva / 100));
            $house = $subtotal * ($commissionRate / 100);
            foreach ($subs as &$sub) {
                $sub['amount'] = $subtotal * ($sub['rate'] / 100);
            }
            unset($sub);
            $main = $amount - $house - array_sum(array_column($subs, 'amount'));
        } else {
            $house = $amount * ($commissionRate / 100);
            foreach ($subs as &$sub) {
                $sub['amount'] = $amount * ($sub['rate'] / 100);
            }
            unset($sub);
            $main = $amount - $house - array_sum(array_column($subs, 'amount'));
            $scheme = $scheme === '' ? 'Total' : $scheme;
        }

        return [
            'mainCredit' => round($main, 6),
            'houseCommission' => round($house, 6),
            'subcommissions' => array_map(static function (array $sub): array {
                $sub['amount'] = round((float) $sub['amount'], 6);
                return $sub;
            }, $subs),
            'scheme' => $scheme,
        ];
    }

    private function insertCommission(array $source, int $originClient, int $recipientId, float $credit, int $operatorId, string $date): int
    {
        $balance = $this->balance($recipientId) + $credit;
        $query = $this->pdo->prepare(
            "INSERT INTO pagos
             (nombre, monto, factura, empresa, status, fecha_asignacion, fecha_captura,
              tipo_movimiento, saldo_acreditable, banco, saldo, usuario_registra, id_factura,
              fecha_banco, detalle, cliente_origen_comision, id_captura, usuario_asigna_fac)
             VALUES
             (:recipient, :amount, 'NA', :company, 'asignado', :assigned_at, :captured_at,
              'Abono por comisión', :credit, :bank, :balance, :operator, 0,
              :bank_date, 'Abono de porcentaje por comision', :origin_client, :capture_id, :operator_assign)"
        );
        $query->execute([
            'recipient' => $recipientId, 'amount' => $source['monto'], 'company' => $source['empresa'],
            'assigned_at' => $date, 'captured_at' => $date, 'credit' => $credit,
            'bank' => $source['banco'], 'balance' => $balance, 'operator' => $operatorId,
            'bank_date' => $date, 'origin_client' => $originClient, 'capture_id' => $source['id_captura'],
            'operator_assign' => $operatorId,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function source(
        string $view,
        bool $filterByClient = false,
        array $documentFilters = [],
        string $movementTypeFilter = '',
        bool $includeExportFields = false
    ): array
    {
        if ($movementTypeFilter === 'withdrawal') {
            $documentFilters = array_values(array_filter(
                $documentFilters,
                static fn (string $filter): bool => !in_array($filter, ['document', 'none'], true)
            ));
        } elseif (array_intersect(['document', 'none'], $documentFilters) !== []) {
            $movementTypeFilter = 'deposit';
        }
        $includeReference = $view === 'sin-asignar' || $includeExportFields;
        $accountStatementReference = $includeReference
            ? 'cec.referencia AS referencia,'
            : '';
        $accountStatementJoin = $includeReference
            ? ' LEFT JOIN captura_edo_cta cec ON cec.id = p.id_captura_edo_cta'
            : '';
        $documentConditions = [];
        foreach ($documentFilters as $documentFilter) {
            $documentConditions[] = match ($documentFilter) {
                'internal' => "p.nombre = '13'",
                'document' => "(COALESCE(p.id_factura, 0) > 0
                    OR (TRIM(COALESCE(p.id_factura_res, '')) REGEXP '^[0-9]+$'
                        AND CAST(TRIM(p.id_factura_res) AS UNSIGNED) > 0))",
                'none' => "COALESCE(p.nombre, '') <> '13'
                    AND COALESCE(p.id_factura, 0) <= 0
                    AND NOT (TRIM(COALESCE(p.id_factura_res, '')) REGEXP '^[0-9]+$'
                        AND CAST(TRIM(p.id_factura_res) AS UNSIGNED) > 0)",
            };
        }
        $assignedDocumentCondition = $documentConditions === []
            ? ''
            : ' AND ((' . implode(') OR (', $documentConditions) . '))';
        $assignedMovementTypeCondition = match ($movementTypeFilter) {
            'deposit' => " AND p.tipo_movimiento = 'Deposito'",
            'withdrawal' => " AND p.tipo_movimiento = 'Retiro'",
            default => '',
        };
        $base = "SELECT p.id, p.nombre AS client_id, p.status, p.id_factura, p.id_factura_res,
                        client_balance.facturas_vivas AS pending_invoice_count,
                        c.id AS bank_capture_id, CAST(c.razon AS UNSIGNED) AS bank_capture_company_id,
                        CAST(COALESCE(c.razon, p.empresa) AS UNSIGNED) AS company_id,
                        COALESCE(e.razon, p.empresa) AS empresa, cl.nombre AS cliente,
                        COALESCE(b.nombre_corto, p.nombre_corto) AS cuenta, p.banco, p.monto,
                        COALESCE(p.saldo_acreditable, 0) AS saldo_acreditable, p.tipo_movimiento,
                        {$accountStatementReference}
                        " . ($includeExportFields ? 'p.fecha_captura,' : '') . "
                        p.detalle AS __detalle, p.descripcion AS __descripcion,
                        p.descripcion_detallada AS __descripcion_detallada,
                        CONCAT_WS(' ', p.detalle, p.descripcion, p.descripcion_detallada) AS detalles,
                        COALESCE(NULLIF(p.fecha_banco, ''), p.fecha_operacion, p.fecha_captura) AS fecha_banco,
                        p.fecha_asignacion, u.nombre AS asigno
                 FROM pagos p
                 LEFT JOIN captura c ON c.id = p.id_captura
                 LEFT JOIN bancos b ON b.id = c.nombre_corto
                 LEFT JOIN empresas e ON e.id = COALESCE(c.razon, p.empresa)
                 LEFT JOIN clientes cl ON cl.id = p.nombre
                 LEFT JOIN (
                     SELECT id_cliente, SUM(COALESCE(documentos_vivos, 0)) AS facturas_vivas
                     FROM claves_cortas GROUP BY id_cliente
                 ) client_balance ON client_balance.id_cliente = CAST(p.nombre AS UNSIGNED)
                 LEFT JOIN usuarios u ON u.id = p.usuario_asigna_fac{$accountStatementJoin}";

        return match ($view) {
            'sin-asignar' => [
                $base . " WHERE (p.nombre = 0 OR p.nombre = '' OR p.nombre IS NULL)
                          AND p.id <> 212733 AND p.monto NOT IN (7.5, 2.88, 8, 1.28, 1.2, 0.8, 5)",
                '`id` DESC',
            ],
            'asignados', 'reasignar' => [
                $base . " WHERE p.status = 'asignado' AND p.tipo_movimiento <> 'Abono por comisión'
                          AND p.banco <> 'STP' AND p.banco <> '99'"
                    . $assignedDocumentCondition . $assignedMovementTypeCondition
                    . ($filterByClient ? '' : ' ORDER BY p.id DESC LIMIT 500'),
                '`id` DESC',
            ],
            'totales' => [
                "SELECT p.id, p.nombre AS client_id, COALESCE(e.razon, p.empresa) AS empresa, cl.nombre AS cliente, p.monto,
                        p.tipo_movimiento, p.banco, p.fecha_banco, p.fecha_asignacion,
                        c.fecha AS fecha_captura, c.hora AS hora_captura, u.nombre AS asigno
                 FROM pagos p
                 LEFT JOIN empresas e ON e.id = p.empresa
                 LEFT JOIN clientes cl ON cl.id = p.nombre
                 LEFT JOIN usuarios u ON u.id = p.usuario_asigna_fac
                 LEFT JOIN captura c ON c.id = p.id_captura
                 WHERE " . ($filterByClient ? "1 = 1" : "p.tipo_movimiento <> 'Abono por comisión'") . "
                   AND p.banco <> 'STP' AND p.banco <> '99'
                 " . ($filterByClient ? '' : 'ORDER BY p.id DESC LIMIT 500'),
                '`id` DESC',
            ],
            'cartera' => [
                "SELECT p.id, p.nombre AS client_id, p.status, p.id_factura, p.id_factura_res,
                         client_balance.facturas_vivas AS pending_invoice_count,
                        CAST(COALESCE(c.razon, p.empresa) AS UNSIGNED) AS company_id,
                        COALESCE(e.razon, p.empresa) AS empresa,
                        COALESCE(b.nombre_corto, p.nombre_corto) AS cuenta, p.monto,
                        COALESCE(p.saldo_acreditable, 0) AS saldo_acreditable, p.tipo_movimiento,
                        p.detalle AS __detalle, p.descripcion AS __descripcion,
                        p.descripcion_detallada AS __descripcion_detallada,
                        CONCAT_WS(' ', p.detalle, p.descripcion, p.descripcion_detallada) AS detalles,
                        COALESCE(NULLIF(p.fecha_banco, ''), p.fecha_operacion, p.fecha_captura) AS fecha_banco,
                        p.fecha_asignacion, origin.nombre AS origen_comision
                 FROM pagos p
                 LEFT JOIN captura c ON c.id = p.id_captura
                 LEFT JOIN bancos b ON b.id = c.nombre_corto
                 LEFT JOIN empresas e ON e.id = COALESCE(c.razon, p.empresa)
                 LEFT JOIN clientes origin ON origin.id = p.cliente_origen_comision
                  LEFT JOIN (
                       SELECT id_cliente, SUM(COALESCE(documentos_vivos, 0)) AS facturas_vivas
                       FROM claves_cortas GROUP BY id_cliente
                  ) client_balance ON client_balance.id_cliente = CAST(p.nombre AS UNSIGNED)
                 WHERE COALESCE(p.saldo_acreditable, 0) <> 0
                   AND p.fecha_asignacion >= DATE_SUB(CURDATE(), INTERVAL 32 MONTH)
                   AND p.fecha_asignacion <= CURDATE()" . ($filterByClient ? '' : ' ORDER BY p.id DESC LIMIT 500'),
                '`fecha_asignacion` DESC, `id` DESC',
            ],
            'traspasos' => [
                "SELECT p.id, co.nombre AS origen, cd.nombre AS destino, ABS(p.monto) AS monto,
                        p.fecha_asignacion AS fecha, p.detalle
                 FROM pagos p
                 LEFT JOIN clientes co ON co.id = p.origen_traspaso
                 LEFT JOIN clientes cd ON cd.id = p.destino_traspaso
                 WHERE p.tipo_captura = 'Manual' AND p.descripcion = 'Traspaso'
                   AND p.tipo_movimiento = 'Deposito'
                   AND p.fecha_asignacion >= DATE_SUB(CURDATE(), INTERVAL 365 DAY)
                 ORDER BY p.id DESC LIMIT 7000",
                '`id` DESC',
            ],
            'stp' => [
                "SELECT p.id, c.nombre AS cliente, p.nombre,
                        CONCAT(COALESCE(p.tarjeta, ''), COALESCE(p.clabe, '')) AS cuenta,
                        p.folio, p.monto, p.fecha_creacion, p.status, p.estado,
                        CONCAT_WS(' ', p.status_pre, p.causa_devolucion) AS error,
                        IF(p.status_notificado = 1, 'Sí', 'No') AS notificado,
                        COALESCE(NULLIF(p.cep, ''), 'No disponible') AS cep
                 FROM pre_ejecuta_plantilla p LEFT JOIN clientes c ON c.id = p.cliente
                 ORDER BY p.id DESC LIMIT 500",
                '`id` DESC',
            ],
            default => throw new RuntimeException('Vista de movimientos desconocida.'),
        };
    }

    private function ensureSupportTables(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS s14_movimiento_comision_links (
                pago_origen_id INT NOT NULL,
                pago_comision_id INT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (pago_origen_id, pago_comision_id),
                KEY idx_comision (pago_comision_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS s14_traspaso_links (
                pago_entrada_id INT NOT NULL PRIMARY KEY,
                pago_salida_id INT NOT NULL UNIQUE,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS s14_movimiento_auditoria (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                accion VARCHAR(40) NOT NULL,
                usuario_id INT NOT NULL,
                pago_id INT NULL,
                datos LONGTEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_pago (pago_id), KEY idx_fecha (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    private function paymentForUpdate(int $id): array
    {
        $query = $this->pdo->prepare('SELECT * FROM pagos WHERE id = :id FOR UPDATE');
        $query->execute(['id' => $id]);
        $payment = $query->fetch();
        if (!$payment) {
            throw new RuntimeException('El movimiento no existe.');
        }
        return $payment;
    }

    private function assertOperator(int $id): void
    {
        $query = $this->pdo->prepare('SELECT id FROM usuarios WHERE id = :id');
        $query->execute(['id' => $id]);
        if (!$query->fetchColumn()) {
            throw new RuntimeException('Selecciona un operador válido para registrar la acción.');
        }
    }

    private static function assertAdministrator(PDO $pdo, int $id): void
    {
        $query = $pdo->prepare('SELECT tipo FROM usuarios WHERE id = :id');
        $query->execute(['id' => $id]);
        $userType = mb_strtolower(trim((string) $query->fetchColumn()), 'UTF-8');
        if ($userType !== 'administrador') {
            throw new RuntimeException('Solo un administrador puede realizar esta acción.');
        }
    }

    private function lockClients(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        sort($ids);
        if ($ids === []) {
            return;
        }
        $query = $this->pdo->prepare('SELECT id FROM clientes WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id FOR UPDATE');
        $query->execute($ids);
        $query->fetchAll();
    }

    private function balance(int $clientId): float
    {
        $query = $this->pdo->prepare('SELECT COALESCE(SUM(saldo_acreditable), 0) FROM pagos WHERE nombre = :client');
        $query->execute(['client' => $clientId]);
        return (float) $query->fetchColumn();
    }

    private function audit(string $action, int $operatorId, ?int $paymentId, array $data): void
    {
        $query = $this->pdo->prepare('INSERT INTO s14_movimiento_auditoria (accion, usuario_id, pago_id, datos) VALUES (:action, :operator, :payment, :data)');
        $query->execute([
            'action' => $action, 'operator' => $operatorId, 'payment' => $paymentId,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    private function transferTransaction(callable $callback): array
    {
        $maxAttempts = 3;
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->transaction($callback);
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1213 || $attempt >= $maxAttempts) {
                    throw $exception;
                }
                // El siguiente intento calcula los saldos después de revertir la transacción anterior.
                usleep(random_int(25_000, 75_000) * $attempt);
            }
        }
    }

    private function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $callback();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function identifier(string $name): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new RuntimeException('Columna de movimiento no permitida.');
        }
        return '`' . $name . '`';
    }

    private static function moneySearchValue(string $value): ?float
    {
        $normalized = preg_replace('/[\s$]/u', '', trim($value)) ?? '';
        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $normalized) === 1) {
            $normalized = str_replace(',', '', $normalized);
        } elseif (preg_match('/^[+-]?\d{1,3}(?:\.\d{3})+,\d+$/', $normalized) === 1) {
            $normalized = str_replace(['.', ','], ['', '.'], $normalized);
        } elseif (preg_match('/^[+-]?\d+,\d{1,2}$/', $normalized) === 1) {
            $normalized = str_replace(',', '.', $normalized);
        }

        return is_numeric($normalized) ? (float) $normalized : null;
    }

    private static function positiveIntegerReference(mixed $value): int
    {
        $normalized = trim((string) $value);
        return preg_match('/^[0-9]+$/D', $normalized) === 1 && (int) $normalized > 0
            ? (int) $normalized
            : 0;
    }

    private static function dateFilterValue(string $value): string
    {
        $value = trim($value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value
            ? $value
            : '';
    }
}
