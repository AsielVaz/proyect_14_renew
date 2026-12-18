<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;
use Throwable;

/** Prepara las facturas internas que recoge dameFacturaSinCuadrarEsp(). */
final class InvoiceDistributionService
{
    public const CLIENT = 13;
    private const PROCESS_USER = 10051;
    private const PRODUCT = 3752;
    private const DESCRIPTION = 'Analizadores y monitores de gas';
    private const MIN_CENTS = 4_000_000;
    private const MAX_CENTS = 40_000_000;
    private const MAX_ROWS = 10_000;

    public function __construct(private readonly PDO $pdo, private readonly int $operatorId)
    {
        if ($operatorId <= 0) throw new RuntimeException('Se requiere una sesión activa.');
    }

    public static function pending(array $invoice): bool
    {
        return (int) $invoice['client_id'] === self::CLIENT
            && (int) $invoice['usuario_crea'] === self::PROCESS_USER
            && (int) $invoice['cuadrado'] === 0
            && trim((string) $invoice['uuid']) === '';
    }

    public function companies(): array
    {
        $rows = $this->pdo->query('SELECT id, razon, rfc FROM empresas ORDER BY razon')->fetchAll();
        return array_filter($rows, fn (array $row): bool =>
            CompanyPanelRepository::canAccessCompany((int) $row['id'], $this->operatorId));
    }

