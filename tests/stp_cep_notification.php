<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\StpCepNotificationService;

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};

putenv('STP_CEP_LINK_SECRET=' . bin2hex(random_bytes(32)));
putenv('APP_URL=https://sistema14.example');
$pdo = db();
$tables = [
    'pre_ejecuta_plantilla' => 'id INT PRIMARY KEY, cliente INT, nombre VARCHAR(40), tarjeta VARCHAR(30), clabe VARCHAR(30),
        institucion INT, monto DECIMAL(12,2), fecha_creacion DATETIME, fecha_ejecucion DATETIME, id_stp INT,
        folio VARCHAR(20), cep VARCHAR(300), concepto VARCHAR(200), telefono_notificacion VARCHAR(20),
        email_alterno VARCHAR(200), cep_generado INT DEFAULT 0, status_notificado INT DEFAULT 0',
    'stp_cat_bancos' => 'id INT PRIMARY KEY, cve_id VARCHAR(3), nombre_corto VARCHAR(51)',
    'clientes' => 'id INT PRIMARY KEY, correo VARCHAR(100)',
    'mensajesBanca' => 'id INT AUTO_INCREMENT PRIMARY KEY, asunto VARCHAR(256), mensaje TEXT, telefono VARCHAR(30),
        correo VARCHAR(100), notificado INT, log TEXT, fecha_inserta DATETIME, fecha_notifica DATETIME, id_cliente INT',
    's14_stp_cep_notification' => 'movement_id INT PRIMARY KEY, accepted_emails TEXT NOT NULL, whatsapp_queue_id INT, retry_after DATETIME',
];
foreach ($tables as $name => $definition) {
    $pdo->exec("CREATE TEMPORARY TABLE {$name} ({$definition}) ENGINE=InnoDB");
}
$pdo->exec("INSERT INTO clientes VALUES (5, 'cliente@example.com')");
$pdo->exec("INSERT INTO stp_cat_bancos VALUES (1, '127', 'Banco de prueba')");
$pdo->exec("INSERT INTO pre_ejecuta_plantilla
    (id, cliente, nombre, clabe, institucion, monto, fecha_creacion, fecha_ejecucion, id_stp, folio, cep,
     concepto, telefono_notificacion, email_alterno)
    VALUES (11, 5, 'Beneficiario de prueba', '000000000000000001', 127, 19540.21,
        '2026-12-05 11:29:58', '2026-12-05 11:30:19', 123456, '0000234', 'https://www.banxico.org.mx/cep/go?id=example',
        'Pago de prueba', '+52 33 1234 5678', 'otro@example.com, CLIENTE@example.com'),
        (12, 6, 'Sin contactos', '', 127, 120, NULL, NULL, 124, '',
        'https://www.banxico.org.mx/cep/go?id=other', '', NULL, NULL),
        (13, 5, 'Enlace ajeno', '', 127, 30, NULL, NULL, 125, '',
        'https://example.com/www.banxico.org.mx/cep/go', '', NULL, NULL)");

$attempts = [];
$service = new StpCepNotificationService($pdo, pdf_document_service(), static function (array $message) use (&$attempts, $assert): array {
    $attempts[] = $message['recipients'];
    $attachment = $message['attachments'][0];
    $assert($attachment['type'] === 'application/pdf' && str_starts_with(base64_decode($attachment['content'], true), '%PDF-'),
        'El correo debe llevar el PDF generado por el motor del sistema.');
    return ['accepted_recipients' => [$message['recipients'][0]]];
});
$first = $service->run();
$assert($first['status'] === 'retry' && $first['whatsapp_queue_id'] > 0 && $attempts === [['cliente@example.com', 'otro@example.com']],
    'Debe encolar WhatsApp y guardar el progreso si Mailchimp solo acepta uno de los destinatarios.');
$queue = $pdo->query('SELECT mensaje, telefono, notificado FROM mensajesBanca')->fetch();
$assert($queue['telefono'] === '3312345678' && (int) $queue['notificado'] === 0,
    'El registro de WhatsApp debe quedar pendiente en la cola actual.');
preg_match('~Descargar PDF: (https://[^\s]+)~', $queue['mensaje'], $matches);
parse_str((string) parse_url($matches[1] ?? '', PHP_URL_QUERY), $link);
$assert(StpCepNotificationService::verifyReceiptLink(11, (int) $link['expires'], $link['signature'])
    && !StpCepNotificationService::verifyReceiptLink(12, (int) $link['expires'], $link['signature'])
    && !StpCepNotificationService::verifyReceiptLink(11, time() - 1, $link['signature'])
    && str_starts_with($service->receipt(11)['bytes'], '%PDF-'),
    'Solo un enlace firmado y vigente permite abrir el PDF correspondiente.');
$assert($service->run()['status'] === 'no_recipients', 'El reintento debe dejar avanzar otros comprobantes.');
$pdo->exec('UPDATE s14_stp_cep_notification SET retry_after = NULL WHERE movement_id = 11');
$final = $service->run();
$assert($final['status'] === 'processed' && $final['emails_accepted'] === 2 && $attempts[1] === ['otro@example.com'],
    'Debe reintentar únicamente el correo que faltaba.');
$assert((int) $pdo->query('SELECT COUNT(*) FROM mensajesBanca')->fetchColumn() === 1
    && (int) $pdo->query('SELECT COUNT(*) FROM pre_ejecuta_plantilla WHERE id IN (11,12) AND cep_generado = 1 AND status_notificado = 1')->fetchColumn() === 2
    && $service->run()['status'] === 'empty', 'Debe marcar ambos estados y descartar enlaces ajenos sin repetir WhatsApp.');
echo "stp_cep_notification: ok\n";
