<?php

declare(strict_types=1);

use App\ChatAccess;
use App\ChatException;
use App\ChatIframeTicket;
use App\ChatQueries;
use App\ChatRepository;

require_once __DIR__ . '/chat.php';

function handle_chat_iframe(): never
{
    send_security_headers();
    $key = ChatIframeTicket::configuredKey();
    $route = $_GET['chat_api'] ?? null;
    if ($route === null) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            exit;
        }
        if ($key === '') {
            http_response_code(503);
            exit('Chat integrado sin configurar.');
        }
        $app = parse_url(env_value('APP_URL'));
        $defaultOrigin = ($app['scheme'] ?? '') . '://' . ($app['host'] ?? '')
            . (isset($app['port']) ? ':' . $app['port'] : '');
        $origin = $_GET['origin'] ?? $defaultOrigin;
        if (!ChatIframeTicket::isOrigin($origin)) {
            http_response_code(400);
            exit('El origen del portal no es válido.');
        }
        $chatEmbedOrigins = [$origin];
        header_remove('X-Frame-Options');
        header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'none'; object-src 'none'; "
            . "frame-ancestors " . $origin);
        require dirname(__DIR__) . '/views/chat-iframe.php';
        exit;
    }

    header('Content-Type: application/json; charset=UTF-8');
    try {
        if ($key === '') {
            throw new ChatException('Chat integrado sin configurar.', 503);
        }
        $route = is_string($route) ? $route : '';
        $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders()) : [];
        $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $headers['authorization'] ?? '');
        if ($route === 'ticket') {
            echo ChatRepository::json(['ok' => true] + chat_iframe_issue_ticket($authorization, $key));
            exit;
        }
        chat_require_method($route);
        $claims = ChatIframeTicket::verify($authorization, $key, time());
        $pdo = db();
        $access = ChatAccess::load($pdo, $claims['user_id'], $claims['origin']);
        if (!$access->ownsWallet($claims['wallet_id'])) {
            throw new ChatException('Tu cartera asignada cambió. Vuelve a abrir el asistente.', 403);
        }
        if ($route === 'record' || $route === 'document') {
            $id = chat_number($_GET['id'] ?? null);
            $kind = is_string($_GET['kind'] ?? null) ? $_GET['kind'] : '';
            $queries = new ChatQueries($pdo);
            if ($route === 'document') {
                chat_iframe_document($queries, $access, $kind, $id);
            }
            try {
                $data = $queries->record($kind, $id, $access);
            } catch (ChatException) {
                throw new ChatException(ChatQueries::NOT_FOUND, 404);
            }
        } else {
            $data = chat_action($pdo, $route, $claims['user_id'], $access);
        }
        echo ChatRepository::json(['ok' => true] + $data);
    } catch (ChatException $error) {
        http_response_code($error->status);
        echo ChatRepository::json(['ok' => false, 'mensaje' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Chat iframe ' . $error::class . ': ' . $error->getCode());
        http_response_code(500);
        echo ChatRepository::json(['ok' => false, 'mensaje' => 'No fue posible acceder al asistente.']);
    }
    exit;
}

function chat_iframe_issue_ticket(string $authorization, string $key): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new ChatException('Método no permitido.', 405);
    }
    if (!hash_equals('Bearer ' . $key, $authorization)) {
        throw new ChatException('La clave de integración no es válida.', 401);
    }
    $user = chat_number($_POST['user_id'] ?? null);
    $origin = $_POST['origin'] ?? null;
    if ($user > 4294967295 || !ChatIframeTicket::isOrigin($origin)) {
        throw new ChatException('Los datos de integración no son válidos.');
    }
    $access = ChatAccess::load(db(), $user, $origin);
    $wallet = $access->walletId();
    if ($wallet === null) {
        throw new ChatException('Tu cuenta no tiene acceso al chat de consultas.', 403);
    }
    return ['ticket' => ChatIframeTicket::issue($key, $origin, $user, $wallet, time())];
}

function chat_iframe_document(ChatQueries $queries, ChatAccess $access, string $kind, int $id): never
{
    $recordKind = match ($kind) {
        'invoice_pdf', 'invoice_xml' => 'factura',
        'complement_pdf', 'complement_xml' => 'complemento',
        default => throw new ChatException(ChatQueries::NOT_FOUND, 404),
    };
    $queries->assertDocument($recordKind, $id, $access);
    try {
        $document = match ($kind) {
            'invoice_pdf' => pdf_document_service()->invoice($id),
            'invoice_xml' => $queries->invoiceXml($id, $access),
            'complement_pdf' => pdf_document_service()->complement($id),
            'complement_xml' => local_complement_stamp_service()->xmlDocument($id),
        };
    } catch (RuntimeException) {
        throw new ChatException(ChatQueries::NOT_FOUND, 404);
    }
    $xml = str_ends_with($kind, '_xml');
    header('Content-Type: ' . ($xml ? 'application/xml; charset=UTF-8' : 'application/pdf'));
    header('Content-Disposition: attachment; filename="Sistema14-' . $id . ($xml ? '.xml' : '.pdf') . '"');
    header('Content-Length: ' . strlen($document['bytes']));
    echo $document['bytes'];
    exit;
}
