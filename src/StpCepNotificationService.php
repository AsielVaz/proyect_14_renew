<?php

declare(strict_types=1);

namespace App;

use Closure;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class StpCepNotificationService
{
    private const LOCK = 's14_stp_cep_notification_cron';
    private const LINK_LIFETIME = 7 * 86400;
    private const SUBJECT = 'Comprobante de transferencia SPEI';
    private const RECEIPT_FIELDS = 'p.id, p.cliente, p.nombre, p.tarjeta, p.clabe, p.institucion, p.monto,
        p.fecha_creacion, p.fecha_ejecucion, p.id_stp, p.folio, p.cep, p.concepto,
        (SELECT b.nombre_corto FROM stp_cat_bancos b
         WHERE b.cve_id = LPAD(p.institucion, 3, \'0\') ORDER BY b.id LIMIT 1) AS banco_destino';

    private readonly Closure $sendEmail;

    public function __construct(
        private readonly PDO $pdo,
        private readonly PdfDocumentService $pdf,
        ?callable $sendEmail = null,
    ) {
        $this->sendEmail = $sendEmail === null
            ? MovementNotificationService::sendWithMandrill(...)
            : Closure::fromCallable($sendEmail);
    }

    public function run(): array
    {
        if ((int) $this->pdo->query("SELECT GET_LOCK('" . self::LOCK . "', 0)")->fetchColumn() !== 1) {
            return ['ok' => true, 'status' => 'busy'];
        }
        try {
            $this->ensureProgressTable();
            $row = $this->pdo->query('SELECT ' . self::RECEIPT_FIELDS . ",
                    p.telefono_notificacion, p.email_alterno, c.correo, d.accepted_emails, d.whatsapp_queue_id
                FROM pre_ejecuta_plantilla p
                LEFT JOIN clientes c ON c.id = p.cliente
                LEFT JOIN s14_stp_cep_notification d ON d.movement_id = p.id
                WHERE p.status_notificado = 0 AND p.cep_generado = 0
                  AND (p.cep LIKE 'https://www.banxico.org.mx/cep/%' OR p.cep LIKE 'https://banxico.org.mx/cep/%')
                  AND (d.retry_after IS NULL OR d.retry_after <= NOW())
                ORDER BY p.id LIMIT 1")->fetch();
            if (!$row) {
                return ['ok' => true, 'status' => 'empty'];
            }

            $id = (int) $row['id'];
            $accepted = json_decode((string) ($row['accepted_emails'] ?? ''), true) ?: [];
            $queueId = isset($row['whatsapp_queue_id']) ? (int) $row['whatsapp_queue_id'] : null;
            try {
                $cepUrl = self::banxicoUrl((string) $row['cep']);
                if ($cepUrl === null) {
                    throw new RuntimeException('El enlace de Banxico no es válido.');
                }
                $recipients = MovementNotificationService::recipientAddresses(
                    preg_split('/[\s,;]+/', (string) $row['correo'] . ' ' . (string) $row['email_alterno']) ?: []
                );
                $phone = self::phone((string) $row['telefono_notificacion']);
                $document = $this->pdf->stpReceipt($row, $cepUrl);
                $amount = '$' . number_format((float) $row['monto'], 2) . ' MXN';
                $text = "Comprobante interno de una transferencia SPEI por {$amount}.";
                if ($phone !== '' && $queueId === null) {
                    $queueId = $this->queueWhatsapp($row, $phone, $text, self::receiptLink($id), $cepUrl);
                }
                $pending = array_values(array_diff($recipients, $accepted));
                if ($pending !== []) {
                    $delivery = ($this->sendEmail)([
                        'subject' => self::SUBJECT,
                        'text' => $text . "\n\nConsulta el CEP oficial: " . $cepUrl,
                        'html' => '<div style="font-family:Arial,sans-serif;color:#131b2d">'
                            . '<h2 style="color:#d45700">Sistema 14</h2><p>' . $text . '</p>'
                            . '<p>Adjuntamos el comprobante en PDF.</p><p><a href="'
                            . htmlspecialchars($cepUrl, ENT_QUOTES, 'UTF-8') . '">Consultar CEP en Banxico</a></p></div>',
                        'recipients' => $pending,
                        'attachments' => [[
                            'type' => 'application/pdf',
                            'name' => $document['filename'],
                            'content' => base64_encode($document['bytes']),
                        ]],
                    ]);
                    $accepted = array_values(array_unique(array_merge(
                        $accepted, array_intersect($pending, $delivery['accepted_recipients'] ?? [])
                    )));
                    $this->saveProgress($id, $accepted, false);
                    if (array_diff($recipients, $accepted) !== []) {
                        throw new RuntimeException('El proveedor no aceptó todos los correos del comprobante.');
                    }
                }

                $this->complete($row);
                return [
                    'ok' => true, 'status' => $recipients === [] && $phone === '' ? 'no_recipients' : 'processed',
                    'movement_id' => $id, 'emails_accepted' => count(array_intersect($recipients, $accepted)),
                    'whatsapp_queue_id' => $queueId,
                ];
            } catch (Throwable $exception) {
                $this->saveProgress($id, $accepted, true);
                error_log('Comprobante SPEI #' . $id . ': ' . $exception->getMessage());
                return ['ok' => false, 'status' => 'retry', 'movement_id' => $id, 'whatsapp_queue_id' => $queueId];
            }
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('" . self::LOCK . "')")->closeCursor();
        }
    }

    private function ensureProgressTable(): void
    {
        try {
            $this->pdo->query('SELECT movement_id FROM s14_stp_cep_notification LIMIT 0')->closeCursor();
        } catch (PDOException $exception) {
            if ($exception->getCode() !== '42S02') {
                throw $exception;
            }
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS s14_stp_cep_notification (
                movement_id INT NOT NULL PRIMARY KEY,
                accepted_emails TEXT NOT NULL,
                whatsapp_queue_id INT NULL,
                retry_after DATETIME NULL
            ) ENGINE=InnoDB');
        }
    }

    private function saveProgress(int $id, array $emails, bool $retry): void
    {
        $retryAt = $retry ? 'DATE_ADD(NOW(), INTERVAL 5 MINUTE)' : 'NULL';
        $query = $this->pdo->prepare("INSERT INTO s14_stp_cep_notification (movement_id, accepted_emails, retry_after)
            VALUES (?, ?, {$retryAt}) ON DUPLICATE KEY UPDATE accepted_emails = VALUES(accepted_emails), retry_after = VALUES(retry_after)");
        $query->execute([$id, json_encode($emails, JSON_THROW_ON_ERROR)]);
    }

    private function queueWhatsapp(array $row, string $phone, string $text, string $pdfLink, string $cepUrl): int
    {
        $this->pdo->beginTransaction();
        try {
            $queue = $this->pdo->prepare('INSERT INTO mensajesBanca
                (asunto, mensaje, telefono, correo, notificado, log, fecha_inserta, fecha_notifica, id_cliente)
                VALUES (?, ?, ?, ?, 0, NULL, NOW(), NULL, ?)');
            $queue->execute([
                self::SUBJECT, $text . "\n\nDescargar PDF: {$pdfLink}\nConsultar CEP en Banxico: {$cepUrl}",
                $phone, mb_substr((string) $row['correo'], 0, 100, 'UTF-8'), (int) $row['cliente'],
            ]);
            $queueId = (int) $this->pdo->lastInsertId();
            $progress = $this->pdo->prepare("INSERT INTO s14_stp_cep_notification (movement_id, accepted_emails, whatsapp_queue_id)
                VALUES (?, '[]', ?) ON DUPLICATE KEY UPDATE whatsapp_queue_id = VALUES(whatsapp_queue_id)");
            $progress->execute([(int) $row['id'], $queueId]);
            $this->pdo->commit();
            return $queueId;
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function complete(array $row): void
    {
        $this->pdo->beginTransaction();
        try {
            $id = (int) $row['id'];
            $finish = $this->pdo->prepare('UPDATE pre_ejecuta_plantilla SET cep_generado = 1, status_notificado = 1
                WHERE id = ? AND status_notificado = 0 AND cep_generado = 0 AND cep = ?');
            $finish->execute([$id, $row['cep']]);
            if ($finish->rowCount() !== 1) {
                throw new RuntimeException('El movimiento cambió durante el envío.');
            }
            $this->pdo->prepare('DELETE FROM s14_stp_cep_notification WHERE movement_id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function receipt(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT ' . self::RECEIPT_FIELDS . ' FROM pre_ejecuta_plantilla p
            LEFT JOIN s14_stp_cep_notification d ON d.movement_id = p.id
            WHERE p.id = ? AND ((p.cep_generado = 1 AND p.status_notificado = 1) OR d.whatsapp_queue_id IS NOT NULL)');
        $query->execute([$id]);
        $row = $query->fetch();
        $cepUrl = $row ? self::banxicoUrl((string) $row['cep']) : null;
        return $cepUrl === null ? null : $this->pdf->stpReceipt($row, $cepUrl);
    }

    private static function banxicoUrl(string $url): ?string
    {
        $url = trim($url);
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        return ($parts['scheme'] ?? '') === 'https'
            && in_array($parts['host'] ?? '', ['www.banxico.org.mx', 'banxico.org.mx'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port'])
            && str_starts_with($parts['path'] ?? '', '/cep/') ? $url : null;
    }

    private static function phone(string $phone): string
    {
        $phone = preg_replace('/\D+/', '', $phone) ?? '';
        return preg_match('/^(?:521?)?([1-9][0-9]{9})$/D', $phone, $match) ? $match[1] : '';
    }

    public static function verifyReceiptLink(int $id, int $expires, string $signature): bool
    {
        $secret = trim(env_value('STP_CEP_LINK_SECRET', ''));
        return $id > 0 && $expires >= time() && $expires <= time() + self::LINK_LIFETIME
            && strlen($secret) >= 32 && !str_starts_with($secret, 'replace_with_')
            && hash_equals(self::sign($id, $expires, $secret), $signature);
    }

    private static function receiptLink(int $id): string
    {
        $secret = trim(env_value('STP_CEP_LINK_SECRET', ''));
        if (strlen($secret) < 32 || str_starts_with($secret, 'replace_with_') || !str_starts_with(app_url(), 'https://')) {
            throw new RuntimeException('Configura STP_CEP_LINK_SECRET y APP_URL con HTTPS para enviar por WhatsApp.');
        }
        $expires = time() + self::LINK_LIFETIME;
        return app_url('?' . http_build_query([
            'stp_cep_pdf' => $id, 'expires' => $expires, 'signature' => self::sign($id, $expires, $secret),
        ]));
    }

    private static function sign(int $id, int $expires, string $secret): string
    {
        return hash_hmac('sha256', "s14-stp-cep-pdf:{$id}:{$expires}", $secret);
    }
}
