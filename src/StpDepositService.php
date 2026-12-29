<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class StpDepositService
{
    private const ACCOUNTS = ['AC_UMBRELLA' => 166, 'REDTRADE' => 174];
    private const OPERATOR = 9999;
    private const CLIENT = 13;
    private const LOCK = 's14_stp_deposits_cron';
    private const BATCH_PER_COMPANY = 50;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(): array
    {
        if ((int) $this->pdo->query("SELECT GET_LOCK('" . self::LOCK . "', 0)")->fetchColumn() !== 1) {
            return ['ok' => true, 'status' => 'busy'];
        }

        try {
            $result = ['ok' => true, 'processed' => 0, 'assigned' => 0, 'unassigned' => 0, 'invoices' => 0, 'errors' => []];
            $companies = new CompanyPanelRepository($this->pdo);
            $invoices = new AutomaticInvoiceService($this->pdo);
            $captures = null;
            $pending = $this->pdo->prepare('SELECT id, conceptoPago FROM stp_operaciones
                WHERE COALESCE(ingresado, 0) = 0 AND monto > 0 AND BINARY UPPER(TRIM(empresa)) = ?
                ORDER BY id LIMIT ' . self::BATCH_PER_COMPANY);
            $bank = $this->pdo->prepare("SELECT razon FROM bancos WHERE id = ? AND status_banco = 'AC'");
            foreach (self::ACCOUNTS as $name => $accountId) {
                $pending->execute([$name]);
                $rows = $pending->fetchAll();
                if ($rows === []) continue;

                $bank->execute([$accountId]);
                $companyId = (int) $bank->fetchColumn();
                if ($companyId <= 0) {
                    $result['errors'][] = ['account' => $accountId, 'reason' => 'cuenta_no_disponible'];
                    continue;
                }
                // El repositorio de movimientos inicializa sus tablas de apoyo antes de la transacción.
                $captures ??= new CaptureAnalysisService(
                    $this->pdo, $companies, new MovementRepository($this->pdo), $invoices
                );
                $matches = $companies->analyzeShortKeys(
                    $companyId, $accountId, array_column($rows, 'conceptoPago'), self::OPERATOR
                );
                foreach ($rows as $index => $row) {
                    try {
                        $this->pdo->beginTransaction();
                        $saved = $this->deposit($name, $companyId, $row, $matches[$index] ?? [], $captures, $invoices);
                        $this->pdo->commit();
                        if ($saved === null) continue;
                        $result['processed']++;
                        $result['assigned'] += $saved['assigned'];
                        $result['unassigned'] += $saved['unassigned'];
                        $result['invoices'] += $saved['automaticInvoices'];
                    } catch (Throwable $error) {
                        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                        error_log('Depósito STP #' . $row['id'] . ': ' . $error->getMessage());
                        $result['errors'][] = ['account' => $accountId, 'id' => $row['id'], 'reason' => 'pendiente'];
                    }
                }
            }
            $result['ok'] = $result['errors'] === [];
            return $result;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('" . self::LOCK . "')")->closeCursor();
        }
    }

    private function deposit(
        string $name,
        int $companyId,
        array $candidate,
        array $match,
        CaptureAnalysisService $captures,
        AutomaticInvoiceService $invoices,
    ): ?array {
        $source = $this->pdo->prepare('SELECT id, fechaOperacion, tsLiquidacion, monto, nombreOrdenante,
                conceptoPago, referenciaNumerica, claveRastreo
            FROM stp_operaciones WHERE id = ? AND COALESCE(ingresado, 0) = 0 AND monto > 0
                AND BINARY UPPER(TRIM(empresa)) = ? FOR UPDATE');
        $source->execute([$candidate['id'], $name]);
        $row = $source->fetch();
        if (!$row) return null;
        if ($row['conceptoPago'] !== $candidate['conceptoPago']) {
            throw new RuntimeException('Cambió el concepto durante el análisis.');
        }

        $accountId = self::ACCOUNTS[$name];
        $bank = $this->pdo->prepare("SELECT banco, nombre_corto FROM bancos
            WHERE id = ? AND razon = ? AND status_banco = 'AC' FOR UPDATE");
        $bank->execute([$accountId, $companyId]);
        $account = $bank->fetch();
        if (!$account) throw new RuntimeException('Cambió la cuenta de la empresa.');

        $date = (string) $row['fechaOperacion'];
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new RuntimeException('Fecha de operación no válida.');
        }
        $timestamp = (int) $row['tsLiquidacion'];
        $amount = CaptureAnalysisService::manualDecimal($row['monto'], false, 'El monto STP');
        $movement = [
            'date' => $date,
            'time' => $timestamp > 0 ? date('H:i:s', intdiv($timestamp, 1000)) : '',
            'type' => 'Deposito', 'amount' => $amount, 'deposit' => $amount, 'withdrawal' => 0, 'balance' => null,
            'description' => (string) $row['conceptoPago'],
            'detail' => trim((string) $row['nombreOrdenante']),
            'reference' => (string) $row['referenciaNumerica'],
            'interbank_reference' => (string) $row['claveRastreo'],
        ];

        if ((int) ($match['client_id'] ?? 0) === self::CLIENT) {
            $preview = $invoices->previewCapture($companyId, [$movement + ['short_key' => $match]], lockKeys: true);
            if ($preview['blocking_reason'] !== '') throw new RuntimeException($preview['blocking_reason']);
            if ($preview['total'] === 1) $movement['short_key'] = $match;
        }

        $saved = $captures->saveBankCaptureWithinTransaction(
            $companyId, $accountId, "Depósito STP {$name} #{$row['id']}", $account, [$movement], self::OPERATOR
        );
        if ($saved['assigned'] !== $saved['automaticInvoices']) {
            throw new RuntimeException('No se generó la factura del depósito asignado.');
        }
        $mark = $this->pdo->prepare('UPDATE stp_operaciones SET ingresado = 1
            WHERE id = ? AND COALESCE(ingresado, 0) = 0');
        $mark->execute([$row['id']]);
        if ($mark->rowCount() !== 1) throw new RuntimeException('No se pudo marcar el depósito STP.');
        return $saved;
    }
}