    private function parties(int $issuer, int $receiver): array
    {
        if (!CompanyPanelRepository::canAccessCompany($issuer, $this->operatorId)) {
            throw new RuntimeException('Selecciona una empresa emisora autorizada.');
        }
        $query = $this->pdo->prepare('SELECT e.razon AS issuer, e.rfc AS issuer_rfc,
                cc.razon_social AS receiver, cc.rfc AS receiver_rfc
            FROM empresas e CROSS JOIN claves_cortas cc INNER JOIN clientes c ON c.id = cc.id_cliente
            WHERE e.id = ? AND cc.id = ? AND c.id = ?');
        $query->execute([$issuer, $receiver, self::CLIENT]);
        $pair = $query->fetch();
        if (!$pair) throw new RuntimeException('Selecciona una emisora y una receptora interna válidas.');

        // Los identificadores pertenecen a tablas distintas. El RFC identifica a la empresa.
        $issuerRfc = strtoupper(trim((string) $pair['issuer_rfc']));
        $receiverRfc = strtoupper(trim((string) $pair['receiver_rfc']));
        if ($issuerRfc === '' || $receiverRfc === '') {
            throw new RuntimeException('Ambas empresas necesitan RFC para calcular la distribución.');
        }
        if ($issuerRfc === $receiverRfc) {
            throw new RuntimeException('La emisora y la receptora deben ser empresas distintas.');
        }
        return $pair;
    }

    public static function amountInCents(string $value): int
    {
        if (!preg_match('/^(\d{1,10}|\d{1,3}(?:,\d{3}){1,3})(?:\.(\d{1,2}))?$/D', trim($value), $match)) {
            throw new RuntimeException('Escribe el monto en pesos con un máximo de dos decimales.');
        }
        return (int) str_replace(',', '', $match[1]) * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }

    /** Distribución ponderada con límites por factura. Todos los importes están en centavos. */
    public static function distribute(int $total): array
    {
        if ($total < self::MIN_CENTS) throw new RuntimeException('El monto mínimo es $40,000.00.');
        if ($total > self::MAX_ROWS * self::MAX_CENTS) {
            throw new RuntimeException('El monto requiere más de 10,000 facturas. Divídelo en lotes menores.');
        }
        $minimum = intdiv($total + self::MAX_CENTS - 1, self::MAX_CENTS);
        $maximum = min(self::MAX_ROWS, intdiv($total, self::MIN_CENTS));
        $count = max($minimum, min($maximum, (int) round($total / random_int(7_000_000, 25_000_000))));
        $amounts = array_fill(0, $count, self::MIN_CENTS);
        $remaining = $total - $count * self::MIN_CENTS;
        $capacity = self::MAX_CENTS - self::MIN_CENTS;
        $weights = [];
        for ($i = 0; $i < $count; $i++) $weights[] = random_int(100, 1100);

        while ($remaining > 0 && $weights) {
            $sum = array_sum($weights);
            $pool = $remaining;
            foreach ($weights as $i => $weight) {
                if ($pool * $weight >= $capacity * $sum) {
                    $amounts[$i] += $capacity;
                    $remaining -= $capacity;
                    unset($weights[$i]);
                }
            }
            if ($remaining !== $pool) continue;
            foreach ($weights as $i => $weight) {
                $share = intdiv($pool * $weight, $sum);
                $amounts[$i] += $share;
                $remaining -= $share;
            }
            // Las fracciones descartadas suman menos de un centavo por fila activa.
            foreach ($weights as $i => $_) {
                if ($remaining === 0) break;
                $amounts[$i]++;
                $remaining--;
            }
        }
        shuffle($amounts);
        return $amounts;
    }

    public function preview(int $issuer, int $receiver, string $amount, array &$batches): array
    {
        $parties = $this->parties($issuer, $receiver);
        $total = self::amountInCents($amount);
        $amounts = self::distribute($total);
        $token = bin2hex(random_bytes(16));
        $batches[$token] = compact('issuer', 'receiver', 'parties', 'amounts')
            + ['operator' => $this->operatorId, 'saved' => []];
        $batches = array_slice($batches, -5, null, true);
        return compact('token', 'amounts', 'total') + $parties;
    }

    /** La sesión conserva los importes originales y los ID confirmados para reintentos. */
    public function saveItem(string $token, int $index, array &$batches): int
    {
        if (!isset($batches[$token]['amounts'][$index]) || $batches[$token]['operator'] !== $this->operatorId) {
            throw new RuntimeException('La distribución ya no está disponible. Revisa el listado antes de volver a calcular.');
        }
        $batch = &$batches[$token];
        if (isset($batch['saved'][$index])) return $batch['saved'][$index];

        $this->pdo->beginTransaction();
        try {
            if ($this->parties($batch['issuer'], $batch['receiver']) !== $batch['parties']) {
                throw new RuntimeException('Los datos de las empresas cambiaron. Revisa la distribución.');
            }
            $catalog = $this->pdo->prepare('SELECT 1 FROM conceptos WHERE id = ? AND concepto = ?');
            $catalog->execute([self::PRODUCT, self::DESCRIPTION]);
            if (!$catalog->fetchColumn()) throw new RuntimeException('No se encontró el concepto provisional 3752.');

            $gross = $batch['amounts'][$index] / 100;
            $net = $gross / 1.16;
            // El proceso externo busca la cartera 13 con usuario_crea 10051 y cuadrado sin asignar.
            $header = $this->pdo->prepare("INSERT INTO facturas
                (nombre, metodo_pago, moneda, forma_pago, status_pago, razon, total_iva, token,
                 tipo_comprobante, uso_cfdi, id_clave_corta, id_captura, folio, usuario_crea, serie,
                 retencion_transporte, xml_total, xml_subtotal, factura_manual, id_pago)
                VALUES (?, 1, 1, 3, 'Pagado', ?, ?, ?, 'I', 3, ?, 0, ?, ?, ?, 'No', ?, ?, 1, 0)");
            $header->execute([self::CLIENT, $batch['issuer'], $gross, bin2hex(random_bytes(20)),
                $batch['receiver'], random_int(100000, 900000), self::PROCESS_USER,
                chr(random_int(65, 90)) . chr(random_int(65, 90)), $gross, $net]);
            $id = (int) $this->pdo->lastInsertId();
            $detail = $this->pdo->prepare('INSERT INTO detalle_factura
                (id_factura, id_producto, cantidad, precio_unitario, precio_con_iva, precio_neto, precio_neto_iva, concepto, iva)
                VALUES (?, ?, 1, ?, ?, ?, ?, ?, 16)');
            $detail->execute([$id, self::PRODUCT, $net, $gross, round($net, 2), $gross, self::DESCRIPTION]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }

        $batch['saved'][$index] = $id;
        error_log("Desahogo de facturas: factura {$id}, operador {$this->operatorId}");
        return $id;
    }
}
