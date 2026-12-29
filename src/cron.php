<?php

declare(strict_types=1);

use App\MovementNotificationService;
use App\ShortKeyLiveDocumentService;
use App\StpCepNotificationService;
use App\StpDepositService;

function handle_cron_endpoint(string $endpoint): never
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Robots-Tag: noindex, nofollow, noarchive');

    if (!in_array($endpoint, ['notificar-movimientos', 'actualizar-documentos-vivos', 'notificar-cep-stp', 'ingresar-depositos-stp'], true)) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Cron no disponible.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $methods = $endpoint === 'ingresar-depositos-stp' ? ['GET', 'POST'] : ['GET'];
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
        http_response_code(405);
        header('Allow: ' . implode(', ', $methods));
        echo json_encode(['ok' => false, 'message' => 'Método no permitido.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $tokenVariable = match ($endpoint) {
        'actualizar-documentos-vivos' => 'SHORT_KEY_LIVE_DOCUMENTS_CRON_TOKEN',
        'notificar-cep-stp' => 'STP_CEP_CRON_TOKEN',
        'ingresar-depositos-stp' => 'STP_DEPOSITS_API_KEY',
        default => 'MOVEMENT_NOTIFICATION_CRON_TOKEN',
    };
    $configuredToken = trim(env_value(
        $tokenVariable,
        $endpoint === 'actualizar-documentos-vivos' ? env_value('MOVEMENT_NOTIFICATION_CRON_TOKEN', '') : ''
    ));
    $providedToken = match ($endpoint) {
        'notificar-cep-stp' => $_SERVER['HTTP_X_CRON_TOKEN'] ?? '',
        'ingresar-depositos-stp' => $_SERVER['HTTP_X_API_KEY'] ?? $_GET['key'] ?? '',
        default => $_GET['token'] ?? '',
    };
    $providedToken = is_string($providedToken) ? trim($providedToken) : '';
    if ($configuredToken === '' || strlen($configuredToken) < 32 || str_starts_with($configuredToken, 'replace_with_')) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'message' => 'El cron no está configurado.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($providedToken === '' || !hash_equals($configuredToken, $providedToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Token no válido.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }

    try {
        $result = match ($endpoint) {
            'actualizar-documentos-vivos' => (new ShortKeyLiveDocumentService(db()))->run(),
            'notificar-cep-stp' => (new StpCepNotificationService(db(), pdf_document_service()))->run(),
            'ingresar-depositos-stp' => (new StpDepositService(db()))->run(),
            default => (new MovementNotificationService(db()))->run(new DateTimeImmutable('now')),
        };
        if (!$result['ok']) {
            http_response_code(500);
        }
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        error_log('Cron ' . $endpoint . ': ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible completar el cron. Revisa el log del servidor.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function handle_stp_cep_download(): never
{
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    $id = filter_input(INPUT_GET, 'stp_cep_pdf', FILTER_VALIDATE_INT) ?: 0;
    $expires = filter_input(INPUT_GET, 'expires', FILTER_VALIDATE_INT) ?: 0;
    $signature = is_string($_GET['signature'] ?? null) ? $_GET['signature'] : '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
        || !StpCepNotificationService::verifyReceiptLink($id, $expires, $signature)) {
        http_response_code(404);
        exit;
    }
    try {
        $document = (new StpCepNotificationService(db(), pdf_document_service()))->receipt($id);
        if ($document === null) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $document['filename'] . '"');
        header('Content-Length: ' . strlen($document['bytes']));
        echo $document['bytes'];
    } catch (Throwable $exception) {
        error_log('Descarga de comprobante SPEI #' . $id . ': ' . $exception->getMessage());
        http_response_code(500);
    }
    exit;
}
