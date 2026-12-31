<?php

declare(strict_types=1);

if (array_key_exists('chat_iframe', $_GET)) {
    define('S14_STATELESS_CHAT', true);
    require __DIR__ . '/src/bootstrap.php';
    require __DIR__ . '/src/chat-iframe.php';
    handle_chat_iframe();
}

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/auth.php';
require __DIR__ . '/src/webauthn.php';

send_security_headers();

if (isset($_GET['cron'])) {
    require __DIR__ . '/src/cron.php';
    handle_cron_endpoint((string) $_GET['cron']);
}

if (isset($_GET['stp_cep_pdf'])) {
    require __DIR__ . '/src/cron.php';
    handle_stp_cep_download();
}

if (isset($_GET['chat_api'])) {
    auth_validate_session();
    require __DIR__ . '/src/chat.php';
    handle_chat_endpoint(is_string($_GET['chat_api']) ? $_GET['chat_api'] : '');
}

handle_authentication();

if (isset($_GET['chat_registro'])) {
    require __DIR__ . '/src/chat.php';
    handle_chat_record();
}

if (isset($_GET['webauthn'])) {
    handle_webauthn_endpoint((string) $_GET['webauthn']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'daily_login_message_dismiss') {
    try {
        verify_csrf();
        auth_dismiss_daily_login_message();
    } catch (RuntimeException $exception) {
        flash('error', $exception->getMessage());
    }
    redirect($_GET === [] ? './' : '?' . http_build_query($_GET));
}

$clientPortal = client_portal_access();
if ($clientPortal !== null) {
    if ($_GET === [] && $_SERVER['REQUEST_METHOD'] === 'GET') {
        redirect('?movement=asignados');
    }
    if (!App\ClientPortalAccess::allowsRoute($_GET, $_SERVER['REQUEST_METHOD'])
        || ($clientPortal->walletId <= 0 && ($_GET['security'] ?? '') !== 'passkeys')) {
        http_response_code(403);
        header('Cache-Control: no-store');
        $message = $clientPortal->walletId <= 0
            ? 'Tu usuario no tiene una cartera asignada. Solicita la asignación a un administrador.'
            : 'Tu usuario no tiene acceso a esta operación.';
        if (isset($_GET['data']) || isset($_GET['global_search']) || isset($_GET['invoice_email']) || isset($_GET['complement_email'])) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
        } else {
            header('Content-Type: text/plain; charset=UTF-8');
            echo $message;
        }
        exit;
    }
}

use App\BillingEmailSender;
use App\Catalogs;
use App\ManualEmailService;
use App\Movements;
use App\Reports;
use App\Statistics;
use App\BankingEditorService;

if (isset($_GET['global_search']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    $query = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120);
    if (mb_strlen($query) < 2) {
        echo json_encode(['ok' => true, 'query' => $query, 'results' => [
            'payments' => [], 'invoices' => [], 'complements' => [], 'captures' => [],
        ], 'total' => 0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }
    try {
        $results = global_search_repository()->search($query, current_operator_id());
        $total = array_sum(array_map('count', $results));
        echo json_encode(['ok' => true, 'query' => $query, 'results' => $results, 'total' => $total],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible completar la búsqueda. Inténtalo nuevamente.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (isset($_GET['wallet_balance']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    try {
        $clientId = filter_var($_GET['client_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$clientId) {
            throw new RuntimeException('La cartera seleccionada no es válida.');
        }
        $data = dashboard_repository()->walletAccreditableBalance((int) $clientId, current_operator_id());
        echo json_encode(['ok' => true, 'data' => $data],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Wallet balance refresh: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible actualizar el saldo. Inténtalo nuevamente.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (isset($_GET['document']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        current_operator_id();
        $documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$documentId) {
            throw new RuntimeException('El documento solicitado no es válido.');
        }
        $documentType = (string) $_GET['document'];
        $documentKind = match ($documentType) {
            'invoice_pdf', 'invoice_xml', 'invoice_pre_xml' => 'factura',
            'complement_pdf', 'complement_xml' => 'complemento',
            default => throw new RuntimeException('Tipo de documento no disponible.'),
        };
        $chatQueries = null;
        $documentAccess = null;
        if ($clientPortal !== null) {
            $clientPortal->assertDocument($documentKind, (int) $documentId);
        } else {
            $chatQueries = new App\ChatQueries(db());
            $documentAccess = App\ChatAccess::load(db(), current_operator_id());
            $chatQueries->assertDocument($documentKind, (int) $documentId, $documentAccess);
        }
        $document = match ($documentType) {
            'invoice_pdf' => pdf_document_service()->invoice((int) $documentId),
            'invoice_xml' => $chatQueries === null
                ? invoice_email_service()->xmlDocument((int) $documentId, false)
                : $chatQueries->invoiceXml((int) $documentId, $documentAccess),
            'invoice_pre_xml' => invoice_email_service()->xmlDocument((int) $documentId, true),
            'complement_pdf' => pdf_document_service()->complement((int) $documentId),
            'complement_xml' => local_complement_stamp_service()->xmlDocument((int) $documentId),
            default => throw new RuntimeException('Tipo de documento no disponible.'),
        };
        header('Content-Type: ' . (str_ends_with($documentType, '_xml') ? 'application/xml; charset=UTF-8' : 'application/pdf'));
        header('Content-Disposition: ' . (str_ends_with($documentType, '_xml') ? 'attachment' : 'inline') . '; filename="' . $document['filename'] . '"');
        header('Content-Length: ' . strlen($document['bytes']));
        header('Cache-Control: ' . ($clientPortal ? 'private, no-store' : 'private, max-age=0, must-revalidate'));
        echo $document['bytes'];
    } catch (RuntimeException $exception) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('PDF fiscal local: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible generar el documento PDF.';
    }
    exit;
}

if (isset($_GET['invoice_email']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
        $clientPortal?->assertDocument('factura', (int) ($_POST['invoice_id'] ?? 0));
        $result = invoice_email_service()->send(
            (int) ($_POST['invoice_id'] ?? 0),
            (string) ($_POST['email'] ?? ''),
            current_operator_id()
        );
        $accepted = in_array((string) ($result['status'] ?? ''), ['sent', 'queued', 'scheduled'], true);
        if (!$accepted) http_response_code(422);
        echo json_encode(['ok' => $accepted, 'result' => $result, 'message' => $result['message'] ?? ''],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Invoice email: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible confirmar el envío. Inténtalo nuevamente.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (isset($_GET['complement_email']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
        $clientPortal?->assertDocument('complemento', (int) ($_POST['complement_id'] ?? 0));
        $result = complement_email_service()->send(
            (int) ($_POST['complement_id'] ?? 0),
            (string) ($_POST['email'] ?? ''),
            current_operator_id()
        );
        $accepted = in_array((string) ($result['status'] ?? ''), ['sent', 'queued', 'scheduled'], true);
        if (!$accepted) http_response_code(422);
        echo json_encode(['ok' => $accepted, 'result' => $result, 'message' => $result['message'] ?? ''],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Complement email: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible confirmar el envío. Inténtalo nuevamente.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (isset($_GET['fondeadora_mail']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    try {
        verify_csrf();
        current_operator_id();
        @set_time_limit(0);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $companyId = filter_var($_POST['company_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        $data = $companyId > 0
            ? fondeadora_mailbox_service()->refreshOne($companyId)
            : fondeadora_mailbox_service()->refreshAll();
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Fondeadora mailbox refresh: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible actualizar los correos de Fondeadora.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

$canAccessCatalogs = Catalogs::isAllowed((string) (current_user()['type'] ?? ''));
$catalogs = $canAccessCatalogs ? Catalogs::all() : [];
$movements = $clientPortal === null
    ? Movements::allowedFor((string) (current_user()['type'] ?? ''))
    : App\ClientPortalAccess::movementModules();
$reports = Reports::all();
$devReportKeys = ['correos-factura', 'correos-contexto'];
$statistics = Statistics::all();
$key = (string) ($_GET['catalog'] ?? '');
if ($key !== '' && !$canAccessCatalogs) {
    flash('error', 'Solo un administrador puede acceder a Catálogos.');
    redirect('./');
}
$catalog = $key !== '' ? Catalogs::get($key) : null;
$reportKey = (string) ($_GET['report'] ?? '');
$report = $reportKey !== '' ? Reports::get($reportKey) : null;
$movementKey = (string) ($_GET['movement'] ?? '');
$isManualReconciliation = $movementKey === 'consiliador-manual';
$movement = $movementKey !== '' ? ($movements[$movementKey] ?? null) : null;
$knownMovement = $movementKey !== '' ? Movements::get($movementKey) : null;
if ($knownMovement && !$movement) {
    flash('error', 'No tienes permiso para abrir ese módulo.');
    redirect('./');
}
$movementAction = $movement['action'] ?? null;
$invoiceView = (string) ($_GET['invoice'] ?? '');
$invoiceDistributionArea = $invoiceView === 'area-desahogo';
$invoiceListView = $invoiceView === 'list' || $invoiceDistributionArea;
$editingInvoice = $invoiceView === 'edit';
$invoiceModule = $invoiceListView || in_array($invoiceView, ['create', 'edit', 'complements', 'desahogo'], true);
$invoiceCreatedBy = $invoiceDistributionArea ? App\InvoiceDistributionService::PROCESS_USER : null;
$invoiceCompanyId = $invoiceListView
    ? (filter_var($_GET['company'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null)
    : null;
$invoiceEditFilters = array_intersect_key($_GET, array_flip(['q', 'from', 'to', 'pending', 'automatic', 'payment_status', 'payment_method', 'company', 'page']));
$invoiceListReturn = $invoiceListView ? '?' . http_build_query(['invoice' => $invoiceView] + $invoiceEditFilters) : '?invoice=list';
if ($invoiceDistributionArea) $invoiceEditFilters['area'] = '1';
if ($editingInvoice) {
    $returnView = $clientPortal === null && ($_GET['area'] ?? '') === '1' ? 'area-desahogo' : 'list';
    $invoiceListReturn = '?' . http_build_query(['invoice' => $returnView] + $invoiceEditFilters);
}
$invoiceTitle = match ($invoiceView) {
    'create' => 'Crear factura',
    'edit' => 'Editar factura',
    'complements' => 'Complementos asociados',
    'desahogo' => 'Desahogo facturas',
    'area-desahogo' => 'Área de desahogo',
    default => 'Facturas',
};
$invoiceReconciliationDay = $invoiceView === 'create' && is_string($_GET['reconciliation_day'] ?? null)
    ? $_GET['reconciliation_day'] : null;
$invoicePendingOnly = $invoiceListView && ($_GET['pending'] ?? '') === '1';
$invoiceAutomaticOnly = $invoiceView === 'list' && ($_GET['automatic'] ?? '') === '1';
$invoicePaymentStates = [
    'settled' => 'Facturas liquidadas',
    'pending' => 'Facturas pendientes',
    'no_payments' => 'Facturas sin pagos',
];
$requestedPaymentStatus = $_GET['payment_status'] ?? (($_GET['without_payment'] ?? '') === '1' ? 'no_payments' : '');
$invoicePaymentStatus = $invoiceListView && in_array($requestedPaymentStatus, array_keys($invoicePaymentStates), true)
    ? $requestedPaymentStatus : '';
$requestedPaymentMethod = $_GET['payment_method'] ?? '';
$invoicePaymentMethod = $invoiceListView && is_string($requestedPaymentMethod)
    && isset(App\InvoiceRepository::PAYMENT_METHODS[$requestedPaymentMethod]) ? $requestedPaymentMethod : '';
$complementView = (string) ($_GET['complement'] ?? '');
$complementModule = in_array($complementView, ['list', 'create', 'detail'], true);
$canIssueFiscalDocuments = $clientPortal === null || $clientPortal->companies() !== [];
if (!$canIssueFiscalDocuments && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['data'])
    && ($invoiceView === 'create' || $complementView === 'create')) {
    flash('error', 'Tu usuario no tiene empresas emisoras autorizadas.');
    redirect($invoiceView === 'create' ? '?invoice=list' : '?complement=list');
}
$companyView = (string) ($_GET['companies'] ?? '');
$companyModule = in_array($companyView, ['list', 'detail', 'captures', 'capture', 'movements', 'account', 'analyze'], true);
$groupView = (string) ($_GET['groups'] ?? '');
$groupModule = in_array($groupView, ['list', 'detail'], true);
$statisticsKey = (string) ($_GET['statistics'] ?? '');
$statistic = $statisticsKey !== '' ? Statistics::get($statisticsKey) : null;
$statisticsModule = $statistic !== null;
$securityView = (string) ($_GET['security'] ?? '');
$securityModule = $securityView === 'passkeys';
$bankingView = (string) ($_GET['banking'] ?? '');
$bankingModule = $bankingView === 'editor';
$devView = (string) ($_GET['dev'] ?? '');
$xmlComplementModule = $devView === 'xml-complements';
$devModule = $devView === 'xml-invoices' || $xmlComplementModule;
$xmlImportUrl = '?dev=' . $devView;
$xmlImportLabel = $xmlComplementModule ? 'Carga de complementos XML' : 'Carga de XML';
$xmlImportKey = $xmlComplementModule ? 'xml_complement' : 'xml_invoice';
$xmlImportSessionKey = $xmlImportKey . '_imports';
if ($bankingModule && !BankingEditorService::isAllowed((string) (current_user()['type'] ?? ''))) {
    flash('error', 'Solo un administrador puede abrir el editor del banking.');
    redirect('./');
}
$dashboardModule = !$catalog && !$report && !$movement && !$invoiceModule && !$complementModule && !$companyModule && !$groupModule && !$statisticsModule && !$securityModule && !$bankingModule && !$devModule;
$action = (string) ($_GET['action'] ?? 'list');
$captureSection = in_array((string) ($_GET['view'] ?? 'manual'), ['all', 'manual', 'deleted'], true)
    ? (string) ($_GET['view'] ?? 'manual')
    : 'manual';
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: null;

if ($bankingModule && isset($_GET['data'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    try {
        current_operator_id();
        $dataAction = (string) $_GET['data'];
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && $dataAction === 'list') {
            echo json_encode(['ok' => true, 'data' => banking_editor_service()->data()],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $dataAction === 'save') {
            verify_csrf();
            $providers = json_decode((string) ($_POST['providers'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($providers)) {
                throw new RuntimeException('La lista de proveedores no tiene un formato válido.');
            }
            $saved = banking_editor_service()->save((int) ($_POST['company_id'] ?? 0), $providers);
            echo json_encode([
                'ok' => true,
                'data' => $saved,
                'message' => 'La distribución de "' . $saved['empresa'] . '" se guardó correctamente.',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            exit;
        }
        throw new RuntimeException('La operación solicitada no está disponible.');
    } catch (JsonException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => 'La lista de proveedores no contiene JSON válido.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Banking editor: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible completar la operación del banking.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ($bankingModule && $_SERVER['REQUEST_METHOD'] === 'GET' && in_array((string) ($_GET['export'] ?? ''), ['xlsx', 'pdf'], true)) {
    try {
        current_operator_id();
        $search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 160);
        $exportType = (string) $_GET['export'];
        if ($exportType === 'pdf') {
            $bytes = banking_editor_service()->pdf($search);
            $contentType = 'application/pdf';
            $fileName = 'editor-banking-' . date('Y-m-d') . '.pdf';
        } else {
            $rows = banking_editor_service()->exportRows($search);
            $headers = [
                'empresa_id' => 'ID empresa', 'clave_corta' => 'Clave corta', 'empresa' => 'Razón social',
                'rfc_empresa' => 'RFC empresa', 'proveedor_id' => 'ID proveedor', 'proveedor' => 'Proveedor',
                'rfc_proveedor' => 'RFC proveedor', 'porcentaje' => 'Porcentaje sugerido',
            ];
            $bytes = xlsx_export_service()->create('Editor del banking', $headers, $rows, [
                'widths' => ['clave_corta' => 22, 'empresa' => 42, 'rfc_empresa' => 20, 'proveedor' => 42, 'rfc_proveedor' => 20, 'porcentaje' => 22],
            ]);
            $contentType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            $fileName = 'editor-banking-' . date('Y-m-d') . '.xlsx';
        }
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: private, no-store, max-age=0');
        echo $bytes;
    } catch (Throwable $exception) {
        error_log('Banking editor export: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible exportar la distribución del banking.';
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['export'] ?? '') === 'xlsx' && $movementKey === 'asignados') {
    $path = null;
    try {
        current_operator_id();
        $repository = movement_repository();
        $clientId = $clientPortal?->walletId ?? (filter_input(INPUT_GET, 'client', FILTER_VALIDATE_INT) ?: null);
        if ($clientId !== null && $clientPortal === null && !$repository->client($clientId)) {
            $clientId = null;
        }
        $excludedCompanies = (array) ($_GET['company_exclude'] ?? []);
        if ($excludedCompanies !== []) {
            $excludedCompanies = array_intersect(
                array_map('intval', $excludedCompanies), array_column($repository->companiesForFilter(), 'id')
            );
        }
        [$from, $to] = filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '');
        $rows = $repository->assignedExportRows(
            trim((string) ($_GET['q'] ?? '')),
            $clientId,
            (array) ($_GET['doc_filter'] ?? []),
            (string) ($_GET['movement_type'] ?? ''),
            $from,
            $to,
            (string) ($_GET['date_type'] ?? 'assigned'),
            $excludedCompanies
        );
        $headers = [
            'id' => 'ID de movimiento', 'cliente' => 'Cliente / cartera', 'client_id' => 'ID de cartera', 'empresa' => 'Empresa',
            'tipo_movimiento' => 'Tipo de movimiento', 'monto' => 'Monto original',
            'banco' => 'Banco', 'cuenta' => 'Cuenta bancaria', 'referencia' => 'Referencia bancaria',
            'fecha_banco' => 'Fecha de banco', 'fecha_asignacion' => 'Fecha de asignación', 'fecha_captura' => 'Fecha de captura',
            'asigno' => 'Asignó', '__detalle' => 'Detalle', '__descripcion' => 'Descripción',
            '__descripcion_detallada' => 'Descripción detallada',
        ];
        if ($clientPortal === null) {
            $headers += ['bank_capture_id' => 'ID de captura', 'id_factura' => 'ID de factura', 'id_factura_res' => 'ID de complemento'];
        }
        session_write_close();
        set_time_limit(300);
        $path = tempnam(sys_get_temp_dir(), 's14-movimientos-');
        if ($path === false) {
            throw new RuntimeException('No fue posible preparar el archivo de Excel.');
        }
        xlsx_export_service()->write($path, 'Movimientos asignados', $headers, $rows, [
            'widths' => ['cliente' => 30, 'empresa' => 32, '__detalle' => 40, '__descripcion' => 45, '__descripcion_detallada' => 65],
            'wrap_text' => true,
        ]);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="movimientos-asignados-' . date('Y-m-d') . '.xlsx"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store, max-age=0');
        readfile($path);
    } catch (Throwable $exception) {
        error_log('Excel movimientos asignados: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible generar el archivo de Excel.';
    } finally {
        if (is_string($path)) {
            unlink($path);
        }
    }
    exit;
}

if ($invoiceListView && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'invoice_archive') {
    $path = null;
    try {
        verify_csrf();
        $operatorId = current_operator_id();
        $archive = new App\InvoiceArchiveService(invoice_repository(), pdf_document_service());
        session_write_close();
        $path = tempnam(sys_get_temp_dir(), 's14-facturas-');
        if (!$path) throw new RuntimeException('No se pudo preparar la descarga de facturas.');
        $archive->write($path, (array) ($_POST['invoices'] ?? []), $operatorId, $invoiceCreatedBy, $invoiceCompanyId);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="facturas-' . date('Y-m-d') . '.zip"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    } catch (Throwable $exception) {
        $expected = $exception instanceof RuntimeException && !($exception instanceof PDOException);
        if (!$expected) error_log('ZIP de facturas: ' . $exception->getMessage());
        http_response_code($expected ? 422 : 500);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => $expected ? $exception->getMessage()
            : 'No fue posible preparar el ZIP de facturas.'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } finally {
        if (is_string($path) && is_file($path)) unlink($path);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['export'] ?? '') === 'xlsx'
    && ($invoiceListView || ($complementModule && $complementView === 'list'))) {
    try {
        $search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 160);
        [$dateFrom, $dateTo] = filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '');
        if ($invoiceListView) {
            $sourceRows = invoice_repository()->exportRows(
                $search, $dateFrom, $dateTo, $invoicePendingOnly, $invoiceAutomaticOnly, $invoicePaymentStatus, $invoicePaymentMethod, $invoiceCreatedBy, $invoiceCompanyId
            );
            $headers = [
                'id' => 'ID', 'fecha' => 'Fecha', 'serie' => 'Serie', 'folio' => 'Folio',
                'uuid' => 'UUID', 'empresa' => 'Empresa emisora', 'cliente' => 'Cliente',
                'rfc' => 'RFC receptor', 'receptor' => 'Razón social receptora',
                'metodo_pago' => 'Método de pago', 'forma_pago' => 'Forma de pago',
                'status_pago' => 'Estado del pago', 'total' => 'Total',
                'saldo_pendiente' => 'Saldo pendiente', 'estado_fiscal' => 'Estado fiscal',
                'usuario' => 'Usuario',
            ];
            $rows = array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'fecha' => (string) $row['fecha'],
                'serie' => (string) ($row['serie'] ?? ''), 'folio' => (string) ($row['folio'] ?? ''),
                'uuid' => (string) ($row['uuid'] ?? ''), 'empresa' => (string) ($row['empresa'] ?? ''),
                'cliente' => (string) ($row['cliente'] ?? ''), 'rfc' => (string) ($row['rfc'] ?? ''),
                'receptor' => (string) ($row['receptor'] ?? ''),
                'metodo_pago' => (string) ($row['metodo_pago'] ?? ''),
                'forma_pago' => (string) ($row['forma_pago'] ?? ''),
                'status_pago' => (string) ($row['status_pago'] ?? ''),
                'total' => (float) ($row['total_iva'] ?? 0),
                'saldo_pendiente' => (float) ($row['saldo_pendiente'] ?? 0),
                'estado_fiscal' => (string) (($row['status'] ?? '') ?: (($row['uuid'] ?? '') !== '' ? 'Timbrada' : (($row['status_error'] ?? '') ?: 'Pendiente'))),
                'usuario' => (string) ($row['usuario'] ?? ''),
            ], $sourceRows);
            $sheet = $invoiceDistributionArea ? 'Área de desahogo' : 'Facturas';
            $fileName = ($invoiceDistributionArea ? 'area-desahogo-' : 'facturas-') . date('Y-m-d') . '.xlsx';
        } else {
            $sourceRows = payment_complement_repository()->exportRows($search, $dateFrom, $dateTo);
            $headers = [
                'id' => 'ID', 'fecha_pago' => 'Fecha de pago', 'fecha_timbrado' => 'Fecha de timbrado',
                'serie' => 'Serie', 'folio' => 'Folio', 'folio_interno' => 'Folio interno',
                'uuid' => 'UUID', 'empresa' => 'Empresa emisora', 'cliente' => 'Cliente',
                'rfc' => 'RFC receptor', 'receptor' => 'Razón social receptora',
                'forma_pago' => 'Forma de pago', 'tratamiento' => 'Tratamiento',
                'total' => 'Total', 'facturas' => 'Facturas relacionadas', 'estado' => 'Estado',
            ];
            $rows = array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'fecha_pago' => (string) ($row['fecha_pago'] ?? ''),
                'fecha_timbrado' => (string) ($row['fecha_timbrado'] ?? ''),
                'serie' => (string) ($row['serie'] ?? ''), 'folio' => (string) ($row['folio'] ?? ''),
                'folio_interno' => (string) ($row['folio_interno'] ?? ''),
                'uuid' => (string) ($row['uuid'] ?? ''), 'empresa' => (string) ($row['empresa'] ?? ''),
                'cliente' => (string) ($row['cliente'] ?? ''), 'rfc' => (string) ($row['rfc'] ?? ''),
                'receptor' => (string) ($row['receptor'] ?? ''),
                'forma_pago' => (string) ($row['forma_pago'] ?? ''),
                'tratamiento' => (string) (($row['tipo_complemento'] ?? '') ?: 'T'),
                'total' => (float) ($row['total_factura'] ?? 0),
                'facturas' => (int) ($row['facturas_relacionadas'] ?? 0),
                'estado' => (string) (($row['uuid'] ?? '') !== '' ? 'Timbrado' : (($row['status'] ?? '') ?: (($row['status_error'] ?? '') ?: 'Pendiente'))),
            ], $sourceRows);
            $sheet = 'Complementos de pago';
            $fileName = 'complementos-de-pago-' . date('Y-m-d') . '.xlsx';
        }
        $bytes = xlsx_export_service()->create($sheet, $headers, $rows);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: private, no-store, max-age=0');
        echo $bytes;
    } catch (Throwable $exception) {
        error_log('Excel fiscal: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible generar el archivo de Excel.';
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['export'] ?? '') === 'xlsx' && $companyView === 'account') {
    try {
        $companyId = (int) ($id ?? 0);
        $accountId = (int) ($_GET['account_id'] ?? 0);
        $export = company_panel_repository()->exportAccountMovements(
            $companyId,
            $accountId,
            $_GET,
            current_operator_id()
        );
        $headers = [
            'id' => 'ID',
            'pago_id' => 'ID pago',
            'fecha_banco' => 'Fecha de banco',
            'fecha_operacion' => 'Fecha de operación',
            'hora_operacion' => 'Hora de operación',
            'fecha_sistema' => 'Fecha de sistema',
            'referencia' => 'Referencia',
            'referencia_interbancaria' => 'Referencia interbancaria',
            'descripcion' => 'Descripción',
            'descripcion_detallada' => 'Descripción detallada',
            'deposito' => 'Depósito',
            'retiro' => 'Retiro',
            'saldo' => 'Saldo',
            'captura_id' => 'ID de captura',
            'codigo_transaccion' => 'Código de transacción',
            'sucursal' => 'Sucursal',
            'cheque' => 'Cheque',
            'movimiento' => 'Movimiento',
            'tipo_movimiento' => 'Tipo de movimiento',
            'asignado' => 'Asignado',
            'cliente_id' => 'ID cliente asignado',
            'cliente' => 'Cliente asignado',
            'facturado' => 'Facturado',
            'cuenta_id' => 'ID cuenta',
            'banco' => 'Banco',
            'nombre_corto' => 'Nombre corto',
            'numero_cuenta' => 'Número de cuenta',
            'clabe' => 'CLABE interbancaria',
            'moneda' => 'Moneda',
            'pago_factura' => 'Estado de factura del pago',
            'pago_status' => 'Estado del pago',
            'id_factura' => 'ID factura',
            'id_complemento' => 'ID complemento',
        ];
        $rows = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'pago_id' => $row['pago_id'] !== null ? (int) $row['pago_id'] : '',
            'fecha_banco' => (string) ($row['fecha'] ?? ''),
            'fecha_operacion' => (string) ($row['fecha_operacion'] ?? ''),
            'hora_operacion' => (string) ($row['hora_operacion'] ?? ''),
            'fecha_sistema' => (string) ($row['fecha_sistema'] ?? ''),
            'referencia' => (string) ($row['referencia'] ?? ''),
            'referencia_interbancaria' => (string) ($row['referencia_interb'] ?? ''),
            'descripcion' => (string) ($row['descripcion'] ?? ''),
            'descripcion_detallada' => (string) ($row['descrip_det'] ?? ''),
            'deposito' => (float) ($row['deposito'] ?? 0),
            'retiro' => (float) ($row['retiro'] ?? 0),
            'saldo' => (float) ($row['saldo'] ?? 0),
            'captura_id' => $row['id_captura'] !== null ? (int) $row['id_captura'] : '',
            'codigo_transaccion' => (string) ($row['cod_transac'] ?? ''),
            'sucursal' => (string) ($row['sucursal'] ?? ''),
            'cheque' => (string) ($row['cheque'] ?? ''),
            'movimiento' => (string) ($row['movimiento'] ?? ''),
            'tipo_movimiento' => (string) ($row['tipo_movimiento'] ?? ''),
            'asignado' => (string) ($row['asignado'] ?? ''),
            'cliente_id' => (string) ($row['cliente_asignado'] ?? ''),
            'cliente' => (string) ($row['cliente'] ?? ''),
            'facturado' => (string) ($row['facturado'] ?? ''),
            'cuenta_id' => (int) ($row['cuenta'] ?? 0),
            'banco' => (string) ($row['banco'] ?? ''),
            'nombre_corto' => (string) ($row['nombre_corto'] ?? ''),
            'numero_cuenta' => (string) ($row['numero_cuenta'] ?? ''),
            'clabe' => (string) ($row['clabe_interbancaria'] ?? ''),
            'moneda' => (string) ($row['moneda'] ?? ''),
            'pago_factura' => (string) ($row['pago_factura'] ?? ''),
            'pago_status' => (string) ($row['pago_status'] ?? ''),
            'id_factura' => (string) ($row['id_factura'] ?? ''),
            'id_complemento' => (string) ($row['id_factura_res'] ?? ''),
        ], $export['rows']);
        $bytes = xlsx_export_service()->create(
            'Estado de cuenta ' . $accountId,
            $headers,
            $rows,
            [
                'wrap_text' => true,
                'widths' => [
                    'fecha_banco' => 16, 'fecha_operacion' => 18, 'fecha_sistema' => 17,
                    'referencia' => 28, 'referencia_interbancaria' => 28,
                    'descripcion' => 44, 'descripcion_detallada' => 48,
                    'deposito' => 15, 'retiro' => 15, 'saldo' => 15,
                    'tipo_movimiento' => 20, 'cliente' => 28, 'banco' => 20,
                    'nombre_corto' => 22, 'numero_cuenta' => 22, 'clabe' => 24,
                ],
            ]
        );
        $period = ($export['from'] ?: 'inicio') . '-a-' . ($export['to'] ?: 'fin');
        $fileName = "estado-cuenta-empresa-{$companyId}-cuenta-{$accountId}-{$period}.xlsx";
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: private, no-store, max-age=0');
        echo $bytes;
    } catch (RuntimeException $exception) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Excel estado de cuenta: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible exportar el estado de cuenta.';
    }
    exit;
}

if ($movementKey === 'correos-manuales' && isset($_GET['mail_action']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
        if (!ManualEmailService::isAllowed((string) (current_user()['type'] ?? ''))) {
            throw new RuntimeException('No tienes permiso para utilizar este módulo.');
        }
        $result = match ((string) $_GET['mail_action']) {
            'generate' => manual_email_service()->generate($_POST),
            'review' => manual_email_service()->review($_POST, $_FILES),
            'send' => manual_email_service()->send($_POST, $_FILES),
            default => throw new RuntimeException('Acción de correo no permitida.'),
        };
        echo json_encode(['ok' => true, 'data' => $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('ManualEmail: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible completar la operación. Inténtalo nuevamente.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (!$catalog && !$report && !$movement && !$invoiceModule && !$complementModule && !$companyModule
    && isset($_GET['calculator']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
        $calculator = (string) $_GET['calculator'];
        $amount = (float) str_replace([',', '$', ' '], '', (string) ($_POST['amount'] ?? '0'));
        $data = match ($calculator) {
            'balance' => dashboard_repository()->calculateBalance(
                (int) ($_POST['client_id'] ?? 0), (string) ($_POST['mode'] ?? ''), $amount, current_operator_id()
            ),
            'banking' => dashboard_repository()->calculateBanking((int) ($_POST['company_id'] ?? 0), $amount),
            'dispersal' => dashboard_repository()->calculateDispersal(
                $amount, (int) ($_POST['units'] ?? 0), (string) ($_POST['accounts'] ?? '')
            ),
            default => throw new RuntimeException('Calculadora desconocida.'),
        };
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ($companyView === 'analyze' && in_array((string) ($_GET['data'] ?? ''), ['parse', 'short_keys', 'load'], true)
    && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
        if (($_GET['data'] ?? '') === 'parse') {
            $analysis = capture_analysis_service()->analyze(
                (int) ($id ?? 0), (int) ($_POST['account_id'] ?? 0),
                (string) ($_POST['capture'] ?? ''), current_operator_id()
            );
            echo json_encode(['ok' => true, 'analysis' => $analysis], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } elseif (($_GET['data'] ?? '') === 'load') {
            $result = capture_analysis_service()->load(
                (int) ($id ?? 0), (int) ($_POST['account_id'] ?? 0),
                (string) ($_POST['capture'] ?? ''), current_operator_id(),
                is_string($_POST['invoice_preview_signature'] ?? null) ? $_POST['invoice_preview_signature'] : ''
            );
            echo json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } else {
            $descriptions = json_decode((string) ($_POST['descriptions'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($descriptions)) {
                throw new RuntimeException('La lista de movimientos no es válida.');
            }
            $matches = company_panel_repository()->analyzeShortKeys(
                (int) ($id ?? 0), (int) ($_POST['account_id'] ?? 0), $descriptions, current_operator_id()
            );
            echo json_encode(['ok' => true, 'matches' => $matches], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
    } catch (Throwable $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ($invoiceView === 'desahogo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        verify_csrf();
        $distribution = new App\InvoiceDistributionService(db(), current_operator_id());
        $_SESSION['invoice_distributions'] ??= [];
        $data = match ($_POST['action'] ?? '') {
            'distribution_preview' => $distribution->preview(
                filter_var($_POST['issuer'] ?? '', FILTER_VALIDATE_INT) ?: 0,
                filter_var($_POST['receiver'] ?? '', FILTER_VALIDATE_INT) ?: 0,
                is_string($_POST['amount'] ?? null) ? $_POST['amount'] : '',
                $_SESSION['invoice_distributions']
            ),
            'distribution_save' => ['id' => $distribution->saveItem(
                is_string($_POST['batch'] ?? null) ? $_POST['batch'] : '',
                (int) filter_var($_POST['index'] ?? '', FILTER_VALIDATE_INT, ['options' => ['default' => -1]]),
                $_SESSION['invoice_distributions']
            )],
            default => throw new RuntimeException('Acción de desahogo no válida.'),
        };
        if (isset($data['id'])) {
            $batch = $_SESSION['invoice_distributions'][$_POST['batch']];
            $count = count($batch['amounts']);
            if (count($batch['saved']) === $count) {
                flash('success', $count === 1 ? 'Se guardó una factura pendiente de desahogo.'
                    : "Se guardaron {$count} facturas pendientes de desahogo.");
            }
        }
        echo json_encode(['ok' => true, 'data' => $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        $internal = !$e instanceof RuntimeException || $e instanceof PDOException;
        if ($internal) error_log('Desahogo de facturas: ' . $e->getMessage());
        http_response_code($internal ? 500 : 422);
        echo json_encode(['ok' => false, 'message' => $internal
            ? 'No se pudo completar la operación. Intenta de nuevo.' : $e->getMessage()]);
    }
    exit;
}

if ($invoiceModule && isset($_GET['data'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        $data = match ((string) $_GET['data']) {
            'receivers' => invoice_repository()->receivers((int) ($_GET['client'] ?? 0)),
            'concepts' => invoice_repository()->concepts((int) ($_GET['company'] ?? 0)),
            default => throw new RuntimeException('Catálogo de facturación desconocido.'),
        };
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ($complementModule && isset($_GET['data'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    try {
        $data = match ((string) $_GET['data']) {
            'receivers' => payment_complement_repository()->receivers(
                (int) ($_GET['client'] ?? 0),
                (int) ($_GET['company_id'] ?? 0)
            ),
            'invoice' => payment_complement_repository()->invoiceByUuid(
                (string) ($_GET['uuid'] ?? ''),
                (string) ($_GET['lookup_mode'] ?? '') === 'manual' ? (int) ($_GET['company_id'] ?? 0) : 0
            ),
            'pending_invoices' => payment_complement_repository()->pendingInvoicesForPayment(
                (int) ($_GET['payment_id'] ?? 0),
                (int) ($_GET['company_id'] ?? 0),
                (int) ($_GET['receiver_id'] ?? 0)
            ),
            default => throw new RuntimeException('Consulta de complementos desconocida.'),
        };
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Complement data: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible consultar la información de complementos.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ($report && ($report['exportCsv'] ?? true) && ($_GET['export'] ?? '') === 'csv') {
    $exportResult = report_repository()->run($reportKey, $report, $_GET, 1, 25, true);
    $fileName = 'reporte-' . $reportKey . '-' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'wb');
    fputcsv($output, array_map(static fn (mixed $column): string => is_array($column) ? $column['label'] : $column, $report['columns']), ',', '"', '');
    foreach ($exportResult['rows'] as $row) {
        fputcsv($output, array_map(static fn (string $column): mixed => $row[$column] ?? '', array_keys($report['columns'])), ',', '"', '');
    }
    fclose($output);
    exit;
}

$actionRequested = $_POST['action'] ?? '';
$invoiceStampJson = $_SERVER['REQUEST_METHOD'] === 'POST' && $invoiceModule
    && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
    && ($actionRequested === 'invoice_stamp'
        || ($actionRequested === 'invoice_create' && ($_POST['stamp_on_save'] ?? '') === '1'));
$expectsJson = $invoiceStampJson;
$stampInvoiceId = null;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $postAction = (string) ($_POST['action'] ?? '');
        if ($complementModule) {
            if (in_array($postAction, ['complement_create', 'complement_stamp'], true)) {
                $operatorId = current_operator_id();
                $isNewComplement = $postAction === 'complement_create';
                $stampOnSave = $isNewComplement && ($_POST['stamp_on_save'] ?? '') === '1';
                if ($isNewComplement) {
                    if ($stampOnSave) {
                        $submission = $_POST['stamp_submission'] ?? '';
                        if (!is_string($submission) || preg_match('/^[a-f0-9]{32}$/D', $submission) !== 1) {
                            throw new RuntimeException('Recarga el formulario antes de guardar y timbrar el complemento.');
                        }
                        $previousComplementId = (int) ($_SESSION['complement_stamp_submissions'][$submission] ?? 0);
                        if ($previousComplementId > 0) {
                            redirect('?complement=detail&id=' . $previousComplementId);
                        }
                        ignore_user_abort(true);
                    }
                    $complementId = payment_complement_repository()->create($_POST);
                    if (!$stampOnSave) {
                        flash('success', 'Complemento #' . $complementId . ' guardado con sus facturas relacionadas. Quedó pendiente de timbrado.');
                        redirect('?complement=detail&id=' . $complementId);
                    }
                    $_SESSION['complement_stamp_submissions'][$submission] = $complementId;
                    $_SESSION['complement_stamp_submissions'] = array_slice($_SESSION['complement_stamp_submissions'], -50, null, true);
                } else {
                    $complementId = (int) ($_POST['id'] ?? 0);
                }
                ignore_user_abort(true);
                @set_time_limit(0);
                try {
                    $clientPortal?->assertDocument('complemento', $complementId, true);
                    $stampResult = local_complement_stamp_service()->stamp($complementId, $operatorId);
                } catch (Throwable $stampException) {
                    if (!$stampOnSave) throw $stampException;
                    flash('error', 'El complemento #' . $complementId . ' se guardó, pero no se pudo confirmar el timbrado. '
                        . $stampException->getMessage() . ' Revisa su estado antes de reintentar.');
                    redirect('?complement=detail&id=' . $complementId);
                }
                $message = (string) $stampResult['message'];
                try {
                    $emailResult = complement_email_service()->sendToComplementContact($complementId, $operatorId, true, true);
                    $message .= ' ' . ($emailResult['status'] === 'skipped'
                        ? $emailResult['message']
                        : 'Se adjuntaron el PDF y el XML al correo del cliente. ' . $emailResult['message']);
                } catch (Throwable $emailException) {
                    error_log('Complement automatic email #' . $complementId . ': ' . $emailException->getMessage());
                    $message .= ' El complemento quedó timbrado, pero el correo automático no pudo completarse: ' . $emailException->getMessage();
                }
                flash('success', $stampOnSave ? 'Complemento #' . $complementId . ' guardado. ' . $message : $message);
                redirect($stampOnSave ? '?complement=detail&id=' . $complementId : '?complement=list');
            } elseif ($postAction === 'complement_delete') {
                payment_complement_repository()->deletePending((int) ($_POST['id'] ?? 0));
                flash('success', 'Complemento pendiente eliminado junto con sus relaciones.');
                redirect('?complement=list');
            } elseif ($postAction === 'complement_resend') {
                $complementId = (int) ($_POST['id'] ?? 0);
                $clientPortal?->assertDocument('complemento', $complementId);
                ignore_user_abort(true);
                @set_time_limit(180);
                $emailResult = complement_email_service()->sendToComplementContact(
                    $complementId, current_operator_id(), true, true
                );
                flash('success', BillingEmailSender::resendMessage($emailResult));
                redirect('?complement=list');
            } else {
                throw new RuntimeException('Acción de complemento no permitida.');
            }
        } elseif ($invoiceModule) {
            if ($editingInvoice) {
                if ($postAction !== 'invoice_update' || !$id || (int) ($_POST['invoice_id'] ?? 0) !== $id) {
                    throw new RuntimeException('La solicitud no coincide con la factura en edición.');
                }
                invoice_repository()->updatePending($id, $_POST, current_operator_id());
                flash('success', 'Se guardaron los cambios de la factura #' . $id . '. Sigue pendiente de timbrado.');
                redirect($invoiceListReturn);
            } elseif (in_array($postAction, ['invoice_create', 'invoice_stamp'], true)) {
                $operatorId = current_operator_id();
                $isNewInvoice = $postAction === 'invoice_create';
                $stampOnSave = $isNewInvoice && ($_POST['stamp_on_save'] ?? '') === '1';
                if ($isNewInvoice) {
                    $submission = $_POST['stamp_submission'] ?? '';
                    $validSubmission = is_string($submission) && preg_match('/^[a-f0-9]{32}$/D', $submission) === 1;
                    $previousInvoiceId = $validSubmission ? (int) ($_SESSION['invoice_stamp_submissions'][$submission] ?? 0) : 0;
                    if ($stampOnSave) {
                        if (!$validSubmission) {
                            throw new RuntimeException('Recarga el formulario antes de guardar y timbrar la factura.');
                        }
                        ignore_user_abort(true);
                    }
                    if ($previousInvoiceId > 0 && (!$invoiceStampJson || !$stampOnSave)) {
                        redirect('?invoice=list&q=' . $previousInvoiceId);
                    }
                    if ($previousInvoiceId <= 0 && $invoiceReconciliationDay !== null) {
                        $reconciliationPaymentId = filter_var($_GET['payment_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
                        if ($reconciliationPaymentId !== (int) ($_POST['payment_id'] ?? 0)) {
                            throw new RuntimeException('El depósito asociado a la conciliación no coincide.');
                        }
                        invoice_repository()->manualReconciliationPrefill(
                            $reconciliationPaymentId,
                            $invoiceReconciliationDay
                        );
                    }
                    $invoiceId = $previousInvoiceId > 0 ? $previousInvoiceId : invoice_repository()->create($_POST, $operatorId);
                    if (!$stampOnSave) {
                        flash('success', 'Factura #' . $invoiceId . ' guardada con sus conceptos y relaciones. Quedó pendiente de timbrado.');
                        redirect($invoiceReconciliationDay !== null
                            ? '?movement=consiliador-manual&day=' . rawurlencode($invoiceReconciliationDay)
                            : '?invoice=list');
                    }
                    $_SESSION['invoice_stamp_submissions'][$submission] = $invoiceId;
                    $_SESSION['invoice_stamp_submissions'] = array_slice($_SESSION['invoice_stamp_submissions'], -50, null, true);
                } else {
                    $invoiceId = (int) ($_POST['id'] ?? 0);
                }
                $stampInvoiceId = $invoiceId > 0 ? $invoiceId : null;
                ignore_user_abort(true);
                @set_time_limit(0);
                try {
                    $clientPortal?->assertDocument('factura', $invoiceId, true);
                    $message = fiscal_document_service()->stampInvoice($invoiceId, $operatorId);
                } catch (Throwable $stampException) {
                    if (!$stampOnSave || $invoiceStampJson) throw $stampException;
                    flash('error', 'La factura #' . $invoiceId . ' se guardó, pero no se pudo confirmar el timbrado. '
                        . $stampException->getMessage() . ' Revisa su estado antes de reintentar.');
                    redirect('?invoice=list&q=' . $invoiceId);
                }
                try {
                    $emailResult = invoice_email_service()->sendToInvoiceContact($invoiceId, $operatorId, true, true);
                    $message .= ' ' . ($emailResult['status'] === 'skipped'
                        ? $emailResult['message']
                        : 'Se prepararon el PDF y el XML para el correo del cliente. ' . $emailResult['message']);
                } catch (Throwable $emailException) {
                    error_log('Invoice automatic email #' . $invoiceId . ': ' . $emailException->getMessage());
                    $message .= ' La factura quedó timbrada, pero el correo automático no pudo completarse: ' . $emailException->getMessage();
                }
                flash('success', $stampOnSave ? 'Factura #' . $invoiceId . ' guardada. ' . $message : $message);
                $stampRedirect = $stampOnSave ? '?invoice=list&q=' . $invoiceId : $invoiceListReturn;
                if ($invoiceStampJson) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['ok' => true, 'redirect' => $stampRedirect], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    exit;
                }
                redirect($stampRedirect);
            } elseif ($postAction === 'invoice_resend') {
                $invoiceId = (int) ($_POST['id'] ?? 0);
                $clientPortal?->assertDocument('factura', $invoiceId);
                ignore_user_abort(true);
                @set_time_limit(180);
                $result = invoice_email_service()->sendToInvoiceContact($invoiceId, current_operator_id(), true, true);
                flash('success', BillingEmailSender::resendMessage($result));
                redirect($invoiceListReturn);
            } elseif ($postAction === 'invoice_reprocess_ai' && $invoicePendingOnly) {
                $invoiceId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($invoiceId === false) {
                    throw new RuntimeException('Selecciona una factura pendiente válida.');
                }
                invoice_repository()->reprocessPendingAi($invoiceId);
                flash('success', 'Factura #' . $invoiceId . ' marcada para reprocesamiento por IA.');
                redirect('?' . http_build_query($_GET));
            } elseif ($postAction === 'invoice_delete') {
                invoice_repository()->deletePending((int) ($_POST['id'] ?? 0));
                flash('success', 'Factura pendiente eliminada junto con sus conceptos.');
                redirect($invoiceListReturn);
            } else {
                throw new RuntimeException('Acción de facturación no permitida.');
            }
        } elseif ($devModule) {
            if ($postAction === $xmlImportKey . '_preview') {
                $file = $_FILES[$xmlComplementModule ? 'complement_xml' : 'invoice_xml'] ?? null;
                if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Selecciona un archivo XML válido para continuar.');
                }
                if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > 5 * 1024 * 1024) {
                    throw new RuntimeException('El archivo XML debe pesar entre 1 byte y 5 MB.');
                }
                $temporaryPath = (string) ($file['tmp_name'] ?? '');
                if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
                    throw new RuntimeException('No fue posible validar el archivo recibido.');
                }
                $xml = file_get_contents($temporaryPath);
                if ($xml === false) throw new RuntimeException('No fue posible leer el archivo XML.');
                $importer = $xmlComplementModule ? xml_complement_import_service() : xml_invoice_import_service();
                if ($xmlComplementModule) {
                    $importer->parse($xml);
                } else {
                    $importer->inspect($xml);
                }
                foreach ((array) ($_SESSION[$xmlImportSessionKey] ?? []) as $oldToken => $stored) {
                    if ((int) ($stored['created'] ?? 0) < time() - 3600) unset($_SESSION[$xmlImportSessionKey][$oldToken]);
                }
                $importToken = bin2hex(random_bytes(20));
                $_SESSION[$xmlImportSessionKey][$importToken] = ['xml' => $xml, 'created' => time()];
                redirect($xmlImportUrl . '&token=' . rawurlencode($importToken));
            } elseif ($postAction === $xmlImportKey . '_save') {
                $importToken = (string) ($_POST['import_token'] ?? '');
                $stored = $_SESSION[$xmlImportSessionKey][$importToken] ?? null;
                if (!preg_match('/^[a-f0-9]{40}$/D', $importToken) || !is_array($stored)
                    || (int) ($stored['created'] ?? 0) < time() - 3600) {
                    throw new RuntimeException('La vista previa venció. Carga nuevamente el archivo XML.');
                }
                if ($xmlComplementModule) {
                    $complementId = xml_complement_import_service()->save((string) $stored['xml'], current_operator_id());
                    unset($_SESSION[$xmlImportSessionKey][$importToken]);
                    flash('success', 'Complemento #' . $complementId . ' importado y vinculado a sus facturas.');
                    redirect('?complement=detail&id=' . $complementId);
                }
                $invoiceId = xml_invoice_import_service()->save(
                    (string) ($stored['xml'] ?? ''),
                    (int) ($_POST['company_id'] ?? 0),
                    (int) ($_POST['receiver_id'] ?? 0),
                    current_operator_id()
                );
                unset($_SESSION[$xmlImportSessionKey][$importToken]);
                flash('success', 'Factura #' . $invoiceId . ' importada desde el XML con todos sus conceptos.');
                redirect('?invoice=list');
            } else {
                throw new RuntimeException('Acción de importación XML no permitida.');
            }
        } elseif ($movement) {
            $paymentId = (int) ($_POST['payment_id'] ?? 0);
            $operatorId = current_operator_id();
            if ($postAction === 'payment_notifier_queue' && $movementKey === 'notificador') {
                $result = payment_notifier_repository()->queue(
                    (string) ($_POST['subject'] ?? ''),
                    (string) ($_POST['message'] ?? ''),
                    is_array($_POST['recipient_phones'] ?? null) ? $_POST['recipient_phones'] : []
                );
                flash('success', $result['records'] . ' notificación' . ($result['records'] === 1 ? '' : 'es')
                    . ' preparada' . ($result['records'] === 1 ? '' : 's') . ' para '
                    . $result['clients'] . ' cliente' . ($result['clients'] === 1 ? '' : 's') . '.');
            } elseif ($postAction === 'manual_capture_create' && $movementKey === 'capturas-manuales') {
                $result = capture_analysis_service()->createManual($_POST, $operatorId);
                $message = 'Captura manual #' . $result['captureId'] . ' registrada como movimiento #' . $result['paymentId'] . '.';
                if ((int) $result['assignedClientId'] > 0) {
                    $message .= ' Se asignó a ' . ($result['assignedClient'] ?: ('la cartera #' . $result['assignedClientId'])) . '.';
                }
                if ((int) ($result['automaticInvoiceId'] ?? 0) > 0) {
                    $message .= ' Se generó la factura automática #' . $result['automaticInvoiceId'] . '.';
                }
                $captureId = (int) $result['captureId'];
                $_SESSION['manual_capture_results'][$captureId] = $message;
                $_SESSION['manual_capture_results'] = array_slice($_SESSION['manual_capture_results'], -20, null, true);
                redirect('?movement=capturas-manuales&view=manual&action=form&registered=' . $captureId);
            } elseif ($postAction === 'manual_capture_delete' && $movementKey === 'capturas-manuales') {
                $captureId = (int) ($_POST['capture_id'] ?? 0);
                capture_analysis_service()->deleteManual($captureId, $operatorId);
                flash('success', 'La captura manual #' . $captureId . ' y sus movimientos asociados fueron eliminados. Se conservó una copia en Capturas eliminadas.');
                redirect('?movement=capturas-manuales&view=manual');
            } elseif ($postAction === 'capture_delete' && $movementKey === 'capturas-manuales') {
                $captureId = (int) ($_POST['capture_id'] ?? 0);
                capture_analysis_service()->deleteCapture($captureId, $operatorId);
                flash('success', 'La captura #' . $captureId . ' fue eliminada y archivada para consulta.');
                redirect('?movement=capturas-manuales&view=deleted');
            } elseif ($postAction === 'movement_assignment_preview') {
                $expectsJson = true;
                $preview = movement_repository()->previewAssignments((array) ($_POST['assignments'] ?? []));
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => true, 'preview' => $preview], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                exit;
            } elseif ($postAction === 'movement_assign_batch') {
                $result = movement_repository()->assignBatch((array) ($_POST['assignments'] ?? []), $operatorId);
                flash('success', $result['movements'] . ' movimientos asignados. Se generaron ' . $result['commissions'] . ' movimientos de comisión.');
            } elseif ($postAction === 'stp_mark_for_return' && $movementKey === 'stp') {
                $orderId = filter_var($_POST['stp_order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                \App\MovementRepository::markStpForReturn(db(), $orderId === false ? 0 : $orderId, $operatorId);
                flash('success', 'La orden STP #' . $orderId . ' quedó marcada para devolución.');
                $returnUrl = (string) ($_POST['return_url'] ?? '');
                redirect(preg_match('/^\?movement=stp(?:&|$)/D', $returnUrl) ? $returnUrl : '?movement=stp');
            } elseif ($postAction === 'movement_mark_without_document') {
                if ($movementKey !== 'asignados'
                    || mb_strtolower(trim((string) (current_user()['type'] ?? '')), 'UTF-8') !== 'administrador') {
                    throw new RuntimeException('Solo un administrador puede realizar esta acción desde Movimientos asignados.');
                }
                movement_repository()->markWithoutDocument($paymentId, $operatorId);
                flash('success', 'El movimiento #' . $paymentId . ' se marcó como que no requiere documento.');
                $returnUrl = (string) ($_POST['return_url'] ?? '');
                if (!preg_match('/^\?movement=asignados(?:&|$)/D', $returnUrl)) {
                    $returnUrl = '?movement=asignados';
                }
                redirect($returnUrl);
            } elseif ($postAction === 'movement_assign') {
                $result = movement_repository()->assign($paymentId, (int) ($_POST['client_id'] ?? 0), $operatorId);
                flash('success', 'Movimiento asignado. Se generaron ' . $result['commissions'] . ' movimientos de comisión.');
            } elseif ($postAction === 'movement_unassign') {
                $result = movement_repository()->unassign($paymentId, $operatorId);
                flash('success', 'Movimiento desasignado. Se eliminaron ' . $result['removedCommissions'] . ' movimientos de comisión.');
            } elseif ($postAction === 'movement_reassign') {
                $result = movement_repository()->reassign($paymentId, (int) ($_POST['client_id'] ?? 0), $operatorId);
                flash('success', 'Movimiento reasignado y comisiones recalculadas.');
            } elseif ($postAction === 'movement_assign_document') {
                if ($movementKey !== 'asignados') {
                    throw new RuntimeException('La asociación manual solo está disponible en Movimientos asignados.');
                }
                $result = movement_repository()->assignDocument(
                    $paymentId,
                    (string) ($_POST['document_type'] ?? ''),
                    (int) ($_POST['document_id'] ?? 0),
                    $operatorId
                );
                $documentLabel = $result['documentType'] === 'invoice' ? 'Factura' : 'Complemento';
                flash('success', $documentLabel . ' #' . $result['documentId'] . ' relacionado con el movimiento #' . $paymentId . '.');
                $returnDocumentFilters = $_POST['return_doc_filter'] ?? [];
                $returnDocumentFilters = is_array($returnDocumentFilters) ? $returnDocumentFilters : [$returnDocumentFilters];
                $returnDocumentFilters = array_values(array_unique(array_intersect(
                    array_map('strval', $returnDocumentFilters),
                    ['internal', 'document', 'none']
                )));
                if (in_array('document', $returnDocumentFilters, true) && in_array('none', $returnDocumentFilters, true)) {
                    $returnDocumentFilters = array_values(array_filter(
                        $returnDocumentFilters,
                        static fn (string $filter): bool => $filter !== 'none'
                    ));
                }
                $returnMovementType = in_array((string) ($_POST['return_movement_type'] ?? ''), ['', 'deposit', 'withdrawal'], true)
                    ? (string) ($_POST['return_movement_type'] ?? '')
                    : '';
                [$returnFrom, $returnTo] = filter_date_range(
                    $_POST['return_from'] ?? '',
                    $_POST['return_to'] ?? ''
                );
                $returnPerPage = in_array((string) ($_POST['return_per_page'] ?? '25'), ['25', '50', '100', 'all'], true)
                    ? (string) ($_POST['return_per_page'] ?? '25')
                    : '25';
                $returnQuery = mb_substr(trim((string) ($_POST['return_q'] ?? '')), 0, 160);
                if ($returnPerPage === 'all' && $returnQuery === '' && $returnDocumentFilters === []
                    && $returnMovementType === '' && $returnFrom === '' && $returnTo === '') {
                    $returnPerPage = '25';
                }
                $returnParams = [
                    'movement' => 'asignados',
                    'client' => max(0, (int) ($_POST['return_client'] ?? 0)) ?: null,
                    'q' => $returnQuery ?: null,
                    'doc_filter' => $returnDocumentFilters ?: null,
                    'movement_type' => $returnMovementType ?: null,
                    'from' => $returnFrom ?: null,
                    'to' => $returnTo ?: null,
                    'date_type' => ($_POST['return_date_type'] ?? '') === 'bank' ? 'bank' : 'assigned',
                    'per_page' => $returnPerPage,
                    'page' => max(1, (int) ($_POST['return_page'] ?? 1)),
                ];
                redirect('?' . http_build_query(array_filter(
                    $returnParams,
                    static fn (mixed $value): bool => $value !== null && $value !== ''
                )));
            } elseif ($postAction === 'transfer_create' && $movementKey === 'traspasos') {
                $originId = (int) ($_POST['origin_id'] ?? 0);
                $destinationId = (int) ($_POST['destination_id'] ?? 0);
                $amount = (float) str_replace([',', '$', ' '], '', (string) ($_POST['amount'] ?? '0'));
                $result = movement_repository()->createTransfer(
                    $originId, $destinationId, $amount, (string) ($_POST['detail'] ?? ''), $operatorId
                );
                $_SESSION['transfer_results'][$result['entryId']] = $result + compact('originId', 'destinationId');
                $_SESSION['transfer_results'] = array_slice($_SESSION['transfer_results'], -20, null, true);
                redirect('?movement=traspasos&action=form&registered=' . $result['entryId']);
            } elseif ($postAction === 'transfer_delete') {
                movement_repository()->deleteTransfer($paymentId, $operatorId);
                flash('success', 'Se eliminaron la entrada y la salida del traspaso.');
            } else {
                throw new RuntimeException('Acción de movimiento no permitida.');
            }
            redirect('?movement=' . rawurlencode($movementKey));
        } elseif ($catalog) {
            if ($postAction === 'save') {
                $recordId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
                $savedId = $key === 'usuarios' && (string) ($_POST['company_access_form'] ?? '') === '1'
                    ? repository()->saveUserWithCompanies(
                        $catalog,
                        $_POST,
                        $recordId,
                        $_FILES,
                        $_POST['company_relations'] ?? [],
                        current_operator_id()
                    )
                    : repository()->save($catalog, $_POST, $recordId, current_operator_id(), $_FILES);
                flash('success', 'Registro guardado correctamente (ID ' . $savedId . ').');
            } elseif ($postAction === 'delete') {
                repository()->delete($catalog, (int) ($_POST['id'] ?? 0), current_operator_id());
                flash('success', 'Registro eliminado correctamente.');
            } else {
                throw new RuntimeException('Acción no permitida.');
            }
            redirect('?catalog=' . rawurlencode($key));
        } else {
            throw new RuntimeException('Módulo desconocido.');
        }
    }
} catch (Throwable $exception) {
    if ($expectsJson) {
        http_response_code(422);
        header('Content-Type: application/json; charset=UTF-8');
        $errorMessage = $exception->getMessage();
        if ($invoiceStampJson && (!($exception instanceof RuntimeException) || $exception instanceof PDOException)) {
            $requestId = auth_request_id();
            error_log('Invoice stamp request ' . $requestId . ': ' . get_class($exception));
            $errorMessage = 'Se produjo un error interno al timbrar. Referencia: ' . $requestId . '.';
        }
        if ($invoiceStampJson && $stampInvoiceId !== null) {
            $errorMessage = 'Factura #' . $stampInvoiceId . ".\n" . $errorMessage;
        }
        echo json_encode(['ok' => false, 'message' => $errorMessage], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if ($editingInvoice) {
        flash('error', $exception instanceof PDOException ? 'No se pudieron guardar los cambios de la factura.' : $exception->getMessage());
        redirect($invoiceListReturn);
    }
    flash('error', $exception->getMessage());
    if ($catalog && $key === 'usuarios' && ($postAction ?? '') === 'save') {
        redirect('?' . http_build_query(['catalog' => 'usuarios', 'action' => 'form', 'id' => $id]));
    }
    if ($invoiceReconciliationDay !== null && ($postAction ?? '') === 'invoice_create') {
        redirect('?' . http_build_query([
            'invoice' => 'create',
            'payment_id' => filter_var($_GET['payment_id'] ?? null, FILTER_VALIDATE_INT) ?: 0,
            'reconciliation_day' => $invoiceReconciliationDay,
        ]));
    }
    if ($invoiceDistributionArea || ($invoicePendingOnly && ($postAction ?? '') === 'invoice_reprocess_ai')) {
        redirect('?' . http_build_query($_GET));
    }
    $target = $movementKey === 'capturas-manuales' && (string) ($_POST['action'] ?? '') === 'manual_capture_create'
        ? '?movement=capturas-manuales&view=manual&action=form'
        : ($movementKey === 'capturas-manuales'
            ? '?movement=capturas-manuales&view=' . rawurlencode((string) ($_POST['return_view'] ?? 'manual'))
            : ($devModule ? $xmlImportUrl : ($complementModule ? '?complement=' . rawurlencode($complementView) : ($invoiceModule ? '?invoice=' . rawurlencode($invoiceView) : ($movement ? '?movement=' . rawurlencode($movementKey) : ($catalog ? '?catalog=' . rawurlencode($key) : './'))))));
    redirect($target);
}

$flash = take_flash();
$movementDocumentAssignment = null;
if ($movementKey === 'asignados' && $action === 'assign-document') {
    try {
        $documentPaymentId = filter_var($_GET['payment_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        $movementDocumentAssignment = movement_repository()->documentCandidates($documentPaymentId);
    } catch (Throwable $exception) {
        flash('error', $exception->getMessage());
        redirect('?movement=asignados');
    }
}
$complementPrefill = null;
$complementPaymentPrefill = null;
$invoicePaymentPrefill = null;
$invoiceEdit = null;
if ($editingInvoice) {
    try {
        $invoiceEdit = invoice_repository()->pendingForEdit((int) $id);
        $invoiceTitle .= ' #' . $invoiceEdit['id'];
    } catch (RuntimeException $exception) {
        flash('error', $exception instanceof PDOException ? 'No se pudo abrir la factura.' : $exception->getMessage());
        redirect($invoiceListReturn);
    }
}
if ($complementView === 'create' && (isset($_GET['invoice_id']) || isset($_GET['payment_id']))) {
    $fromPayment = !isset($_GET['invoice_id']);
    try {
        if ($fromPayment) {
            $sourcePaymentId = filter_var($_GET['payment_id'], FILTER_VALIDATE_INT) ?: 0;
            $complementPaymentPrefill = payment_complement_repository()->paymentPrefill($sourcePaymentId);
            $sourceInvoiceId = $complementPaymentPrefill['source_invoice_id'];
        } else {
            $sourceInvoiceId = filter_var($_GET['invoice_id'], FILTER_VALIDATE_INT) ?: 0;
        }
        if (!$fromPayment || $sourceInvoiceId > 0) {
            $complementPrefill = payment_complement_repository()->invoiceById($sourceInvoiceId);
            if (!$complementPrefill || (int) $complementPrefill['metodo_pago'] !== 2) {
                throw new RuntimeException('La factura seleccionada no existe o no usa el método PPD.');
            }
            $clientPortal?->assertCompany((int) $complementPrefill['company_id']);
            if (trim((string) $complementPrefill['uuid']) === '') {
                throw new RuntimeException('La factura PPD debe estar timbrada antes de crear su complemento de pago.');
            }
            if ((float) $complementPrefill['saldo'] <= 0) {
                throw new RuntimeException('La factura seleccionada ya no tiene saldo pendiente.');
            }
        }
    } catch (Throwable $exception) {
        flash('error', $exception->getMessage());
        redirect($fromPayment ? '?movement=asignados' : '?invoice=list');
    }
}
if ($invoiceView === 'create' && isset($_GET['payment_id'])) {
    try {
        $sourcePaymentId = filter_var($_GET['payment_id'], FILTER_VALIDATE_INT) ?: 0;
        $invoicePaymentPrefill = $invoiceReconciliationDay !== null
            ? invoice_repository()->manualReconciliationPrefill($sourcePaymentId, $invoiceReconciliationDay)
            : invoice_repository()->paymentPrefill($sourcePaymentId);
    } catch (Throwable $exception) {
        flash('error', $exception->getMessage());
        redirect($invoiceReconciliationDay !== null
            ? '?movement=consiliador-manual&day=' . rawurlencode($invoiceReconciliationDay)
            : '?movement=asignados');
    }
}
$record = null;
$userCompanyOptions = [];
if ($catalog && $action === 'form' && $id) {
    $record = repository()->find($catalog, $id);
    if (!$record) {
        flash('error', 'No se encontró el registro solicitado.');
        redirect('?catalog=' . rawurlencode($key));
    }
}
if ($catalog && $key === 'usuarios' && $action === 'form') {
    $userCompanyOptions = repository()->userCompanyOptions($id ?: null);
}

$companyError = null;
$companyData = null;
$companyResult = null;
$companySummary = null;
$companyCapture = null;
$renderCompanyCapture = $companyView === 'capture' && ($_GET['capture_format'] ?? '') === 'rendered';
if ($companyModule) {
    try {
        $operatorId = current_operator_id();
        $companyPage = max(1, (int) ($_GET['page'] ?? 1));
        if ($companyView === 'list') {
            $companyResult = company_panel_repository()->companies(
                trim((string) ($_GET['q'] ?? '')),
                $companyPage,
                $operatorId,
                (int) ($_GET['per_page'] ?? 6),
                (string) ($_GET['sort'] ?? 'id_asc')
            );
        } else {
            $companyId = (int) ($id ?? 0);
            $companyData = company_panel_repository()->company($companyId, $operatorId);
            if ($companyView === 'detail') {
                $companySummary = company_panel_repository()->summary($companyId, $operatorId);
            } elseif ($companyView === 'captures') {
                $companyResult = company_panel_repository()->captures($companyId, $_GET, $companyPage, $operatorId);
            } elseif ($companyView === 'movements') {
                $companyResult = company_panel_repository()->movements($companyId, $_GET, $companyPage, $operatorId);
            } elseif ($companyView === 'capture') {
                $captureId = (int) ($_GET['capture_id'] ?? 0);
                $companyCapture = company_panel_repository()->capture($companyId, $captureId, $operatorId, $renderCompanyCapture);
                $companyResult = company_panel_repository()->captureMovements($captureId, $companyPage);
            } elseif ($companyView === 'account') {
                $companyResult = company_panel_repository()->accountMovements(
                    $companyId, (int) ($_GET['account_id'] ?? 0), $_GET, $companyPage, $operatorId
                );
            } elseif ($companyView === 'analyze') {
                $companyResult = ['account' => company_panel_repository()->accountMovements(
                    $companyId, (int) ($_GET['account_id'] ?? 0), [], 1, $operatorId, 1
                )['account']];
            }
        }
    } catch (Throwable $exception) {
        $companyError = $exception->getMessage();
    }
}
$groupError = null;
$groupData = null;
$groupRows = [];
if ($groupModule) {
    try {
        if ($groupView === 'detail') {
            $groupData = group_repository()->group((int) ($id ?? 0), current_operator_id());
        } else {
            $groupRows = group_repository()->groups(current_operator_id());
        }
    } catch (Throwable $exception) {
        $groupError = $exception->getMessage();
    }
}
$statisticsError = null;
$statisticsResult = null;
$statisticsClients = [];
if ($statisticsModule) {
    try {
        $statisticsClients = ($statistic['clientFilter'] ?? false) ? statistics_repository()->clients() : [];
        $statisticsResult = statistics_repository()->run($statisticsKey, $_GET);
    } catch (Throwable $exception) {
        $statisticsError = $exception->getMessage();
    }
}
$paymentNotifierRecipients = $movementKey === 'notificador'
    ? payment_notifier_repository()->recipientGroups()
    : [];
$xmlInvoiceToken = $devModule ? (string) ($_GET['token'] ?? '') : '';
$xmlInvoicePreview = null;
if ($devModule && $xmlInvoiceToken !== '') {
    $storedImport = $_SESSION[$xmlImportSessionKey][$xmlInvoiceToken] ?? null;
    if (!preg_match('/^[a-f0-9]{40}$/D', $xmlInvoiceToken) || !is_array($storedImport)
        || (int) ($storedImport['created'] ?? 0) < time() - 3600) {
        unset($_SESSION[$xmlImportSessionKey][$xmlInvoiceToken]);
        flash('error', 'La vista previa del XML venció. Carga nuevamente el archivo.');
        redirect($xmlImportUrl);
    }
    try {
        $importer = $xmlComplementModule ? xml_complement_import_service() : xml_invoice_import_service();
        $xmlInvoicePreview = $importer->inspect((string) ($storedImport['xml'] ?? ''));
    } catch (Throwable $exception) {
        unset($_SESSION[$xmlImportSessionKey][$xmlInvoiceToken]);
        flash('error', $exception->getMessage());
        redirect($xmlImportUrl);
    }
}
$passkeys = $securityModule ? passkey_repository()->publicCredentialsForUser(current_operator_id()) : [];
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <base href="<?= e(app_url('/')) ?>">
    <link rel="icon" href="assets/favicon.ico?v=20261119" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png?v=20261119">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png?v=20261119">
    <title><?= e($devModule ? $xmlImportLabel : ($securityModule ? 'Llaves de acceso' : ($statistic['label'] ?? ($groupModule ? ($groupData['nombre'] ?? 'Grupos') : ($companyModule ? ($companyData['razon'] ?? 'Empresas') : ($complementModule ? ($complementView === 'create' ? 'Nuevo complemento de pago' : ($complementView === 'detail' ? 'Facturas asociadas al complemento' : 'Complementos de pago')) : ($invoiceModule ? $invoiceTitle : ($catalog['label'] ?? $report['label'] ?? $movement['label'] ?? 'Sistema 14')))))))) ?> · Sistema 14</title>
    <!-- Restaurar el tema y la posición del menú antes de mostrar los componentes. -->
    <script src="<?= e(versioned_asset('assets/theme.js')) ?>"></script>
    <script src="<?= e(versioned_asset('assets/navigation.js')) ?>"></script>
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/theme.css')) ?>">
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/app.css')) ?>">
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/chat.css')) ?>">
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/dark.css')) ?>" media="screen">
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/navigation.css')) ?>">
    <?php if ($invoiceListView): ?><link rel="stylesheet" href="<?= e(versioned_asset('assets/invoice-list.css')) ?>"><?php endif; ?>
    <?php if ($invoiceView === 'desahogo'): ?>
        <link rel="stylesheet" href="<?= e(versioned_asset('assets/invoice-distribution.css')) ?>">
    <?php endif; ?>
</head>
<body class="<?= $companyModule ? 'company-module' : '' ?><?= $companyView === 'list' ? ' company-directory-module' : '' ?><?= $companyView === 'detail' ? ' company-detail-module' : '' ?>">
<a class="skip-link" href="#main-content">Saltar al contenido</a>
<aside class="sidebar" id="s14-sidebar">
    <div class="sidebar-brand-row">
        <a class="brand" href="./" aria-label="Ir al panel principal de Sistema 14"><span class="s14-mark"><img src="assets/logo-s14.png" alt="Sistema 14"></span></a>
        <button class="nav-position-toggle" type="button" aria-controls="s14-sidebar" aria-label="Cambiar a menú horizontal" hidden>
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <rect x="3" y="4" width="18" height="16" rx="2.5"/>
                <path class="nav-top-icon" d="M4 9h16M5 6.5h14"/>
                <path class="nav-side-icon" d="M9 5v14M6 6v12"/>
            </svg>
        </button>
        <button class="mobile-menu-toggle" type="button" aria-controls="s14-sidebar" aria-expanded="false" aria-label="Abrir menú principal">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
        </button>
    </div>
    <div class="nav-strip">
    <button class="nav-scroll nav-prev" type="button" aria-label="Ver opciones anteriores" aria-controls="main-nav">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>
    </button>
    <nav class="main-nav" id="main-nav" aria-label="Principal">
        <?php if ($clientPortal === null): ?>
        <a class="dashboard-link <?= $dashboardModule ? 'active' : '' ?>" href="./">
            <span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11.5 12 4l9 7.5M5.5 10v10h13V10M9.5 20v-6h5v6"/></svg></span>
            <span class="nav-long">Panel principal</span><span class="nav-short">Inicio</span>
        </a>
        <a class="dashboard-link <?= $companyModule ? 'active' : '' ?>" href="?companies=list">
            <span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V4h14v17M3 21h18M8 8h2m4 0h2m-8 4h2m4 0h2m-8 4h2m4 0h2"/></svg></span>
            <span class="nav-long">Panel de empresas</span><span class="nav-short">Empresas</span>
        </a>
        <a class="dashboard-link <?= $groupModule ? 'active' : '' ?>" href="?groups=list">
            <span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm8-1a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5ZM3 20a5 5 0 0 1 10 0m0-7a4 4 0 0 1 8 4v3"/></svg></span>
            <span class="nav-long">Grupos de carteras</span><span class="nav-short">Grupos</span>
        </a>
        <?php endif; ?>
        <?php if ($canAccessCatalogs): ?>
        <details class="catalog-menu" <?= $catalog ? 'open' : '' ?>>
            <summary>
                <span><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5.5 12 2l8 3.5-8 3.5-8-3.5Zm0 6L12 15l8-3.5M4 17.5 12 21l8-3.5"/></svg></span> Catálogos</span>
                <span class="chevron"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 8 4 4 4-4"/></svg></span>
            </summary>
            <div class="catalog-links">
                <?php foreach ($catalogs as $navKey => $item): ?>
                    <?php if (in_array($navKey, ['cuentas-especiales', 'fondeadoras', 'contactos'], true)) continue; ?>
                    <a class="<?= $key === $navKey ? 'active' : '' ?>" href="?catalog=<?= e($navKey) ?>">
                        <span></span><?= e($item['label']) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
        <details class="catalog-menu movement-menu" <?= $movement && !in_array($movementKey, ['totales', 'stp', 'consiliador-manual'], true) ? 'open' : '' ?>>
            <summary>
                <span><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h14m0 0-3-3m3 3-3 3M20 16H6m0 0 3 3m-3-3 3-3"/></svg></span> Movimientos</span>
                <span class="chevron"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 8 4 4 4-4"/></svg></span>
            </summary>
            <div class="catalog-links">
                <?php foreach ($movements as $navKey => $item): ?>
                    <?php if (in_array($navKey, ['totales', 'stp', 'consiliador-manual'], true) || ($navKey === 'cartera' && $clientPortal === null)) continue; ?>
                    <a class="<?= $movementKey === $navKey ? 'active' : '' ?>" href="?movement=<?= e($navKey) ?>">
                        <span></span><?= e($item['label']) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </details>
        <details class="catalog-menu" <?= $invoiceModule || $complementModule || $isManualReconciliation ? 'open' : '' ?>>
            <summary><span><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h10l3 3v15H6V3Zm10 0v4h4M9 11h6m-6 4h6m-6 4h4"/></svg></span> Facturación</span><span class="chevron"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 8 4 4 4-4"/></svg></span></summary>
            <div class="catalog-links">
                <a class="<?= $invoiceView === 'list' || $editingInvoice ? 'active' : '' ?>" href="?invoice=list"><span></span>Facturas</a>
                <?php if ($clientPortal === null): ?><a class="<?= $invoiceView === 'desahogo' ? 'active' : '' ?>" href="?invoice=desahogo"><span></span>Desahogo facturas</a><?php endif; ?>
                <?php if ($clientPortal === null): ?><a class="<?= $invoiceDistributionArea ? 'active' : '' ?>" href="?invoice=area-desahogo"><span></span>Área de desahogo</a><?php endif; ?>
                <a class="<?= $complementModule ? 'active' : '' ?>" href="?complement=list"><span></span>Complementos de pago</a>
                <?php if ($clientPortal === null): ?><a class="<?= $isManualReconciliation ? 'active' : '' ?>" href="?movement=consiliador-manual"><span></span>Consiliador manual</a><?php endif; ?>
            </div>
        </details>
        <?php if ($clientPortal === null): ?>
        <details class="catalog-menu report-menu" <?= ($report && !in_array($reportKey, $devReportKeys, true)) || in_array($movementKey, ['totales', 'stp'], true) || $bankingModule ? 'open' : '' ?>>
            <summary>
                <span><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18H6V3Zm3 5h6m-6 4h6m-6 4h4"/></svg></span> Reportes</span>
                <span class="chevron"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 8 4 4 4-4"/></svg></span>
            </summary>
            <div class="catalog-links">
                <a class="<?= $movementKey === 'totales' ? 'active' : '' ?>" href="?movement=totales"><span></span>Log de movimientos</a>
                <a class="<?= $movementKey === 'stp' ? 'active' : '' ?>" href="?movement=stp"><span></span>Movimientos STP</a>
                <?php if (BankingEditorService::isAllowed((string) (current_user()['type'] ?? ''))): ?><a class="<?= $bankingModule ? 'active' : '' ?>" href="?banking=editor"><span></span>Editor del banking</a><?php endif; ?>
                <?php foreach ($reports as $navKey => $item): ?>
                    <?php if (in_array($navKey, ['disparador', 'facturas-canceladas', 'log-general'], true) || in_array($navKey, $devReportKeys, true)) continue; ?>
                    <a class="<?= $reportKey === $navKey ? 'active' : '' ?>" href="?report=<?= e($navKey) ?>">
                        <span></span><?= e($item['label']) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </details>
        <details class="catalog-menu dev-menu" <?= $devModule || in_array($reportKey, $devReportKeys, true) ? 'open' : '' ?>>
            <summary>
                <span><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 9-4 3 4 3m8-6 4 3-4 3m-2-9-4 12"/></svg></span> Dev</span>
                <span class="chevron"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 8 4 4 4-4"/></svg></span>
            </summary>
            <div class="catalog-links">
                <?php foreach ($devReportKeys as $navKey): ?>
                    <a class="<?= $reportKey === $navKey ? 'active' : '' ?>" href="?report=<?= e($navKey) ?>">
                        <span></span><?= e($reports[$navKey]['label']) ?>
                    </a>
                <?php endforeach; ?>
                <a class="<?= $devView === 'xml-invoices' ? 'active' : '' ?>" href="?dev=xml-invoices"><span></span>Carga de XML</a>
                <a class="<?= $xmlComplementModule ? 'active' : '' ?>" href="?dev=xml-complements"><span></span>Carga de complementos XML</a>
            </div>
        </details>
        <details class="catalog-menu statistics-menu" <?= $statisticsModule ? 'open' : '' ?>>
            <summary>
                <span><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 20v-7h4v7m2 0V9h4v11m2 0V4h4v16M3 20h19"/></svg></span> Estadísticas</span>
                <span class="chevron"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 8 4 4 4-4"/></svg></span>
            </summary>
            <div class="catalog-links">
                <?php foreach ($statistics as $navKey => $item): ?>
                    <a class="<?= $statisticsKey === $navKey ? 'active' : '' ?>" href="?statistics=<?= e($navKey) ?>">
                        <span></span><?= e($item['label']) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
    </nav>
    <button class="nav-scroll nav-next" type="button" aria-label="Ver más opciones" aria-controls="main-nav">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    </button>
    </div>
    <?php $signedUser = current_user(); ?>
    <button class="nav-account-toggle" type="button" aria-controls="nav-account" aria-expanded="false" aria-label="Cuenta y preferencias" title="Cuenta y preferencias">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
    </button>
    <div id="nav-account">
    <div class="session-user">
        <span class="session-avatar"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 8a7 7 0 0 1 14 0"/></svg></span>
        <div class="session-copy"><span><?= e($signedUser['name'] ?? '') ?></span><small><?= e($signedUser['type'] ?? '') ?></small></div>
        <a class="session-security-link <?= $securityModule ? 'active' : '' ?>" href="?security=passkeys">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="8" cy="15" r="3"/><path d="M10.5 13 20 3m-3 3 2 2m-5 1 2 2"/></svg>
            Seguridad
        </a>
        <form method="post" action="?auth=logout">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button type="submit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 5H5v14h5m4-3 4-4-4-4m4 4H9"/></svg>Cerrar sesión</button>
        </form>
    </div>
    <p class="phase">
        <span>Sistema 14 · PHP <?= e(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) ?></span>
        <button type="button" class="theme-switch" role="switch" aria-label="Modo oscuro" aria-checked="false" data-theme-switch hidden>
            <span class="theme-track" aria-hidden="true">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5"/></svg>
                <svg viewBox="0 0 24 24"><path d="M20.5 14A9 9 0 0 1 10 3.5 9 9 0 1 0 20.5 14Z"/></svg>
            </span>
        </button>
    </p>
    </div>
</aside>

<main id="main-content">
    <header class="topbar">
        <div class="topbar-copy">
            <p class="eyebrow"><?= $devModule ? 'Herramientas de desarrollo' : ($securityModule ? 'Seguridad de la cuenta' : ($statisticsModule ? 'Análisis operativo' : ($groupModule ? 'Carteras agrupadas' : ($companyModule ? 'Tesorería por empresa' : ($invoiceModule || $complementModule ? 'Facturación CFDI' : ($report || in_array($movementKey, ['totales', 'stp'], true) ? 'Consulta y análisis' : ($movement ? 'Operación' : 'Administración'))))))) ?></p>
            <h1><?= e($devModule ? $xmlImportLabel : ($securityModule ? 'Llaves de acceso' : ($statistic['label'] ?? ($groupModule ? ($groupData['nombre'] ?? 'Grupos de carteras') : ($companyModule ? ($companyData['razon'] ?? 'Panel de empresas') : ($complementModule ? ($complementView === 'create' ? 'Nuevo complemento de pago' : ($complementView === 'detail' ? 'Facturas asociadas al complemento' : 'Complementos de pago')) : ($invoiceModule ? $invoiceTitle : ($catalog['label'] ?? $report['label'] ?? ($movementAction === 'transfer' && $action === 'form' ? 'Nuevo traspaso' : ($movement['label'] ?? 'Panel principal')))))))))) ?></h1>
            <?php if ($invoiceView === 'desahogo'): ?><p class="topbar-description">Distribuye el monto en facturas internas de $40,000 a $400,000 cada una.</p><?php endif; ?>
            <?php if ($dashboardModule): ?><p class="topbar-description">Visión general de saldos, movimientos y carteras de clientes del sistema.</p><?php endif; ?>
            <?php if ($securityModule): ?><p class="topbar-description">Administra los dispositivos que pueden autenticar tu cuenta sin contraseña.</p><?php endif; ?>
        </div>
        <div class="topbar-actions">
            <?php if ($clientPortal === null) require __DIR__ . '/views/chat-launcher.php'; ?>
            <button type="button" class="global-search-trigger" data-global-search-open aria-haspopup="dialog" aria-controls="global-search-dialog">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
                <span>Buscar</span><kbd>Ctrl K</kbd>
            </button>
            <?php if ($catalog && $action !== 'form'): ?>
                <a class="button primary" href="?catalog=<?= e($key) ?>&amp;action=form">+ Nuevo registro</a>
            <?php elseif ($movementKey === 'capturas-manuales' && $action !== 'form'): ?>
                <a class="button primary" href="?movement=capturas-manuales&amp;view=manual&amp;action=form">+ Nueva captura</a>
            <?php elseif ($movementKey === 'traspasos' && $action !== 'form'): ?>
                <a class="button primary" href="?movement=traspasos&amp;action=form">+ Nuevo traspaso</a>
            <?php elseif ($invoiceView === 'list' && $canIssueFiscalDocuments): ?>
                <a class="button primary" href="?invoice=create">+ Nueva factura</a>
            <?php elseif ($complementView === 'list' && $canIssueFiscalDocuments): ?>
                <a class="button primary" href="?complement=create">+ Nuevo complemento</a>
            <?php elseif ($dashboardModule): ?>
                <div class="dashboard-calculator-shortcuts" aria-label="Calculadoras">
                    <button type="button" class="calculator-shortcut" data-calculator-open="balance" aria-label="Abrir calculadora de saldos" title="Calculadora de saldos">$</button>
                    <button type="button" class="calculator-shortcut" data-calculator-open="banking" aria-label="Abrir calculadora de banking" title="Calculadora de banking">%</button>
                    <button type="button" class="calculator-shortcut" data-calculator-open="dispersal" aria-label="Abrir dispersor" title="Dispersor"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h14m0 0-3-3m3 3-3 3M20 16H6m0 0 3 3m-3-3 3-3"/></svg></button>
                    <button type="button" class="calculator-shortcut mailbox-shortcut" data-calculator-open="fondeadora" data-fondeadora-open aria-label="Actualizar correos de Fondeadora" aria-controls="fondeadoraMailboxModal" title="Actualizar correos de Fondeadora"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18v12H3V6Zm1 1 8 6 8-6M18 16h3m-1.5-1.5V18"/></svg></button>
                </div>
            <?php endif; ?>
        </div>
    </header>

    <div class="global-search-backdrop" data-global-search-backdrop hidden>
        <section class="global-search-dialog" id="global-search-dialog" role="dialog" aria-modal="true" aria-labelledby="global-search-title" aria-describedby="global-search-help">
            <header class="global-search-header">
                <span class="global-search-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg></span>
                <div><h2 id="global-search-title">Búsqueda general</h2><p id="global-search-help"><?= $clientPortal ? 'Busca movimientos, facturas y complementos de tu cartera.' : 'Busca pagos, facturas y capturas de estados de cuenta.' ?></p></div>
                <button type="button" class="global-search-close" data-global-search-close aria-label="Cerrar búsqueda"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
            </header>
            <form class="global-search-form" data-global-search-form role="search">
                <label class="sr-only" for="global-search-input">Buscar por ID, descripción, monto, folio, UUID o referencia</label>
                <span class="global-search-input-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg></span>
                <input id="global-search-input" type="search" name="q" minlength="2" maxlength="120" autocomplete="off" spellcheck="false" placeholder="ID, descripción, monto, folio, UUID o referencia…" aria-describedby="global-search-status">
                <kbd>Esc</kbd>
            </form>
            <div class="global-search-status" id="global-search-status" data-global-search-status role="status" aria-live="polite">Escribe al menos 2 caracteres para buscar.</div>
            <div class="global-search-results" data-global-search-results></div>
        </section>
    </div>

    <?php if ($flash): ?>
        <div class="toast-stack" aria-live="polite">
            <div class="glass-toast <?= e($flash['type']) ?>" data-auto-dismiss>
                <span class="toast-icon"><?= $flash['type'] === 'success' ? '✓' : '!' ?></span>
                <div><strong><?= $flash['type'] === 'success' ? 'Operación completada' : 'No se pudo completar' ?></strong><p><?= e($flash['message']) ?></p></div>
                <button type="button" class="toast-close" aria-label="Cerrar notificación">×</button>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($devModule): ?>
        <?php require APP_ROOT . ($xmlComplementModule ? '/views/xml-complement-upload.php' : '/views/xml-invoice-upload.php'); ?>
    <?php elseif ($securityModule): ?>
        <?php require APP_ROOT . '/views/passkeys.php'; ?>
    <?php elseif ($groupModule): ?>
        <?php if ($groupError): ?>
            <section class="panel"><div class="empty"><strong>No se pudo abrir el módulo de grupos.</strong><br><?= e($groupError) ?><br><a class="button action" href="?groups=list">Volver a grupos</a></div></section>
        <?php elseif ($groupView === 'list'): ?>
            <?php
            $groupsBalance = array_sum(array_map(static fn (array $group): float => (float) $group['saldo'], $groupRows));
            $groupsWallets = array_sum(array_map(static fn (array $group): int => (int) $group['carteras'], $groupRows));
            ?>
            <section class="group-directory" aria-labelledby="group-directory-title">
                <header class="group-directory-hero">
                    <div><span class="group-hero-mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm8-1a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5ZM3 20a5 5 0 0 1 10 0m0-7a4 4 0 0 1 8 4v3"/></svg></span><div><h2 id="group-directory-title">Saldos por grupo</h2><p>Carteras consolidadas por el grupo asignado en su configuración.</p></div></div>
                    <div class="group-total"><span>Saldo agrupado</span><strong><?= e(report_value($groupsBalance, 'money')) ?></strong><small><?= number_format($groupsWallets) ?> carteras en <?= number_format(count($groupRows)) ?> grupos</small></div>
                </header>

                <div class="group-grid">
                    <?php foreach ($groupRows as $group): ?>
                        <article class="group-card" style="--group-accent: <?= e($group['color']) ?>">
                            <header><span class="group-card-id">#<?= e($group['id']) ?></span><span class="group-output-account"><?= e($group['cuenta_salida_nombre']) ?></span></header>
                            <h3><?= e($group['nombre']) ?></h3>
                            <div class="group-card-balance"><span>Saldo acreditable</span><strong><?= e(report_value($group['saldo'], 'money')) ?></strong></div>
                            <div class="group-card-meta"><span><?= number_format((int) $group['carteras']) ?> cartera<?= (int) $group['carteras'] === 1 ? '' : 's' ?></span><?php if (trim((string) ($group['cliente_padre_nombre'] ?? '')) !== ''): ?><span>Líder: <?= e($group['cliente_padre_nombre']) ?></span><?php endif; ?></div>
                            <div class="group-member-stack" aria-label="Carteras del grupo">
                                <?php foreach (array_slice($group['integrantes'], 0, 5) as $member): ?><span title="<?= e($member) ?>"><?= e(mb_strtoupper(mb_substr((string) $member, 0, 1))) ?></span><?php endforeach; ?>
                                <?php if (count($group['integrantes']) > 5): ?><span class="group-member-more">+<?= count($group['integrantes']) - 5 ?></span><?php endif; ?>
                                <?php if ($group['integrantes'] === []): ?><small>Sin carteras activas</small><?php endif; ?>
                            </div>
                            <footer><a class="button action" href="?groups=detail&amp;id=<?= e($group['id']) ?>">Ver carteras <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 10h12m0 0-4-4m4 4-4 4"/></svg></a></footer>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($groupRows === []): ?><p class="empty">No hay grupos configurados.</p><?php endif; ?>
                </div>
            </section>
        <?php else: ?>
            <?php $groupAccent = (string) $groupData['color']; ?>
            <section class="group-detail" style="--group-accent: <?= e($groupAccent) ?>">
                <a class="button action group-back" href="?groups=list">← Volver a grupos</a>
                <header class="group-detail-hero">
                    <div class="group-detail-identity"><span>#<?= e($groupData['id']) ?></span><div><h2><?= e($groupData['nombre']) ?></h2><p><?= number_format((int) $groupData['carteras']) ?> carteras asociadas · Salida <?= e($groupData['cuenta_salida_nombre']) ?></p></div></div>
                    <div class="group-detail-balance"><span>Saldo total del grupo</span><strong><?= e(report_value($groupData['saldo'], 'money')) ?></strong></div>
                </header>
                <div class="group-detail-summary">
                    <article><span>Carteras activas</span><strong><?= number_format((int) $groupData['carteras']) ?></strong></article>
                    <article><span>Movimientos pendientes</span><strong><?= number_format((int) $groupData['movimientos_pend']) ?></strong></article>
                    <article><span>Monto pendiente</span><strong><?= e(report_value($groupData['dinero_sin_fact'], 'money')) ?></strong></article>
                    <article><span>Cartera líder</span><strong><?= e($groupData['cliente_padre_nombre'] ?: 'Sin configurar') ?></strong></article>
                </div>
                <div class="group-wallet-grid">
                    <?php foreach ($groupData['wallets'] as $wallet): ?>
                        <?php $memberColor = preg_match('/^[0-9a-fA-F]{6}$/', ltrim((string) $wallet['color'], '#')) ? '#' . ltrim((string) $wallet['color'], '#') : $groupAccent; ?>
                        <article class="group-wallet-card" style="--wallet-accent: <?= e($memberColor) ?>">
                            <header><span class="group-wallet-avatar"><?= e(mb_strtoupper(mb_substr((string) $wallet['nombre'], 0, 1))) ?></span><div><h3><?= e($wallet['nombre']) ?></h3><small><?= e($wallet['clave_corta'] ?: 'Sin clave corta') ?> · #<?= e($wallet['id']) ?></small></div><?php if ((int) $wallet['lidera'] === 1): ?><span class="group-leader-badge">Líder</span><?php endif; ?></header>
                            <div class="group-wallet-balance"><span>Saldo acreditable</span><strong><?= e(report_value($wallet['saldo'], 'money')) ?></strong></div>
                            <dl><div><dt>Mov. pendientes</dt><dd><?= number_format((int) $wallet['movimientos_pend']) ?> · <?= e(report_value($wallet['dinero_sin_fact'], 'money')) ?></dd></div><div><dt>Cheques pendientes</dt><dd><?= number_format((int) $wallet['cheques_pend']) ?> · <?= e(report_value($wallet['cheques_pend_dinero'], 'money')) ?></dd></div><div><dt>Facturas sin pago</dt><dd><?= number_format((int) $wallet['facturas_sin_pago']) ?></dd></div></dl>
                            <footer><small><?= $wallet['ultima_act'] ? 'Actualizado ' . e(display_date($wallet['ultima_act'], true)) : 'Sin fecha de actualización' ?></small><a class="button action" href="?movement=cartera&amp;client=<?= e($wallet['id']) ?>">Ver movimientos</a></footer>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($groupData['wallets'] === []): ?><p class="empty">Este grupo no tiene carteras activas disponibles.</p><?php endif; ?>
                </div>
            </section>
        <?php endif; ?>
    <?php elseif ($companyModule): ?>
        <?php if ($companyError): ?>
            <section class="panel"><div class="empty"><strong>No se pudo abrir el panel.</strong><br><?= e($companyError) ?><br><a class="button action" href="?companies=list">Volver a empresas</a></div></section>
        <?php elseif ($companyView === 'list'): ?>
            <?php
            $companyStats = $companyResult['stats'] ?? [];
            $companyTotal = (int) ($companyResult['total'] ?? 0);
            $companyPerPage = (int) ($companyResult['perPage'] ?? 6);
            $companyCurrentPage = (int) ($companyResult['page'] ?? 1);
            $companyLastPage = (int) ($companyResult['lastPage'] ?? 1);
            $companyStart = $companyTotal > 0 ? (($companyCurrentPage - 1) * $companyPerPage) + 1 : 0;
            $companyEnd = min($companyCurrentPage * $companyPerPage, $companyTotal);
            $companyListQuery = [
                'companies' => 'list',
                'q' => (string) ($_GET['q'] ?? ''),
                'sort' => (string) ($companyResult['sort'] ?? 'id_asc'),
                'per_page' => $companyPerPage,
            ];
            $pageWindowStart = max(1, $companyCurrentPage - 2);
            $pageWindowEnd = min($companyLastPage, $companyCurrentPage + 2);
            ?>
            <section class="company-directory-shell" aria-labelledby="company-directory-title">
                <header class="company-directory-hero">
                    <div class="company-directory-heading">
                        <span class="company-directory-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 21V4.8a1.8 1.8 0 0 1 1.3-1.7l7-2.1A1.3 1.3 0 0 1 15 2.2V21M3 21h18M8 7h2m-2 4h2m-2 4h2m7-7h2v13m-2-9h2m-2 4h2"/></svg></span>
                        <div><p>Empresas activas</p><h1 id="company-directory-title">Directorio de empresas</h1><span>Consulta cada empresa, sus cuentas bancarias, capturas importadas y movimientos conciliados.</span></div>
                    </div>
                    <span class="company-operational-status"><i aria-hidden="true"></i>Vista operativa</span>
                </header>

                <div class="company-kpi-grid" aria-label="Resumen del directorio">
                    <article class="company-kpi is-featured"><span class="company-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 21V5l10-3v19M3 21h18M8 8h2m-2 4h2m-2 4h2m7-8h4v13m-3-9h1m-1 4h1"/></svg></span><div><strong><?= number_format((int) ($companyStats['empresas'] ?? 0)) ?></strong><span>Empresas registradas</span></div></article>
                    <article class="company-kpi"><span class="company-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m3 9 9-5 9 5M5 10h14M6 10v7m4-7v7m4-7v7m4-7v7M4 20h16M3 17h18"/></svg></span><div><strong><?= number_format((int) ($companyStats['cuentas'] ?? 0)) ?></strong><span>Cuentas bancarias activas</span></div></article>
                    <article class="company-kpi"><span class="company-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 7h15m0 0-3-3m3 3-3 3M20 17H5m0 0 3 3m-3-3 3-3"/></svg></span><div><strong><?= number_format((int) ($companyStats['movimientos'] ?? 0)) ?></strong><span>Movimientos conciliados</span></div></article>
                    <article class="company-kpi"><span class="company-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h9l4 4v14H6V3Zm9 0v5h5M9 12h7m-7 4h7"/></svg></span><div><strong><?= number_format((int) ($companyStats['capturas'] ?? 0)) ?></strong><span>Capturas importadas</span></div></article>
                </div>

                <form method="get" class="company-toolbar" role="search">
                    <input type="hidden" name="companies" value="list">
                    <input type="hidden" name="per_page" value="<?= $companyPerPage ?>">
                    <div class="company-search-field"><label class="sr-only" for="companyDirectorySearch">Buscar empresa</label><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg><input id="companyDirectorySearch" type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Razón social, RFC o ID de empresa..." autocomplete="off"><button type="submit">Buscar</button></div>
                    <label class="company-select-field"><span class="sr-only">Estado</span><select aria-label="Estado de las empresas"><option>Estado: Activas</option></select></label>
                    <label class="company-select-field"><span class="sr-only">Ordenar empresas</span><select name="sort" data-company-auto-submit><option value="id_asc" <?= ($companyResult['sort'] ?? '') === 'id_asc' ? 'selected' : '' ?>>Orden: ID (asc)</option><option value="id_desc" <?= ($companyResult['sort'] ?? '') === 'id_desc' ? 'selected' : '' ?>>Orden: ID (desc)</option><option value="name_asc" <?= ($companyResult['sort'] ?? '') === 'name_asc' ? 'selected' : '' ?>>Nombre A–Z</option><option value="name_desc" <?= ($companyResult['sort'] ?? '') === 'name_desc' ? 'selected' : '' ?>>Nombre Z–A</option><option value="accounts_desc" <?= ($companyResult['sort'] ?? '') === 'accounts_desc' ? 'selected' : '' ?>>Más cuentas</option></select></label>
                    <div class="company-view-switch" role="group" aria-label="Vista del directorio"><button type="button" data-company-view="grid" aria-pressed="true" aria-label="Vista de tarjetas"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><rect x="14" y="14" width="6" height="6" rx="1"/></svg></button><button type="button" data-company-view="list" aria-pressed="false" aria-label="Vista de lista"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h11M4 6h1M4 12h1M4 18h1"/></svg></button></div>
                </form>

                <div class="company-results-meta"><strong><?= number_format($companyTotal) ?> resultados</strong><span>Mostrando <?= number_format($companyStart) ?>–<?= number_format($companyEnd) ?> de <?= number_format($companyTotal) ?></span></div>

                <?php if (($companyResult['rows'] ?? []) !== []): ?>
                    <div class="company-grid" data-company-view-panel="grid">
                        <?php foreach ($companyResult['rows'] as $item): ?>
                            <?php $companyInitials = mb_strtoupper(mb_substr(trim((string) $item['razon']), 0, 2)); ?>
                            <article class="company-card">
                                <div class="company-card-head">
                                    <div class="company-card-media">
                                        <?php if (trim((string) ($item['logo'] ?? '')) !== ''): ?><img src="<?= e(company_asset_url($item['logo'])) ?>" alt="Logo de <?= e($item['razon']) ?>" loading="lazy" data-company-logo><span data-company-logo-fallback hidden><?= e($companyInitials) ?></span><?php else: ?><span><?= e($companyInitials) ?></span><?php endif; ?>
                                    </div>
                                    <div class="company-card-identity"><span class="company-id-badge">#<?= e($item['id']) ?></span><h2 title="<?= e($item['razon']) ?>"><?= e($item['razon']) ?></h2><p><?= e($item['rfc'] ?: 'RFC no registrado') ?></p></div>
                                    <span class="company-status"><i aria-hidden="true"></i>Activa</span>
                                </div>
                                <dl class="company-card-metrics">
                                    <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 9 9-5 9 5M5 10h14M6 10v7m4-7v7m4-7v7m4-7v7M4 20h16"/></svg><strong><?= number_format((int) $item['cuentas']) ?></strong></dt><dd><?= (int) $item['cuentas'] === 1 ? 'Cuenta activa' : 'Cuentas activas' ?></dd></div>
                                    <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l4 4v14H6V3Zm9 0v5h5M9 12h7m-7 4h7"/></svg><strong><?= number_format((int) $item['capturas']) ?></strong></dt><dd>Capturas</dd></div>
                                    <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h15m0 0-3-3m3 3-3 3M20 17H5m0 0 3 3m-3-3 3-3"/></svg><strong><?= number_format((int) $item['movimientos']) ?></strong></dt><dd>Movimientos</dd></div>
                                </dl>
                                <footer class="company-card-footer"><a class="company-primary-action" href="?companies=detail&amp;id=<?= e($item['id']) ?>">Ver panel <span aria-hidden="true">→</span></a></footer>
                            </article>
                        <?php endforeach; ?>
                    </div>
                    <div class="company-list-wrap" data-company-view-panel="list" hidden>
                        <table class="company-list-table"><thead><tr><th>Empresa</th><th>RFC</th><th>ID</th><th>Cuentas</th><th>Capturas</th><th>Movimientos</th><th>Estado</th><th><span class="sr-only">Acciones</span></th></tr></thead><tbody>
                        <?php foreach ($companyResult['rows'] as $item): ?><tr><td><strong><?= e($item['razon']) ?></strong></td><td><?= e($item['rfc'] ?: 'No registrado') ?></td><td>#<?= e($item['id']) ?></td><td><?= number_format((int) $item['cuentas']) ?></td><td><?= number_format((int) $item['capturas']) ?></td><td><?= number_format((int) $item['movimientos']) ?></td><td><span class="company-status"><i aria-hidden="true"></i>Activa</span></td><td><a class="button action" href="?companies=detail&amp;id=<?= e($item['id']) ?>">Ver panel <span aria-hidden="true">→</span></a></td></tr><?php endforeach; ?>
                        </tbody></table>
                    </div>
                <?php else: ?>
                    <div class="company-empty"><span aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg></span><strong>No encontramos empresas</strong><p>Prueba con otra razón social, RFC o ID.</p><a class="button action" href="?companies=list">Limpiar búsqueda</a></div>
                <?php endif; ?>

                <footer class="company-pagination">
                    <form method="get"><input type="hidden" name="companies" value="list"><input type="hidden" name="q" value="<?= e($_GET['q'] ?? '') ?>"><input type="hidden" name="sort" value="<?= e($companyResult['sort'] ?? 'id_asc') ?>"><label>Resultados por página:<select name="per_page" data-company-auto-submit><option value="6" <?= $companyPerPage === 6 ? 'selected' : '' ?>>6</option><option value="12" <?= $companyPerPage === 12 ? 'selected' : '' ?>>12</option><option value="24" <?= $companyPerPage === 24 ? 'selected' : '' ?>>24</option></select></label></form>
                    <nav aria-label="Paginación de empresas">
                        <a class="company-page-link company-page-arrow<?= $companyCurrentPage <= 1 ? ' is-disabled' : '' ?>" href="?<?= e(http_build_query($companyListQuery + ['page' => max(1, $companyCurrentPage - 1)])) ?>" aria-label="Página anterior"<?= $companyCurrentPage <= 1 ? ' aria-disabled="true" tabindex="-1"' : '' ?>>‹</a>
                        <?php for ($companyPageNumber = $pageWindowStart; $companyPageNumber <= $pageWindowEnd; $companyPageNumber++): ?><a class="company-page-link<?= $companyPageNumber === $companyCurrentPage ? ' is-active' : '' ?>" href="?<?= e(http_build_query($companyListQuery + ['page' => $companyPageNumber])) ?>"<?= $companyPageNumber === $companyCurrentPage ? ' aria-current="page"' : '' ?>><?= $companyPageNumber ?></a><?php endfor; ?>
                        <a class="company-page-link company-page-arrow<?= $companyCurrentPage >= $companyLastPage ? ' is-disabled' : '' ?>" href="?<?= e(http_build_query($companyListQuery + ['page' => min($companyLastPage, $companyCurrentPage + 1)])) ?>" aria-label="Página siguiente"<?= $companyCurrentPage >= $companyLastPage ? ' aria-disabled="true" tabindex="-1"' : '' ?>>›</a>
                    </nav>
                </footer>
            </section>
        <?php elseif ($companyView === 'detail'): ?>
            <?php
            $companyInitials = mb_strtoupper(mb_substr(trim((string) $companyData['razon']), 0, 2));
            $companyAddress = trim(implode(' ', array_filter([
                $companyData['calle'], $companyData['numero'], $companyData['colonia'],
                $companyData['cp'], $companyData['estado'],
            ])));
            ?>
            <div class="company-detail-shell">
                <header class="company-detail-hero">
                    <div class="company-detail-identity">
                        <div class="company-identity-logo">
                            <?php if (trim((string) ($companyData['logo'] ?? '')) !== ''): ?><img src="<?= e(company_asset_url($companyData['logo'])) ?>" alt="Logo de <?= e($companyData['razon']) ?>" width="100" height="100" fetchpriority="high" data-company-logo><span data-company-logo-fallback hidden><?= e($companyInitials) ?></span><?php else: ?><span><?= e($companyInitials) ?></span><?php endif; ?>
                        </div>
                        <div class="company-detail-divider" aria-hidden="true"></div>
                        <div class="company-detail-copy"><p>Empresa #<?= e($companyData['id']) ?></p><h1><?= e($companyData['razon']) ?></h1><span><?= e($companyData['rfc'] ?: 'RFC no registrado') ?> · <?= e($companyAddress ?: 'Domicilio no registrado') ?></span></div>
                    </div>
                    <a class="company-all-link" href="?companies=list"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><rect x="14" y="14" width="6" height="6" rx="1"/></svg>Todas las empresas</a>
                </header>

                <section class="company-detail-kpis" aria-label="Resumen de la empresa">
                    <article class="is-featured"><span class="company-detail-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h9l4 4v14H6V3Zm9 0v5h5M9 12h7m-7 4h7"/></svg></span><div><span>Capturas</span><strong><?= number_format((int) ($companySummary['capturas'] ?? 0)) ?></strong><a class="button action" href="?companies=captures&amp;id=<?= e($companyData['id']) ?>">Consultar <b aria-hidden="true">→</b></a></div></article>
                    <article><span class="company-detail-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 7h15m0 0-3-3m3 3-3 3M20 17H5m0 0 3 3m-3-3 3-3"/></svg></span><div><span>Movimientos</span><strong><?= number_format((int) ($companySummary['movimientos'] ?? 0)) ?></strong><a class="button action" href="?companies=movements&amp;id=<?= e($companyData['id']) ?>">Consultar <b aria-hidden="true">→</b></a></div></article>
                    <article><span class="company-detail-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h9l4 4v14H6V3Zm9 0v5h5M9 12h7m-7 4h7"/><path d="m10 18 2 2 4-4"/></svg></span><div><span>Por facturar</span><strong><?= number_format((int) ($companySummary['pendientes'] ?? 0)) ?></strong><small>Movimientos no retirados</small></div></article>
                    <article><span class="company-detail-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v5c0 1.7 3.1 3 7 3s7-1.3 7-3V6M5 11v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5"/></svg></span><div><span>Depósitos sin facturar</span><strong><?= e(report_value($companySummary['sin_facturar'] ?? 0, 'money')) ?></strong><small>Importe acumulado</small></div></article>
                </section>

                <section class="company-bank-panel" aria-labelledby="company-bank-title">
                    <header class="company-bank-heading">
                        <div class="company-bank-title"><span class="company-bank-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m3 9 9-5 9 5M5 10h14M6 10v7m4-7v7m4-7v7m4-7v7M4 20h16M3 17h18"/></svg></span><div><p>Bancos</p><h2 id="company-bank-title">Cuentas activas</h2><span>Saldo calculado con los depósitos y retiros importados.</span></div></div>
                        <nav class="company-bank-nav" aria-label="Consultas de la empresa"><a class="is-primary" href="?companies=captures&amp;id=<?= e($companyData['id']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l4 4v14H6V3Zm9 0v5h5M9 12h7m-7 4h7"/></svg>Capturas</a><a href="?companies=movements&amp;id=<?= e($companyData['id']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h15m0 0-3-3m3 3-3 3M20 17H5m0 0 3 3m-3-3 3-3"/></svg>Movimientos</a></nav>
                    </header>
                    <div class="company-account-grid">
                        <?php foreach ($companyData['accounts'] as $account): ?>
                            <?php
                            $accountColor = preg_match('/^#?[0-9a-f]{6}$/i', (string) $account['color'])
                                ? '#' . ltrim((string) $account['color'], '#')
                                : '#f26a0a';
                            $accountIdentity = mb_strtoupper(trim((string) $account['banco'] . ' ' . (string) $account['nombre_corto']));
                            $accountLogo = str_contains($accountIdentity, 'ASP') ? company_asset_url('img/asp.jpg') : '';
                            $accountFallbackSource = trim((string) ($account['banco'] ?: $account['nombre_corto'] ?: 'Banco'));
                            $accountInitials = mb_strtoupper(mb_substr($accountFallbackSource, 0, 3));
                            ?>
                            <article class="company-account-card" style="--account-color: <?= e($accountColor) ?>">
                                <div class="company-account-main">
                                    <div class="company-bank-logo"><?php if ($accountLogo !== ''): ?><img src="<?= e($accountLogo) ?>" alt="Logo de <?= e($account['banco']) ?>" width="200" height="200" loading="lazy" data-company-logo><span data-company-logo-fallback hidden><?= e($accountInitials) ?></span><?php else: ?><span><?= e($accountInitials) ?></span><?php endif; ?></div>
                                    <div class="company-account-copy"><span class="company-account-bank"><i aria-hidden="true"></i><?= e($account['banco'] ?: 'Banco no registrado') ?> · <?= e($account['moneda'] ?: 'MXN') ?></span><h3><?= e($account['nombre_corto'] ?: ('Cuenta #' . $account['id'])) ?></h3><strong><?= e(report_value($account['saldo'], 'money')) ?></strong><p><?= e($account['numero_cuenta'] ?: 'Número no registrado') ?></p></div>
                                </div>
                                <dl class="company-account-metrics"><div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 8 4-8 4-8-4 8-4Zm-8 9 8 4 8-4M4 17l8 4 8-4"/></svg>Capturas</dt><dd><?= number_format((int) $account['capturas']) ?></dd></div><div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4m8-4v4M4 10h16M8 14h2m4 0h2m-8 3h2"/></svg>Última actividad</dt><dd><?= $account['ultima_actividad'] ? e(display_date($account['ultima_actividad'], true)) : 'Sin movimientos' ?></dd></div></dl>
                                <footer class="company-account-actions"><a class="is-primary" href="?companies=account&amp;id=<?= e($companyData['id']) ?>&amp;account_id=<?= e($account['id']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18H6V3Zm3 5h6m-6 4h6m-6 4h4"/></svg>Estado de cuenta</a><a href="?companies=captures&amp;id=<?= e($companyData['id']) ?>&amp;account=<?= e($account['id']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m5 18 5-5 3 3 2-2 4 4"/></svg>Capturas</a><a href="?companies=analyze&amp;id=<?= e($companyData['id']) ?>&amp;account_id=<?= e($account['id']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19V5m0 14h16M7 15l4-4 3 2 5-6"/></svg>Analizar captura</a></footer>
                            </article>
                        <?php endforeach; ?>
                        <?php if ($companyData['accounts'] === []): ?><div class="company-bank-empty"><strong>Sin cuentas activas</strong><span>Esta empresa no tiene cuentas bancarias activas para consultar.</span></div><?php endif; ?>
                    </div>
                </section>
            </div>
        <?php elseif ($companyView === 'analyze'): ?>
            <section class="report-intro capture-analysis-breadcrumb"><p><a href="?companies=detail&amp;id=<?= e($companyData['id']) ?>"><?= e($companyData['razon']) ?></a> · Analizar captura bancaria</p><span class="operation-badge"><?= e(($companyResult['account']['banco'] ?? '') . ' · ' . ($companyResult['account']['nombre_corto'] ?? '')) ?></span></section>
            <section class="panel capture-analyzer-panel">
                <div class="panel-heading capture-analyzer-heading"><span class="capture-section-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h9l4 4v14H6V3Zm9 0v5h5M9 12h7m-7 4h7"/></svg></span><div><p class="eyebrow">Paso previo a la carga</p><h2>Analizar movimientos</h2><p class="panel-copy">Pega la captura conservando su formato. Se validarán claves cortas y comisiones antes de guardar; todos los renglones se tratarán como movimientos nuevos.</p></div><a class="button capture-back-button" href="?companies=detail&amp;id=<?= e($companyData['id']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5m6-6-6 6 6 6"/></svg>Volver al panel</a></div>
                <form id="captureAnalyzer" class="capture-analyzer" data-parser-url="?companies=analyze&amp;id=<?= e($companyData['id']) ?>&amp;data=parse" data-loader-url="?companies=analyze&amp;id=<?= e($companyData['id']) ?>&amp;data=load" data-company-id="<?= e($companyData['id']) ?>" data-account-id="<?= e($companyResult['account']['id']) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <label class="field capture-input-field"><span>Contenido de la captura *</span><div id="captureEditor" class="capture-editor" contenteditable="true" role="textbox" aria-multiline="true" aria-describedby="captureEditorHelp" data-placeholder="Pega aquí la tabla o captura copiada desde el portal bancario…"></div><small id="captureEditorHelp">Puedes pegar una tabla HTML o contenido tabulado. Máximo 2 MB y 500 movimientos.</small></label>
                    <div class="capture-analyzer-actions"><button type="button" class="button" id="clearCaptureAnalysis"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m-8 0 1 14h8l1-14M10 11v6m4-6v6"/></svg>Limpiar</button><button type="submit" class="button primary" id="analyzeCapture"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 5 11 7-11 7V5Z"/></svg><span>Analizar antes de cargar</span></button></div>
                </form>
            </section>
            <section class="panel capture-analysis-result" id="captureAnalysisResult" aria-live="polite" hidden>
                <div class="panel-heading capture-result-heading"><span class="capture-section-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 20V10h3v10H5Zm6 0V4h3v16h-3Zm6 0v-7h3v7h-3Z"/></svg></span><div><p class="eyebrow">Resultado del análisis</p><h2>Movimientos detectados</h2><p class="panel-copy" id="captureAnalysisMessage"></p></div></div>
                <section class="capture-bank-balance" id="captureBankBalance" aria-labelledby="captureBankBalanceTitle" hidden>
                    <div class="capture-bank-balance-heading"><p class="eyebrow">Proyección del saldo de la cuenta</p><h3 id="captureBankBalanceTitle">Antes y después de cargar</h3></div>
                    <div class="capture-bank-balance-grid">
                        <article><span>Saldo anterior a la captura</span><strong id="captureBankBalanceBefore">$0.00</strong><small id="captureBankBalanceBeforeDetail">Saldo registrado antes de cargar</small></article>
                        <span class="capture-bank-balance-arrow" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12h14m-5-5 5 5-5 5"/></svg></span>
                        <article class="is-after"><span>Saldo posterior a la captura</span><strong id="captureBankBalanceAfter">$0.00</strong><small id="captureBankBalanceChange">Después de sumar depósitos y restar retiros</small></article>
                    </div>
                </section>
                <div class="company-summary-grid capture-analysis-summary" id="captureAnalysisSummary"></div>
                <div class="table-wrap capture-results-table"><table class="movement-table"><thead><tr><th>#</th><th>Fecha</th><th>Descripción / referencia</th><th>Tipo</th><th>Importe</th><th>Clave corta asociada</th></tr></thead><tbody id="captureAnalysisRows"></tbody></table></div>
                <section class="capture-commission-summary" id="captureCommissionSummary" hidden>
                    <div class="capture-commission-heading"><div><p class="eyebrow">Proyección automática</p><h3>Resumen de comisiones</h3><span>Se generará únicamente para movimientos nuevos con clave corta identificada.</span></div><strong id="captureCommissionTotal">$0.00</strong></div>
                    <div class="capture-commission-kpis"><div><span>Movimientos asignables</span><strong id="captureCommissionMovements">0</strong></div><div><span>Registros de comisión</span><strong id="captureCommissionCount">0</strong></div></div>
                    <div class="table-wrap"><table class="capture-commission-table"><thead><tr><th>Cartera receptora</th><th>Comisión estimada</th></tr></thead><tbody id="captureCommissionRows"></tbody></table></div>
                </section>
                <div class="capture-analysis-note"><span aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10h.01"/></svg></span><strong>Revisión previa</strong><span>“Sin clave asociada” no impide cargar el movimiento: se registrará como <b>sin asignar</b>. Aunque dos renglones sean idénticos, ambos se cargarán.</span></div>
                <div class="capture-load-actions"><div><strong id="captureLoadTitle">Revisa el resultado antes de cargar</strong><span id="captureLoadStatus">La carga volverá a validar todos los datos en el servidor.</span></div><button type="button" class="button primary" id="loadCaptureMovements" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 5-5m-5 5-5-5M5 20h14"/></svg><span>Cargar movimientos al sistema</span></button></div>
            </section>
        <?php elseif (in_array($companyView, ['captures', 'movements', 'account'], true)): ?>
            <?php
                $isCaptures = $companyView === 'captures';
                $isAccount = $companyView === 'account';
                $sectionLabel = $isCaptures ? 'Capturas bancarias' : ($isAccount ? 'Estado de cuenta' : 'Movimientos de la empresa');
                $baseQuery = ['companies' => $companyView, 'id' => $companyData['id']];
                if ($isAccount) { $baseQuery['account_id'] = (int) ($_GET['account_id'] ?? 0); }
                foreach (['q', 'from', 'to', 'account'] as $filterKey) { if (isset($_GET[$filterKey]) && $_GET[$filterKey] !== '') { $baseQuery[$filterKey] = (string) $_GET[$filterKey]; } }
            ?>
            <section class="report-intro"><p><a href="?companies=detail&amp;id=<?= e($companyData['id']) ?>"><?= e($companyData['razon']) ?></a> · <?= e($sectionLabel) ?></p><span class="operation-badge"><?= $isAccount ? e(($companyResult['account']['banco'] ?? '') . ' · ' . ($companyResult['account']['nombre_corto'] ?? '')) : 'Consulta histórica' ?></span></section>
            <section class="panel">
                <div class="panel-heading list-tools"><div><p class="eyebrow">Tesorería</p><h2><?= e($sectionLabel) ?></h2><p class="panel-copy"><?= count($companyResult['rows'] ?? []) ?> registros en esta página</p></div><a class="button" href="?companies=detail&amp;id=<?= e($companyData['id']) ?>">Volver al panel</a></div>
                <form method="get" class="report-filters company-filters"><input type="hidden" name="companies" value="<?= e($companyView) ?>"><input type="hidden" name="id" value="<?= e($companyData['id']) ?>"><?php if ($isAccount): ?><input type="hidden" name="account_id" value="<?= e($_GET['account_id'] ?? '') ?>"><?php endif; ?><input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="ID, referencia, descripción…"><label>Desde<input type="date" name="from" value="<?= e($_GET['from'] ?? '') ?>"></label><label>Hasta<input type="date" name="to" value="<?= e($_GET['to'] ?? '') ?>"></label><?php if (!$isAccount): ?><label>Cuenta<select name="account"><option value="">Todas</option><?php foreach ($companyData['accounts'] as $account): ?><option value="<?= e($account['id']) ?>" <?= (string) ($_GET['account'] ?? '') === (string) $account['id'] ? 'selected' : '' ?>><?= e($account['banco'] . ' · ' . $account['nombre_corto']) ?></option><?php endforeach; ?></select></label><?php endif; ?><button class="button">Filtrar</button><?php if ($isAccount): ?><button class="button primary" type="submit" name="export" value="xlsx"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 5-5m-5 5-5-5M5 20h14"/></svg>Exportar Excel</button><?php endif; ?></form>
                <div class="table-wrap"><table class="movement-table"><thead><tr>
                    <?php if ($isCaptures): ?><th>Captura</th><th>Fecha</th><th>Cuenta</th><th>Movimientos</th><th>Depósitos</th><th>Retiros</th><th></th>
                    <?php elseif ($isAccount): ?><th>Movimiento</th><th>Fecha</th><th>Referencia / descripción</th><th>Depósito</th><th>Retiro</th><th>Saldo</th><th>Captura</th>
                    <?php else: ?><th>Movimiento</th><th>Fecha</th><th>Cliente / cuenta</th><th>Tipo / estado</th><th>Monto</th><th>Factura</th><th>Captura</th><?php endif; ?>
                </tr></thead><tbody>
                    <?php foreach ($companyResult['rows'] ?? [] as $row): ?><tr>
                        <?php if ($isCaptures): ?>
                            <td><span class="movement-cell-main">#<?= e($row['id']) ?></span></td><td><?= e(display_date(trim((string) ($row['fecha'] . ' ' . $row['hora'])), true)) ?></td><td><span class="movement-cell-main"><?= e($row['nombre_corto'] ?: ('Cuenta #' . $row['cuenta_id'])) ?></span><span class="movement-cell-secondary"><?= e(($row['banco'] ?: 'Banco no identificado') . ' · ' . ($row['moneda'] ?: 'MXN')) ?></span></td><td><?= number_format((int) $row['movimientos']) ?></td><td><?= e(report_value($row['depositos'], 'money')) ?></td><td><?= e(report_value($row['retiros'], 'money')) ?></td><td><a class="button action" href="?companies=capture&amp;id=<?= e($companyData['id']) ?>&amp;capture_id=<?= e($row['id']) ?>">Ver detalle</a></td>
                        <?php elseif ($isAccount): ?>
                            <td><span class="movement-cell-main">#<?= e($row['id']) ?></span><?php if ($row['pago_id']): ?><span class="movement-cell-secondary">Pago #<?= e($row['pago_id']) ?></span><?php endif; ?></td><td><?= e(display_date($row['fecha'] ?: $row['fecha_sistema'], true)) ?></td><td><span class="movement-cell-main"><?= e($row['referencia'] ?: 'Sin referencia') ?></span><span class="movement-cell-secondary movement-description-text"><?= e($row['descripcion'] ?: $row['descrip_det']) ?></span></td><td><?= e(report_value($row['deposito'], 'money')) ?></td><td><?= e(report_value($row['retiro'], 'money')) ?></td><td><?= e(report_value($row['saldo'], 'money')) ?></td><td><?php if ($row['id_captura']): ?><a href="?companies=capture&amp;id=<?= e($companyData['id']) ?>&amp;capture_id=<?= e($row['id_captura']) ?>">#<?= e($row['id_captura']) ?></a><?php else: ?>—<?php endif; ?></td>
                        <?php else: ?>
                            <td><span class="movement-cell-main">#<?= e($row['id']) ?></span></td><td><?= e(display_date($row['fecha_banco'] ?: ($row['fecha_operacion'] ?: $row['fecha_captura']), true)) ?></td><td><span class="movement-cell-main"><?= e($row['cliente']) ?></span><span class="movement-cell-secondary"><?= e($row['cuenta'] ?: 'Sin cuenta') ?></span></td><td><span class="movement-cell-main"><?= e($row['tipo_movimiento'] ?: '—') ?></span><span class="movement-cell-secondary"><?= e($row['status'] ?: 'Sin estado') ?></span></td><td><span class="movement-cell-main"><?= e(report_value($row['monto'], 'money')) ?></span><span class="movement-cell-secondary">Acreditable: <?= e(report_value($row['saldo_acreditable'], 'money')) ?></span></td><td><?= e($row['factura'] ?: '—') ?></td><td><?php if ($row['id_captura']): ?><a href="?companies=capture&amp;id=<?= e($companyData['id']) ?>&amp;capture_id=<?= e($row['id_captura']) ?>">#<?= e($row['id_captura']) ?></a><?php else: ?>—<?php endif; ?></td>
                        <?php endif; ?>
                    </tr><?php endforeach; ?>
                    <?php if (($companyResult['rows'] ?? []) === []): ?><tr><td colspan="7" class="empty">No hay registros para los filtros seleccionados.</td></tr><?php endif; ?>
                </tbody></table></div>
                <div class="pagination"><?php if (($companyResult['page'] ?? 1) > 1): ?><a class="button" href="?<?= e(http_build_query($baseQuery + ['page' => $companyResult['page'] - 1])) ?>">← Anterior</a><?php endif; ?><span>Página <?= e($companyResult['page'] ?? 1) ?></span><?php if ($companyResult['hasNext'] ?? false): ?><a class="button" href="?<?= e(http_build_query($baseQuery + ['page' => $companyResult['page'] + 1])) ?>">Siguiente →</a><?php endif; ?></div>
            </section>
        <?php elseif ($companyView === 'capture'): ?>
            <?php
            $capturePageQuery = ['companies' => 'capture', 'id' => $companyData['id'], 'capture_id' => $companyCapture['id']];
            if ($renderCompanyCapture) {
                $capturePageQuery['capture_format'] = 'rendered';
            }
            $capturePreview = $renderCompanyCapture ? App\BankCapturePreview::html((string) $companyCapture['captura']) : null;
            ?>
            <section class="report-intro"><p><a href="?companies=captures&amp;id=<?= e($companyData['id']) ?>">Capturas de <?= e($companyData['razon']) ?></a> · Captura #<?= e($companyCapture['id']) ?></p><span class="operation-badge"><?= e(($companyCapture['banco'] ?: 'Banco') . ' · ' . ($companyCapture['nombre_corto'] ?: ('Cuenta #' . $companyCapture['cuenta_id']))) ?></span></section>
            <div class="company-summary-grid capture-summary"><article><span>Movimientos</span><strong><?= number_format((int) ($companyCapture['summary']['movimientos'] ?? 0)) ?></strong></article><article><span>Depósitos</span><strong><?= e(report_value($companyCapture['summary']['depositos'] ?? 0, 'money')) ?></strong></article><article><span>Retiros</span><strong><?= e(report_value($companyCapture['summary']['retiros'] ?? 0, 'money')) ?></strong></article><article><span>Fecha de captura</span><strong><?= e(display_date(trim((string) ($companyCapture['fecha'] . ' ' . $companyCapture['hora'])), true)) ?></strong></article></div>
            <section class="panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Contenido importado</p>
                        <h2>Archivo bancario original</h2>
                        <?php if (!$renderCompanyCapture && (int) $companyCapture['captura_longitud'] > 50000): ?>
                            <p class="panel-copy">Vista limitada a los primeros 50,000 caracteres de <?= number_format((int) $companyCapture['captura_longitud']) ?>.</p>
                        <?php endif; ?>
                    </div>
                    <div class="panel-actions">
                        <a class="button" href="?<?= e(http_build_query(array_replace($capturePageQuery, ['capture_format' => $renderCompanyCapture ? null : 'rendered']))) ?>"><?= $renderCompanyCapture ? 'Ver texto original' : 'Ver captura renderizada' ?></a>
                        <a class="button" href="?companies=captures&amp;id=<?= e($companyData['id']) ?>">Volver</a>
                    </div>
                </div>
                <?php if ($capturePreview !== null): ?>
                    <iframe class="capture-preview" title="Contenido de la captura bancaria" sandbox srcdoc="<?= e($capturePreview) ?>"></iframe>
                <?php elseif (trim((string) $companyCapture['captura']) !== ''): ?>
                    <pre class="capture-raw"><?= e($companyCapture['captura']) ?></pre>
                <?php else: ?>
                    <p class="empty">La captura no tiene contenido original guardado.</p>
                <?php endif; ?>
            </section>
            <section class="panel"><div class="panel-heading"><div><p class="eyebrow">Desglose</p><h2>Movimientos de la captura</h2></div></div><div class="table-wrap"><table class="movement-table"><thead><tr><th>Movimiento</th><th>Fecha</th><th>Referencia / descripción</th><th>Depósito</th><th>Retiro</th><th>Saldo</th><th>Tipo</th></tr></thead><tbody><?php foreach ($companyResult['rows'] ?? [] as $row): ?><tr><td><span class="movement-cell-main">#<?= e($row['id']) ?></span><?php if ($row['pago_id']): ?><span class="movement-cell-secondary">Pago #<?= e($row['pago_id']) ?></span><?php endif; ?></td><td><?= e(display_date($row['fecha'] ?: $row['fecha_sistema'], true)) ?></td><td><span class="movement-cell-main"><?= e($row['referencia'] ?: 'Sin referencia') ?></span><span class="movement-cell-secondary movement-description-text"><?= e($row['descripcion'] ?: $row['descrip_det']) ?></span></td><td><?= e(report_value($row['deposito'], 'money')) ?></td><td><?= e(report_value($row['retiro'], 'money')) ?></td><td><?= e(report_value($row['saldo'], 'money')) ?></td><td><?= e($row['tipo_movimiento'] ?: '—') ?></td></tr><?php endforeach; ?><?php if (($companyResult['rows'] ?? []) === []): ?><tr><td colspan="7" class="empty">La captura no contiene movimientos desglosados.</td></tr><?php endif; ?></tbody></table></div><div class="pagination"><?php if (($companyResult['page'] ?? 1) > 1): ?><a class="button" href="?<?= e(http_build_query($capturePageQuery + ['page' => $companyResult['page'] - 1])) ?>">← Anterior</a><?php endif; ?><span>Página <?= e($companyResult['page'] ?? 1) ?></span><?php if ($companyResult['hasNext'] ?? false): ?><a class="button" href="?<?= e(http_build_query($capturePageQuery + ['page' => $companyResult['page'] + 1])) ?>">Siguiente →</a><?php endif; ?></div></section>
        <?php endif; ?>
    <?php elseif ($complementModule): ?>
        <?php if ($complementView === 'create'): ?>
            <?php
            $complementData = payment_complement_repository()->formData();
            $invoiceComplementContext = $complementPrefill !== null;
            $paymentComplementContext = $complementPaymentPrefill !== null;
            $complementHeaderPrefill = $complementPrefill ?? $complementPaymentPrefill;
            $complementInitialClientId = (int) ($complementPaymentPrefill['client_id'] ?? $complementPrefill['client_id'] ?? $clientPortal?->walletId ?? 0);
            $complementInitialCompanyId = (int) ($complementHeaderPrefill['company_id'] ?? 0);
            if ($clientPortal && !$clientPortal->canIssue($complementInitialCompanyId)) {
                $complementInitialCompanyId = !$complementHeaderPrefill && count($complementData['companies']) === 1 ? (int) $complementData['companies'][0]['id'] : 0;
            }
            $paymentPrefillReceivers = $complementInitialClientId > 0
                ? payment_complement_repository()->receivers($complementInitialClientId, $complementInitialCompanyId)
                : [];
            $paymentReceiversWithDocuments = array_values(array_filter(
                $paymentPrefillReceivers,
                static fn (array $receiver): bool => (int) ($receiver['documentos_vivos'] ?? 0) > 0
            ));
            $paymentReceiversWithoutDocuments = array_values(array_filter(
                $paymentPrefillReceivers,
                static fn (array $receiver): bool => (int) ($receiver['documentos_vivos'] ?? 0) <= 0
            ));
            $paymentAutoReceiverId = $invoiceComplementContext
                ? (in_array((int) $complementPrefill['receiver_id'], array_map(static fn (array $receiver): int => (int) $receiver['id'], $paymentReceiversWithDocuments), true)
                    ? (int) $complementPrefill['receiver_id'] : 0)
                : (count($paymentReceiversWithDocuments) === 1 ? (int) $paymentReceiversWithDocuments[0]['id'] : 0);
            if ($invoiceComplementContext && $paymentComplementContext && $paymentAutoReceiverId === 0) {
                $invoiceReceiverRfc = strtoupper(trim((string) $complementPrefill['receiver_rfc']));
                foreach ($paymentReceiversWithDocuments as $receiver) {
                    if ($invoiceReceiverRfc !== '' && $invoiceReceiverRfc === strtoupper(trim((string) $receiver['rfc']))) {
                        $paymentAutoReceiverId = (int) $receiver['id'];
                        break;
                    }
                }
            }
            ?>
            <section class="report-intro"><p>Registra el pago y relaciónalo con una o varias facturas PPD. Los saldos se verifican nuevamente al guardar.</p><span class="operation-badge">Guardado transaccional</span></section>
            <form method="post" id="complementForm" data-confirm="¿Guardar este complemento y aplicar los montos a las facturas seleccionadas?" data-confirm-title="Confirmar complemento"<?= $invoiceComplementContext ? ' data-prefill-invoice-uuid="' . e($complementPrefill['uuid']) . '"' : '' ?><?= $paymentComplementContext ? ' data-prefill-payment-maximum="' . e($complementPaymentPrefill['maximum']) . '"' : '' ?>>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complement_create">
                <input type="hidden" name="stamp_submission" value="<?= e(bin2hex(random_bytes(16))) ?>">
                <?php if ($invoiceComplementContext): ?><input type="hidden" name="source_invoice_id" value="<?= e($complementPrefill['id']) ?>"><?php endif; ?>
                <?php if ($paymentComplementContext): ?><input type="hidden" name="payment_id" value="<?= e($complementPaymentPrefill['id']) ?>"><?php endif; ?>
                <section class="panel invoice-form-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Datos del pago</p><h2>Emisor y receptor</h2></div><a class="button" href="?complement=list">Volver</a></div>
                    <div class="form-grid invoice-header-grid">
                        <label class="field"><span>Empresa emisora *</span><select name="company_id" id="complementCompany" required><option value="">Seleccionar…</option><?php foreach ($complementData['companies'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $complementInitialCompanyId ? 'selected' : '' ?>><?= e($item['razon']) ?> · <?= e($item['rfc']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span><?= $clientPortal ? 'Cartera' : 'Cliente *' ?></span><select name="client_id" id="complementClient" required><?php if ($clientPortal === null): ?><option value="">Seleccionar…</option><?php endif; ?><?php foreach ($complementData['clients'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $complementInitialClientId ? 'selected' : '' ?>><?= e($item['nombre']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Razón social / clave corta *</span>
                            <select name="receiver_id" id="complementReceiver" required<?= $complementInitialClientId <= 0 ? ' disabled' : '' ?>>
                                <option value=""><?= $complementInitialClientId > 0 ? 'Seleccionar…' : 'Selecciona primero un cliente…' ?></option>
                                <?php if ($paymentReceiversWithDocuments !== []): ?><optgroup label="Con documentos vivos para el RFC"><?php foreach ($paymentReceiversWithDocuments as $item): ?><option value="<?= e($item['id']) ?>" data-documents-live="<?= e($item['documentos_vivos']) ?>" <?= (int) $item['id'] === $paymentAutoReceiverId ? 'selected' : '' ?>><?= e(($item['clave_corta'] ?: 'Sin clave') . ' · ' . $item['razon_social'] . ' · ' . ($item['rfc'] ?: 'RFC no registrado') . ' · ' . (int) $item['documentos_vivos'] . ' documento(s) del RFC') ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                                <?php if ($paymentReceiversWithoutDocuments !== []): ?><optgroup label="Sin documentos vivos para el RFC" disabled><?php foreach ($paymentReceiversWithoutDocuments as $item): ?><option value="<?= e($item['id']) ?>" data-documents-live="0" disabled><?= e(($item['clave_corta'] ?: 'Sin clave') . ' · ' . $item['razon_social'] . ' · ' . ($item['rfc'] ?: 'RFC no registrado') . ' · Sin documentos para este RFC') ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                            </select>
                        </label>
                        <label class="field"><span>Forma en que se recibió el pago *</span><select name="form_id" required><option value="">Seleccionar…</option><?php foreach ($complementData['forms'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['clave'] === 3 ? 'selected' : '' ?>><?= e(str_pad((string) $item['clave'], 2, '0', STR_PAD_LEFT)) ?> · <?= e(trim((string) $item['forma_pago'])) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Fecha del pago *</span><input type="date" name="payment_date" value="<?= e($paymentComplementContext ? $complementPaymentPrefill['payment_date'] : date('Y-m-d')) ?>" required></label>
                        <?php if ($paymentComplementContext): ?>
                            <label class="field"><span>Movimiento de pago</span><input type="text" value="#<?= e($complementPaymentPrefill['id']) ?>" readonly aria-readonly="true"></label>
                            <label class="field"><span>Monto máximo disponible</span><input type="text" value="<?= e(report_value($complementPaymentPrefill['maximum'], 'money')) ?>" readonly aria-readonly="true" data-complement-payment-maximum-value></label>
                        <?php else: ?>
                            <label class="field"><span>Movimiento de pago</span><input type="number" name="payment_id" min="1" placeholder="ID opcional"></label>
                        <?php endif; ?>
                    </div>
                    <?php if ($paymentComplementContext): ?><div class="complement-payment-context" role="note"><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 4h14v16H5V4Zm3 4h8M8 12h8m-8 4h5"/></svg></span><div><strong>Movimiento #<?= e($complementPaymentPrefill['id']) ?> precargado</strong><p><?= $clientPortal ? 'Selecciona una empresa emisora autorizada para tu usuario.' : 'Empresa y cliente se sugieren desde el movimiento, pero puedes cambiarlos.' ?> Disponible para aplicar: <b data-complement-payment-remaining><?= e(report_value($complementPaymentPrefill['maximum'], 'money')) ?></b>.</p></div></div><?php endif; ?>
                </section>
                <section class="panel invoice-concepts-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Documentos relacionados</p><h2>Facturas PPD</h2><?php if ($paymentComplementContext): ?><p class="panel-copy">Al seleccionar una clave corta, se muestran las facturas pendientes de su RFC y de la empresa emisora.</p><?php endif; ?></div></div>
                    <?php if ($paymentComplementContext): ?>
                        <section class="pending-invoices-panel" id="pendingInvoicesPanel" aria-labelledby="pendingInvoicesTitle" hidden>
                            <header><div><p class="eyebrow">Saldo por aplicar</p><h3 id="pendingInvoicesTitle">Facturas pendientes del RFC</h3><span id="pendingInvoicesSummary">Consulta las facturas PPD del mismo RFC, aunque estén registradas en otra cartera.</span></div></header>
                            <div class="pending-invoices-status" id="pendingInvoicesStatus" role="status" aria-live="polite">Preparado para consultar.</div>
                            <div class="table-wrap"><table class="pending-invoices-table"><thead><tr><th>Factura</th><th>Fecha</th><th>Total</th><th>Pagado</th><th>Saldo pendiente</th><th><span class="sr-only">Acción</span></th></tr></thead><tbody id="pendingInvoicesBody"></tbody></table></div>
                        </section>
                    <?php endif; ?>
                    <details id="complementUuidCapture">
                        <summary>Consultar por UUID</summary>
                        <div class="complement-uuid-control"><input type="text" id="complementManualUuid" maxlength="50" placeholder="UUID fiscal" aria-label="UUID fiscal"><button type="button" class="button" id="complementLookupUuid">Consultar</button></div>
                    </details>
                    <div class="table-wrap"><table class="invoice-lines complement-lines"><thead><tr><th>UUID / factura</th><th>Saldo anterior</th><th>Monto pagado</th><th>Parcialidad</th><th>Saldo restante</th><th>Tratamiento fiscal</th><th></th></tr></thead><tbody id="complementLines"></tbody></table></div>
                    <div class="invoice-summary"><div><span>Facturas</span><strong id="complementCount">0</strong></div><div><span>Total del complemento</span><strong id="complementTotal">$0.00</strong></div><button type="submit" class="button">Guardar complemento</button><button type="submit" class="button primary" name="stamp_on_save" value="1">Timbrar</button></div>
                </section>
            </form>
        <?php elseif ($complementView === 'detail'): ?>
            <?php $complement = payment_complement_repository()->find((int) ($id ?? 0)); ?>
            <?php if (!$complement): ?>
                <section class="panel"><div class="empty">No se encontró el complemento solicitado. <a class="button action" href="?complement=list">Volver al listado</a></div></section>
            <?php else: ?>
                <section class="report-intro"><p>Relación fiscal y aplicación del pago a sus facturas PPD.</p><span class="operation-badge"><?= e(trim((string) ($complement['uuid'] ?? '')) !== '' ? 'Timbrado' : 'Pendiente de timbrado') ?></span></section>
                <section class="panel">
                    <div class="panel-heading"><div><p class="eyebrow">Complemento #<?= e($complement['id']) ?></p><h2><?= e(($complement['serie'] ?? 'P') . ($complement['folio'] ?? '')) ?></h2><p class="panel-copy"><?= e($complement['uuid'] ?: 'Aún no tiene UUID fiscal') ?></p></div><div class="panel-actions"><?php if (trim((string) ($complement['uuid'] ?? '')) === ''): ?><?php if ($clientPortal === null || $clientPortal->canIssue((int) $complement['razon'])): ?><form method="post" data-confirm="¿Timbrar este complemento con el tratamiento fiscal definido al crearlo?" data-confirm-title="Timbrar complemento"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complement_stamp"><input type="hidden" name="id" value="<?= e($complement['id']) ?>"><button type="submit" class="button primary">Timbrar complemento</button></form><?php endif; ?><?php else: ?><button type="button" class="button primary" data-complement-email-trigger data-email-sender="<?= e(BillingEmailSender::label($complement)) ?>" data-complement-id="<?= e($complement['id']) ?>" data-complement-folio="<?= e(($complement['serie'] ?? 'P') . ($complement['folio'] ?? '')) ?>" data-complement-email="<?= e($complement['cliente_correo'] ?? '') ?>">Enviar a otro correo</button><?php endif; ?><a class="button" href="?complement=list">Volver</a></div></div>
                    <dl class="complement-detail-grid">
                        <div><dt>Empresa emisora</dt><dd><?= e($complement['empresa'] ?: '—') ?></dd></div><div><dt>Cliente</dt><dd><?= e($complement['cliente'] ?: '—') ?></dd></div>
                        <div><dt>Receptor</dt><dd><?= e($complement['receptor'] ?: '—') ?><small><?= e($complement['rfc'] ?: '') ?></small></dd></div><div><dt>Forma de pago</dt><dd><?= e(trim((string) ($complement['forma_pago'] ?? '—'))) ?></dd></div>
                        <div><dt>Fecha del pago</dt><dd><time datetime="<?= e($complement['fecha_pago']) ?>"><?= e(display_date($complement['fecha_pago'], true)) ?></time></dd></div><div><dt>Tratamiento</dt><dd><?= e($complement['cadena'] ?: 'T') ?></dd></div>
                        <div><dt>Movimiento asociado</dt><dd><?= (int) ($complement['id_pago'] ?? 0) > 0 ? '#' . e($complement['id_pago']) : '—' ?></dd></div><div><dt>Total</dt><dd><?= e(report_value($complement['total_factura'], 'money')) ?></dd></div>
                    </dl>
                    <div class="table-wrap"><table class="movement-table"><thead><tr><th>Factura</th><th>UUID</th><th>Saldo anterior</th><th>Pago / parcialidad</th><th>Saldo restante</th></tr></thead><tbody><?php foreach ($complement['relations'] as $relation): ?><tr>
                        <td><span class="movement-cell-main">#<?= e($relation['id_factura']) ?></span><span class="movement-cell-secondary"><?= e(($relation['serie'] ?? '') . ($relation['folio'] ?? '')) ?> · <?= e($relation['empresa'] ?? '') ?></span></td>
                        <td><?= e($relation['uuid_rel']) ?></td><td><?= e(report_value($relation['saldo'], 'money')) ?></td>
                        <td><span class="movement-cell-main"><?= e(report_value($relation['monto'], 'money')) ?></span><span class="movement-cell-secondary">Parcialidad <?= e($relation['num_pago']) ?></span></td><td><?= e(report_value($relation['restante'], 'money')) ?></td>
                    </tr><?php endforeach; ?><?php if ($complement['relations'] === []): ?><tr><td colspan="5" class="empty">Este complemento no tiene facturas relacionadas.</td></tr><?php endif; ?></tbody></table></div>
                </section>
            <?php endif; ?>
        <?php else: ?>
            <?php $complementPage = max(1, (int) ($_GET['page'] ?? 1)); $complementSearch = trim((string) ($_GET['q'] ?? '')); [$complementFrom, $complementTo] = filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? ''); $complementResult = payment_complement_repository()->paginate($complementSearch, $complementPage, 30, $complementFrom, $complementTo); $complementFilters = ['complement'=>'list','q'=>$complementSearch,'from'=>$complementFrom,'to'=>$complementTo]; ?>
            <section class="report-intro"><p>Complementos de recepción de pagos, sus facturas relacionadas y estado fiscal.</p><span class="operation-badge">CFDI tipo P</span></section>
                            <section class="panel"><div class="panel-heading list-tools"><div><p class="eyebrow">Facturación</p><h2>Complementos de pago</h2><p class="panel-copy"><?= number_format(count($complementResult['rows'])) ?> resultados en esta página</p></div><form method="get" class="report-filters document-filters"><input type="hidden" name="complement" value="list"><input type="search" name="q" value="<?= e($complementSearch) ?>" placeholder="ID, UUID, RFC, cliente…" aria-label="Buscar complementos"><label><span>Desde</span><input type="date" name="from" value="<?= e($complementFrom) ?>"></label><label><span>Hasta</span><input type="date" name="to" value="<?= e($complementTo) ?>"></label><button class="button primary document-search-submit" type="submit">Filtrar</button><a class="button" href="?<?= e(http_build_query($complementFilters + ['export'=>'xlsx'])) ?>">Exportar a Excel</a><?php if ($complementSearch !== '' || $complementFrom !== '' || $complementTo !== ''): ?><a class="button subtle" href="?complement=list">Limpiar</a><?php endif; ?></form></div>
                <div class="table-wrap"><table class="movement-table invoice-table document-table"><thead><tr><th>ID / folio</th><th>Emisor</th><th>Receptor</th><th>Pago</th><th>Total</th><th>Timbrar</th><th>Estado / acciones</th></tr></thead><tbody><?php foreach ($complementResult['rows'] as $row): ?><?php $complementStamped = trim((string) ($row['uuid'] ?? '')) !== ''; $canStampComplement = $clientPortal === null || $clientPortal->canIssue((int) $row['company_id']); ?><tr data-record-row data-record-kind="complement" data-record-id="<?= e($row['id']) ?>">
                    <td><span class="movement-cell-main">#<?= e($row['id']) ?></span><span class="movement-cell-secondary"><?= e(($row['serie'] ?? 'P') . ($row['folio_interno'] ?? $row['folio'] ?? '')) ?></span><span class="movement-cell-secondary"><b>Fecha:</b> <time datetime="<?= e($row['fecha_pago'] ?? '') ?>"><?= e(display_date($row['fecha_pago'] ?? '', true)) ?></time></span></td>
                    <td><span class="movement-cell-main"><?= e($row['empresa'] ?: '—') ?></span><span class="movement-cell-secondary"><?= e($row['facturas_relacionadas']) ?> factura(s)</span></td>
                    <td><span class="movement-cell-main"><?= e($row['cliente'] ?: '—') ?></span><span class="movement-cell-secondary"><?= e($row['rfc'] ?: '') ?> · <?= e($row['receptor'] ?: '') ?></span></td>
                    <td><span class="movement-cell-main"><?= e(trim((string) ($row['forma_pago'] ?? '—'))) ?></span><span class="movement-cell-secondary">Tratamiento <?= e($row['tipo_complemento'] ?: 'T') ?></span></td>
                    <td><?= e(report_value($row['total_factura'], 'money')) ?></td>
                    <td class="document-stamp-cell"><?php if (!$complementStamped && $canStampComplement): ?><form method="post" data-confirm="¿Timbrar este complemento con el tratamiento fiscal definido al crearlo?" data-confirm-title="Timbrar complemento"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complement_stamp"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" class="button primary compact" aria-label="Timbrar complemento #<?= e($row['id']) ?>">Timbrar</button></form><?php else: ?><span aria-label="<?= $complementStamped ? 'Complemento ya timbrado' : 'Emisora sin autorización de timbrado' ?>">—</span><?php endif; ?></td>
                    <td><span class="movement-cell-main"><?= e($complementStamped ? 'Timbrado' : ($row['status'] ?: 'Pendiente')) ?></span><span class="movement-cell-secondary"><?= e($row['uuid'] ?: ($row['status_error'] ?: 'Sin UUID')) ?></span>
                        <div class="record-action-controls">
                            <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-label="Abrir acciones del complemento #<?= e($row['id']) ?>">•••</button>
                            <div class="record-action-source" hidden>
                                <a data-record-action data-action-label="Ver facturas asociadas" data-action-icon="⌕" href="?complement=detail&amp;id=<?= e($row['id']) ?>">Ver facturas asociadas</a>
                                <?php if (!$complementStamped): ?>
                                    <?php if ($canStampComplement): ?><form method="post" data-confirm="¿Timbrar este complemento con el tratamiento fiscal definido al crearlo?" data-confirm-title="Timbrar complemento"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complement_stamp"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" data-record-action data-action-label="Timbrar complemento" data-action-icon="✓">Timbrar</button></form><?php endif; ?>
                                    <a data-record-action data-action-label="Vista PDF" data-action-icon="▧" href="?document=complement_pdf&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">PDF</a>
                                    <form method="post" data-confirm="¿Eliminar este complemento pendiente y todas sus relaciones?" data-confirm-title="Eliminar complemento"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complement_delete"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" data-record-action data-action-label="Eliminar pendiente" data-action-icon="×" data-action-danger>Eliminar</button></form>
                                <?php else: ?>
                                    <form method="post" data-confirm="¿Reenviar el PDF y el XML al correo del cliente desde <?= e(BillingEmailSender::label($row)) ?>?" data-confirm-accept="Reenviar" data-confirm-title="Reenviar complemento"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complement_resend"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" data-record-action data-action-label="Reenviar por correo" data-action-icon="↗">Reenviar</button></form>
                                    <button type="button" data-record-action data-action-label="Enviar a otro correo" data-action-icon="mail" data-complement-email-trigger data-email-sender="<?= e(BillingEmailSender::label($row)) ?>" data-complement-id="<?= e($row['id']) ?>" data-complement-folio="<?= e(($row['serie'] ?? 'P') . ($row['folio_interno'] ?? $row['folio'] ?? '')) ?>" data-complement-email="<?= e($row['cliente_correo'] ?? '') ?>">Enviar a otro correo</button>
                                    <button type="button" data-record-action data-action-label="Copiar UUID" data-action-icon="⧉" data-copy-uuid="<?= e($row['uuid']) ?>">Copiar UUID</button>
                                    <a data-record-action data-action-label="Descargar PDF" data-action-icon="▧" href="?document=complement_pdf&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">PDF</a>
                                    <a data-record-action data-action-label="Descargar XML" data-action-icon="&lt;/&gt;" href="?document=complement_xml&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">XML</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                </tr><?php endforeach; ?><?php if ($complementResult['rows'] === []): ?><tr><td colspan="7" class="empty">No hay complementos para mostrar.</td></tr><?php endif; ?></tbody></table></div>
                <div class="pagination"><span>Página <?= $complementResult['page'] ?><?= $complementResult['hasNext'] ? ' · Hay más resultados' : '' ?></span><div><?php if ($complementResult['page'] > 1): ?><a class="button" href="?<?= e(http_build_query($complementFilters + ['page'=>$complementResult['page']-1])) ?>">← Anterior</a><?php endif; ?><?php if ($complementResult['hasNext']): ?><a class="button" href="?<?= e(http_build_query($complementFilters + ['page'=>$complementResult['page']+1])) ?>">Siguiente →</a><?php endif; ?></div></div>
            </section>
        <?php endif; ?>
    <?php elseif ($invoiceModule): ?>
        <?php if ($invoiceView === 'desahogo'): ?>
            <?php require APP_ROOT . '/views/invoice-distribution.php'; ?>
        <?php elseif ($invoiceView === 'create' || $editingInvoice): ?>
            <?php
            $invoiceData = invoice_repository()->formData();
            $prefill = $invoiceEdit ?? $invoicePaymentPrefill;
            $invoiceInitialCompanyId = (int) ($prefill['company_id'] ?? 0);
            $invoiceInitialClientId = (int) ($prefill['client_id'] ?? $clientPortal?->walletId ?? 0);
            $invoiceInitialReceiverId = (int) ($prefill['receiver_id'] ?? 0);
            if ($editingInvoice) {
                $invoiceData['companies'] = array_filter($invoiceData['companies'], static fn (array $company): bool => (int) $company['id'] !== 132);
            }
            if ($clientPortal && !$clientPortal->canIssue($invoiceInitialCompanyId)) {
                $invoiceInitialCompanyId = !$invoicePaymentPrefill && count($invoiceData['companies']) === 1 ? (int) $invoiceData['companies'][0]['id'] : 0;
            }
            ?>
            <?php if ($editingInvoice): ?>
                <section class="report-intro"><p><strong><?= e(trim($invoiceEdit['serie'] . $invoiceEdit['folio']) ?: 'Factura #' . $id) ?></strong> · El folio se conserva al guardar. El timbrado se realiza desde el listado.</p><span class="operation-badge">Sin UUID</span></section>
            <?php else: ?>
                <section class="report-intro"><p>Genera facturas con los catálogos de empresas, clientes, razones sociales, conceptos y claves fiscales de Sistema 14.</p><span class="operation-badge">Guardado transaccional</span></section>
            <?php endif; ?>
            <form method="post" id="invoiceForm" data-confirm="<?= $editingInvoice ? '¿Guardar los cambios de la factura #' . e($id) . ' sin timbrarla?' : '¿Guardar esta factura y todos sus conceptos?' ?>" data-confirm-title="<?= $editingInvoice ? 'Confirmar cambios' : 'Confirmar factura' ?>" data-prefill-receiver="<?= e($invoiceInitialReceiverId) ?>"<?= isset($invoicePaymentPrefill['withdrawal_id']) ? ' data-reconciliation-amount="' . e($invoicePaymentPrefill['amount']) . '"' : '' ?>>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <?php if ($editingInvoice): ?>
                    <input type="hidden" name="action" value="invoice_update">
                    <input type="hidden" name="invoice_id" value="<?= e($id) ?>">
                    <input type="hidden" name="revision" value="<?= e($invoiceEdit['revision']) ?>">
                    <input type="hidden" name="line_count" value="0">
                    <script type="application/json" nonce="<?= e(csp_nonce()) ?>" id="invoiceEditData"><?= json_encode($invoiceEdit, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
                <?php else: ?>
                    <input type="hidden" name="action" value="invoice_create">
                    <input type="hidden" name="stamp_submission" value="<?= e(bin2hex(random_bytes(16))) ?>">
                <?php endif; ?>
                <section class="panel invoice-form-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Datos fiscales</p><h2>Emisor y receptor</h2></div><a class="button" href="<?= e($invoiceListReturn) ?>"><?= $editingInvoice ? 'Cancelar' : 'Volver' ?></a></div>
                    <div class="form-grid invoice-header-grid">
                        <label class="field"><span>Empresa emisora *</span><select name="company_id" id="invoiceCompany" required><option value="">Seleccionar…</option><?php foreach ($invoiceData['companies'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $invoiceInitialCompanyId ? 'selected' : '' ?>><?= e($item['razon']) ?> · <?= e($item['rfc']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span><?= $clientPortal ? 'Cartera' : 'Cliente *' ?></span><select name="client_id" id="invoiceClient" required><?php if ($clientPortal === null): ?><option value="">Seleccionar…</option><?php endif; ?><?php foreach ($invoiceData['clients'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $invoiceInitialClientId ? 'selected' : '' ?>><?= e($item['nombre']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Razón social / clave corta *</span><select name="receiver_id" id="invoiceReceiver" required disabled><option value="">Selecciona primero un cliente…</option></select></label>
                        <label class="field"><span>Régimen fiscal del receptor</span><input type="text" id="invoiceReceiverRegime" value="Selecciona una clave corta" readonly aria-readonly="true"><small>Se obtiene automáticamente de la clave corta seleccionada.</small></label>
                        <label class="field"><span>Método de pago *</span><select name="method_id" required><?php foreach ($invoiceData['methods'] as $item): ?><option value="<?= e($item['id']) ?>"><?= e($item['clave']) ?> · <?= e($item['metodo_pago']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Forma de pago *</span><select name="form_id" required><option value="">Seleccionar…</option><?php foreach ($invoiceData['forms'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['clave'] === 3 ? 'selected' : '' ?>><?= e(str_pad((string) $item['clave'], 2, '0', STR_PAD_LEFT)) ?> · <?= e($item['forma_pago']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Uso CFDI *</span><select name="use_id" required><option value="">Seleccionar…</option><?php foreach ($invoiceData['uses'] as $item): ?><option value="<?= e($item['id']) ?>" <?= strtoupper(trim((string) $item['cod_sat'])) === 'G03' ? 'selected' : '' ?>><?= e($item['cod_sat']) ?> · <?= e($item['uso_cfdi']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Moneda *</span><select name="currency_id" required><?php foreach ($invoiceData['currencies'] as $item): ?><option value="<?= e($item['id']) ?>"><?= e($item['clave_moneda']) ?> · <?= e($item['moneda']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Tipo de comprobante *</span><select name="voucher_type" required><option value="I">Ingreso</option><option value="E">Egreso</option><option value="T">Traslado</option><option value="N">Nómina</option><option value="P">Pago</option></select></label>
                        <label class="field"><span>Estatus de pago *</span><select name="status_payment"><option value="Pagado">Pagado</option><option value="No Pagado">No pagado</option></select></label>
                        <label class="field"><span>Retención de IVA 4%</span><select name="retention" id="invoiceRetention"><option value="No">No</option><option value="Si">Sí</option></select></label>
                        <?php if ($editingInvoice): ?>
                            <label class="field"><span>Pago asociado</span><input type="text" value="<?= (int) $invoiceEdit['payment_id'] > 0 ? '#' . e($invoiceEdit['payment_id']) : 'Sin pago directo' ?>" readonly></label>
                        <?php elseif ($invoicePaymentPrefill): ?><input type="hidden" name="payment_id" value="<?= e($invoicePaymentPrefill['id']) ?>"><label class="field"><span>Pago asociado</span><input type="text" value="#<?= e($invoicePaymentPrefill['id']) ?> · <?= e(report_value($invoicePaymentPrefill['amount'], 'money')) ?>" readonly aria-readonly="true"></label><?php else: ?><label class="field"><span>Pago asociado</span><input type="number" name="payment_id" min="1" placeholder="ID opcional"></label><?php endif; ?>
                    </div>
                    <?php if ($invoicePaymentPrefill): ?><div class="complement-payment-context" role="note"><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 4h14v16H5V4Zm3 4h8M8 12h8m-8 4h5"/></svg></span><div><strong>Movimiento #<?= e($invoicePaymentPrefill['id']) ?> precargado</strong><?php if (isset($invoicePaymentPrefill['withdrawal_id'])): ?><p>Receptor identificado por el retiro #<?= e($invoicePaymentPrefill['withdrawal_id']) ?>. <a class="button action" href="?movement=consiliador-manual&amp;day=<?= e($invoicePaymentPrefill['reconciliation_day']) ?>">Volver al Consiliador manual</a></p><?php else: ?><p><?= $clientPortal ? 'Selecciona una empresa emisora autorizada para tu usuario.' : 'Empresa y cliente se sugieren automáticamente, pero ambos permanecen editables.' ?></p><?php endif; ?></div></div><?php endif; ?>
                </section>
                <section class="panel invoice-concepts-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Partidas</p><h2>Conceptos de factura</h2><p class="panel-copy">Aquí se muestra el resumen. La configuración de cada partida se realiza en una ventana independiente.</p></div><div class="panel-actions"><button type="button" class="button" id="importInvoiceCapture" aria-haspopup="dialog" aria-controls="invoiceImportModal" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 19h14"/></svg><span>Importar captura</span></button><button type="button" class="button primary" id="addInvoiceConcept" aria-haspopup="dialog" aria-controls="invoiceConceptModal" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span>Agregar concepto</span></button></div></div>
                    <div class="table-wrap"><table class="invoice-lines"><thead><tr><th>Concepto / descripción</th><th>Cantidad</th><th>P/U con IVA</th><th>IVA</th><th>Total</th><th>Acciones</th></tr></thead><tbody id="invoiceLines"><tr class="invoice-empty"><td colspan="6" class="empty">Selecciona una empresa y agrega al menos un concepto.</td></tr></tbody></table></div>
                    <div class="invoice-summary"><div><span>Subtotal</span><strong id="invoiceSubtotal">$0.00</strong></div><div><span>IVA trasladado</span><strong id="invoiceTax">$0.00</strong></div><div><span>Retención IVA 4%</span><strong id="invoiceRetainedTax">$0.00</strong></div><div><span>Total</span><strong id="invoiceTotal">$0.00</strong></div>
                        <?php if ($editingInvoice): ?>
                            <button type="submit" id="saveInvoiceChanges" class="button primary" disabled>Guardar cambios</button>
                        <?php else: ?>
                            <button type="submit" class="button">Guardar factura</button><button type="submit" class="button primary" name="stamp_on_save" value="1">Timbrar</button>
                        <?php endif; ?>
                    </div>
                </section>
            </form>
                <div class="glass-modal-backdrop invoice-concept-modal" id="invoiceConceptModal" hidden>
                    <section class="glass-modal invoice-concept-dialog" role="dialog" aria-modal="true" aria-labelledby="invoiceConceptTitle" aria-describedby="invoiceConceptHelp">
                        <header class="invoice-concept-modal-header">
                            <div><p class="eyebrow">Partida de factura</p><h2 id="invoiceConceptTitle">Agregar concepto</h2><p id="invoiceConceptHelp">Selecciona el concepto y configura sus datos antes de incorporarlo al resumen.</p></div>
                            <button type="button" class="invoice-concept-close" id="invoiceConceptClose" aria-label="Cerrar configuración de concepto"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                        </header>
                        <div class="invoice-concept-form-grid">
                            <label class="field invoice-concept-select"><span>Concepto *</span><select id="invoiceConcept" disabled required><option value="">Selecciona primero una empresa…</option></select><small id="invoiceConceptHint">La cantidad y el total son libres; el precio unitario se calcula automáticamente.</small></label>
                            <label class="field invoice-concept-description"><span>Descripción *</span><textarea id="invoiceConceptDescription" rows="3" maxlength="1000" required></textarea></label>
                            <label class="field"><span>Cantidad *</span><input type="number" id="invoiceConceptQuantity" min="1" step="1" value="1" required data-quantity-decimals="6"></label>
                            <label class="field"><span>Total con IVA *</span><input type="number" id="invoiceConceptPrice" min="0" step="0.01" value="0" required></label>
                            <label class="field"><span>IVA *</span><select id="invoiceConceptTax"><option value="16">16%</option><option value="0">0%</option></select></label>
                            <div class="invoice-concept-preview" aria-live="polite"><span>Precio unitario con IVA</span><strong id="invoiceConceptPreviewTotal">$0.00</strong></div>
                        </div>
                        <div class="glass-modal-actions">
                            <button type="button" class="button" id="invoiceConceptCancel">Cancelar</button>
                            <button type="button" class="button primary" id="saveInvoiceConcept">Agregar al resumen</button>
                        </div>
                    </section>
                </div>
                <div class="glass-modal-backdrop invoice-import-modal" id="invoiceImportModal" hidden>
                    <section class="glass-modal invoice-import-dialog" role="dialog" aria-modal="true" aria-labelledby="invoiceImportTitle" aria-describedby="invoiceImportHelp">
                        <header class="invoice-concept-modal-header">
                            <div><p class="eyebrow">Plantilla de conceptos</p><h2 id="invoiceImportTitle">Importar factura</h2><p id="invoiceImportHelp">Pega el código HTML o copia directamente la tabla de la factura. Se cargarán únicamente los conceptos que existan para la empresa seleccionada.</p></div>
                            <button type="button" class="invoice-concept-close" id="invoiceImportClose" aria-label="Cerrar importación"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                        </header>
                        <label class="field invoice-import-source"><span>HTML de la factura *</span><textarea id="invoiceImportHtml" rows="12" maxlength="500000" placeholder="Pega aquí el HTML de la factura…" spellcheck="false"></textarea><small>La plantilla debe incluir columnas de descripción, clave SAT, cantidad, unidad, subtotal, IVA y total.</small></label>
                        <div class="invoice-import-status" id="invoiceImportStatus" role="status" aria-live="polite" hidden></div>
                        <div class="glass-modal-actions">
                            <button type="button" class="button" id="invoiceImportCancel">Cancelar</button>
                            <button type="button" class="button primary" id="processInvoiceImport">Importar conceptos</button>
                        </div>
                    </section>
                </div>
        <?php elseif ($invoiceView === 'complements'): ?>
            <?php $invoiceComplements = invoice_repository()->associatedComplements((int) ($id ?? 0)); ?>
            <?php if (!$invoiceComplements): ?>
                <section class="panel"><div class="empty">No se encontró la factura PPD solicitada. <a class="button action" href="?invoice=list">Volver al listado</a></div></section>
            <?php else: ?>
                <section class="report-intro"><p>Complementos de pago aplicados exclusivamente a esta factura PPD.</p><span class="operation-badge"><?= e($invoiceComplements['complement_count']) ?> complemento(s)</span></section>
                <section class="panel">
                    <div class="panel-heading"><div><p class="eyebrow">Factura #<?= e($invoiceComplements['id']) ?></p><h2><?= e(($invoiceComplements['serie'] ?? '') . ($invoiceComplements['folio'] ?? '')) ?></h2><p class="panel-copy"><?= e($invoiceComplements['uuid'] ?: 'Factura sin UUID') ?></p></div><a class="button" href="?invoice=list">Volver a facturas</a></div>
                    <dl class="complement-detail-grid">
                        <div><dt>Empresa emisora</dt><dd><?= e($invoiceComplements['empresa']) ?></dd></div><div><dt>Cliente</dt><dd><?= e($invoiceComplements['cliente']) ?></dd></div>
                        <div><dt>Clave corta / receptor</dt><dd><?= e($invoiceComplements['clave_corta']) ?><small><?= e($invoiceComplements['receptor']) ?></small></dd></div><div><dt>Complementos asociados</dt><dd><?= e($invoiceComplements['complement_count']) ?></dd></div>
                        <div><dt>Total de la factura</dt><dd><?= e(report_value($invoiceComplements['total_iva'], 'money')) ?></dd></div><div><dt>Total pagado</dt><dd><?= e(report_value($invoiceComplements['paid'], 'money')) ?></dd></div>
                        <div><dt>Saldo restante</dt><dd><?= e(report_value($invoiceComplements['balance'], 'money')) ?></dd></div>
                    </dl>
                    <div class="table-wrap"><table class="movement-table"><thead><tr><th>Complemento</th><th>UUID</th><th>Fecha de pago</th><th>Pago / parcialidad</th><th>Saldo restante</th><th>Estado</th></tr></thead><tbody><?php foreach ($invoiceComplements['complements'] as $relation): ?><tr>
                        <td><a href="?complement=detail&amp;id=<?= e($relation['id_complemento']) ?>">#<?= e($relation['id_complemento']) ?> · <?= e(($relation['serie'] ?? 'P') . ($relation['folio'] ?? '')) ?></a></td><td><?= e($relation['uuid'] ?: 'Sin UUID') ?></td><td><time datetime="<?= e($relation['fecha_pago']) ?>"><?= e(display_date($relation['fecha_pago'], true)) ?></time></td>
                        <td><span class="movement-cell-main"><?= e(report_value($relation['monto'], 'money')) ?></span><span class="movement-cell-secondary">Parcialidad <?= e($relation['num_pago']) ?></span></td><td><?= e(report_value($relation['restante'], 'money')) ?></td><td><?= e(trim((string) $relation['uuid']) !== '' ? 'Timbrado' : ($relation['status'] ?: ($relation['status_error'] ?: 'Pendiente'))) ?></td>
                    </tr><?php endforeach; ?><?php if ($invoiceComplements['complements'] === []): ?><tr><td colspan="6" class="empty">Esta factura todavía no tiene complementos asociados.</td></tr><?php endif; ?></tbody></table></div>
                </section>
            <?php endif; ?>
        <?php else: ?>
            <?php
            $invoicePage = max(1, (int) ($_GET['page'] ?? 1));
            $invoiceSearch = trim((string) ($_GET['q'] ?? ''));
            $invoiceIssuers = invoice_repository()->issuers();
            [$invoiceFrom, $invoiceTo] = filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '');
            $invoiceResult = invoice_repository()->page(
                $invoiceSearch, $invoicePage, 25, $invoiceFrom, $invoiceTo, $invoicePendingOnly, $invoiceAutomaticOnly,
                paymentStatus: $invoicePaymentStatus,
                paymentMethod: $invoicePaymentMethod,
                createdBy: $invoiceCreatedBy, companyId: $invoiceCompanyId
            );
            $invoicePendingCount = invoice_repository()->countPendingStamp(
                $invoiceSearch, $invoiceFrom, $invoiceTo, $invoiceAutomaticOnly, $invoicePaymentStatus, $invoicePaymentMethod, $invoiceCreatedBy, $invoiceCompanyId
            );
            $invoiceFilters = ['invoice' => $invoiceView, 'q' => $invoiceSearch, 'from' => $invoiceFrom, 'to' => $invoiceTo,
                'company' => $invoiceCompanyId,
                'pending' => $invoicePendingOnly ? '1' : null, 'automatic' => $invoiceAutomaticOnly ? '1' : null,
                'payment_status' => $invoicePaymentStatus ?: null, 'payment_method' => $invoicePaymentMethod ?: null];
            $invoiceToggleFilters = array_replace($invoiceFilters, ['pending' => $invoicePendingOnly ? null : '1']);
            $invoiceToggleAutomatic = array_replace($invoiceFilters, ['automatic' => $invoiceAutomaticOnly ? null : '1']);
            $invoiceClearPaymentStatus = array_replace($invoiceFilters, ['payment_status' => null]);
            $invoiceClearSearch = array_replace($invoiceFilters, ['q' => null, 'from' => null, 'to' => null, 'company' => null]);
            $invoicePaymentCodes = array_flip(App\InvoiceRepository::PAYMENT_METHODS);
            ?>
            <section class="panel invoice-list" data-invoice-list>
                <div class="panel-heading list-tools invoice-list-heading">
                    <div>
                        <h2><?= $invoicePendingOnly ? 'Facturas pendientes de timbrado' : 'Listado de facturas' ?></h2>
                        <p class="panel-copy">
                            <?= $invoicePendingOnly
                                ? ($invoicePendingCount === 1 ? '1 pendiente de timbrado' : number_format($invoicePendingCount) . ' pendientes de timbrado')
                                : (count($invoiceResult['rows']) === 1 ? '1 resultado en esta página' : count($invoiceResult['rows']) . ' resultados en esta página') ?>
                        </p>
                    </div>
                    <div class="invoice-list-actions">
                        <a class="button" href="?<?= e(http_build_query($invoiceFilters + ['export' => 'xlsx'])) ?>">Exportar a Excel</a>
                        <button class="button" type="button" data-archive-start aria-expanded="false" aria-controls="invoiceArchive" hidden>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="m7 12 3 3 7-7"/></svg>
                            Seleccionar facturas
                        </button>
                    </div>
                </div>
                <form method="get" class="report-filters document-filters invoice-list-filters">
                        <input type="hidden" name="invoice" value="<?= e($invoiceView) ?>">
                        <?php if ($invoicePendingOnly): ?><input type="hidden" name="pending" value="1"><?php endif; ?>
                        <?php if ($invoiceAutomaticOnly): ?><input type="hidden" name="automatic" value="1"><?php endif; ?>
                        <div class="invoice-list-query">
                            <label><span>Emisor</span>
                                <select name="company" aria-label="Emisor">
                                    <option value="">Todas las empresas</option>
                                    <?php foreach ($invoiceIssuers as $issuer): ?>
                                        <option value="<?= e($issuer['id']) ?>" <?= $invoiceCompanyId === (int) $issuer['id'] ? 'selected' : '' ?>><?= e($issuer['razon']) ?><?= trim((string) $issuer['rfc']) !== '' ? ' · ' . e($issuer['rfc']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label><span>Buscar facturas</span><input type="search" name="q" value="<?= e($invoiceSearch) ?>" placeholder="Folio, UUID, cliente o monto…"></label>
                            <div class="invoice-date-range">
                                <label><span>Desde</span><input type="date" name="from" value="<?= e($invoiceFrom) ?>"></label>
                                <label><span>Hasta</span><input type="date" name="to" value="<?= e($invoiceTo) ?>"></label>
                            </div>
                            <button class="button primary document-search-submit" type="submit">Filtrar</button>
                        </div>
                        <fieldset class="movement-segment-filter">
                            <legend>Método de pago</legend>
                            <div class="movement-document-segments">
                                <?php foreach (['', ...array_keys(App\InvoiceRepository::PAYMENT_METHODS)] as $method): ?>
                                    <label>
                                        <input type="radio" name="payment_method" value="<?= e($method) ?>" <?= $invoicePaymentMethod === $method ? 'checked' : '' ?>>
                                        <span><?= $method === '' ? 'Todos' : e($method) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <fieldset class="movement-segment-filter">
                            <legend>Saldo de la factura</legend>
                            <div class="movement-document-segments">
                                <?php foreach ($invoicePaymentStates as $paymentState => $paymentLabel): ?>
                                    <label>
                                        <input type="radio" name="payment_status" value="<?= e($paymentState) ?>" <?= $invoicePaymentStatus === $paymentState ? 'checked' : '' ?>>
                                        <span><?= e($paymentLabel) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <div class="invoice-list-toggles">
                            <a class="button<?= $invoicePendingOnly ? ' primary' : '' ?>" href="?<?= e(http_build_query($invoiceToggleFilters)) ?>"><?= $invoicePendingOnly ? 'Quitar pendientes' : 'Pendientes (' . number_format($invoicePendingCount) . ')' ?></a>
                            <?php if (!$invoiceDistributionArea): ?><a class="button<?= $invoiceAutomaticOnly ? ' primary' : '' ?>" href="?<?= e(http_build_query($invoiceToggleAutomatic)) ?>"><?= $invoiceAutomaticOnly ? 'Quitar automáticas' : 'Solo automáticas' ?></a><?php endif; ?>
                            <?php if ($invoicePaymentStatus !== ''): ?><a class="button subtle" href="?<?= e(http_build_query($invoiceClearPaymentStatus)) ?>">Quitar filtro de saldo</a><?php endif; ?>
                            <?php if ($invoiceCompanyId || $invoiceSearch !== '' || $invoiceFrom !== '' || $invoiceTo !== ''): ?><a class="button subtle" href="?<?= e(http_build_query($invoiceClearSearch)) ?>">Limpiar</a><?php endif; ?>
                        </div>
                </form>
                <div id="invoiceArchive" class="invoice-archive" hidden
                     data-limit="<?= App\InvoiceArchiveService::MAX_INVOICES ?>"
                     data-scope="<?= e(hash('sha256', csrf_token() . http_build_query($invoiceFilters))) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <label><input type="checkbox" data-archive-all> Seleccionar esta página</label>
                    <div class="invoice-archive-copy">
                        <strong data-archive-count aria-live="polite"></strong>
                        <span>Hasta <?= App\InvoiceArchiveService::MAX_INVOICES ?> facturas. Sin timbre, se incluyen el PDF y el XML previos.</span>
                    </div>
                    <div class="invoice-list-actions">
                        <button type="button" class="button" data-archive-cancel>Cancelar</button>
                        <button type="button" class="button primary" data-archive-download disabled>Descargar ZIP</button>
                    </div>
                </div>
                <p class="invoice-archive-message" data-archive-message role="status" hidden></p>
                <div class="table-wrap"<?= $invoiceDistributionArea ? ' tabindex="0" role="region" aria-label="Facturas del área de desahogo"' : '' ?>><table class="movement-table invoice-table document-table<?= $invoiceDistributionArea ? ' distribution-invoice-table' : '' ?>"><thead><tr><th>ID / folio</th><th>Emisor</th><th>Receptor</th><th>Pago</th><th>Saldo pendiente</th><th>Total</th><th>Fecha</th><th>Estado fiscal / acciones</th></tr></thead><tbody><?php foreach ($invoiceResult['rows'] as $row): ?><?php $invoiceStamped = trim((string) ($row['uuid'] ?? '')) !== ''; $distributionPending = App\InvoiceDistributionService::pending($row); $canStampInvoice = !$distributionPending && ($clientPortal === null || $clientPortal->canIssue((int) $row['company_id'])); ?><tr data-record-row data-record-kind="invoice" data-record-id="<?= e($row['id']) ?>">
                    <td><div class="invoice-list-id">
                        <input type="checkbox" data-archive-item value="<?= e($row['id']) ?>" aria-label="Seleccionar factura #<?= e($row['id']) ?>" hidden>
                        <div><span class="movement-cell-main">#<?= e($row['id']) ?></span><span class="movement-cell-secondary"><?= e(($row['serie'] ?? '') . ($row['folio'] ?? '')) ?></span></div>
                    </div></td>
                    <td><span class="movement-cell-main"><?= e($row['empresa']) ?></span><span class="movement-cell-secondary"><?= e($row['usuario']) ?></span></td>
                    <td><span class="movement-cell-main"><?= e($row['cliente']) ?></span><span class="movement-cell-secondary"><?= e($row['rfc']) ?> · <?= e($row['receptor']) ?></span></td>
                    <td>
                        <?php
                        $methodCode = $invoicePaymentCodes[(int) $row['method_id']] ?? '';
                        $methodLabel = (string) $row['metodo_pago'];
                        if ($methodCode !== '') {
                            $methodLabel = preg_replace('/\s*\(' . $methodCode . '\)\s*$/i', '', $methodLabel);
                        }
                        ?>
                        <span class="movement-cell-main" title="<?= e($row['metodo_pago']) ?>">
                            <?php if ($methodCode !== ''): ?><strong class="invoice-payment-method-code"><?= e($methodCode) ?></strong><?php endif; ?>
                            <?= e($methodLabel) ?>
                        </span>
                        <span class="movement-cell-secondary"><?= e(implode(' · ', array_filter([$row['forma_pago'], $row['status_pago']]))) ?></span>
                    </td>
                    <td>
                        <span class="movement-cell-main"><?= $row['payment_state'] === 'settled' ? 'Liquidada' : e(report_value($row['saldo_pendiente'], 'money')) ?></span>
                        <?php $invoicePaymentCount = (int) $row['cantidad_pagos']; ?>
                        <?php if ($invoicePaymentCount > 0): ?>
                            <span class="movement-cell-secondary"><?= $invoicePaymentCount ?> <?= $invoicePaymentCount === 1 ? 'pago' : 'pagos' ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= e(report_value($row['total_iva'], 'money')) ?></td>
                    <td><time class="movement-cell-main" datetime="<?= e($row['fecha']) ?>"><?= e(display_date($row['fecha'], true)) ?></time></td>
                    <td><span class="movement-cell-secondary"><?= e($distributionPending ? 'Desahogo pendiente' : ($row['uuid'] ?: ($row['status_error'] ?: '—'))) ?></span>
                        <div class="record-action-controls">
                            <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-label="Abrir acciones de la factura #<?= e($row['id']) ?>">•••</button>
                            <div class="record-action-source" hidden>
                                <?php if ((int) $row['method_id'] === 2): ?>
                                    <?php if ($canStampInvoice): ?><a data-record-action data-action-label="Hacer complemento de pago" data-action-icon="$" href="?complement=create&amp;invoice_id=<?= e($row['id']) ?>" target="_blank" rel="noopener">Hacer complemento de pago</a><?php endif; ?>
                                    <a data-record-action data-action-label="Ver complementos asociados" data-action-icon="⌕" href="?invoice=complements&amp;id=<?= e($row['id']) ?>">Ver complementos asociados</a>
                                <?php endif; ?>
                                <?php if (!$invoiceStamped): ?>
                                    <?php if ($clientPortal === null || $clientPortal->canIssue((int) $row['company_id'])): ?>
                                        <a data-record-action data-action-icon="edit" href="?<?= e(http_build_query(['invoice' => 'edit', 'id' => $row['id']] + $invoiceEditFilters)) ?>">Editar factura</a>
                                    <?php endif; ?>
                                    <?php if ($invoicePendingOnly && $row['sin_sello_sat'] && ($clientPortal === null || $clientPortal->canIssue((int) $row['company_id']))): ?>
                                        <form method="post">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="invoice_reprocess_ai">
                                            <input type="hidden" name="id" value="<?= e($row['id']) ?>">
                                            <button type="submit" data-record-action data-action-icon="↻">Reprocesar IA</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($canStampInvoice): ?><form method="post" data-confirm="¿Timbrar fiscalmente la factura #<?= e($row['id']) ?>? Esta operación emitirá el CFDI." data-confirm-title="Timbrar factura"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invoice_stamp"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button id="invoiceStamp<?= e($row['id']) ?>" type="submit" data-record-action data-action-label="Timbrar factura" data-action-icon="✓">Timbrar</button></form><?php endif; ?>
                                    <a data-record-action data-action-label="Ver PDF previo" data-action-icon="▧" href="?document=invoice_pdf&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">Ver PDF</a>
                                    <a data-record-action data-action-label="Descargar PRE XML" data-action-icon="&lt;/&gt;" href="<?= e($clientPortal ? '?document=invoice_pre_xml&id=' . $row['id'] : 'https://ultra.sistema14.com/api/xml/sinfirma/XML-factura-' . $row['id'] . '.xml') ?>" target="_blank" rel="noopener">PRE XML</a>
                                    <form method="post" data-confirm="¿Eliminar esta factura pendiente y todos sus conceptos?" data-confirm-title="Eliminar factura"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invoice_delete"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" data-record-action data-action-label="Eliminar pendiente" data-action-icon="×" data-action-danger>Eliminar</button></form>
                                <?php else: ?>
                                    <button type="button" data-record-action data-action-label="Copiar UUID" data-action-icon="⧉" data-copy-uuid="<?= e($row['uuid']) ?>">Copiar UUID</button>
                                    <a data-record-action data-action-label="Ver PDF" data-action-icon="▧" href="?document=invoice_pdf&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">Ver PDF</a>
                                    <a data-record-action data-action-label="Descargar XML" data-action-icon="&lt;/&gt;" href="<?= e($clientPortal ? '?document=invoice_xml&id=' . $row['id'] : 'https://ultra.sistema14.com/api/gateWayFactura.php?factura=' . $row['id']) ?>" target="_blank" rel="noopener">XML</a>
                                    <form method="post" data-confirm="¿Reenviar el PDF y el XML al correo del cliente desde <?= e(BillingEmailSender::label($row)) ?>?" data-confirm-accept="Reenviar" data-confirm-title="Reenviar factura"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invoice_resend"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" data-record-action data-action-label="Reenviar por correo" data-action-icon="↗">Reenviar</button></form>
                                <?php endif; ?>
                                <button type="button" data-record-action data-action-label="Enviar a correo" data-action-icon="mail" data-invoice-email-trigger data-email-sender="<?= e(BillingEmailSender::label($row)) ?>" data-invoice-id="<?= e($row['id']) ?>" data-invoice-folio="<?= e(trim((string) (($row['serie'] ?? '') . ($row['folio'] ?? ''))) ?: ('#' . $row['id'])) ?>" data-invoice-email="<?= e($row['cliente_correo'] ?? '') ?>">Enviar a correo</button>
                            </div>
                        </div>
                    </td>
                </tr><?php endforeach; ?><?php if ($invoiceResult['rows'] === []): ?><tr><td colspan="8" class="empty">No hay facturas para mostrar.</td></tr><?php endif; ?></tbody></table></div>
                <div class="pagination"><span>Página <?= $invoiceResult['page'] ?><?= $invoiceResult['hasNext'] ? ' · Hay más resultados' : '' ?></span><div><?php if ($invoiceResult['page'] > 1): ?><a class="button" href="?<?= e(http_build_query($invoiceFilters + ['page'=>$invoiceResult['page']-1])) ?>">← Anterior</a><?php endif; ?><?php if ($invoiceResult['hasNext']): ?><a class="button" href="?<?= e(http_build_query($invoiceFilters + ['page'=>$invoiceResult['page']+1])) ?>">Siguiente →</a><?php endif; ?></div></div>
            </section>
        <?php endif; ?>
    <?php elseif ($movement): ?>
        <?php if ($isManualReconciliation): ?>
            <?php require __DIR__ . '/views/manual-reconciliation.php'; ?>
        <?php elseif ($movementKey === 'notificador'): ?>
            <?php require __DIR__ . '/views/payment-notifier.php'; ?>
        <?php elseif ($movementKey === 'correos-manuales'): ?>
            <?php $manualEmailCompanies = manual_email_service()->companies(); ?>
            <?php require __DIR__ . '/views/manual-email.php'; ?>
        <?php elseif ($movementKey === 'capturas-manuales'): ?>
            <?php
            $manualCaptureSuccess = null;
            if ($captureSection === 'manual' && $action === 'form') {
                $registeredCaptureId = filter_var($_GET['registered'] ?? null, FILTER_VALIDATE_INT);
                if ($registeredCaptureId > 0) {
                    $manualCaptureSuccess = $_SESSION['manual_capture_results'][$registeredCaptureId] ?? null;
                    unset($_SESSION['manual_capture_results'][$registeredCaptureId]);
                }
            }
            $manualCaptureCatalog = capture_analysis_service()->manualCatalog(current_operator_id());
            $manualCapturePerPage = in_array((int) ($_GET['per_page'] ?? 25), [25, 50, 100], true)
                ? (int) $_GET['per_page']
                : 25;
            $captureSearch = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120);
            $manualCaptureResult = match (true) {
                $action === 'form' => [],
                $captureSection === 'manual' => capture_analysis_service()->manualPage(
                    max(1, (int) ($_GET['page'] ?? 1)),
                    current_operator_id(),
                    $manualCapturePerPage,
                    $captureSearch
                ),
                default => capture_analysis_service()->capturePage(
                    $captureSection,
                    max(1, (int) ($_GET['page'] ?? 1)),
                    current_operator_id(),
                    $manualCapturePerPage,
                    $captureSearch
                ),
            };
            $deletedCaptureDetail = $captureSection === 'deleted' && $action === 'detail'
                ? capture_analysis_service()->deletedCapture((int) ($_GET['capture_id'] ?? 0), current_operator_id())
                : null;
            ?>
            <?php require __DIR__ . '/views/manual-captures.php'; ?>
        <?php else: ?>
        <?php
        $movementPage = max(1, (int) ($_GET['page'] ?? 1));
        $movementSearch = trim((string) ($_GET['q'] ?? ''));
        $movementSupportsDateRange = in_array($movementKey, ['cartera', 'asignados'], true);
        [$movementFrom, $movementTo] = $movementSupportsDateRange
            ? filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '')
            : ['', ''];
        $requestedDateType = $_GET['date_type'] ?? '';
        $movementDateType = $movementSupportsDateRange && in_array($requestedDateType, ['bank', 'assigned'], true)
            ? $requestedDateType
            : ($movementKey === 'cartera' ? 'bank' : 'assigned');
        $requestedMovementPerPage = strtolower(trim((string) ($_GET['per_page'] ?? '25')));
        $movementPerPageValue = '25';
        $movementPerPage = 25;
        $movementTypeFilterLabels = [
            '' => 'Todos',
            'deposit' => 'Depósitos',
            'withdrawal' => 'Retiros',
        ];
        $requestedDocumentFilters = $_GET['doc_filter'] ?? [];
        $requestedDocumentFilters = is_array($requestedDocumentFilters)
            ? $requestedDocumentFilters
            : [$requestedDocumentFilters];
        $movementDocumentFilters = $movementKey === 'asignados'
            ? array_values(array_unique(array_intersect(
                array_map('strval', $requestedDocumentFilters),
                ['internal', 'document', 'none']
            )))
            : [];
        if (in_array('document', $movementDocumentFilters, true)
            && in_array('none', $movementDocumentFilters, true)) {
            $movementDocumentFilters = array_values(array_filter(
                $movementDocumentFilters,
                static fn (string $filter): bool => $filter !== 'none'
            ));
        }
        $requestedMovementTypeFilter = (string) ($_GET['movement_type'] ?? '');
        $movementTypeFilter = $movementKey === 'asignados'
            && array_key_exists($requestedMovementTypeFilter, $movementTypeFilterLabels)
                ? $requestedMovementTypeFilter
                : '';
        if ($movementTypeFilter === 'withdrawal') {
            $movementDocumentFilters = array_values(array_filter(
                $movementDocumentFilters,
                static fn (string $filter): bool => !in_array($filter, ['document', 'none'], true)
            ));
        }
        $movementDocumentFilterForcesDeposits = array_intersect(
            ['document', 'none'],
            $movementDocumentFilters
        ) !== [];
        if ($movementDocumentFilterForcesDeposits) {
            $movementTypeFilter = 'deposit';
        }
        $movementCompanies = $movementKey === 'asignados'
            ? movement_repository()->companiesForFilter()
            : [];
        $validMovementCompanyIds = array_map(
            static fn (array $company): int => (int) $company['id'],
            $movementCompanies
        );
        $requestedExcludedCompanies = $_GET['company_exclude'] ?? [];
        $requestedExcludedCompanies = is_array($requestedExcludedCompanies)
            ? $requestedExcludedCompanies
            : [$requestedExcludedCompanies];
        $movementExcludedCompanies = $movementKey === 'asignados'
            ? array_values(array_unique(array_intersect(
                array_map('intval', $requestedExcludedCompanies),
                $validMovementCompanyIds
            )))
            : [];
        $movementListsAll = $movementKey === 'sin-asignar';
        $movementSupportsFullPagination = in_array($movementKey, ['cartera', 'asignados'], true);
        $movementHasAppliedFilter = $movementSearch !== '' || $movementFrom !== '' || $movementTo !== ''
            || $movementDocumentFilters !== [] || $movementTypeFilter !== ''
            || $movementExcludedCompanies !== [];
        if ($movementSupportsFullPagination && in_array($requestedMovementPerPage, ['25', '50', '100'], true)) {
            $movementPerPageValue = $requestedMovementPerPage;
            $movementPerPage = (int) $requestedMovementPerPage;
        } elseif ($movementSupportsFullPagination && $requestedMovementPerPage === 'all' && $movementHasAppliedFilter) {
            $movementPerPageValue = 'all';
            $movementPerPage = 0;
        }
        $movementClientId = $clientPortal?->walletId ?? (filter_input(INPUT_GET, 'client', FILTER_VALIDATE_INT) ?: null);
        $movementClient = $movementClientId ? movement_repository()->client($movementClientId) : null;
        $movementHasVisibleSearch = in_array($movementKey, ['sin-asignar', 'asignados'], true);
        $isTransferForm = $movementAction === 'transfer' && $action === 'form';
        $isDocumentAssignment = $movementKey === 'asignados'
            && $action === 'assign-document'
            && is_array($movementDocumentAssignment);
        $isMovementAdministrator = mb_strtolower(
            trim((string) (current_user()['type'] ?? '')),
            'UTF-8'
        ) === 'administrador';
        $canMarkWithoutDocument = $movementKey === 'asignados' && $isMovementAdministrator
            && Movements::allowsNoDocumentOperator(current_operator_id());
        $hasMovementContextActions = in_array($movementKey, ['asignados', 'cartera'], true);
        $movementResult = ($isTransferForm || $isDocumentAssignment) ? null : movement_repository()->page(
            $movementKey,
            $movement,
            $movementListsAll ? '' : $movementSearch,
            $movementPage,
            $movementPerPage,
            $clientPortal?->walletId ?? ($movementClient ? $movementClientId : null),
            $movementDocumentFilters,
            $movementTypeFilter,
            $movementFrom,
            $movementTo,
            $movementDateType,
            $movementExcludedCompanies
        );
        $visibleMovementInvoices = $visibleMovementComplements = [];
        $movementRows = $movementResult['rows'] ?? [];
        $movementInvoiceReferences = array_column($movementRows, 'id_factura');
        $movementPpdInvoiceIssuers = $movementKey === 'asignados' && $canIssueFiscalDocuments
            ? payment_complement_repository()->linkedPpdInvoiceIssuers($movementInvoiceReferences)
            : [];
        if ($clientPortal !== null) {
            $visibleMovementInvoices = $clientPortal->visibleDocumentIds('factura', array_merge(
                $movementInvoiceReferences,
                array_column($movementRows, 'matched_invoice_id')
            ));
            $visibleMovementComplements = $clientPortal->visibleDocumentIds('complemento', array_column($movementRows, 'id_factura_res'));
        }
        $movementPaginationQuery = [
            'movement' => $movementKey,
            'client' => $movementClient['id'] ?? null,
            'q' => $movementSearch ?: null,
            'doc_filter' => $movementDocumentFilters ?: null,
            'movement_type' => $movementTypeFilter ?: null,
            'company_exclude' => $movementExcludedCompanies ?: null,
            'from' => $movementFrom ?: null,
            'to' => $movementTo ?: null,
            'date_type' => $movementSupportsDateRange ? $movementDateType : null,
            'per_page' => $movementSupportsFullPagination ? $movementPerPageValue : null,
        ];
        $movementReturnUrl = '?' . http_build_query(array_filter(
            $movementPaginationQuery + ['page' => $movementPage],
            static fn (mixed $value): bool => $value !== null && $value !== ''
        ));
        $movementPageNumbers = [];
        if ($movementSupportsFullPagination && $movementPerPageValue !== 'all' && $movementResult) {
            $currentMovementPage = (int) $movementResult['page'];
            $lastMovementPage = (int) $movementResult['lastPage'];
            $firstVisiblePage = max(1, $currentMovementPage - 2);
            $lastVisiblePage = min($lastMovementPage, $currentMovementPage + 2);
            if ($currentMovementPage <= 3) {
                $lastVisiblePage = min($lastMovementPage, 5);
            }
            if ($currentMovementPage >= $lastMovementPage - 2) {
                $firstVisiblePage = max(1, $lastMovementPage - 4);
            }
            $movementPageNumbers = range($firstVisiblePage, $lastVisiblePage);
        }
        $movementClients = in_array($movementAction, ['assign', 'reassign', 'transfer'], true) ? movement_repository()->clients() : [];
        ?>
        <section class="report-intro movement-intro">
            <p><?= e($movementClient ? 'Movimientos de la cartera ' . $movementClient['nombre'] . ' (#' . $movementClient['id'] . ').' : $movement['description']) ?></p>
            <?php if ($movementClient && $clientPortal === null): ?><a class="button" href="?<?= e(http_build_query(['movement'=>$movementKey,'q'=>$movementSearch ?: null,'doc_filter'=>$movementDocumentFilters ?: null,'movement_type'=>$movementTypeFilter ?: null,'company_exclude'=>$movementExcludedCompanies ?: null,'from'=>$movementFrom ?: null,'to'=>$movementTo ?: null,'date_type'=>$movementDateType,'per_page'=>$movementSupportsFullPagination ? $movementPerPageValue : null])) ?>">Quitar filtro de cartera</a><?php endif; ?>
            <?php if (in_array($movementAction, ['assign', 'reassign', 'unassign', 'transfer'], true)): ?>
                <span class="operation-badge">Operación transaccional y auditada</span>
            <?php endif; ?>
        </section>

        <?php if ($isTransferForm): ?>
            <?php
            $registeredEntryId = filter_var($_GET['registered'] ?? null, FILTER_VALIDATE_INT);
            $transferSuccess = $_SESSION['transfer_results'][$registeredEntryId] ?? null;
            if ($transferSuccess !== null):
                unset($_SESSION['transfer_results'][$registeredEntryId]);
            ?>
                <dialog open class="glass-modal transfer-success" data-transfer-success aria-labelledby="transferSuccessTitle" aria-describedby="transferSuccessMessage">
                    <div class="glass-modal-icon" aria-hidden="true">✓</div>
                    <div class="glass-modal-copy">
                        <h2 id="transferSuccessTitle">Traspaso registrado</h2>
                        <p id="transferSuccessMessage">Entrada #<?= e($transferSuccess['entryId']) ?> y salida #<?= e($transferSuccess['exitId']) ?>.</p>
                    </div>
                    <form method="dialog" class="glass-modal-actions">
                        <a class="button" href="?movement=traspasos" title="Volver al listado de traspasos">Continuar</a>
                        <button class="button primary" type="submit" autofocus>Seguir traspasando</button>
                    </form>
                </dialog>
            <?php endif; ?>
            <section class="panel transfer-form-panel">
                <div class="panel-heading">
                    <div><p class="eyebrow">Nuevo movimiento</p><h2>Registrar traspaso</h2></div>
                    <a class="button" href="?movement=traspasos">Volver al listado</a>
                </div>
                <form method="post" action="?movement=traspasos&amp;action=form" class="transfer-form" data-transfer-form data-confirm="¿Registrar este traspaso entre carteras?" data-confirm-title="Confirmar traspaso">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="transfer_create">
                    <div class="transfer-route" role="group" aria-label="Dirección del traspaso">
                        <label class="transfer-account-card transfer-origin-card">
                            <span class="transfer-card-heading">
                                <span class="transfer-card-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M5 12h14M13 6l6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                                <span><small>Paso 1 · Origen</small><strong>Sale dinero de</strong></span>
                            </span>
                            <select name="origin_id" required data-transfer-origin aria-describedby="transferOriginHelp">
                                <option value="">Seleccionar cartera origen…</option>
                                <?php foreach ($movementClients as $client): ?>
                                    <option value="<?= e($client['id']) ?>" <?= (int) $client['id'] === ($transferSuccess['originId'] ?? null) ? 'selected' : '' ?>><?= e($client['nombre']) ?> (#<?= e($client['id']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <small id="transferOriginHelp" class="transfer-card-help">Se registrará un retiro por el monto indicado.</small>
                        </label>

                        <div class="transfer-direction" aria-hidden="true">
                            <span>ENVÍA</span>
                            <svg viewBox="0 0 112 34" fill="none"><path d="M2 17h101" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="m92 5 12 12-12 12" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </div>

                        <label class="transfer-account-card transfer-destination-card">
                            <span class="transfer-card-heading">
                                <span class="transfer-card-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M5 12h14M13 6l6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                                <span><small>Paso 2 · Destino</small><strong>Recibe dinero en</strong></span>
                            </span>
                            <select name="destination_id" required data-transfer-destination aria-describedby="transferDestinationHelp">
                                <option value="">Seleccionar cartera destino…</option>
                                <?php foreach ($movementClients as $client): ?>
                                    <option value="<?= e($client['id']) ?>" <?= (int) $client['id'] === ($transferSuccess['destinationId'] ?? null) ? 'selected' : '' ?>><?= e($client['nombre']) ?> (#<?= e($client['id']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <small id="transferDestinationHelp" class="transfer-card-help">Se registrará un depósito por el mismo monto.</small>
                        </label>
                    </div>

                    <div class="transfer-route-summary" data-transfer-route-summary role="status" aria-live="polite">
                        <span class="transfer-summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 12h16M14 6l6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                        <div><small>Ruta del traspaso</small><strong data-transfer-summary>Selecciona la cartera que envía y la cartera que recibe.</strong></div>
                    </div>

                    <div class="transfer-details-grid">
                        <label class="field"><span>Monto que se transfiere *</span><input type="number" name="amount" min="0.01" step="0.01" inputmode="decimal" placeholder="$0.00" required data-transfer-amount></label>
                        <label class="field"><span>Motivo o detalle *</span><input type="text" name="detail" maxlength="500" placeholder="Ej. Ajuste entre carteras" required></label>
                    </div>
                    <p class="transfer-validation" data-transfer-validation role="alert" hidden></p>
                    <div class="form-actions transfer-actions"><button class="button primary" type="submit">Confirmar traspaso</button></div>
                </form>
            </section>
        <?php elseif ($isDocumentAssignment): ?>
            <?php require __DIR__ . '/views/movement-document-assignment.php'; ?>
        <?php else: ?>
        <section class="panel movement-panel<?= $movementKey === 'cartera' ? ' movement-panel-cartera' : '' ?>">
            <?php if ($movementAction === 'assign'): ?>
                <form method="post" id="assignmentBatchForm" data-assignment-batch>
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="movement_assign_batch">
                </form>
            <?php endif; ?>
            <div class="panel-heading list-tools">
                <div><p class="eyebrow">Movimientos</p><h2><?= number_format((int) $movementResult['total']) ?> movimientos</h2><p class="panel-copy"><?= $movementListsAll ? 'Total de movimientos pendientes' : ($movementSupportsFullPagination ? 'Total de resultados encontrados' : 'Resultados de la página actual') ?></p></div>
                <form method="get" class="search<?= $movementKey === 'asignados' ? ' movement-filter-toolbar' : '' ?>"<?= $movementHasVisibleSearch ? ' data-visible-movement-search' : '' ?><?= $movementListsAll ? ' data-local-movement-search' : '' ?>>
                    <input type="hidden" name="movement" value="<?= e($movementKey) ?>">
                    <?php if ($movementClient): ?><input type="hidden" name="client" value="<?= e($movementClient['id']) ?>"><?php endif; ?>
                    <?php if ($movementKey === 'asignados'): ?><label class="movement-query-filter"><span>Buscar movimientos</span><input type="search" name="q" value="<?= e($movementSearch) ?>" placeholder="Descripción, detalle, monto…" title="Usa comillas dobles para buscar solo por nombre del cliente."<?= $movementHasVisibleSearch ? ' autocomplete="off" aria-describedby="visibleMovementSearchStatus" data-visible-movement-input data-client-quoted-search' : '' ?>></label><?php else: ?><input type="search" name="q" value="<?= e($movementSearch) ?>" placeholder="Buscar por descripción, detalle, monto…"<?= $movementHasVisibleSearch ? ' autocomplete="off" aria-describedby="visibleMovementSearchStatus" data-visible-movement-input' : '' ?>><?php endif; ?>
                    <?php if ($movementSupportsDateRange): ?>
                        <fieldset class="movement-segment-filter">
                            <legend>Filtrar rango por</legend>
                            <div>
                                <label><input type="radio" name="date_type" value="bank" <?= $movementDateType === 'bank' ? 'checked' : '' ?>><span>Fecha de banco</span></label>
                                <label><input type="radio" name="date_type" value="assigned" <?= $movementDateType === 'assigned' ? 'checked' : '' ?>><span>Fecha de asignación</span></label>
                            </div>
                        </fieldset>
                        <label class="movement-date-filter"><span><?= $movementKey === 'asignados' ? 'Fecha inicio' : 'Desde' ?></span><input type="date" name="from" value="<?= e($movementFrom) ?>"></label>
                        <label class="movement-date-filter"><span><?= $movementKey === 'asignados' ? 'Fecha fin' : 'Hasta' ?></span><input type="date" name="to" value="<?= e($movementTo) ?>"></label>
                    <?php endif; ?>
                    <?php if ($movementKey === 'asignados'): ?><label class="movement-type-filter"><span>Tipo de movimiento</span><select name="movement_type" data-movement-type-filter><?php foreach ($movementTypeFilterLabels as $filterValue => $filterLabel): ?><option value="<?= e($filterValue) ?>" <?= $movementTypeFilter === $filterValue ? 'selected' : '' ?>><?= e($filterLabel) ?></option><?php endforeach; ?></select></label><?php endif; ?>
                    <?php if ($movementKey === 'asignados' && $movementCompanies !== []): ?>
                        <?php $selectedMovementCompanyCount = count($movementCompanies) - count($movementExcludedCompanies); ?>
                        <div class="movement-company-filter-group">
                            <span>Empresas</span>
                            <details class="movement-company-filter" data-company-filter>
                                <summary><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V6h7v14M11 10h9v10M7 9h1m-1 4h1m-1 4h1m7-3h1m-1 3h1"/></svg><span>Seleccionar</span><b data-company-filter-count><?= $selectedMovementCompanyCount === count($movementCompanies) ? 'Todas' : e($selectedMovementCompanyCount . ' de ' . count($movementCompanies)) ?></b></summary>
                                <div class="movement-company-filter-panel">
                                    <header><div><strong>Empresas visibles</strong><small>Desmarca las que no quieras mostrar.</small></div><span data-company-filter-live role="status" aria-live="polite"><?= e($selectedMovementCompanyCount . ' seleccionadas') ?></span></header>
                                    <label class="movement-company-filter-search"><span class="sr-only">Buscar empresa dentro del filtro</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg><input type="search" placeholder="Buscar empresa…" autocomplete="off" data-company-filter-search></label>
                                    <div class="movement-company-filter-actions"><button class="button action" type="button" data-company-filter-all>Marcar todas</button><button class="button action" type="button" data-company-filter-none>Desmarcar todas</button></div>
                                    <div class="movement-company-filter-options" data-company-filter-options>
                                        <?php foreach ($movementCompanies as $company): ?>
                                            <?php $companyExcluded = in_array((int) $company['id'], $movementExcludedCompanies, true); ?>
                                            <label data-company-filter-option data-company-search="<?= e(mb_strtolower((string) $company['razon']) . ' ' . $company['id']) ?>"><input type="checkbox" value="<?= e($company['id']) ?>" data-company-filter-checkbox <?= $companyExcluded ? '' : 'checked' ?>><span><strong><?= e($company['razon']) ?></strong><small>#<?= e($company['id']) ?></small></span></label>
                                        <?php endforeach; ?>
                                        <p class="movement-company-filter-empty" data-company-filter-empty hidden>No hay empresas que coincidan.</p>
                                    </div>
                                    <footer><button class="button primary" type="submit">Aplicar empresas</button></footer>
                                </div>
                            </details>
                        </div>
                    <?php endif; ?>
                    <?php if ($movementKey === 'asignados'): ?>
                        <fieldset class="movement-document-filters">
                            <legend>Tipo de relación</legend>
                            <div><label><input type="checkbox" name="doc_filter[]" value="internal" <?= in_array('internal', $movementDocumentFilters, true) ? 'checked' : '' ?>><span>Interno</span></label></div>
                        </fieldset>
                        <fieldset class="movement-segment-filter">
                            <legend>Documento</legend>
                            <div class="movement-document-segments">
                                <?php foreach (['' => 'Todos', 'document' => 'Con documento', 'none' => 'Sin documento'] as $filterValue => $filterLabel): ?>
                                    <?php $filterSelected = $filterValue === '' ? !$movementDocumentFilterForcesDeposits : in_array($filterValue, $movementDocumentFilters, true); ?>
                                    <label>
                                        <input type="radio" name="doc_filter[]" data-document-filter value="<?= e($filterValue) ?>" <?= $filterSelected ? 'checked' : '' ?><?= $filterValue !== '' && $movementTypeFilter === 'withdrawal' ? ' disabled' : '' ?>>
                                        <span><?= e($filterLabel) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    <?php endif; ?>
                    <?php if ($movementSupportsFullPagination): ?><label class="movement-page-size"><span>Registros</span><select name="per_page"><option value="25" <?= $movementPerPageValue === '25' ? 'selected' : '' ?>>25</option><option value="50" <?= $movementPerPageValue === '50' ? 'selected' : '' ?>>50</option><option value="100" <?= $movementPerPageValue === '100' ? 'selected' : '' ?>>100</option><?php if ($movementHasAppliedFilter): ?><option value="all" <?= $movementPerPageValue === 'all' ? 'selected' : '' ?>>Todos</option><?php endif; ?></select></label><?php endif; ?>
                    <?php if (!$movementListsAll): ?><button class="button<?= $movementKey === 'asignados' ? ' movement-filter-submit' : '' ?>" type="submit">Buscar</button><?php endif; ?>
                    <?php if ($movementKey === 'asignados'): ?><button class="button movement-filter-submit" type="submit" name="export" value="xlsx">Exportar a Excel</button><?php endif; ?>
                    <?php if ($movementKey === 'cartera' && ($movementSearch !== '' || $movementFrom !== '' || $movementTo !== '' || $movementDateType !== 'bank')): ?><a class="button subtle" href="?<?= e(http_build_query(['movement'=>'cartera','client'=>$movementClient['id'] ?? null])) ?>">Limpiar</a><?php endif; ?>
                    <?php if ($movementHasVisibleSearch): ?><small class="movement-visible-search-status" id="visibleMovementSearchStatus" data-visible-movement-status aria-live="polite"><?= number_format(count($movementResult['rows'])) ?> registros visibles. <?= $movementListsAll ? 'Escribe para filtrar todos los movimientos pendientes.' : 'Escribe para filtrar esta página; presiona Enter para buscar en todo el historial.' ?></small><?php endif; ?>
                </form>
            </div>
            <?php if ($movementAction === 'assign' && $movementResult['rows'] !== []): ?>
                <div class="batch-assignment-bar">
                    <div><strong>Asignación por lote</strong><span>Selecciona una o más carteras. Los movimientos sin selección permanecerán sin asignar.</span></div>
                    <button class="button primary" type="submit" form="assignmentBatchForm">Guardar asignaciones seleccionadas</button>
                </div>
            <?php endif; ?>
            <?php if (in_array($movementAction, ['assign', 'reassign'], true)): ?>
                <template id="movementClientOptions"><?php foreach ($movementClients as $client): ?><option value="<?= e($client['id']) ?>"><?= e($client['nombre']) ?></option><?php endforeach; ?></template>
            <?php endif; ?>
            <div class="table-wrap">
                <table class="movement-table<?= $movementKey === 'cartera' ? ' movement-table-cartera' : '' ?><?= $movementAction || $hasMovementContextActions ? ' has-actions' : '' ?>"<?= $movementHasVisibleSearch ? ' data-visible-movement-table' : '' ?>>
                    <thead><tr><?php foreach ($movement['columns'] as $column): ?><th><?= e(is_array($column) ? $column['label'] : $column) ?></th><?php endforeach; ?><?php if ($movementAction || $hasMovementContextActions): ?><th><?= $movementAction === 'assign' ? 'Cartera destino' : 'Acción' ?></th><?php endif; ?></tr></thead>
                    <tbody<?= $movementHasVisibleSearch ? ' data-visible-movement-body' : '' ?>>
                    <?php foreach ($movementResult['rows'] as $row): ?>
                        <?php
                        $isWithdrawalMovement = strcasecmp(
                            trim((string) ($row['tipo_movimiento'] ?? '')),
                            'Retiro'
                        ) === 0;
                        $movementNeedsNoDocument = (int) ($row['id_factura'] ?? 0) === 2;
                        $movementInvoiceId = Movements::invoiceDocumentId($row['id_factura'] ?? null);
                        $rawMovementComplementId = trim((string) ($row['id_factura_res'] ?? ''));
                        $movementComplementId = preg_match('/^[0-9]+$/D', $rawMovementComplementId)
                            && (int) $rawMovementComplementId > 0
                                ? (int) $rawMovementComplementId
                                : 0;
                        $hasStoredMovementDocument = $movementInvoiceId > 0 || $movementComplementId > 0;
                        $hasStoredMovementComplement = $movementComplementId > 0;
                        $matchedMovementInvoiceId = !$hasStoredMovementDocument
                            && (int) ($row['client_id'] ?? 0) === 13
                                ? (int) ($row['matched_invoice_id'] ?? 0)
                                : 0;
                        $displayMovementInvoiceId = $isWithdrawalMovement
                            ? 0
                            : ($movementInvoiceId > 0 ? $movementInvoiceId : $matchedMovementInvoiceId);
                        if ($clientPortal !== null) {
                            $displayMovementInvoiceId = isset($visibleMovementInvoices[$displayMovementInvoiceId]) ? $displayMovementInvoiceId : 0;
                            $movementComplementId = isset($visibleMovementComplements[$movementComplementId]) ? $movementComplementId : 0;
                        }
                        $movementPendingInvoiceCount = max(0, (int) ($row['pending_invoice_count'] ?? 0));
                        $movementClientHasPendingInvoices = $movementPendingInvoiceCount > 0;
                        $linkedPpdIssuer = (int) ($movementPpdInvoiceIssuers[$movementInvoiceId] ?? 0);
                        $canComplementLinkedPpd = $hasStoredMovementDocument
                            && $displayMovementInvoiceId === $movementInvoiceId
                            && !$hasStoredMovementComplement
                            && $linkedPpdIssuer > 0
                            && ($clientPortal === null || $clientPortal->canIssue($linkedPpdIssuer));
                        ?>
                        <?php $canCreateMovementComplement = $hasMovementContextActions
                            && !$movementNeedsNoDocument
                            && $canIssueFiscalDocuments
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && abs((float) ($row['monto'] ?? 0)) > 0.005
                            && (int) ($row['client_id'] ?? 0) > 0
                            && (int) ($row['company_id'] ?? 0) > 0
                            && (!$hasStoredMovementDocument || $canComplementLinkedPpd)
                            && $matchedMovementInvoiceId <= 0; ?>
                        <?php $canCreateMovementInvoice = $hasMovementContextActions
                            && !$movementNeedsNoDocument
                            && $canIssueFiscalDocuments
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && (int) ($row['client_id'] ?? 0) > 0
                            && (int) ($row['company_id'] ?? 0) > 0
                            && !$hasStoredMovementDocument
                            && $matchedMovementInvoiceId <= 0;
                        $canAssignMovementDocument = $clientPortal === null && $movementKey === 'asignados'
                            && !$movementNeedsNoDocument
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && (int) ($row['company_id'] ?? 0) > 0
                            && !$hasStoredMovementDocument
                            && $matchedMovementInvoiceId <= 0;
                        $canMarkMovementWithoutDocument = $canMarkWithoutDocument
                            && !$movementNeedsNoDocument
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && !$hasStoredMovementDocument
                            && $matchedMovementInvoiceId <= 0;
                        $movementComplementUnavailableWithoutDocuments = $hasMovementContextActions
                            && !$movementNeedsNoDocument
                            && $canIssueFiscalDocuments
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && abs((float) ($row['monto'] ?? 0)) > 0.005
                            && (int) ($row['client_id'] ?? 0) > 0
                            && (int) ($row['company_id'] ?? 0) > 0
                            && !$hasStoredMovementDocument
                            && $matchedMovementInvoiceId <= 0
                            && !$movementClientHasPendingInvoices;
                        $hasMovementCreationActions = $canCreateMovementComplement || $canCreateMovementInvoice || $canAssignMovementDocument;
                        $hasStpContextMenu = $movementKey === 'stp' && $isMovementAdministrator;
                        $stpHasBanxicoCep = $hasStpContextMenu && stripos((string) ($row['cep'] ?? ''), 'banxico') !== false;
                        $bankCaptureId = (int) ($row['bank_capture_id'] ?? 0);
                        $bankCaptureCompanyId = (int) ($row['bank_capture_company_id'] ?? 0);
                        $canViewBankCapture = in_array($movementKey, ['asignados', 'sin-asignar'], true)
                            && $clientPortal === null
                            && $bankCaptureId > 0
                            && App\CompanyPanelRepository::canAccessCompany($bankCaptureCompanyId, current_operator_id());
                        $hasMovementContextMenu = $hasStpContextMenu || $canMarkMovementWithoutDocument || $canViewBankCapture
                            || (!$isWithdrawalMovement
                            && ($displayMovementInvoiceId > 0
                                || $movementComplementId > 0
                                || $hasMovementCreationActions)); ?>
                        <?php
                        $visibleMovementSearchText = '';
                        if ($movementHasVisibleSearch) {
                            $visibleMovementSearchValues = [];
                            foreach ($movement['columns'] as $searchColumnKey => $searchColumn) {
                                $searchColumnConfig = is_array($searchColumn) ? $searchColumn : [];
                                $searchColumnRaw = $row[$searchColumnKey] ?? '';
                                $visibleMovementSearchValues[] = (string) $searchColumnRaw;
                                $visibleMovementSearchValues[] = display_field_value((string) $searchColumnKey, $searchColumnRaw, $searchColumnConfig['format'] ?? 'text');
                                if (is_array($searchColumn)) {
                                    foreach ((array) ($searchColumn['secondary'] ?? []) as $searchSecondaryKey => $searchSecondaryLabel) {
                                        $searchSecondaryKey = is_int($searchSecondaryKey) ? (string) $searchSecondaryLabel : (string) $searchSecondaryKey;
                                        $searchSecondaryRaw = $row[$searchSecondaryKey] ?? '';
                                        $visibleMovementSearchValues[] = (string) $searchSecondaryRaw;
                                        $visibleMovementSearchValues[] = display_field_value(
                                            $searchSecondaryKey,
                                            $searchSecondaryRaw,
                                            ((array) ($searchColumn['secondaryFormat'] ?? []))[$searchSecondaryKey] ?? 'text'
                                        );
                                    }
                                }
                            }
                            $visibleMovementSearchText = implode(' ', $visibleMovementSearchValues);
                        }
                        ?>
                        <tr<?= $hasMovementContextMenu ? ' data-record-row' : '' ?><?= $movementAction === 'assign' ? ' data-assignment-row' : '' ?><?= $movementHasVisibleSearch ? ' data-visible-search-row data-visible-search-text="' . e($visibleMovementSearchText) . '"' : '' ?><?= $movementKey === 'asignados' ? ' data-visible-client-name="' . e($row['cliente'] ?? '') . '"' : '' ?>>
                            <?php foreach ($movement['columns'] as $columnKey => $column): ?>
                                <?php
                                $columnConfig = is_array($column) ? $column : [];
                                $format = $columnConfig['format'] ?? 'text';
                                $secondaryColumns = (array) ($columnConfig['secondary'] ?? []);
                                $secondaryFormats = (array) ($columnConfig['secondaryFormat'] ?? []);
                                $titleParts = [display_field_value((string) $columnKey, $row[$columnKey] ?? null, $format)];
                                foreach ($secondaryColumns as $secondaryKey => $secondaryLabel) {
                                    if (is_int($secondaryKey)) {
                                        $secondaryKey = (string) $secondaryLabel;
                                        $secondaryLabel = '';
                                    }
                                    if (($row[$secondaryKey] ?? null) !== null && ($row[$secondaryKey] ?? '') !== '') {
                                        $secondaryValue = display_field_value((string) $secondaryKey, $row[$secondaryKey], $secondaryFormats[$secondaryKey] ?? 'text');
                                        $titleParts[] = ($secondaryLabel !== '' ? $secondaryLabel . ': ' : '') . $secondaryValue;
                                    }
                                }
                                ?>
                                <td<?= $movementKey === 'cartera' && $columnKey === 'fecha_banco' ? ' class="movement-date-cell"' : '' ?> title="<?= e(implode(' · ', $titleParts)) ?>">
                                    <span class="movement-cell-main<?= in_array($columnKey, ['detalles', 'detalle', 'descripcion', 'descripcion_detallada'], true) ? ' movement-detail-text' : '' ?>">
                                    <?php if ($columnKey === 'cep' && filter_var($row[$columnKey] ?? '', FILTER_VALIDATE_URL)): ?>
                                        <?php $cepPdfUrl = legacy_cep_pdf_url((int) ($row['id'] ?? 0)); ?>
                                        <span class="stp-document-links">
                                            <a
                                                class="stp-document-button stp-document-button--cep"
                                                href="<?= e($row[$columnKey]) ?>"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                title="Abrir comprobante CEP en Banxico"
                                            ><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 1.5h6l3 3v10h-9zM9.5 1.5v3h3M5.5 7h5M5.5 9.5h5M5.5 12h3.5"/></svg><span>CEP</span></a>
                                            <?php if ($cepPdfUrl !== ''): ?>
                                                <a
                                                    class="stp-document-button stp-document-button--s14"
                                                    href="<?= e($cepPdfUrl) ?>"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    title="Descargar PDF de Sistema 14"
                                                ><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 1.5v8M5 6.5l3 3 3-3M2.5 11.5v2h11v-2"/></svg><span>S14</span></a>
                                            <?php endif; ?>
                                        </span>
                                    <?php else: ?>
                                        <?= e(display_field_value((string) $columnKey, $row[$columnKey] ?? null, $format)) ?>
                                    <?php endif; ?>
                                    </span>
                                    <?php if ($movementKey === 'asignados' && $columnKey === 'tipo_movimiento' && $movementNeedsNoDocument): ?>
                                        <span class="movement-cell-secondary">No requiere documento</span>
                                    <?php endif; ?>
                                    <?php foreach ($secondaryColumns as $secondaryKey => $secondaryLabel): ?>
                                        <?php
                                        if (is_int($secondaryKey)) {
                                            $secondaryKey = (string) $secondaryLabel;
                                            $secondaryLabel = '';
                                        }
                                        $secondaryRaw = $row[$secondaryKey] ?? null;
                                        if ($secondaryRaw === null || $secondaryRaw === '') {
                                            continue;
                                        }
                                        ?>
                                        <span class="movement-cell-secondary<?= in_array($secondaryKey, ['detalles', 'detalle', 'descripcion', 'descripcion_detallada'], true) ? ' movement-detail-text' : '' ?>">
                                            <?php if ($secondaryLabel !== ''): ?><b><?= e($secondaryLabel) ?>:</b><?php endif; ?>
                                            <?= e(display_field_value((string) $secondaryKey, $secondaryRaw, $secondaryFormats[$secondaryKey] ?? 'text')) ?>
                                        </span>
                                    <?php endforeach; ?>
                                    <?php if ($hasStpContextMenu && $columnKey === 'status'): ?>
                                        <div class="record-action-source" hidden>
                                            <?php if ($stpHasBanxicoCep): ?>
                                            <button type="button" data-record-action data-action-icon="✓" disabled>Movimiento completado</button>
                                            <?php else: ?>
                                            <form method="post"
                                                data-confirm-title="Tramitar devolución STP"
                                                data-confirm="Al confirmar, la orden STP #<?= e($row['id']) ?> quedará marcada para devolución. Esta marca deja constancia de la solicitud de reintegro del importe a la cartera. ¿Entiendes y deseas continuar?"
                                                data-confirm-accept="Entiendo y confirmo">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="action" value="stp_mark_for_return">
                                                <input type="hidden" name="stp_order_id" value="<?= e($row['id']) ?>">
                                                <input type="hidden" name="return_url" value="<?= e($movementReturnUrl) ?>">
                                                <button type="submit" data-record-action data-action-danger>Tramitar devolución</button>
                                            </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <?php if ($movementAction || $hasMovementContextActions): ?>
                                <td class="movement-action">
                                    <?php if ($canViewBankCapture): ?>
                                        <div class="record-action-source" hidden>
                                            <a data-record-action data-action-label="Ver captura" data-action-icon="document"
                                               href="?companies=capture&amp;id=<?= e($bankCaptureCompanyId) ?>&amp;capture_id=<?= e($bankCaptureId) ?>&amp;capture_format=rendered"
                                               target="_blank" rel="noopener">Ver captura</a>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($movementAction === 'assign'): ?>
                                        <div class="movement-record-actions movement-assignment-actions">
                                            <select name="assignments[<?= e($row['id']) ?>]" form="assignmentBatchForm" aria-label="Cartera para movimiento <?= e($row['id']) ?>" data-client-picker>
                                                <option value="">Seleccionar cartera…</option>
                                            </select>
                                            <?php if ($canViewBankCapture): ?>
                                                <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-label="Abrir acciones del movimiento #<?= e($row['id']) ?>">•••</button>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($movementAction === 'reassign'): ?>
                                        <form method="post" class="inline-operation" data-confirm="¿Confirmar esta reasignación y su cálculo de comisiones?" data-confirm-title="Confirmar reasignación">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="movement_reassign">
                                            <input type="hidden" name="payment_id" value="<?= e($row['id']) ?>">
                                            <select name="client_id" aria-label="Cartera" required data-client-picker><option value="">Cartera…</option></select>
                                            <button class="button primary" type="submit">Reasignar</button>
                                        </form>
                                    <?php elseif ($movementAction === 'unassign'): ?>
                                        <div class="movement-record-actions">
                                            <form method="post" class="inline-operation single-action" data-confirm="¿Desasignar este movimiento y eliminar todas sus comisiones relacionadas?" data-confirm-title="Confirmar desasignación">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="movement_unassign"><input type="hidden" name="payment_id" value="<?= e($row['id']) ?>">
                                                <button class="button danger" type="submit">Desasignar</button>
                                            </form>
                                            <?php if ($hasMovementContextMenu): ?>
                                                <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-label="Abrir acciones del movimiento #<?= e($row['id']) ?>">•••</button>
                                                <?php require __DIR__ . '/views/movement-fiscal-actions.php'; ?>
                                                <?php if ($canMarkMovementWithoutDocument): ?>
                                                    <div class="record-action-source" hidden><form method="post" data-confirm="¿Confirmas que el movimiento #<?= e($row['id']) ?> no requiere factura, complemento ni otro documento?" data-confirm-title="Movimiento sin documento"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="movement_mark_without_document"><input type="hidden" name="payment_id" value="<?= e($row['id']) ?>"><input type="hidden" name="return_url" value="<?= e($movementReturnUrl) ?>"><button type="submit" data-record-action data-action-label="Movimiento sin documento" data-action-icon="—">Movimiento sin documento</button></form></div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($movementAction === 'transfer'): ?>
                                        <form method="post" class="inline-operation single-action" data-confirm="¿Eliminar de forma permanente la entrada y la salida de este traspaso?" data-confirm-title="Eliminar traspaso">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="transfer_delete"><input type="hidden" name="payment_id" value="<?= e($row['id']) ?>">
                                            <button class="button danger" type="submit">Eliminar par</button>
                                        </form>
                                    <?php elseif ($hasMovementContextMenu): ?>
                                        <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-label="Abrir acciones del movimiento #<?= e($row['id']) ?>">•••</button>
                                        <?php require __DIR__ . '/views/movement-fiscal-actions.php'; ?>
                                        <?php if ($canMarkMovementWithoutDocument): ?>
                                            <div class="record-action-source" hidden><form method="post" data-confirm="¿Confirmas que el movimiento #<?= e($row['id']) ?> no requiere factura, complemento ni otro documento?" data-confirm-title="Movimiento sin documento"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="movement_mark_without_document"><input type="hidden" name="payment_id" value="<?= e($row['id']) ?>"><input type="hidden" name="return_url" value="<?= e($movementReturnUrl) ?>"><button type="submit" data-record-action data-action-label="Movimiento sin documento" data-action-icon="—">Movimiento sin documento</button></form></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span aria-hidden="true">—</span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($movementResult['rows'] === []): ?><tr><td colspan="<?= count($movement['columns']) + ($movementAction || $hasMovementContextActions ? 1 : 0) ?>" class="empty">No hay movimientos para mostrar.</td></tr><?php endif; ?>
                    <?php if ($movementHasVisibleSearch && $movementResult['rows'] !== []): ?><tr class="movement-visible-search-empty" data-visible-search-empty hidden><td colspan="<?= count($movement['columns']) + ($movementAction || $hasMovementContextActions ? 1 : 0) ?>" class="empty"><?= $movementListsAll ? 'Ningún movimiento pendiente coincide con la búsqueda.' : 'Ningún registro visible coincide. Presiona Enter para buscar en todo el historial.' ?></td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($movementAction === 'assign' && $movementResult['rows'] !== []): ?>
                <div class="batch-assignment-bar">
                    <div><strong>Asignación por lote</strong><span>Selecciona una o más carteras. Los movimientos sin selección permanecerán sin asignar.</span></div>
                    <button class="button primary" type="submit" form="assignmentBatchForm">Guardar asignaciones seleccionadas</button>
                </div>
            <?php endif; ?>
            <?php if (!$movementListsAll): ?>
            <div class="pagination">
                <span><?php if ($movementSupportsFullPagination && $movementPerPageValue === 'all'): ?><?= number_format((int) $movementResult['total']) ?> resultados<?php elseif ($movementSupportsFullPagination): ?>Página <?= e($movementResult['page']) ?> de <?= e($movementResult['lastPage']) ?> · <?= number_format((int) $movementResult['total']) ?> resultados<?php else: ?>Página <?= e($movementResult['page']) ?><?= $movementResult['hasNext'] ? ' · Hay más resultados' : '' ?><?php endif; ?></span>
                <?php if ($movementSupportsFullPagination && $movementPerPageValue !== 'all'): ?>
                    <nav class="pagination-pages" aria-label="Páginas de movimientos">
                        <?php if ($movementResult['page'] > 1): ?><a class="button pagination-direction" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] - 1])) ?>" rel="prev">← Anterior</a><?php endif; ?>
                        <?php if ($movementPageNumbers !== [] && $movementPageNumbers[0] > 1): ?><a class="button pagination-number" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => 1])) ?>" aria-label="Ir a la página 1">1</a><?php if ($movementPageNumbers[0] > 2): ?><span class="pagination-ellipsis" aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
                        <?php foreach ($movementPageNumbers as $pageNumber): ?><?php if ($pageNumber === (int) $movementResult['page']): ?><span class="button pagination-number is-current" aria-current="page"><?= e($pageNumber) ?></span><?php else: ?><a class="button pagination-number" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $pageNumber])) ?>" aria-label="Ir a la página <?= e($pageNumber) ?>"><?= e($pageNumber) ?></a><?php endif; ?><?php endforeach; ?>
                        <?php if ($movementPageNumbers !== [] && $movementPageNumbers[count($movementPageNumbers) - 1] < (int) $movementResult['lastPage']): ?><?php if ($movementPageNumbers[count($movementPageNumbers) - 1] < (int) $movementResult['lastPage'] - 1): ?><span class="pagination-ellipsis" aria-hidden="true">…</span><?php endif; ?><a class="button pagination-number" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['lastPage']])) ?>" aria-label="Ir a la página <?= e($movementResult['lastPage']) ?>"><?= e($movementResult['lastPage']) ?></a><?php endif; ?>
                        <?php if ($movementResult['page'] < $movementResult['lastPage']): ?><a class="button pagination-direction" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] + 1])) ?>" rel="next">Siguiente →</a><?php endif; ?>
                    </nav>
                <?php else: ?>
                    <div><?php if ($movementResult['page'] > 1): ?><a class="button" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] - 1])) ?>">← Anterior</a><?php endif; ?><?php if ($movementResult['hasNext']): ?><a class="button" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] + 1])) ?>">Siguiente →</a><?php endif; ?></div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <?php endif; ?>
    <?php elseif ($statisticsModule): ?>
        <?php
        $statFrom = (string) ($statisticsResult['from'] ?? ($_GET['from'] ?? date('Y-01-01')));
        $statTo = (string) ($statisticsResult['to'] ?? ($_GET['to'] ?? date('Y-m-d')));
        $selectedStatClient = max(0, (int) ($_GET['client'] ?? 0));
        if ($selectedStatClient <= 0 && $statisticsClients !== []) {
            $selectedStatClient = (int) $statisticsClients[0]['id'];
        }
        $formatStatisticValue = static function (mixed $value, string $format): string {
            return match ($format) {
                'money' => '$' . number_format((float) $value, 2),
                'number' => number_format((float) $value, (float) $value === floor((float) $value) ? 0 : 2),
                default => (string) $value,
            };
        };
        $renderStatisticChart = static function (array $chart, string $id = ''): void {
            $payload = json_encode([
                'labels' => array_values($chart['labels'] ?? []),
                'series' => array_values($chart['series'] ?? []),
                'format' => $chart['format'] ?? 'number',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS | JSON_HEX_QUOT);
            ?>
            <div class="statistics-chart"<?= $id !== '' ? ' id="' . e($id) . '"' : '' ?>>
                <div class="statistics-chart-plot" data-statistics-chart="<?= e($payload ?: '{}') ?>" role="img" aria-label="Gráfica estadística"></div>
            </div>
            <?php
        };
        ?>
        <section class="report-intro statistics-intro">
            <p><?= e($statistic['description']) ?></p>
            <span class="operation-badge">Datos al <?= e(display_date(date('Y-m-d'))) ?></span>
        </section>
        <section class="panel statistics-filter-panel">
            <?php if ($statistic['dateFilter'] ?? true): ?>
                <form method="get" class="statistics-filters">
                    <input type="hidden" name="statistics" value="<?= e($statisticsKey) ?>">
                    <label><span>Desde</span><input type="date" name="from" value="<?= e($statFrom) ?>" required></label>
                    <label><span>Hasta</span><input type="date" name="to" value="<?= e($statTo) ?>" required></label>
                    <?php if ($statistic['clientFilter'] ?? false): ?>
                        <label class="statistics-client-filter"><span>Cliente</span><select name="client" required>
                            <?php foreach ($statisticsClients as $client): ?>
                                <option value="<?= e($client['id']) ?>" <?= $selectedStatClient === (int) $client['id'] ? 'selected' : '' ?>><?= e($client['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                    <?php endif; ?>
                    <button class="button primary" type="submit">Actualizar estadísticas</button>
                </form>
            <?php else: ?>
                <div class="statistics-filters">
                    <p class="panel-copy">El saldo se calcula con todos los movimientos asociados a cada cuenta bancaria activa.</p>
                    <a class="button primary" href="?statistics=<?= e($statisticsKey) ?>">Actualizar saldos</a>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($statisticsError !== null): ?>
            <section class="panel"><div class="empty"><strong>No se pudo generar la estadística.</strong><br><?= e($statisticsError) ?></div></section>
        <?php elseif ($statisticsResult !== null): ?>
            <?php if (!empty($statisticsResult['summary'])): ?>
                <section class="statistics-summary">
                    <?php foreach ($statisticsResult['summary'] as $summary): ?>
                        <article class="stat-card"><span><?= e($summary['label']) ?></span><strong><?= e($formatStatisticValue($summary['value'], $summary['format'])) ?></strong></article>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>

            <?php if (($statisticsResult['type'] ?? '') === 'multi'): ?>
                <div class="statistics-grid">
                    <?php foreach ($statisticsResult['charts'] as $chartIndex => $chart): ?>
                        <section class="panel statistics-chart-panel"><div class="panel-heading"><div><p class="eyebrow">Comparativo semanal</p><h2><?= e($chart['title']) ?></h2></div></div><?php $renderStatisticChart($chart, 'statisticsChart' . $chartIndex); ?></section>
                    <?php endforeach; ?>
                </div>
            <?php elseif (($statisticsResult['type'] ?? '') === 'table'): ?>
                <div class="statistics-grid statistics-grid-two">
                    <?php foreach ($statisticsResult['charts'] as $chartIndex => $chart): ?>
                        <section class="panel statistics-chart-panel"><div class="panel-heading"><h2><?= e($chart['title']) ?></h2></div><?php $renderStatisticChart($chart, 'statisticsChart' . $chartIndex); ?></section>
                    <?php endforeach; ?>
                </div>
                <section class="panel report-panel statistics-table-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Detalle agrupado</p><h2><?= number_format($statisticsResult['total']) ?> cuentas</h2><p class="panel-copy">100 resultados por página</p></div></div>
                    <div class="table-wrap"><table class="report-table"><thead><tr>
                        <?php foreach ($statisticsResult['columns'] as $label): ?><th><?= e($label) ?></th><?php endforeach; ?>
                    </tr></thead><tbody>
                        <?php foreach ($statisticsResult['rows'] as $row): ?><tr>
                            <?php foreach ($statisticsResult['columns'] as $column => $label): ?><td><?= e($formatStatisticValue($row[$column] ?? '', $statisticsResult['format'][$column] ?? 'text')) ?></td><?php endforeach; ?>
                        </tr><?php endforeach; ?>
                        <?php if ($statisticsResult['rows'] === []): ?><tr><td colspan="<?= count($statisticsResult['columns']) ?>" class="empty">No hay cuentas STP en el periodo seleccionado.</td></tr><?php endif; ?>
                    </tbody></table></div>
                    <div class="pagination">
                        <span>Página <?= e($statisticsResult['page']) ?> de <?= e(max(1, (int) ceil($statisticsResult['total'] / 100))) ?></span>
                        <div>
                            <?php if ($statisticsResult['page'] > 1): ?><a class="button" href="?<?= e(http_build_query(['statistics' => $statisticsKey, 'from' => $statFrom, 'to' => $statTo, 'page' => $statisticsResult['page'] - 1])) ?>">← Anterior</a><?php endif; ?>
                            <?php if ($statisticsResult['hasNext']): ?><a class="button" href="?<?= e(http_build_query(['statistics' => $statisticsKey, 'from' => $statFrom, 'to' => $statTo, 'page' => $statisticsResult['page'] + 1])) ?>">Siguiente →</a><?php endif; ?>
                        </div>
                    </div>
                </section>
            <?php else: ?>
                <section class="panel statistics-chart-panel statistics-chart-main">
                    <div class="panel-heading"><div><p class="eyebrow"><?= ($statistic['dateFilter'] ?? true) ? 'Periodo ' . e(display_date($statFrom)) . ' a ' . e(display_date($statTo)) : 'Saldo acumulado al ' . e(display_date($statTo)) ?></p><h2><?= e($statistic['label']) ?></h2></div></div>
                    <?php $renderStatisticChart($statisticsResult, 'statisticsChartMain'); ?>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    <?php elseif ($bankingModule): ?>
        <?php require __DIR__ . '/views/banking-editor.php'; ?>
    <?php elseif ($report): ?>
        <?php
        $reportPage = max(1, (int) ($_GET['page'] ?? 1));
        $reportResult = report_repository()->run($reportKey, $report, $_GET, $reportPage);
        $reportTableClass = match ($reportKey) {
            'log-general' => 'general-log-table',
            'ingreso-stp' => 'stp-income-table',
            default => '',
        };
        $queryValues = ['report' => $reportKey, 'q' => (string) ($_GET['q'] ?? '')];
        if ($report['dateFilter'] ?? false) {
            $queryValues['from'] = (string) ($_GET['from'] ?? date('Y-m-01'));
            $queryValues['to'] = (string) ($_GET['to'] ?? date('Y-m-d'));
        }
        ?>
        <section class="report-intro">
            <p><?= e($report['description']) ?></p>
            <div>
                <?php if ($reportKey === 'banking' && BankingEditorService::isAllowed((string) (current_user()['type'] ?? ''))): ?><a class="button primary" href="?banking=editor">Editar porcentajes</a><?php endif; ?>
                <?php if ($report['exportCsv'] ?? true): ?><a class="button" href="?<?= e(http_build_query($queryValues + ['export' => 'csv'])) ?>">Exportar CSV</a><?php endif; ?>
            </div>
        </section>
        <section class="panel report-panel">
            <div class="panel-heading list-tools">
                <div><p class="eyebrow">Resultados</p><h2><?= number_format(count($reportResult['rows'])) ?> registros</h2><p class="panel-copy">Resultados de la página actual</p></div>
                <form method="get" class="report-filters">
                    <input type="hidden" name="report" value="<?= e($reportKey) ?>">
                    <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Buscar en el reporte…">
                    <?php if ($report['dateFilter'] ?? false): ?>
                        <label><span>Desde</span><input type="date" name="from" value="<?= e($queryValues['from']) ?>"></label>
                        <label><span>Hasta</span><input type="date" name="to" value="<?= e($queryValues['to']) ?>"></label>
                    <?php endif; ?>
                    <button class="button primary" type="submit">Aplicar filtros</button>
                </form>
            </div>
            <div class="table-wrap">
                <table class="<?= e(trim('report-table ' . $reportTableClass)) ?>">
                    <thead><tr><?php foreach ($report['columns'] as $column): ?><th><?= e(is_array($column) ? $column['label'] : $column) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($reportResult['rows'] as $row): ?>
                        <tr class="<?= ($row['estado'] ?? '') === 'Fuera de rango' ? 'row-warning' : '' ?>">
                            <?php foreach ($report['columns'] as $columnKey => $column): ?>
                                <?php $format = is_array($column) ? ($column['format'] ?? 'text') : 'text'; ?>
                                <td<?= $reportTableClass !== '' ? ' data-label="' . e(is_array($column) ? $column['label'] : $column) . '"' : '' ?>><?= e(display_field_value((string) $columnKey, $row[$columnKey] ?? null, $format)) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($reportResult['rows'] === []): ?><tr><td colspan="<?= count($report['columns']) ?>" class="empty">No hay resultados para los filtros seleccionados.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="pagination">
                <span>Página <?= $reportResult['page'] ?><?= $reportResult['hasNext'] ? ' · Hay más resultados' : '' ?></span>
                <div>
                    <?php if ($reportResult['page'] > 1): ?><a class="button" href="?<?= e(http_build_query($queryValues + ['page' => $reportResult['page'] - 1])) ?>">← Anterior</a><?php endif; ?>
                    <?php if ($reportResult['hasNext']): ?><a class="button" href="?<?= e(http_build_query($queryValues + ['page' => $reportResult['page'] + 1])) ?>">Siguiente →</a><?php endif; ?>
                </div>
            </div>
        </section>
    <?php elseif (!$catalog): ?>
        <?php
        $dashboardOverview = dashboard_overview(current_operator_id());
        $dashboardWallets = dashboard_repository()->wallets('', 1, current_operator_id(), 0);
        $dashboardCalculators = dashboard_repository()->calculatorData(current_operator_id());
        $fondeadoraSnapshot = fondeadora_mailbox_service()->snapshot();
        $walletRows = $dashboardWallets['rows'];
        $walletCounts = [
            'all' => count($walletRows),
            'available' => count(array_filter($walletRows, static fn (array $wallet): bool => (float) $wallet['saldo'] >= -0.005)),
            'movements' => count(array_filter($walletRows, static fn (array $wallet): bool => (int) $wallet['movimientos_pend'] > 0)),
            'balance' => count(array_filter($walletRows, static fn (array $wallet): bool => abs((float) $wallet['saldo']) > 0.005)),
        ];
        ?>
        <section class="dashboard-summary">
            <article class="summary-card summary-card-primary">
                <span class="summary-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v5c0 1.7 3.1 3 7 3s7-1.3 7-3V6M5 11v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5"/></svg></span>
                <div><span>Saldos internos</span><strong><?= e(report_value($dashboardOverview['internalBalance'], 'money')) ?></strong><small>Cartera interna #13</small></div>
            </article>
            <a class="summary-card summary-card-link" href="?movement=sin-asignar" aria-label="Ver movimientos sin asignar">
                <span class="summary-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h14m0 0-3-3m3 3-3 3M20 16H6m0 0 3 3m-3-3 3-3"/></svg></span>
                <div><span>Movimientos pendientes</span><strong><?= e(report_value($dashboardOverview['pendingBalance'], 'money')) ?></strong><small><?= number_format($dashboardOverview['pendingCount']) ?> movimientos</small></div>
            </a>
            <article class="summary-card <?= abs($dashboardOverview['balanceDifference']) > 0.01 ? 'is-warning' : '' ?>">
                <span class="summary-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v18M6 6h12M8 6 4 14h8L8 6Zm8 0-4 8h8l-4-8ZM4 14c.7 2 2 3 4 3s3.3-1 4-3m0 0c.7 2 2 3 4 3s3.3-1 4-3"/></svg></span>
                <div><span>Diferencia de saldos</span><strong><?= e(report_value($dashboardOverview['balanceDifference'], 'money')) ?></strong><small>Estados de cuenta contra pagos</small></div>
                <?php if (abs($dashboardOverview['balanceDifference']) <= 0.01): ?><span class="summary-status" role="img" aria-label="Saldos conciliados"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 12 3 3 7-7"/></svg></span><?php endif; ?>
            </article>
        </section>

        <section class="dashboard-summary dashboard-summary-stp" aria-label="Saldos STP">
            <article class="summary-card summary-card-stp">
                <span class="summary-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 10h16M6 10v8m4-8v8m4-8v8m4-8v8M3 18h18M12 3l9 5H3l9-5Z"/></svg></span>
                <div>
                    <span>Saldo STP Umbrella (API)</span>
                    <strong><?= e(report_value($dashboardOverview['stpUmbrellaBalance'], 'money')) ?></strong>
                    <small><?= !empty($dashboardOverview['stpUmbrellaUpdatedAt']) ? 'Actualizado ' . e(display_date($dashboardOverview['stpUmbrellaUpdatedAt'], true)) : 'Sin actualización registrada' ?></small>
                    <small>Diferencia <b><?= e(report_value($dashboardOverview['stpUmbrellaBalanceDifference'], 'money')) ?></b></small>
                </div>
            </article>
            <article class="summary-card summary-card-stp">
                <span class="summary-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 10h16M6 10v8m4-8v8m4-8v8m4-8v8M3 18h18M12 3l9 5H3l9-5Z"/></svg></span>
                <div>
                    <span>Saldo STP código y chips</span>
                    <strong><?= e(report_value($dashboardOverview['stpCodigoBalance'], 'money')) ?></strong>
                    <small><?= !empty($dashboardOverview['stpCodigoUpdatedAt']) ? 'Actualizado ' . e(display_date($dashboardOverview['stpCodigoUpdatedAt'], true)) : 'Sin actualización registrada' ?></small>
                </div>
            </article>
        </section>

        <div class="glass-modal-backdrop dashboard-calculator-modal" data-calculator-modal="balance" hidden>
            <section class="glass-modal calculator-modal-card" role="dialog" aria-modal="true" aria-labelledby="balanceCalculatorTitle">
                <header><span class="calculator-icon">$</span><div><p class="eyebrow">Herramienta operativa</p><h2 id="balanceCalculatorTitle">Calculadora de saldos</h2><p>Calcula cuánto necesitas o cuánto queda según las comisiones de la cartera.</p></div></header>
                <div class="calculator-modal-content">
                    <form data-dashboard-calculator="balance" class="calculator-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <label><span>Operación</span><select name="mode" required><option value="necesito">Dinero que necesito</option><option value="queda">Dinero que me queda</option></select></label>
                        <label><span>Cartera</span><select name="client_id" required><option value="">Seleccionar…</option><?php foreach ($dashboardCalculators['clients'] as $client): ?><option value="<?= e($client['id']) ?>"><?= e($client['nombre']) ?></option><?php endforeach; ?></select></label>
                        <label><span>Monto</span><input type="number" name="amount" min="0.01" step="0.01" placeholder="0.00" required></label>
                        <button type="submit" class="button primary">Calcular</button>
                    </form>
                    <div class="calculator-result balance-calculator-result" data-calculator-result hidden><span>Resultado</span><strong data-balance-result>$0.00</strong><small data-balance-detail></small></div>
                </div>
                <div class="glass-modal-actions"><button type="button" class="button" data-calculator-close>Cerrar</button></div>
            </section>
        </div>

        <div class="glass-modal-backdrop dashboard-calculator-modal" data-calculator-modal="banking" hidden>
            <section class="glass-modal calculator-modal-card calculator-modal-wide" role="dialog" aria-modal="true" aria-labelledby="bankingCalculatorTitle">
                <header><span class="calculator-icon">%</span><div><p class="eyebrow">Herramienta operativa</p><h2 id="bankingCalculatorTitle">Calculadora de banking</h2><p>Distribuye el monto entre proveedores según los porcentajes configurados.</p></div></header>
                <div class="calculator-modal-content">
                    <form data-dashboard-calculator="banking" class="calculator-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <label><span>Empresa</span><select name="company_id" required><option value="">Seleccionar…</option><?php foreach ($dashboardCalculators['companies'] as $company): ?><option value="<?= e($company['id']) ?>"><?= e($company['razon']) ?></option><?php endforeach; ?></select></label>
                        <label><span>Monto</span><input type="number" name="amount" min="0.01" step="0.01" placeholder="0.00" required></label>
                        <button type="submit" class="button primary">Calcular</button>
                    </form>
                    <div class="calculator-table" data-calculator-result hidden><table><thead><tr><th>Proveedor</th><th>Monto</th><th>% calc.</th><th>% config.</th></tr></thead><tbody data-banking-rows></tbody><tfoot><tr><th>Total</th><th data-banking-total></th><th colspan="2"></th></tr></tfoot></table></div>
                </div>
                <div class="glass-modal-actions"><button type="button" class="button" data-calculator-close>Cerrar</button></div>
            </section>
        </div>

        <div class="glass-modal-backdrop dashboard-calculator-modal" data-calculator-modal="dispersal" hidden>
            <section class="glass-modal calculator-modal-card calculator-modal-wide" role="dialog" aria-modal="true" aria-labelledby="dispersalCalculatorTitle">
                <header><span class="calculator-icon">⇄</span><div><p class="eyebrow">Herramienta operativa</p><h2 id="dispersalCalculatorTitle">Dispersor</h2><p>Divide un monto entre bancas y vuelve a distribuirlo entre cuentas.</p></div></header>
                <div class="calculator-modal-content">
                    <form data-dashboard-calculator="dispersal" class="calculator-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <label><span>Cantidad de bancas</span><select name="units" required><option value="">Seleccionar…</option><?php for ($units = 1; $units <= 5; $units++): ?><option value="<?= $units ?>"><?= $units ?> banca<?= $units === 1 ? '' : 's' ?></option><?php endfor; ?></select></label>
                        <label><span>Monto</span><input type="number" name="amount" min="0.01" step="0.01" placeholder="0.00" required></label>
                        <label><span>Cuentas</span><input type="text" name="accounts" placeholder="Cuenta 1, Cuenta 2…" required></label>
                        <button type="submit" class="button primary">Calcular</button>
                    </form>
                    <div class="calculator-table" data-calculator-result hidden><table><thead><tr><th>Salida / cuenta</th><th>Monto</th></tr></thead><tbody data-dispersal-rows></tbody><tfoot><tr><th>Total</th><th data-dispersal-total></th></tr></tfoot></table></div>
                </div>
                <div class="glass-modal-actions"><button type="button" class="button" data-calculator-close>Cerrar</button></div>
            </section>
        </div>

        <div class="glass-modal-backdrop dashboard-calculator-modal" data-calculator-modal="fondeadora" id="fondeadoraMailboxModal" hidden>
            <section class="glass-modal calculator-modal-card calculator-modal-wide fondeadora-mailbox-modal" role="dialog" aria-modal="true" aria-labelledby="fondeadoraMailboxTitle" aria-describedby="fondeadoraMailboxHelp">
                <header><span class="calculator-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18v12H3V6Zm1 1 8 6 8-6"/></svg></span><div><p class="eyebrow">Códigos de acceso</p><h2 id="fondeadoraMailboxTitle">Correos de Fondeadora</h2><p id="fondeadoraMailboxHelp">Muestra el último código recibido y permite consultar cada cuenta por separado.</p></div></header>
                <input type="hidden" value="<?= e(csrf_token()) ?>" data-fondeadora-csrf>
                <script type="application/json" data-fondeadora-initial><?= json_encode($fondeadoraSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
                <div class="fondeadora-mailbox-status" data-fondeadora-status role="status" aria-live="polite">Presiona Consultar en la empresa que quieras actualizar.</div>
                <div class="fondeadora-mailbox-summary" data-fondeadora-summary hidden></div>
                <div class="calculator-table fondeadora-mailbox-table" data-fondeadora-table hidden>
                    <table>
                        <thead><tr><th>Empresa</th><th>Correo</th><th>Último código</th><th>Tipo</th><th>Fecha del correo</th><th>Consulta</th></tr></thead>
                        <tbody data-fondeadora-rows></tbody>
                    </table>
                </div>
                <div class="glass-modal-actions"><button type="button" class="button" data-calculator-close>Cerrar</button></div>
            </section>
        </div>

        <section class="panel wallet-panel">
            <div class="panel-heading wallet-heading">
                <span class="wallet-heading-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16v13H4V7Zm4 0V4h8v3M8 12h8"/></svg></span>
                <div><p class="eyebrow">Operación financiera</p><h2>Carteras de clientes</h2><p class="panel-copy">Saldos, movimientos, cheques y facturas pendientes con la información calculada por el sistema.</p></div>
            </div>
            <div class="wallet-toolbar">
                <div class="wallet-filters" role="group" aria-label="Filtrar carteras de esta página">
                    <button type="button" class="wallet-filter is-active" data-wallet-filter="all" aria-pressed="true">Todas <span><?= $walletCounts['all'] ?></span></button>
                    <button type="button" class="wallet-filter" data-wallet-filter="available" aria-pressed="false">Disponibles <span><?= $walletCounts['available'] ?></span></button>
                    <button type="button" class="wallet-filter" data-wallet-filter="movements" aria-pressed="false">Con movimientos <span><?= $walletCounts['movements'] ?></span></button>
                    <button type="button" class="wallet-filter" data-wallet-filter="balance" aria-pressed="false">Con saldo <span><?= $walletCounts['balance'] ?></span></button>
                </div>
                <div class="search wallet-search" role="search">
                    <label class="sr-only" for="wallet-search">Buscar cartera o clave</label>
                    <span class="search-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg></span>
                    <input id="wallet-search" type="search" placeholder="Filtrar carteras al escribir…" autocomplete="off">
                    <small data-wallet-search-result><?= number_format(count($walletRows)) ?> carteras visibles</small>
                </div>
            </div>
            <div class="wallet-grid">
                <?php foreach ($walletRows as $wallet): ?>
                    <?php $walletColor = preg_match('/^[0-9a-fA-F]{6}$/', ltrim((string) $wallet['color'], '#')) ? '#' . ltrim((string) $wallet['color'], '#') : 'var(--color-primary)'; ?>
                    <article class="wallet-card <?= (float) $wallet['saldo'] < -0.005 ? 'is-negative' : '' ?>" style="--wallet-accent: <?= e($walletColor) ?>" data-wallet-card data-wallet-id="<?= e($wallet['id']) ?>" data-wallet-search="<?= e(implode(' ', [$wallet['id'], $wallet['nombre'], $wallet['clave_corta']])) ?>" data-wallet-available="<?= (float) $wallet['saldo'] >= -0.005 ? 'true' : 'false' ?>" data-wallet-movements="<?= (int) $wallet['movimientos_pend'] > 0 ? 'true' : 'false' ?>" data-wallet-balance="<?= abs((float) $wallet['saldo']) > 0.005 ? 'true' : 'false' ?>">
                        <button type="button" class="wallet-balance-refresh" data-wallet-balance-refresh aria-label="Actualizar saldo de <?= e($wallet['nombre']) ?>" title="Actualizar saldo"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6v5h-5M4 18v-5h5M18.5 9A7 7 0 0 0 6.2 6.5L4 11m16 2-2.2 4.5A7 7 0 0 1 5.5 15"/></svg></button>
                        <span class="sr-only" data-wallet-balance-status role="status" aria-live="polite"></span>
                        <header><div class="wallet-identity"><span class="wallet-avatar"><?= e(mb_strtoupper(mb_substr((string) $wallet['nombre'], 0, 1))) ?></span><div><h3><?= e($wallet['nombre']) ?></h3><small><?= e($wallet['clave_corta'] ?: 'Sin clave corta') ?> · #<?= e($wallet['id']) ?></small></div></div><span class="wallet-state"><i aria-hidden="true"></i><span data-wallet-state-label><?= (float) $wallet['saldo'] < -0.005 ? 'Saldo negativo' : 'Disponible' ?></span></span></header>
                        <div class="wallet-balance"><span>Saldo acreditable</span><strong data-wallet-balance-value><?= e(report_value($wallet['saldo'], 'money')) ?></strong></div>
                        <dl>
                            <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h14m0 0-3-3m3 3-3 3M20 16H6m0 0 3 3m-3-3 3-3"/></svg>Mov. pendientes</dt><dd><?= number_format((int) $wallet['movimientos_pend']) ?> · <?= e(report_value($wallet['dinero_sin_fact'], 'money')) ?></dd></div>
                            <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h10l3 3v15H6V3Zm10 0v4h4M9 11h6m-6 4h6"/></svg>Cheques pendientes</dt><dd><?= number_format((int) $wallet['cheques_pend']) ?> · <?= e(report_value($wallet['cheques_pend_dinero'], 'money')) ?></dd></div>
                            <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h10l3 3v15H6V3Zm10 0v4h4M9 11h6m-6 4h4"/></svg>Facturas sin pago</dt><dd><?= number_format((int) $wallet['facturas_sin_pago']) ?></dd></div>
                        </dl>
                        <footer><small><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5h14v15H5V5Zm3-2v4m8-4v4M5 9h14"/></svg><span data-wallet-updated>Actualizado <?= $wallet['ultima_act'] ? e(display_date($wallet['ultima_act'], true)) : 'sin fecha' ?></span></small><a class="button action" href="?movement=cartera&amp;client=<?= e($wallet['id']) ?>">Ver movimientos <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 10h12m0 0-4-4m4 4-4 4"/></svg></a></footer>
                    </article>
                <?php endforeach; ?>
                <?php if ($dashboardWallets['rows'] === []): ?><p class="empty wallet-empty">No se encontraron carteras.</p><?php endif; ?>
                <p class="empty wallet-filter-empty" hidden>No hay carteras que coincidan con la búsqueda y el filtro seleccionados.</p>
            </div>
        </section>
    <?php elseif ($action === 'form'): ?>
        <section class="panel form-panel">
            <div class="panel-heading">
                <div><p class="eyebrow"><?= $record ? 'Edición' : 'Alta' ?></p><h2><?= $record ? e($record[$catalog['title']] ?? ('Registro ' . $id)) : 'Nuevo registro' ?></h2></div>
                <a class="button" href="?catalog=<?= e($key) ?>">Cancelar</a>
            </div>
            <?php
            $isUserEditor = $key === 'usuarios';
            $companyRelationLabels = [1 => 'Facturación particular', 2 => 'Facturación proveedor', 0 => 'Sin relación'];
            $linkedCompanyCount = count(array_filter($userCompanyOptions, static fn (array $company): bool => $company['tipo_rel'] !== 0));
            $catalogFormGroups = [];
            $catalogSectionDescriptions = $catalog['sections'] ?? [];
            $currentGroup = (string) (array_key_first($catalogSectionDescriptions) ?? 'Datos del registro');
            foreach ($catalog['fields'] as $fieldName => $fieldDefinition) {
                if (!empty($fieldDefinition['section'])) {
                    $currentGroup = (string) $fieldDefinition['section'];
                }
                $catalogFormGroups[$currentGroup]['title'] = $currentGroup;
                $catalogFormGroups[$currentGroup]['fields'][$fieldName] = $fieldDefinition;
            }
            $catalogFormClass = $isUserEditor ? 'user-editor-form' : 'catalog-editor-form';
            ?>
            <form method="post" class="<?= e($catalogFormClass) ?>" enctype="multipart/form-data"<?= $isUserEditor ? ' data-user-editor' : '' ?><?= $key === 'carteras' ? ' data-wallet-validation' : '' ?>>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= e($record['id'] ?? '') ?>">
                <?php if ($isUserEditor): ?>
                    <input type="hidden" name="company_access_form" value="1">
                    <div class="user-editor-tabs" role="tablist" aria-label="Secciones del usuario">
                        <button type="button" class="user-editor-tab is-active" id="user-tab-data" role="tab" aria-selected="true" aria-controls="user-panel-data" tabindex="0" data-user-tab="data">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c.8-4.3 3.5-6.5 8-6.5s7.2 2.2 8 6.5"/></svg>
                            <span>Datos de usuario</span>
                        </button>
                        <button type="button" class="user-editor-tab" id="user-tab-billing" role="tab" aria-selected="false" aria-controls="user-panel-billing" tabindex="-1" data-user-tab="billing">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v14H4zM8 9h8m-8 4h5"/></svg>
                            <span>Características de facturación</span>
                            <strong data-user-company-count><?= $linkedCompanyCount ?></strong>
                        </button>
                    </div>
                    <section class="user-editor-panel is-active" id="user-panel-data" role="tabpanel" aria-labelledby="user-tab-data" data-user-panel="data">
                        <div class="user-editor-data-grid">
                <?php endif; ?>
                <div class="catalog-editor-sections">
                <?php foreach ($catalogFormGroups as $formGroup): ?>
                        <section class="catalog-editor-section" aria-labelledby="catalog-section-<?= e($key) ?>-<?= e(preg_replace('/[^a-zA-Z0-9_-]/', '-', mb_strtolower($formGroup['title']))) ?>">
                            <header class="catalog-editor-section-heading">
                                <h3 id="catalog-section-<?= e($key) ?>-<?= e(preg_replace('/[^a-zA-Z0-9_-]/', '-', mb_strtolower($formGroup['title']))) ?>"><?= e($formGroup['title']) ?></h3>
                                <p><?= e($catalogSectionDescriptions[$formGroup['title']] ?? 'Completa la información necesaria para este registro.') ?></p>
                            </header>
                            <div class="form-grid catalog-editor-section-fields">
                <?php foreach ($formGroup['fields'] as $name => $field): ?>
                    <?php
                    $column = (string) ($field['column'] ?? $name);
                    $value = ($field['writeOnly'] ?? false) ? '' : ($record[$column] ?? '');
                    $required = ($field['required'] ?? false) && !($record && ($field['writeOnly'] ?? false));
                    $wide = ($field['type'] ?? '') === 'textarea';
                    $inputId = 'catalog-field-' . preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) $name);
                    ?>
                    <label class="field <?= $wide ? 'wide' : '' ?><?= ($field['type'] ?? '') === 'checkbox' ? ' checkbox-field' : '' ?>" for="<?= e($inputId) ?>">
                        <span><?= e($field['label']) ?><?= $required ? ' *' : '' ?></span>
                        <?php if ($field['type'] === 'textarea'): ?>
                            <textarea id="<?= e($inputId) ?>" name="<?= e($name) ?>" rows="4" <?= $required ? 'required' : '' ?>><?= e($value) ?></textarea>
                        <?php elseif ($field['type'] === 'select'): ?>
                            <select id="<?= e($inputId) ?>" name="<?= e($name) ?>" <?= $required ? 'required' : '' ?>>
                                <option value="">Seleccionar…</option>
                                <?php foreach ($field['options'] as $optionValue => $optionLabel): ?>
                                    <?php $optionSelected = (string) $value === (string) $optionValue || (($field['caseInsensitiveOptions'] ?? false) && strcasecmp((string) $value, (string) $optionValue) === 0); ?>
                                    <option value="<?= e($optionValue) ?>" <?= $optionSelected ? 'selected' : '' ?>><?= e($optionLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($field['type'] === 'relation'): ?>
                            <select id="<?= e($inputId) ?>" name="<?= e($name) ?>" <?= $required ? 'required' : '' ?>>
                                <option value="">Seleccionar…</option>
                                <?php foreach (repository()->options($field['relation']) as $option): ?>
                                    <option value="<?= e($option['option_value']) ?>" <?= (string) $value === (string) $option['option_value'] ? 'selected' : '' ?>><?= e($option['option_label']) ?><?= ($field['showId'] ?? true) ? ' (#' . e($option['option_value']) . ')' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($field['type'] === 'checkbox'): ?>
                            <span class="checkbox-control">
                                <input id="<?= e($inputId) ?>" type="checkbox" name="<?= e($name) ?>" value="<?= e($field['checkedValue'] ?? '1') ?>" <?= (!$record && ($field['defaultChecked'] ?? false)) || in_array((string) $value, ['1', 'true', 'on', 'si', 'Sí'], true) ? 'checked' : '' ?>>
                                <span>Habilitado</span>
                            </span>
                        <?php elseif ($field['type'] === 'file'): ?>
                            <input id="<?= e($inputId) ?>" type="file" name="<?= e($name) ?>" <?= !empty($field['accept']) ? 'accept="' . e($field['accept']) . '"' : '' ?> <?= $required ? 'required' : '' ?>>
                            <?php if ((string) $value !== ''): ?><small>Hay una imagen guardada. Selecciona otra únicamente para reemplazarla.</small><?php endif; ?>
                        <?php else: ?>
                            <input id="<?= e($inputId) ?>" type="<?= e($field['type']) ?>" name="<?= e($name) ?>" value="<?= e($value) ?>"
                                <?= $required ? 'required' : '' ?>
                                <?= isset($field['maxlength']) && $field['maxlength'] ? 'maxlength="' . e($field['maxlength']) . '"' : '' ?>
                                <?= isset($field['step']) ? 'step="' . e($field['step']) . '"' : '' ?>
                                <?= isset($field['min']) && $field['min'] !== null ? 'min="' . e($field['min']) . '"' : '' ?>
                                <?= isset($field['max']) && $field['max'] !== null ? 'max="' . e($field['max']) . '"' : '' ?>
                                <?= isset($field['inputMode']) ? 'inputmode="' . e($field['inputMode']) . '"' : '' ?>
                                <?= isset($field['autocomplete']) ? 'autocomplete="' . e($field['autocomplete']) . '"' : '' ?>
                                <?= ($field['writeOnly'] ?? false) && $record ? 'placeholder="Dejar vacío para conservar"' : '' ?>>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
                            </div>
                        </section>
                <?php endforeach; ?>
                </div>
                <?php if ($isUserEditor): ?>
                        </div>
                    </section>
                    <section class="user-editor-panel" id="user-panel-billing" role="tabpanel" aria-labelledby="user-tab-billing" data-user-panel="billing" hidden>
                        <header class="user-company-heading">
                            <div>
                                <h3>Empresas disponibles para facturación</h3>
                                <p>Elige el tipo de relación de facturación para cada empresa.</p>
                            </div>
                            <span><strong data-user-company-summary><?= $linkedCompanyCount ?></strong> con relación</span>
                        </header>
                        <div class="user-company-toolbar">
                            <label class="user-company-search">
                                <span class="sr-only">Buscar empresa</span>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
                                <input type="search" placeholder="Buscar por razón social o RFC…" autocomplete="off" data-user-company-search>
                            </label>
                        </div>
                        <div class="user-company-grid" data-user-company-grid>
                            <?php foreach ($userCompanyOptions as $company): ?>
                                <div class="user-company-option<?= $company['tipo_rel'] !== 0 ? ' is-selected' : '' ?>" data-user-company-option data-company-search="<?= e(mb_strtolower(trim($company['razon'] . ' ' . $company['rfc']))) ?>">
                                    <div class="user-company-copy" id="billing-company-<?= e($company['id']) ?>">
                                        <strong><?= e($company['razon']) ?></strong>
                                        <small><?= e($company['rfc'] !== '' ? $company['rfc'] : 'RFC no registrado') ?></small>
                                    </div>
                                    <fieldset class="movement-segment-filter" aria-labelledby="billing-company-<?= e($company['id']) ?>">
                                        <div class="movement-document-segments">
                                            <?php foreach ($companyRelationLabels as $relationType => $relationLabel): ?>
                                                <label>
                                                    <input type="radio" name="company_relations[<?= e($company['id']) ?>]" value="<?= $relationType ?>" <?= $company['tipo_rel'] === $relationType ? 'checked' : '' ?>>
                                                    <span><?= e($relationLabel) ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="empty user-company-empty" data-user-company-empty <?= $userCompanyOptions !== [] ? 'hidden' : '' ?>>No hay empresas que coincidan con la búsqueda.</p>
                    </section>
                <?php endif; ?>
                <div class="form-actions wide<?= $isUserEditor ? ' user-editor-actions' : '' ?>"><a class="button" href="?catalog=<?= e($key) ?>">Cancelar</a><button class="button primary" type="submit">Guardar registro</button></div>
            </form>
        </section>
    <?php else: ?>
        <?php
        $search = trim((string) ($_GET['q'] ?? ''));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $result = repository()->page($catalog, $search, $page);
        ?>
        <section class="panel">
            <div class="panel-heading list-tools">
                <div><p class="eyebrow">Registros</p><h2><?= number_format(count($result['rows'])) ?> resultados</h2><p class="panel-copy">Resultados de la página actual</p></div>
                <form method="get" class="search">
                    <input type="hidden" name="catalog" value="<?= e($key) ?>">
                    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Buscar en este catálogo…">
                    <button class="button" type="submit">Buscar</button>
                </form>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><?php foreach ($catalog['list'] as $column): ?><th><?= e(ucwords(str_replace('_', ' ', $column))) ?></th><?php endforeach; ?><th>Acciones</th></tr></thead>
                    <tbody>
                    <?php foreach ($result['rows'] as $row): ?>
                        <tr>
                            <?php foreach ($catalog['list'] as $column): ?><td><?= e(display_field_value((string) $column, $row[$column] ?? '')) ?></td><?php endforeach; ?>
                            <td class="actions">
                                <a class="button action" href="?catalog=<?= e($key) ?>&amp;action=form&amp;id=<?= e($row['id']) ?>">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5 4 4M4 20l4.5-1L20 7.5a2.8 2.8 0 0 0-4-4L4.5 15 4 20Z"/></svg>
                                    Editar
                                </a>
                                <form method="post" data-confirm="¿Eliminar definitivamente este registro?" data-confirm-title="Eliminar registro">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($row['id']) ?>">
                                    <button class="button action danger" type="submit">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 13a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-13M10 10v7m4-7v7"/></svg>
                                        Eliminar
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($result['rows'] === []): ?><tr><td colspan="<?= count($catalog['list']) + 1 ?>" class="empty">No hay resultados para mostrar.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="pagination">
                <span>Página <?= $result['page'] ?><?= $result['hasNext'] ? ' · Hay más resultados' : '' ?></span>
                <div>
                    <?php if ($result['page'] > 1): ?><a class="button" href="?catalog=<?= e($key) ?>&amp;q=<?= e(rawurlencode($search)) ?>&amp;page=<?= $result['page'] - 1 ?>">← Anterior</a><?php endif; ?>
                    <?php if ($result['hasNext']): ?><a class="button" href="?catalog=<?= e($key) ?>&amp;q=<?= e(rawurlencode($search)) ?>&amp;page=<?= $result['page'] + 1 ?>">Siguiente →</a><?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php require __DIR__ . '/views/daily-login-message.php'; ?>

<?php if ($clientPortal === null) require __DIR__ . '/views/chat.php'; ?>

<div class="glass-modal-backdrop" id="confirmationModal" hidden>
    <section class="glass-modal" role="dialog" aria-modal="true" aria-labelledby="confirmationTitle" aria-describedby="confirmationMessage">
        <div class="glass-modal-icon">?</div>
        <div class="glass-modal-copy">
            <p class="eyebrow">Confirmación requerida</p>
            <h2 id="confirmationTitle">Confirmar operación</h2>
            <p id="confirmationMessage"></p>
        </div>
        <div class="commission-preview" id="confirmationDetails" hidden></div>
        <div class="glass-modal-actions">
            <button type="button" class="button" id="confirmationCancel">Cancelar</button>
            <button type="button" class="button primary" id="confirmationAccept">Confirmar</button>
        </div>
    </section>
</div>

<div class="system-loader" id="systemLoader" role="status" aria-live="polite" aria-busy="true" hidden>
    <div class="system-loader-card">
        <span class="system-loader-emblem" aria-hidden="true"><span class="s14-mark"><img src="assets/logo-s14.png" alt=""></span></span>
        <div class="system-loader-copy"><strong id="systemLoaderTitle">Cargando módulo</strong><p id="systemLoaderMessage">Preparando la información solicitada…</p></div>
        <span class="system-loader-progress" aria-hidden="true"></span>
    </div>
</div>

<div class="record-context-menu" id="recordContextMenu" role="menu" aria-label="Acciones del registro" hidden></div>

<div class="glass-modal-backdrop invoice-email-modal" id="invoiceEmailModal" hidden>
    <section class="glass-modal invoice-email-dialog" role="dialog" aria-modal="true" aria-labelledby="invoiceEmailTitle" aria-describedby="invoiceEmailDescription">
        <div class="glass-modal-icon invoice-email-icon" aria-hidden="true">@</div>
        <div class="glass-modal-copy">
            <p class="eyebrow">Mailchimp Transactional</p>
            <h2 id="invoiceEmailTitle">Enviar factura por correo</h2>
            <p id="invoiceEmailDescription">Se adjuntará el PDF y, cuando esté disponible, el XML timbrado.</p>
        </div>
        <form id="invoiceEmailForm" class="invoice-email-form" data-endpoint="?invoice_email=1">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="invoice_id" id="invoiceEmailInvoiceId" value="">
            <div class="invoice-email-document"><span>Factura seleccionada</span><strong id="invoiceEmailFolio">—</strong></div>
            <label class="field"><span>Correo destinatario *</span><input type="email" name="email" id="invoiceEmailRecipient" maxlength="100" autocomplete="email" placeholder="cliente@empresa.com" required></label>
            <div class="invoice-email-sender"><span>Remitente</span><strong id="invoiceEmailSender"></strong></div>
            <div class="invoice-email-result" id="invoiceEmailResult" role="status" aria-live="polite" hidden></div>
            <div class="glass-modal-actions">
                <button type="button" class="button" id="invoiceEmailCancel">Cancelar</button>
                <button type="submit" class="button primary" id="invoiceEmailSend"><span>Enviar factura</span></button>
            </div>
        </form>
    </section>
</div>

<div class="glass-modal-backdrop invoice-email-modal" id="complementEmailModal" hidden>
    <section class="glass-modal invoice-email-dialog" role="dialog" aria-modal="true" aria-labelledby="complementEmailTitle" aria-describedby="complementEmailDescription">
        <div class="glass-modal-icon invoice-email-icon" aria-hidden="true">@</div>
        <div class="glass-modal-copy">
            <p class="eyebrow">Mailchimp Transactional</p>
            <h2 id="complementEmailTitle">Enviar complemento por correo</h2>
            <p id="complementEmailDescription">Se adjuntarán el PDF y el XML timbrado.</p>
        </div>
        <form id="complementEmailForm" class="invoice-email-form" data-endpoint="?complement_email=1">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="complement_id" id="complementEmailComplementId" value="">
            <div class="invoice-email-document"><span>Complemento seleccionado</span><strong id="complementEmailFolio">—</strong></div>
            <label class="field"><span>Correo destinatario *</span><input type="email" name="email" id="complementEmailRecipient" maxlength="100" autocomplete="email" placeholder="destinatario@empresa.com" required></label>
            <div class="invoice-email-sender"><span>Remitente</span><strong id="complementEmailSender"></strong></div>
            <div class="invoice-email-result" id="complementEmailResult" role="status" aria-live="polite" hidden></div>
            <div class="glass-modal-actions">
                <button type="button" class="button" id="complementEmailCancel">Cancelar</button>
                <button type="submit" class="button primary" id="complementEmailSend"><span>Enviar complemento</span></button>
            </div>
        </form>
    </section>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
(() => {
    const systemLoader = document.getElementById('systemLoader');
    const systemLoaderTitle = document.getElementById('systemLoaderTitle');
    const systemLoaderMessage = document.getElementById('systemLoaderMessage');
    let systemLoaderRevealTimer = null;
    let systemLoaderHideTimer = null;
    const hideSystemLoader = () => {
        window.clearTimeout(systemLoaderRevealTimer);
        window.clearTimeout(systemLoaderHideTimer);
        systemLoader.classList.remove('is-visible');
        document.body.classList.remove('has-system-loader');
        window.setTimeout(() => {
            if (!systemLoader.classList.contains('is-visible')) systemLoader.hidden = true;
        }, 220);
    };
    const showSystemLoader = (title, message, options = {}) => {
        const {delay = 0, autoHide = 0} = options;
        window.clearTimeout(systemLoaderRevealTimer);
        window.clearTimeout(systemLoaderHideTimer);
        const reveal = () => {
            systemLoaderTitle.textContent = title;
            systemLoaderMessage.textContent = message;
            systemLoader.hidden = false;
            document.body.classList.add('has-system-loader');
            window.requestAnimationFrame(() => systemLoader.classList.add('is-visible'));
            if (autoHide > 0) systemLoaderHideTimer = window.setTimeout(hideSystemLoader, autoHide);
        };
        systemLoaderRevealTimer = window.setTimeout(reveal, delay);
    };
    window.addEventListener('pageshow', hideSystemLoader);

    const moduleLoaderCopy = (url) => {
        const params = url.searchParams;
        if (params.has('invoice')) return ['Cargando facturación', 'Consultando facturas, receptores y estado fiscal…'];
        if (params.has('complement')) return ['Cargando complementos', 'Consultando documentos de pago y sus relaciones…'];
        if (params.has('movement')) return ['Cargando movimientos', 'Preparando movimientos, filtros y relaciones bancarias…'];
        if (params.has('companies')) return ['Cargando empresas', 'Consultando cuentas, capturas y movimientos bancarios…'];
        if (params.has('report')) return ['Generando reporte', 'Procesando la información y los filtros seleccionados…'];
        if (params.has('statistics')) return ['Calculando estadísticas', 'Analizando la información del periodo seleccionado…'];
        if (params.has('catalog')) return ['Cargando catálogo', 'Preparando los registros disponibles…'];
        if (params.has('dev')) return ['Cargando herramienta', 'Preparando la validación e importación del CFDI…'];
        return ['Cargando Sistema 14', 'Actualizando la información del panel…'];
    };

    const thirdPartyOperations = {
        invoice_stamp: ['Timbrando factura', 'Conectando con Ultra Sistema 14. Esto puede tardar unos segundos…'],
        invoice_resend: ['Reenviando factura', 'Obteniendo el PDF y el XML para enviarlos al correo del cliente…'],
        complement_stamp: ['Timbrando complemento', 'Construyendo el CFDI, conectando con Iofacturo y guardando PDF/XML localmente…'],
        complement_resend: ['Reenviando complemento', 'Generando el PDF, adjuntando el XML y esperando la respuesta de Mailchimp…'],
    };

    document.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method === 'dialog') return;
        const action = form.querySelector('[name="action"]')?.value || '';
        const submitter = event.submitter;
        const isStampOnSave = (action === 'invoice_create' || action === 'complement_create')
            && submitter?.name === 'stamp_on_save' && submitter.value === '1';
        if (action === 'invoice_stamp' || (action === 'invoice_create' && isStampOnSave)) {
            event.preventDefault();
            void submitInvoiceStamp(form, submitter);
            return;
        }
        const operation = thirdPartyOperations[isStampOnSave ? action.replace('_create', '_stamp') : action];
        if (operation) {
            showSystemLoader(operation[0], operation[1], {delay: 80});
            return;
        }
        if (form.target === '_blank' || submitter?.formTarget === '_blank'
            || submitter?.name === 'export' || submitter?.value === 'xlsx') return;
        const target = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        const copy = moduleLoaderCopy(target);
        showSystemLoader(
            form.method.toLowerCase() === 'post' ? 'Procesando operación' : copy[0],
            form.method.toLowerCase() === 'post' ? 'Validando y guardando la información de forma segura…' : copy[1],
            {delay: 180}
        );
    });

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || link.target === '_blank') return;
        const rawHref = link.getAttribute('href') || '';
        if (rawHref.startsWith('#') || rawHref.startsWith('javascript:') || rawHref.startsWith('mailto:') || rawHref.startsWith('tel:')) return;
        const target = new URL(link.href, window.location.href);
        if (target.origin !== window.location.origin || target.searchParams.has('export') || target.searchParams.has('document')) return;
        const copy = moduleLoaderCopy(target);
        showSystemLoader(copy[0], copy[1], {delay: 180});
    });

    document.querySelectorAll('a[href*="ultra.sistema14.com"], a[href*="old.sistema14.com"]').forEach((link) => {
        link.addEventListener('click', () => {
            showSystemLoader('Abriendo documento', 'Solicitando el archivo a Sistema 14…', {autoHide: 1200});
        });
    });

    const dismissToast = (toast) => {
        if (!(toast instanceof HTMLElement) || toast.classList.contains('is-leaving')) return;
        toast.classList.add('is-leaving');
        window.setTimeout(() => toast.remove(), 240);
    };
    document.querySelectorAll('.toast-close').forEach((button) => {
        button.addEventListener('click', () => dismissToast(button.closest('.glass-toast')));
    });

    document.querySelectorAll('[data-auto-dismiss]').forEach((toast) => {
        window.setTimeout(() => {
            dismissToast(toast);
        }, 5200);
    });

    const recordContextMenu = document.getElementById('recordContextMenu');
    let activeRecordRow = null;
    const closeRecordMenu = () => {
        recordContextMenu.hidden = true;
        recordContextMenu.replaceChildren();
        activeRecordRow?.classList.remove('has-open-menu');
        activeRecordRow = null;
    };
    const openRecordMenu = (row, x, y) => {
        closeRecordMenu();
        const actions = Array.from(row.querySelectorAll('.record-action-source [data-record-action]'));
        if (actions.length === 0) return;
        actions.forEach((original) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'record-context-item';
            item.setAttribute('role', 'menuitem');
            if (original.hasAttribute('data-action-danger')) item.classList.add('is-danger');
            const actionDisabled = original.hasAttribute('data-action-disabled') || original.disabled;
            if (actionDisabled) {
                item.disabled = true;
                item.classList.add('is-disabled');
                item.setAttribute('aria-disabled', 'true');
            }
            const icon = document.createElement('span');
            if (original.dataset.actionIcon === 'receipt') {
                icon.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Zm3 5h6m-6 4h6"/></svg>';
            } else if (original.dataset.actionIcon === 'document') {
                icon.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h10l3 3v15H6V3Zm10 0v4h4M9 11h6m-6 4h6m-6 4h4"/></svg>';
            } else if (original.dataset.actionIcon === 'edit') {
                icon.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16-1 5 5-1L21 7l-4-4L4 16Zm10-10 4 4"/></svg>';
            } else if (original.dataset.actionIcon === 'mail') {
                icon.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18v12H3V6Zm1 1 8 6 8-6"/></svg>';
            } else {
                icon.textContent = original.dataset.actionIcon || '•';
            }
            const label = document.createElement('span');
            label.textContent = original.dataset.actionLabel || original.textContent.trim();
            item.append(icon, label);
            if (!actionDisabled) {
                item.addEventListener('click', () => {
                    closeRecordMenu();
                    original.click();
                });
            }
            recordContextMenu.appendChild(item);
        });
        recordContextMenu.hidden = false;
        row.classList.add('has-open-menu');
        activeRecordRow = row;
        const width = Math.max(220, recordContextMenu.offsetWidth);
        const height = recordContextMenu.offsetHeight;
        recordContextMenu.style.left = `${Math.max(8, Math.min(window.innerWidth - width - 8, x))}px`;
        recordContextMenu.style.top = `${Math.max(8, Math.min(window.innerHeight - height - 8, y))}px`;
        recordContextMenu.querySelector('button')?.focus({preventScroll: true});
    };
    document.querySelectorAll('[data-record-row]').forEach((row) => {
        row.addEventListener('contextmenu', (event) => {
            if (event.target.closest('a, button, input, select, textarea')) return;
            event.preventDefault();
            openRecordMenu(row, event.clientX, event.clientY);
        });
        row.querySelector('[data-record-menu-trigger]')?.addEventListener('click', (event) => {
            const rect = event.currentTarget.getBoundingClientRect();
            openRecordMenu(row, rect.right - 220, rect.bottom + 6);
        });
    });
    document.addEventListener('pointerdown', (event) => {
        if (!recordContextMenu.hidden && !recordContextMenu.contains(event.target)
            && !event.target.closest('[data-record-menu-trigger]')) closeRecordMenu();
    });
    document.addEventListener('keydown', (event) => {
        if (recordContextMenu.hidden) return;
        if (event.key === 'Escape') {
            const trigger = activeRecordRow?.querySelector('[data-record-menu-trigger]');
            closeRecordMenu();
            trigger?.focus({preventScroll: true});
        }
        if (['ArrowDown', 'ArrowUp'].includes(event.key) && recordContextMenu.contains(event.target)) {
            event.preventDefault();
            const items = Array.from(recordContextMenu.querySelectorAll('button:enabled'));
            const index = items.indexOf(document.activeElement);
            items[(index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length]?.focus();
        }
    });
    window.addEventListener('resize', closeRecordMenu);
    document.addEventListener('scroll', (event) => {
        if (!recordContextMenu.contains(event.target)) closeRecordMenu();
    }, true);

    document.querySelectorAll('[data-proxy-action]').forEach((button) => {
        button.addEventListener('click', () => document.getElementById(button.dataset.proxyAction)?.click());
    });

    document.querySelectorAll('[data-copy-uuid]').forEach((button) => {
        button.addEventListener('click', async () => {
            const uuid = button.dataset.copyUuid || '';
            if (!uuid) return;
            try {
                let copied = false;
                if (navigator.clipboard?.writeText) {
                    try {
                        await navigator.clipboard.writeText(uuid);
                        copied = true;
                    } catch (error) {
                        copied = false;
                    }
                }
                if (!copied) {
                    const helper = document.createElement('textarea');
                    helper.value = uuid;
                    helper.style.position = 'fixed';
                    helper.style.opacity = '0';
                    document.body.appendChild(helper);
                    helper.select();
                    copied = document.execCommand('copy');
                    helper.remove();
                }
                if (!copied) throw new Error('No se pudo copiar');
                showToast('UUID copiado al portapapeles.', 'success');
            } catch (error) {
                showToast('No fue posible copiar el UUID al portapapeles.');
            }
        });
    });

    const invoiceEmailModal = document.getElementById('invoiceEmailModal');
    const invoiceEmailForm = document.getElementById('invoiceEmailForm');
    const invoiceEmailRecipient = document.getElementById('invoiceEmailRecipient');
    const invoiceEmailInvoiceId = document.getElementById('invoiceEmailInvoiceId');
    const invoiceEmailFolio = document.getElementById('invoiceEmailFolio');
    const invoiceEmailSender = document.getElementById('invoiceEmailSender');
    const invoiceEmailResult = document.getElementById('invoiceEmailResult');
    const invoiceEmailSend = document.getElementById('invoiceEmailSend');
    const invoiceEmailCancel = document.getElementById('invoiceEmailCancel');
    let invoiceEmailSending = false;

    const closeInvoiceEmailModal = () => {
        if (invoiceEmailSending) return;
        invoiceEmailModal.classList.remove('is-visible');
        document.body.classList.remove('has-invoice-email-modal');
        window.setTimeout(() => {
            if (!invoiceEmailModal.classList.contains('is-visible')) invoiceEmailModal.hidden = true;
        }, 220);
    };

    const openInvoiceEmailModal = (button) => {
        invoiceEmailForm.reset();
        invoiceEmailInvoiceId.value = button.dataset.invoiceId || '';
        invoiceEmailFolio.textContent = button.dataset.invoiceFolio || `#${button.dataset.invoiceId || ''}`;
        invoiceEmailRecipient.value = button.dataset.invoiceEmail || '';
        invoiceEmailSender.textContent = button.dataset.emailSender;
        invoiceEmailResult.hidden = true;
        invoiceEmailResult.className = 'invoice-email-result';
        invoiceEmailResult.textContent = '';
        invoiceEmailSend.disabled = false;
        invoiceEmailSend.querySelector('span').textContent = 'Enviar factura';
        invoiceEmailCancel.disabled = false;
        invoiceEmailCancel.textContent = 'Cancelar';
        invoiceEmailSending = false;
        invoiceEmailModal.hidden = false;
        document.body.classList.add('has-invoice-email-modal');
        window.requestAnimationFrame(() => invoiceEmailModal.classList.add('is-visible'));
        window.setTimeout(() => invoiceEmailRecipient.focus(), 80);
    };

    document.querySelectorAll('[data-invoice-email-trigger]').forEach((button) => {
        button.addEventListener('click', () => openInvoiceEmailModal(button));
    });

    invoiceEmailCancel?.addEventListener('click', closeInvoiceEmailModal);
    invoiceEmailModal?.addEventListener('click', (event) => {
        if (event.target === invoiceEmailModal) closeInvoiceEmailModal();
    });

    invoiceEmailForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (invoiceEmailSending || !invoiceEmailForm.reportValidity()) return;
        invoiceEmailSending = true;
        invoiceEmailSend.disabled = true;
        invoiceEmailCancel.disabled = true;
        invoiceEmailSend.querySelector('span').textContent = 'Esperando respuesta…';
        invoiceEmailResult.hidden = false;
        invoiceEmailResult.className = 'invoice-email-result is-waiting';
        invoiceEmailResult.textContent = 'Generando el PDF y esperando la respuesta de Mailchimp Transactional…';
        try {
            const response = await fetch(invoiceEmailForm.dataset.endpoint, {
                method: 'POST',
                body: new FormData(invoiceEmailForm),
                headers: {'Accept': 'application/json'},
            });
            const data = await response.json();
            if (data.result?.from) invoiceEmailSender.textContent = `${data.result.fromName} <${data.result.from}>`;
            if (!response.ok || !data.ok) throw new Error(data.message || data.result?.message || 'Mailchimp no aceptó el correo.');
            const status = String(data.result?.status || 'sent');
            invoiceEmailResult.className = `invoice-email-result is-success is-${status}`;
            invoiceEmailResult.textContent = data.result?.message || 'Correo aceptado correctamente.';
            invoiceEmailSend.querySelector('span').textContent = status === 'sent' ? 'Enviado correctamente' : 'Aceptado por Mailchimp';
            invoiceEmailCancel.textContent = 'Cerrar';
            invoiceEmailCancel.disabled = false;
            showToast(invoiceEmailResult.textContent, 'success');
        } catch (error) {
            invoiceEmailResult.className = 'invoice-email-result is-error';
            invoiceEmailResult.textContent = error instanceof Error ? error.message : 'No fue posible confirmar el envío.';
            invoiceEmailSend.disabled = false;
            invoiceEmailSend.querySelector('span').textContent = 'Intentar nuevamente';
            invoiceEmailCancel.disabled = false;
            showToast(invoiceEmailResult.textContent, 'error');
        } finally {
            invoiceEmailSending = false;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && invoiceEmailModal && !invoiceEmailModal.hidden) closeInvoiceEmailModal();
    });

    const complementEmailModal = document.getElementById('complementEmailModal');
    const complementEmailForm = document.getElementById('complementEmailForm');
    const complementEmailRecipient = document.getElementById('complementEmailRecipient');
    const complementEmailComplementId = document.getElementById('complementEmailComplementId');
    const complementEmailFolio = document.getElementById('complementEmailFolio');
    const complementEmailSender = document.getElementById('complementEmailSender');
    const complementEmailResult = document.getElementById('complementEmailResult');
    const complementEmailSend = document.getElementById('complementEmailSend');
    const complementEmailCancel = document.getElementById('complementEmailCancel');
    let complementEmailSending = false;

    const closeComplementEmailModal = () => {
        if (complementEmailSending) return;
        complementEmailModal.classList.remove('is-visible');
        document.body.classList.remove('has-invoice-email-modal');
        window.setTimeout(() => {
            if (!complementEmailModal.classList.contains('is-visible')) complementEmailModal.hidden = true;
        }, 220);
    };

    const openComplementEmailModal = (button) => {
        complementEmailForm.reset();
        complementEmailComplementId.value = button.dataset.complementId || '';
        complementEmailFolio.textContent = button.dataset.complementFolio || `#${button.dataset.complementId || ''}`;
        complementEmailRecipient.value = button.dataset.complementEmail || '';
        complementEmailSender.textContent = button.dataset.emailSender;
        complementEmailResult.hidden = true;
        complementEmailResult.className = 'invoice-email-result';
        complementEmailResult.textContent = '';
        complementEmailSend.disabled = false;
        complementEmailSend.querySelector('span').textContent = 'Enviar complemento';
        complementEmailCancel.disabled = false;
        complementEmailCancel.textContent = 'Cancelar';
        complementEmailSending = false;
        complementEmailModal.hidden = false;
        document.body.classList.add('has-invoice-email-modal');
        window.requestAnimationFrame(() => complementEmailModal.classList.add('is-visible'));
        window.setTimeout(() => complementEmailRecipient.focus(), 80);
    };

    document.querySelectorAll('[data-complement-email-trigger]').forEach((button) => {
        button.addEventListener('click', () => openComplementEmailModal(button));
    });

    complementEmailCancel?.addEventListener('click', closeComplementEmailModal);
    complementEmailModal?.addEventListener('click', (event) => {
        if (event.target === complementEmailModal) closeComplementEmailModal();
    });

    complementEmailForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (complementEmailSending || !complementEmailForm.reportValidity()) return;
        complementEmailSending = true;
        complementEmailSend.disabled = true;
        complementEmailCancel.disabled = true;
        complementEmailSend.querySelector('span').textContent = 'Esperando respuesta…';
        complementEmailResult.hidden = false;
        complementEmailResult.className = 'invoice-email-result is-waiting';
        complementEmailResult.textContent = 'Generando el PDF, adjuntando el XML y esperando la respuesta de Mailchimp Transactional…';
        try {
            const response = await fetch(complementEmailForm.dataset.endpoint, {
                method: 'POST',
                body: new FormData(complementEmailForm),
                headers: {'Accept': 'application/json'},
            });
            const data = await response.json();
            if (data.result?.from) complementEmailSender.textContent = `${data.result.fromName} <${data.result.from}>`;
            if (!response.ok || !data.ok) throw new Error(data.message || data.result?.message || 'Mailchimp no aceptó el correo.');
            const status = String(data.result?.status || 'sent');
            complementEmailResult.className = `invoice-email-result is-success is-${status}`;
            complementEmailResult.textContent = data.result?.message || 'Correo aceptado correctamente.';
            complementEmailSend.querySelector('span').textContent = status === 'sent' ? 'Enviado correctamente' : 'Aceptado por Mailchimp';
            complementEmailCancel.textContent = 'Cerrar';
            complementEmailCancel.disabled = false;
            showToast(complementEmailResult.textContent, 'success');
        } catch (error) {
            complementEmailResult.className = 'invoice-email-result is-error';
            complementEmailResult.textContent = error instanceof Error ? error.message : 'No fue posible confirmar el envío.';
            complementEmailSend.disabled = false;
            complementEmailSend.querySelector('span').textContent = 'Intentar nuevamente';
            complementEmailCancel.disabled = false;
            showToast(complementEmailResult.textContent, 'error');
        } finally {
            complementEmailSending = false;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && complementEmailModal && !complementEmailModal.hidden) closeComplementEmailModal();
    });

    const invoiceCompany = document.getElementById('invoiceCompany');
    const invoiceClient = document.getElementById('invoiceClient');
    const invoiceReceiver = document.getElementById('invoiceReceiver');
    const invoiceReceiverRegime = document.getElementById('invoiceReceiverRegime');
    const invoiceConcept = document.getElementById('invoiceConcept');
    const invoiceLines = document.getElementById('invoiceLines');
    const invoiceForm = document.getElementById('invoiceForm');
    const invoiceEdit = JSON.parse(document.getElementById('invoiceEditData')?.textContent || 'null');
    const saveInvoiceChanges = document.getElementById('saveInvoiceChanges');
    const addInvoiceConcept = document.getElementById('addInvoiceConcept');
    const invoiceConceptModal = document.getElementById('invoiceConceptModal');
    const invoiceConceptClose = document.getElementById('invoiceConceptClose');
    const invoiceConceptCancel = document.getElementById('invoiceConceptCancel');
    const saveInvoiceConcept = document.getElementById('saveInvoiceConcept');
    const invoiceConceptTitle = document.getElementById('invoiceConceptTitle');
    const invoiceConceptDescription = document.getElementById('invoiceConceptDescription');
    const invoiceConceptQuantity = document.getElementById('invoiceConceptQuantity');
    const invoiceConceptPrice = document.getElementById('invoiceConceptPrice');
    const invoiceConceptTax = document.getElementById('invoiceConceptTax');
    const invoiceConceptHint = document.getElementById('invoiceConceptHint');
    const invoiceConceptPreviewTotal = document.getElementById('invoiceConceptPreviewTotal');
    const invoiceRetention = document.getElementById('invoiceRetention');
    const importInvoiceCapture = document.getElementById('importInvoiceCapture');
    const invoiceImportModal = document.getElementById('invoiceImportModal');
    const invoiceImportClose = document.getElementById('invoiceImportClose');
    const invoiceImportCancel = document.getElementById('invoiceImportCancel');
    const invoiceImportHtml = document.getElementById('invoiceImportHtml');
    const invoiceImportStatus = document.getElementById('invoiceImportStatus');
    const processInvoiceImport = document.getElementById('processInvoiceImport');
    const invoiceMoney = new Intl.NumberFormat('es-MX', {style: 'currency', currency: 'MXN'});
    let editingInvoiceLine = null;
    let invoiceConceptPreviousFocus = null;
    let invoiceImportPreviousFocus = null;

    const movementClientOptions = document.getElementById('movementClientOptions');
    if (movementClientOptions) {
        document.querySelectorAll('select[data-client-picker]').forEach((select) => {
            select.appendChild(movementClientOptions.content.cloneNode(true));
            const assignmentRow = select.closest('[data-assignment-row]');
            if (assignmentRow) {
                const syncAssignmentRow = () => {
                    assignmentRow.classList.toggle('is-assignment-selected', select.value !== '');
                };
                select.addEventListener('change', syncAssignmentRow);
                syncAssignmentRow();
            }
        });
    }

    const visibleMovementSearch = document.querySelector('[data-visible-movement-search]');
    const visibleMovementInput = visibleMovementSearch?.querySelector('[data-visible-movement-input]');
    const visibleMovementStatus = visibleMovementSearch?.querySelector('[data-visible-movement-status]');
    const visibleMovementBody = document.querySelector('[data-visible-movement-body]');
    if (visibleMovementSearch && visibleMovementInput && visibleMovementBody) {
        const localOnly = visibleMovementSearch.hasAttribute('data-local-movement-search');
        const supportsQuotedClientSearch = visibleMovementInput.hasAttribute('data-client-quoted-search');
        const visibleMovementRows = Array.from(visibleMovementBody.querySelectorAll('[data-visible-search-row]'));
        const visibleMovementEmpty = visibleMovementBody.querySelector('[data-visible-search-empty]');
        const discardTimers = new Map();
        const normalizeVisibleSearch = (value) => String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLocaleLowerCase('es-MX')
            .replace(/\s+/g, ' ')
            .trim();
        visibleMovementRows.forEach((row) => {
            row.dataset.normalizedVisibleSearch = normalizeVisibleSearch(row.dataset.visibleSearchText);
            if (supportsQuotedClientSearch) {
                row.dataset.normalizedVisibleClient = normalizeVisibleSearch(row.dataset.visibleClientName);
            }
        });

        const showVisibleMovementRow = (row) => {
            window.clearTimeout(discardTimers.get(row));
            discardTimers.delete(row);
            row.classList.remove('is-visible-search-discarded');
            row.removeAttribute('aria-hidden');
            if (row.hidden) {
                row.hidden = false;
                row.classList.add('is-visible-search-restored');
                window.requestAnimationFrame(() => row.classList.remove('is-visible-search-restored'));
            }
        };
        const discardVisibleMovementRow = (row) => {
            window.clearTimeout(discardTimers.get(row));
            if (row.hidden) return;
            row.classList.add('is-visible-search-discarded');
            row.setAttribute('aria-hidden', 'true');
            const timer = window.setTimeout(() => {
                row.hidden = true;
                row.classList.remove('is-visible-search-discarded');
                discardTimers.delete(row);
            }, 170);
            discardTimers.set(row, timer);
        };
        const filterVisibleMovements = () => {
            const query = normalizeVisibleSearch(visibleMovementInput.value);
            const clientQuery = supportsQuotedClientSearch ? (/^"([^"]+)"$/.exec(query)?.[1].trim() ?? '') : '';
            const terms = query.split(' ').filter(Boolean);
            let matches = 0;
            visibleMovementRows.forEach((row) => {
                const searchable = row.dataset.normalizedVisibleSearch || '';
                const matchesRow = clientQuery
                    ? row.dataset.normalizedVisibleClient.includes(clientQuery)
                    : terms.length === 0 || terms.every((term) => searchable.includes(term));
                if (matchesRow) {
                    matches += 1;
                    showVisibleMovementRow(row);
                } else {
                    discardVisibleMovementRow(row);
                }
            });
            if (visibleMovementEmpty) visibleMovementEmpty.hidden = matches !== 0;
            if (visibleMovementStatus) {
                visibleMovementStatus.textContent = localOnly
                    ? (query
                        ? `${matches} de ${visibleMovementRows.length} movimientos pendientes coinciden.`
                        : `${visibleMovementRows.length} movimientos pendientes. Escribe para filtrar.`)
                    : query
                    ? `${matches} de ${visibleMovementRows.length} registros visibles coinciden. Presiona Enter para buscar en todo el historial.`
                    : `${visibleMovementRows.length} registros visibles. Escribe para filtrar esta página; presiona Enter para buscar en todo el historial.`;
            }
        };
        visibleMovementInput.addEventListener('input', filterVisibleMovements);
        visibleMovementInput.addEventListener('search', filterVisibleMovements);
        visibleMovementSearch.addEventListener('submit', (event) => {
            if (event.submitter?.name === 'export') return;
            if (localOnly) {
                event.preventDefault();
                filterVisibleMovements();
                return;
            }
            if (visibleMovementStatus) visibleMovementStatus.textContent = 'Buscando en todo el historial…';
            visibleMovementSearch.classList.add('is-searching-history');
        });
        if (localOnly && visibleMovementInput.value) filterVisibleMovements();
    }

    document.querySelectorAll('[data-company-filter]').forEach((filter) => {
        const form = filter.closest('form');
        const checkboxes = Array.from(filter.querySelectorAll('[data-company-filter-checkbox]'));
        const options = Array.from(filter.querySelectorAll('[data-company-filter-option]'));
        const count = filter.querySelector('[data-company-filter-count]');
        const live = filter.querySelector('[data-company-filter-live]');
        const search = filter.querySelector('[data-company-filter-search]');
        const empty = filter.querySelector('[data-company-filter-empty]');
        const normalize = (value) => String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLocaleLowerCase('es-MX')
            .trim();
        const updateCount = () => {
            const selected = checkboxes.filter((checkbox) => checkbox.checked).length;
            count.textContent = selected === checkboxes.length ? 'Todas' : `${selected} de ${checkboxes.length}`;
            live.textContent = `${selected} empresa${selected === 1 ? '' : 's'} seleccionada${selected === 1 ? '' : 's'}`;
        };
        const setAll = (checked) => {
            checkboxes.forEach((checkbox) => { checkbox.checked = checked; });
            updateCount();
        };
        filter.querySelector('[data-company-filter-all]')?.addEventListener('click', () => setAll(true));
        filter.querySelector('[data-company-filter-none]')?.addEventListener('click', () => setAll(false));
        checkboxes.forEach((checkbox) => checkbox.addEventListener('change', updateCount));
        search?.addEventListener('input', () => {
            const query = normalize(search.value);
            let visible = 0;
            options.forEach((option) => {
                const matches = query === '' || normalize(option.textContent).includes(query);
                option.hidden = !matches;
                if (matches) visible++;
            });
            if (empty) empty.hidden = visible !== 0;
        });
        search?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') event.preventDefault();
        });
        form?.addEventListener('submit', () => {
            form.querySelectorAll('[data-generated-company-exclusion]').forEach((input) => input.remove());
            checkboxes.filter((checkbox) => !checkbox.checked).forEach((checkbox) => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'company_exclude[]';
                hidden.value = checkbox.value;
                hidden.dataset.generatedCompanyExclusion = 'true';
                form.appendChild(hidden);
            });
        });
        filter.addEventListener('toggle', () => {
            if (filter.open) window.requestAnimationFrame(() => search?.focus());
        });
        document.addEventListener('pointerdown', (event) => {
            if (filter.open && !filter.contains(event.target)) filter.open = false;
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && filter.open) {
                filter.open = false;
                filter.querySelector('summary')?.focus();
            }
        });
        updateCount();
    });

    const fiscalRegimeNames = {
        '601': 'General de Ley Personas Morales',
        '603': 'Personas Morales con Fines no Lucrativos',
        '605': 'Sueldos y Salarios e Ingresos Asimilados a Salarios',
        '606': 'Arrendamiento',
        '607': 'Régimen de Enajenación o Adquisición de Bienes',
        '608': 'Demás ingresos',
        '609': 'Consolidación',
        '610': 'Residentes en el Extranjero sin Establecimiento Permanente en México',
        '611': 'Ingresos por Dividendos (socios y accionistas)',
        '612': 'Personas Físicas con Actividades Empresariales y Profesionales',
        '614': 'Ingresos por intereses',
        '615': 'Régimen de los ingresos por obtención de premios',
        '616': 'Sin obligaciones fiscales',
        '620': 'Sociedades Cooperativas de Producción que optan por diferir sus ingresos',
        '621': 'Incorporación Fiscal',
        '622': 'Actividades Agrícolas, Ganaderas, Silvícolas y Pesqueras',
        '623': 'Opcional para Grupos de Sociedades',
        '624': 'Coordinados',
        '625': 'Régimen de las Actividades Empresariales con ingresos a través de Plataformas Tecnológicas',
        '626': 'Régimen Simplificado de Confianza',
        '628': 'Hidrocarburos',
        '629': 'De los Regímenes Fiscales Preferentes y de las Empresas Multinacionales',
        '630': 'Enajenación de acciones en bolsa de valores',
    };

    const updateInvoiceReceiverRegime = () => {
        if (!invoiceReceiverRegime) return;
        const option = invoiceReceiver?.options[invoiceReceiver.selectedIndex];
        const regime = String(option?.dataset.regime || '').trim();
        invoiceReceiverRegime.value = regime
            ? `${regime} · ${fiscalRegimeNames[regime] || 'Régimen fiscal registrado'}`
            : (option?.value ? 'Sin régimen fiscal registrado' : 'Selecciona una clave corta');
    };

    const recalculateInvoice = () => {
        if (!invoiceLines) return;
        if (invoiceEdit) {
            const count = invoiceLines.querySelectorAll('tr[data-invoice-line]').length;
            invoiceForm.elements.line_count.value = String(count);
            saveInvoiceChanges.disabled = !count || !invoiceReceiver.value || !!invoiceLines.querySelector('[data-missing-concept]');
        }
        let subtotal = 0;
        let taxTotal = 0;
        let retainedTax = 0;
        const retainsVat = invoiceRetention?.value === 'Si';
        invoiceLines.querySelectorAll('tr[data-invoice-line]').forEach((row) => {
            const quantity = Number(row.querySelector('[name="quantity[]"]').value) || 0;
            const grossUnit = Number(row.querySelector('[name="unit_price[]"]').value) || 0;
            const taxRate = Number(row.querySelector('[name="tax_rate[]"]').value) || 0;
            const gross = Math.round(quantity * grossUnit * 100) / 100;
            const net = Math.round((taxRate > 0 ? gross / (1 + taxRate / 100) : gross) * 100) / 100;
            subtotal += net;
            taxTotal += gross - net;
            if (retainsVat && taxRate > 0) retainedTax += Math.round(net * 0.04 * 1000000) / 1000000;
            row.querySelector('[data-line-total]').textContent = invoiceMoney.format(gross);
        });
        retainedTax = Math.round(retainedTax * 100) / 100;
        document.getElementById('invoiceSubtotal').textContent = invoiceMoney.format(subtotal);
        document.getElementById('invoiceTax').textContent = invoiceMoney.format(taxTotal);
        document.getElementById('invoiceRetainedTax').textContent = invoiceMoney.format(retainedTax ? -retainedTax : 0);
        document.getElementById('invoiceTotal').textContent = invoiceMoney.format(subtotal + taxTotal - retainedTax);
    };

    const loadInvoiceCatalog = async (type, id, select) => {
        const isComplementReceiver = type === 'receivers' && select?.id === 'complementReceiver';
        select.disabled = true;
        if (type === 'concepts') {
            if (addInvoiceConcept) addInvoiceConcept.disabled = true;
            if (importInvoiceCapture) importInvoiceCapture.disabled = true;
        }
        select.innerHTML = '<option value="">Cargando…</option>';
        if (type === 'receivers') updateInvoiceReceiverRegime();
        if (!id) {
            select.innerHTML = `<option value="">Selecciona primero ${type === 'receivers' ? 'un cliente' : 'una empresa'}…</option>`;
            if (type === 'receivers') updateInvoiceReceiverRegime();
            return;
        }
        try {
            const parameter = type === 'receivers' ? 'client' : 'company';
            const moduleQuery = isComplementReceiver ? 'complement=create' : 'invoice=create';
            const companyQuery = isComplementReceiver
                ? `&company_id=${encodeURIComponent(document.getElementById('complementCompany')?.value || '')}`
                : '';
            const response = await fetch(`?${moduleQuery}&data=${type}&${parameter}=${encodeURIComponent(id)}${companyQuery}`, {headers: {'Accept': 'application/json'}});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error('No fue posible cargar el catálogo.');
            select.innerHTML = '<option value="">Seleccionar…</option>';
            let liveReceiverGroup = null;
            let unavailableReceiverGroup = null;
            if (isComplementReceiver) {
                liveReceiverGroup = document.createElement('optgroup');
                liveReceiverGroup.label = 'Con documentos vivos para el RFC';
                unavailableReceiverGroup = document.createElement('optgroup');
                unavailableReceiverGroup.label = 'Sin documentos vivos para el RFC';
                unavailableReceiverGroup.disabled = true;
            }
            result.data.forEach((item) => {
                const option = document.createElement('option');
                option.value = item.id;
                if (type === 'receivers') {
                    const hasLiveDocuments = Number(item.documentos_vivos) > 0;
                    option.textContent = `${item.rfc} · ${item.razon_social} · ${item.clave_corta}${isComplementReceiver ? (hasLiveDocuments ? ` · ${Number(item.documentos_vivos)} documento(s) del RFC` : ' · Sin documentos para este RFC') : ''}`;
                    option.dataset.regime = item.regimen_fiscal || '';
                    if (isComplementReceiver) {
                        option.disabled = !hasLiveDocuments;
                        option.dataset.documentsLive = String(Math.max(0, Number(item.documentos_vivos) || 0));
                        (hasLiveDocuments ? liveReceiverGroup : unavailableReceiverGroup).appendChild(option);
                        return;
                    }
                } else {
                    option.textContent = `${item.clave_sat} · ${item.concepto}`;
                    option.dataset.description = item.concepto;
                    option.dataset.code = item.clave_sat;
                    option.dataset.unit = item.clave_unidad_medida;
                    option.dataset.tax = item.impuesto;
                    option.dataset.applies = item.aplica_iva;
                }
                select.appendChild(option);
            });
            if (isComplementReceiver) {
                if (liveReceiverGroup.children.length > 0) select.appendChild(liveReceiverGroup);
                if (unavailableReceiverGroup.children.length > 0) select.appendChild(unavailableReceiverGroup);
            }
            select.disabled = result.data.length === 0;
            if (type === 'concepts') {
                if (addInvoiceConcept) addInvoiceConcept.disabled = result.data.length === 0;
                if (importInvoiceCapture) importInvoiceCapture.disabled = result.data.length === 0;
            }
            if (result.data.length === 0) select.options[0].textContent = 'No hay opciones disponibles';
            if (type === 'receivers') updateInvoiceReceiverRegime();
        } catch (error) {
            select.innerHTML = '<option value="">Error al cargar</option>';
            if (type === 'concepts') {
                if (addInvoiceConcept) addInvoiceConcept.disabled = true;
                if (importInvoiceCapture) importInvoiceCapture.disabled = true;
            }
            if (type === 'receivers') updateInvoiceReceiverRegime();
            showToast(error instanceof Error ? error.message : 'No fue posible cargar el catálogo.', 'error');
        }
    };

    invoiceClient?.addEventListener('change', () => {
        updateInvoiceReceiverRegime();
        loadInvoiceCatalog('receivers', invoiceClient.value, invoiceReceiver);
        if (invoiceEdit) recalculateInvoice();
    });
    invoiceReceiver?.addEventListener('change', updateInvoiceReceiverRegime);
    if (invoiceEdit) invoiceReceiver.addEventListener('change', recalculateInvoice);
    let selectedInvoiceCompany = invoiceCompany?.value;
    invoiceCompany?.addEventListener('change', () => {
        if (invoiceEdit && invoiceLines.querySelector('[data-invoice-line]')
            && !window.confirm('Cambiar la empresa emisora quitará las partidas actuales. ¿Continuar?')) {
            invoiceCompany.value = selectedInvoiceCompany;
            return;
        }
        selectedInvoiceCompany = invoiceCompany.value;
        if (invoiceConceptModal && !invoiceConceptModal.hidden) closeInvoiceConceptModal();
        if (invoiceImportModal && !invoiceImportModal.hidden) closeInvoiceImportModal();
        loadInvoiceCatalog('concepts', invoiceCompany.value, invoiceConcept);
        invoiceLines.querySelectorAll('tr[data-invoice-line]').forEach((row) => row.remove());
        if (!invoiceLines.querySelector('.invoice-empty')) {
            const empty = document.createElement('tr');
            empty.className = 'invoice-empty';
            empty.innerHTML = '<td colspan="6" class="empty">Agrega al menos un concepto.</td>';
            invoiceLines.appendChild(empty);
        }
        recalculateInvoice();
    });

    const syncQuantityStep = (input) => {
        const decimals = Number(input.dataset.quantityDecimals);
        const quantity = input.valueAsNumber || 0;
        // Las flechas usan min como base del paso. Así se conserva la fracción escrita.
        const fraction = Number((quantity % 1).toFixed(decimals));
        input.min = fraction > 0 ? String(fraction) : '1';
        input.setCustomValidity(
            quantity !== Number(quantity.toFixed(decimals)) ? `Usa hasta ${decimals} decimales en la cantidad.` : ''
        );
    };

    document.addEventListener('input', ({target}) => {
        if (target instanceof HTMLInputElement && target.hasAttribute('data-quantity-decimals')) {
            syncQuantityStep(target);
        }
    });

    const setInvoiceConceptQuantity = (value) => {
        invoiceConceptQuantity.value = value;
        syncQuantityStep(invoiceConceptQuantity);
    };

    const updateInvoiceConceptPreview = () => {
        if (!invoiceConceptPreviewTotal) return;
        const quantity = Number(invoiceConceptQuantity?.value) || 0;
        const total = Number(invoiceConceptPrice?.value) || 0;
        invoiceConceptPreviewTotal.textContent = invoiceMoney.format(quantity > 0 ? total / quantity : 0);
    };

    const defaultInvoiceConceptTotal = () => invoiceLines?.querySelector('tr[data-invoice-line]')
        ? '0' : invoiceForm?.dataset.reconciliationAmount || '0';

    const configureInvoiceConcept = (useDefaults = true) => {
        const option = invoiceConcept?.options[invoiceConcept.selectedIndex];
        if (!option?.value) {
            if (useDefaults && invoiceConceptDescription) invoiceConceptDescription.value = '';
            if (invoiceConceptHint) invoiceConceptHint.textContent = 'Selecciona un concepto para capturar la cantidad y el total con IVA.';
            updateInvoiceConceptPreview();
            return;
        }
        if (invoiceConceptQuantity) {
            invoiceConceptQuantity.removeAttribute('max');
            if (useDefaults) setInvoiceConceptQuantity('1');
        }
        if (invoiceConceptPrice) {
            invoiceConceptPrice.min = '0';
            invoiceConceptPrice.removeAttribute('max');
            if (useDefaults) invoiceConceptPrice.value = defaultInvoiceConceptTotal();
        }
        if (useDefaults && invoiceConceptDescription) invoiceConceptDescription.value = option.dataset.description || '';
        if (invoiceConceptTax) {
            const appliesTax = String(option.dataset.applies).toLowerCase() !== 'no';
            invoiceConceptTax.disabled = !appliesTax;
            if (!appliesTax) invoiceConceptTax.value = '0';
            else if (useDefaults) invoiceConceptTax.value = option.dataset.tax || '16';
        }
        if (invoiceConceptHint) invoiceConceptHint.textContent = 'Cantidad y total libres; el precio unitario se calcula automáticamente sin mínimos ni máximos del catálogo.';
        updateInvoiceConceptPreview();
    };

    function closeInvoiceConceptModal() {
        if (!invoiceConceptModal || invoiceConceptModal.hidden) return;
        invoiceConceptModal.classList.remove('is-visible');
        invoiceConceptModal.hidden = true;
        editingInvoiceLine = null;
        if (invoiceConceptPreviousFocus && document.contains(invoiceConceptPreviousFocus)) invoiceConceptPreviousFocus.focus();
    }

    const openInvoiceConceptModal = (row = null) => {
        if (!invoiceConceptModal || !invoiceConcept || invoiceConcept.disabled) {
            showToast('Selecciona una empresa con conceptos disponibles.', 'error');
            return;
        }
        editingInvoiceLine = row;
        invoiceConceptPreviousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : addInvoiceConcept;
        if (row) {
            invoiceConcept.value = row.querySelector('[name="concept_id[]"]')?.value || '';
            configureInvoiceConcept(false);
            invoiceConceptDescription.value = row.querySelector('[name="description[]"]')?.value || '';
            setInvoiceConceptQuantity(row.querySelector('[name="quantity[]"]')?.value || '1');
            const storedQuantity = Number(invoiceConceptQuantity.value) || 0;
            const storedUnitPrice = Number(row.querySelector('[name="unit_price[]"]')?.value) || 0;
            invoiceConceptPrice.value = String(Math.round(storedQuantity * storedUnitPrice * 100) / 100);
            invoiceConceptTax.value = row.querySelector('[name="tax_rate[]"]')?.value || '16';
            invoiceConceptTitle.textContent = 'Editar concepto';
            saveInvoiceConcept.textContent = 'Guardar cambios';
        } else {
            invoiceConcept.value = '';
            configureInvoiceConcept(true);
            setInvoiceConceptQuantity('1');
            invoiceConceptPrice.value = defaultInvoiceConceptTotal();
            invoiceConceptTax.value = '16';
            invoiceConceptTitle.textContent = 'Agregar concepto';
            saveInvoiceConcept.textContent = 'Agregar al resumen';
        }
        invoiceConcept.dispatchEvent(new Event('select:sync'));
        invoiceConceptTax.dispatchEvent(new Event('select:sync'));
        updateInvoiceConceptPreview();
        invoiceConceptModal.hidden = false;
        window.requestAnimationFrame(() => {
            invoiceConceptModal.classList.add('is-visible');
            (invoiceConcept.closest('.search-select')?.querySelector('button') || invoiceConcept).focus();
        });
    };

    const hiddenInvoiceInput = (name, value) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        return input;
    };

    const renderInvoiceLine = (row, option, values) => {
        row.replaceChildren();
        delete row.dataset.missingConcept;
        row.dataset.invoiceLine = 'true';
        const conceptCell = document.createElement('td');
        const conceptName = document.createElement('strong');
        conceptName.className = 'invoice-line-title';
        conceptName.textContent = `${option.dataset.code} · ${option.dataset.unit}`;
        const descriptionText = document.createElement('span');
        descriptionText.className = 'invoice-line-description';
        descriptionText.textContent = values.description;
        conceptCell.append(
            hiddenInvoiceInput('concept_id[]', option.value),
            hiddenInvoiceInput('description[]', values.description),
            conceptName,
            descriptionText
        );

        const quantityCell = document.createElement('td');
        quantityCell.append(hiddenInvoiceInput('quantity[]', values.quantity), document.createTextNode(values.quantity));
        const priceCell = document.createElement('td');
        priceCell.append(hiddenInvoiceInput('unit_price[]', values.price), document.createTextNode(invoiceMoney.format(Number(values.price))));
        const taxCell = document.createElement('td');
        taxCell.append(hiddenInvoiceInput('tax_rate[]', values.tax), document.createTextNode(`${values.tax}%`));
        const totalCell = document.createElement('td');
        const total = document.createElement('strong');
        total.dataset.lineTotal = 'true';
        totalCell.appendChild(total);

        const actionCell = document.createElement('td');
        actionCell.className = 'invoice-line-actions';
        const edit = document.createElement('button');
        edit.type = 'button';
        edit.className = 'button compact';
        edit.textContent = 'Editar';
        edit.addEventListener('click', () => openInvoiceConceptModal(row));
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'button danger compact invoice-remove-line';
        remove.textContent = 'Quitar';
        remove.addEventListener('click', () => {
            row.remove();
            if (!invoiceLines.querySelector('tr[data-invoice-line]')) {
                invoiceLines.innerHTML = '<tr class="invoice-empty"><td colspan="6" class="empty">Agrega al menos un concepto.</td></tr>';
            }
            recalculateInvoice();
        });
        actionCell.append(edit, remove);
        row.append(conceptCell, quantityCell, priceCell, taxCell, totalCell, actionCell);
        for (const [index, label] of ['Cantidad', 'P/U con IVA', 'IVA', 'Total'].entries()) {
            row.cells[index + 1].dataset.label = label;
        }
    };

    if (invoiceForm && (invoiceClient?.value || invoiceEdit)) {
        if (invoiceEdit) {
            for (const name of ['method_id', 'form_id', 'use_id', 'currency_id', 'voucher_type', 'status_payment', 'retention']) {
                const value = invoiceEdit[name];
                if (value != null && value !== '') invoiceForm.elements[name].value = String(value);
            }
            invoiceClient.disabled = invoiceCompany.disabled = true;
            invoiceLines.querySelector('.empty').textContent = 'Cargando partidas…';
        }
        Promise.all([
            loadInvoiceCatalog('receivers', invoiceClient.value, invoiceReceiver),
            loadInvoiceCatalog('concepts', invoiceCompany.value, invoiceConcept),
        ]).then(() => {
            const receiverId = invoiceForm.dataset.prefillReceiver || '';
            if (receiverId && Array.from(invoiceReceiver.options).some((option) => option.value === receiverId)) {
                invoiceReceiver.value = receiverId;
                invoiceReceiver.dispatchEvent(new Event('change', {bubbles: true}));
            }
            if (!invoiceEdit) return;
            invoiceClient.disabled = invoiceCompany.disabled = false;
            const options = new Map(Array.from(invoiceConcept.options, (option) => [option.value, option]));
            if (invoiceEdit.lines.length) invoiceLines.replaceChildren();
            else invoiceLines.querySelector('.empty').textContent = 'Agrega al menos un concepto.';
            for (const line of invoiceEdit.lines) {
                const option = options.get(String(line.concept_id));
                const row = document.createElement('tr');
                const quantity = Number(line.quantity);
                const price = line.gross != null && quantity > 0 ? Number(line.gross) / quantity : Number(line.price);
                renderInvoiceLine(row, option || {value: '', dataset: {code: 'Fuera de catálogo', unit: 'Elige otro concepto'}}, {
                    description: line.description ?? option?.dataset.description ?? '',
                    quantity: String(quantity), price: String(price), tax: String(line.tax ?? 16),
                });
                if (!option) row.dataset.missingConcept = 'true';
                invoiceLines.appendChild(row);
            }
            recalculateInvoice();
        });
    }

    const setInvoiceImportStatus = (message = '', type = '') => {
        if (!invoiceImportStatus) return;
        invoiceImportStatus.textContent = message;
        invoiceImportStatus.dataset.type = type;
        invoiceImportStatus.hidden = message === '';
    };

    const normalizeInvoiceImportCode = (value) => String(value || '').replace(/\s+/g, '').toUpperCase();

    const parseInvoiceImportNumber = (value) => {
        let normalized = String(value || '')
            .replace(/\u00a0/g, '')
            .replace(/\s+/g, '')
            .replace(/[^0-9,.-]/g, '');
        if (!normalized) return Number.NaN;
        const comma = normalized.lastIndexOf(',');
        const dot = normalized.lastIndexOf('.');
        if (comma >= 0 && dot >= 0) {
            const decimal = comma > dot ? ',' : '.';
            const thousands = decimal === ',' ? /\./g : /,/g;
            normalized = normalized.replace(thousands, '');
            if (decimal === ',') normalized = normalized.replace(',', '.');
        } else {
            const separator = comma >= 0 ? ',' : (dot >= 0 ? '.' : '');
            if (separator) {
                const parts = normalized.split(separator);
                const last = parts.pop() || '';
                const groupedThousands = separator === ',' && parts.length >= 1 && last.length === 3
                    && parts.every((part, index) => index === 0 ? /^-?\d{1,3}$/.test(part) : /^\d{3}$/.test(part));
                normalized = groupedThousands ? `${parts.join('')}${last}` : `${parts.join('')}.${last}`;
            }
        }
        return Number(normalized);
    };

    function closeInvoiceImportModal() {
        if (!invoiceImportModal || invoiceImportModal.hidden) return;
        invoiceImportModal.classList.remove('is-visible');
        invoiceImportModal.hidden = true;
        if (invoiceImportPreviousFocus && document.contains(invoiceImportPreviousFocus)) invoiceImportPreviousFocus.focus();
    }

    const openInvoiceImportModal = () => {
        if (!invoiceImportModal || !invoiceConcept || invoiceConcept.disabled) {
            showToast('Selecciona una empresa con conceptos disponibles.', 'error');
            return;
        }
        invoiceImportPreviousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : importInvoiceCapture;
        setInvoiceImportStatus();
        invoiceImportModal.hidden = false;
        window.requestAnimationFrame(() => {
            invoiceImportModal.classList.add('is-visible');
            invoiceImportHtml?.focus();
        });
    };

    const invoiceImportRows = (html) => {
        const documentCopy = new DOMParser().parseFromString(html, 'text/html');
        const candidates = Array.from(documentCopy.querySelectorAll('table')).map((table) => ({
            table,
            rows: Array.from(table.rows).filter((row) => row.cells.length >= 9),
        })).map((candidate) => ({
            ...candidate,
            score: candidate.rows.filter((row) => {
                const cells = Array.from(row.cells);
                return /\d{8}/.test(cells[1]?.textContent || '')
                    && Number.isFinite(parseInvoiceImportNumber(cells[2]?.textContent || ''))
                    && Number.isFinite(parseInvoiceImportNumber(cells[8]?.textContent || ''));
            }).length,
        })).filter((candidate) => candidate.rows.length > 0 && candidate.score > 0);
        if (!candidates.length) throw new Error('No se encontró una tabla de conceptos con el formato esperado.');
        candidates.sort((left, right) => right.score - left.score || right.rows.length - left.rows.length);
        return candidates[0].rows;
    };

    const invoiceImportOption = (rawCode) => {
        const normalized = normalizeInvoiceImportCode(rawCode);
        const numericCode = String(rawCode || '').match(/\b\d{8}\b/)?.[0] || '';
        return Array.from(invoiceConcept?.options || []).find((option) => {
            if (!option.value) return false;
            const catalogCode = normalizeInvoiceImportCode(option.dataset.code);
            return catalogCode !== '' && (catalogCode === normalized || catalogCode === numericCode);
        }) || null;
    };

    const importInvoiceConcepts = () => {
        const html = invoiceImportHtml?.value.trim() || '';
        if (!html) {
            setInvoiceImportStatus('Pega primero el HTML de la factura.', 'error');
            invoiceImportHtml?.focus();
            return;
        }
        if (html.length > 500000) {
            setInvoiceImportStatus('El contenido supera el límite permitido de 500 KB.', 'error');
            return;
        }

        let rows;
        try {
            rows = invoiceImportRows(html);
        } catch (error) {
            setInvoiceImportStatus(error instanceof Error ? error.message : 'No fue posible leer la plantilla.', 'error');
            return;
        }

        const imported = [];
        const omitted = [];
        rows.forEach((sourceRow) => {
            const cells = Array.from(sourceRow.cells).map((cell) => cell.textContent?.trim() || '');
            const description = cells[0];
            const rawCode = cells[1];
            const quantity = parseInvoiceImportNumber(cells[2]);
            const total = parseInvoiceImportNumber(cells[8]);
            if (!description || !rawCode || !Number.isFinite(quantity) || quantity <= 0 || !Number.isFinite(total) || total < 0) return;
            const option = invoiceImportOption(rawCode);
            if (!option) {
                omitted.push(rawCode);
                return;
            }
            const appliesTax = String(option.dataset.applies || '').toLowerCase() !== 'no';
            const tax = appliesTax && Number(option.dataset.tax || 16) > 0 ? '16' : '0';
            imported.push({
                option,
                values: {
                    description: description.slice(0, 1000),
                    quantity: String(quantity),
                    price: String(Math.round((total / quantity) * 1000000) / 1000000),
                    tax,
                },
            });
        });

        if (!imported.length) {
            const detail = omitted.length ? ` No se encontraron en el catálogo: ${Array.from(new Set(omitted)).slice(0, 5).join(', ')}.` : '';
            setInvoiceImportStatus(`La plantilla no contiene conceptos válidos para la empresa seleccionada.${detail}`, 'error');
            return;
        }

        invoiceLines.querySelector('.invoice-empty')?.remove();
        imported.forEach(({option, values}) => {
            const row = document.createElement('tr');
            renderInvoiceLine(row, option, values);
            invoiceLines.appendChild(row);
        });
        recalculateInvoice();
        invoiceImportHtml.value = '';
        closeInvoiceImportModal();
        const uniqueOmitted = Array.from(new Set(omitted));
        showToast(uniqueOmitted.length
            ? `${imported.length} concepto(s) importados. ${uniqueOmitted.length} clave(s) no se agregaron porque no existen en el catálogo: ${uniqueOmitted.slice(0, 4).join(', ')}.`
            : `${imported.length} concepto(s) importados correctamente.`, 'success');
    };

    addInvoiceConcept?.addEventListener('click', () => openInvoiceConceptModal());
    invoiceRetention?.addEventListener('change', recalculateInvoice);
    importInvoiceCapture?.addEventListener('click', openInvoiceImportModal);
    processInvoiceImport?.addEventListener('click', importInvoiceConcepts);
    invoiceImportClose?.addEventListener('click', closeInvoiceImportModal);
    invoiceImportCancel?.addEventListener('click', closeInvoiceImportModal);
    invoiceImportHtml?.addEventListener('paste', (event) => {
        const clipboardHtml = event.clipboardData?.getData('text/html') || '';
        if (!clipboardHtml) return;
        event.preventDefault();
        invoiceImportHtml.setRangeText(clipboardHtml, invoiceImportHtml.selectionStart, invoiceImportHtml.selectionEnd, 'end');
    });
    invoiceImportModal?.addEventListener('click', (event) => {
        if (event.target === invoiceImportModal) closeInvoiceImportModal();
    });
    invoiceImportModal?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeInvoiceImportModal();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(invoiceImportModal.querySelectorAll('button:not([disabled]), textarea:not([disabled])'));
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
    invoiceConcept?.addEventListener('change', () => configureInvoiceConcept(true));
    [invoiceConceptQuantity, invoiceConceptPrice].forEach((control) => control?.addEventListener('input', updateInvoiceConceptPreview));
    invoiceConceptClose?.addEventListener('click', closeInvoiceConceptModal);
    invoiceConceptCancel?.addEventListener('click', closeInvoiceConceptModal);
    invoiceConceptModal?.addEventListener('click', (event) => {
        if (event.target === invoiceConceptModal) closeInvoiceConceptModal();
    });
    invoiceConceptModal?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeInvoiceConceptModal();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(invoiceConceptModal.querySelectorAll('button:not([disabled]), select:not([disabled]), textarea:not([disabled]), input:not([disabled])'));
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
    saveInvoiceConcept?.addEventListener('click', () => {
        const option = invoiceConcept?.options[invoiceConcept.selectedIndex];
        if (!option?.value) {
            invoiceConcept?.focus();
            showToast('Selecciona un concepto.', 'error');
            return;
        }
        const controls = [invoiceConceptDescription, invoiceConceptQuantity, invoiceConceptPrice];
        const invalid = controls.find((control) => !control?.checkValidity());
        if (invalid) {
            invalid.reportValidity();
            invalid.focus();
            return;
        }
        const description = invoiceConceptDescription.value.trim();
        if (!description) {
            invoiceConceptDescription.setCustomValidity('Captura la descripción del concepto.');
            invoiceConceptDescription.reportValidity();
            invoiceConceptDescription.setCustomValidity('');
            return;
        }
        invoiceLines.querySelector('.invoice-empty')?.remove();
        const row = editingInvoiceLine || document.createElement('tr');
        const quantity = Number(invoiceConceptQuantity.value);
        const totalWithTax = Number(invoiceConceptPrice.value);
        const unitPrice = totalWithTax / quantity;
        renderInvoiceLine(row, option, {
            description,
            quantity: invoiceConceptQuantity.value,
            price: invoiceEdit ? String(unitPrice) : unitPrice.toFixed(6),
            tax: invoiceConceptTax.value,
        });
        if (!editingInvoiceLine) invoiceLines.appendChild(row);
        closeInvoiceConceptModal();
        recalculateInvoice();
    });

    const complementClient = document.getElementById('complementClient');
    const complementCompany = document.getElementById('complementCompany');
    const complementReceiver = document.getElementById('complementReceiver');
    const complementLines = document.getElementById('complementLines');
    const complementForm = document.getElementById('complementForm');
    const pendingInvoicesPanel = document.getElementById('pendingInvoicesPanel');
    const pendingInvoicesBody = document.getElementById('pendingInvoicesBody');
    const pendingInvoicesStatus = document.getElementById('pendingInvoicesStatus');
    const pendingInvoicesSummary = document.getElementById('pendingInvoicesSummary');
    const complementFromPayment = complementForm?.hasAttribute('data-prefill-payment-maximum') ?? false;
    let complementPaymentMaximum = Number(complementForm?.dataset.prefillPaymentMaximum || 0);
    const complementPaymentRemaining = document.querySelector('[data-complement-payment-remaining]');
    const complementPaymentMaximumValue = document.querySelector('[data-complement-payment-maximum-value]');
    const complementTreatmentLabels = {
        T: 'Típico · IVA 16%',
        T0: 'Tasa 0%',
        SV: 'Sin IVA',
        4: 'Retención 4%',
    };

    const complementAmountFormat = new Intl.NumberFormat('es-MX', {
        minimumFractionDigits: 2, maximumFractionDigits: 2,
    });

    const readComplementAmount = (value) => {
        const decimal = value.trim().replaceAll(',', '');
        return /^-?(?:\d+(?:\.\d{0,2})?|\.\d{1,2})$/.test(decimal) ? Number(decimal) : NaN;
    };

    const formatComplementAmountInput = (event) => {
        const input = event.currentTarget;
        const {value, selectionStart} = input;
        const decimal = value.replaceAll(',', '');
        if (event.isComposing || !/^-?\d*(?:\.\d*)?$/.test(decimal)) return;

        const [integer, fraction] = decimal.split('.');
        const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        const formatted = fraction === undefined ? grouped : `${grouped}.${fraction.slice(0, 2)}`;
        if (formatted === value) return;

        const beforeCaret = value.slice(0, selectionStart);
        let remaining = beforeCaret.replaceAll(',', '').length;
        let caret = 0;
        while (remaining > 0 && caret < formatted.length) {
            if (formatted[caret++] !== ',') remaining--;
        }
        if (formatted[caret] === ',' && (beforeCaret.endsWith(',') || event.inputType === 'deleteContentForward')) {
            caret++;
        }
        input.value = formatted;
        input.setSelectionRange(caret, caret);
    };

    const complementAmountCents = (input) => {
        const amount = readComplementAmount(input.value);
        return Number.isNaN(amount) ? 0 : Math.round(amount * 100);
    };

    const complementTotalCents = (excludedRow = null) => {
        if (!complementLines) return 0;
        return Array.from(complementLines.querySelectorAll('tr[data-complement-line]'))
            .filter((row) => row !== excludedRow)
            .reduce((sum, row) => sum + complementAmountCents(row.querySelector('[name="amount[]"]')), 0);
    };

    const complementCoversPayment = (appliedCents) =>
        appliedCents > 0 && appliedCents === Math.round(complementPaymentMaximum * 100);

    const complementLineLimitCents = (row, appliedElsewhere) => {
        const balance = Math.round((Number(row.dataset.balance) || 0) * 100);
        if (!complementFromPayment) return Math.max(0, balance);
        const available = Math.round(complementPaymentMaximum * 100) - appliedElsewhere;
        return Math.max(0, Math.min(balance, available));
    };

    const limitComplementAmount = (row, input, appliedElsewhere) => {
        const amount = complementAmountCents(input);
        const limited = Math.max(0, Math.min(amount, complementLineLimitCents(row, appliedElsewhere)));
        if (limited !== amount) input.value = complementAmountFormat.format(limited / 100);
        return limited;
    };

    const syncPendingInvoiceButtons = () => {
        if (!pendingInvoicesBody || !complementLines) return;
        const selected = new Set(Array.from(complementLines.querySelectorAll('tr[data-complement-line]'))
            .filter((row) => row.dataset.validated === 'true')
            .map((row) => row.querySelector('[name="invoice_uuid[]"]').value.trim().toUpperCase()).filter(Boolean));
        const noCapacity = complementFromPayment
            && complementTotalCents() >= Math.round(complementPaymentMaximum * 100);
        pendingInvoicesBody.querySelectorAll('[data-pending-invoice-add]').forEach((button) => {
            const added = selected.has((button.dataset.pendingInvoiceUuid || '').toUpperCase());
            const applying = button.dataset.applying === 'true';
            const complete = button.dataset.pendingInvoiceComplete === 'true';
            button.disabled = complete || added || applying || noCapacity;
            button.textContent = complete ? 'Completa' : (added ? 'Agregada' : (applying ? 'Agregando…' : 'Aplicar'));
            button.title = complete
                ? 'La factura ya no tiene saldo pendiente; se muestra porque coincide con el total del movimiento.'
                : (noCapacity && !added ? 'El saldo del movimiento ya fue aplicado' : '');
        });
    };

    const recalculateComplement = () => {
        if (!complementLines) return;
        const rows = Array.from(complementLines.querySelectorAll('tr[data-complement-line]'));
        let appliedCents = 0;
        rows.forEach((row) => {
            const input = row.querySelector('[name="amount[]"]');
            const amount = limitComplementAmount(row, input, appliedCents);
            appliedCents += amount;
            const balance = Math.round((Number(row.dataset.balance) || 0) * 100);
            row.querySelector('[data-complement-remaining]').textContent = invoiceMoney.format((balance - amount) / 100);
        });
        const total = appliedCents / 100;
        document.getElementById('complementCount').textContent = String(rows.filter((row) => row.dataset.validated === 'true').length);
        document.getElementById('complementTotal').textContent = invoiceMoney.format(total);
        if (complementPaymentRemaining && complementFromPayment) {
            const remaining = Math.max(0, complementPaymentMaximum - total);
            complementPaymentRemaining.textContent = invoiceMoney.format(remaining);
            complementPaymentRemaining.classList.toggle('is-exceeded', total > complementPaymentMaximum + 0.001);
        }
        syncPendingInvoiceButtons();
    };

    const lookupComplementInvoice = async (row, lookupMode) => {
        const uuidInput = row.querySelector('[name="invoice_uuid[]"]');
        const manualToken = row.querySelector('[name="invoice_manual_token[]"]');
        const uuid = uuidInput.value.trim();
        if (!uuid || !complementClient.value || !complementCompany.value || !complementReceiver.value) {
            showToast('Selecciona emisor, cliente y razón social, y captura el UUID de la factura.');
            return false;
        }
        try {
            const lookupUrl = new URL(window.location.href);
            lookupUrl.search = '';
            lookupUrl.searchParams.set('complement', 'create');
            lookupUrl.searchParams.set('data', 'invoice');
            lookupUrl.searchParams.set('uuid', uuid);
            if (lookupMode === 'manual') {
                lookupUrl.searchParams.set('lookup_mode', 'manual');
                lookupUrl.searchParams.set('company_id', complementCompany.value);
            }
            const response = await fetch(lookupUrl, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            const result = await response.json();
            if (!row.isConnected) return false;
            if (!response.ok || !result.ok || !result.data) throw new Error('No se encontró una factura con ese UUID.');
            const invoice = result.data;
            if (Number(invoice.metodo_pago) !== 2) throw new Error('La factura encontrada no usa el método PPD.');
            if (String(invoice.company_id) !== complementCompany.value) {
                throw new Error('La factura no corresponde a la empresa emisora seleccionada.');
            }
            const manualPaste = lookupMode === 'manual';
            if (manualPaste && !invoice.manual_lookup_token) {
                throw new Error('No fue posible autorizar la relación manual por UUID. Pégalo nuevamente.');
            }
            if (Number(invoice.saldo) <= 0) throw new Error('La factura ya no tiene saldo pendiente.');
            const taxTreatment = String(invoice.tax_treatment || '');
            if (!Object.hasOwn(complementTreatmentLabels, taxTreatment)) {
                throw new Error('No fue posible determinar el tratamiento fiscal de la factura.');
            }
            const inheritedTreatment = Array.from(complementLines.querySelectorAll('tr[data-complement-line][data-validated="true"]'))
                .filter((item) => item !== row)
                .map((item) => item.dataset.taxTreatment || '')
                .find(Boolean);
            if (inheritedTreatment && inheritedTreatment !== taxTreatment) {
                throw new Error(`La factura usa ${complementTreatmentLabels[taxTreatment]}, pero el complemento ya heredó ${complementTreatmentLabels[inheritedTreatment]}. Crea complementos separados.`);
            }
            const duplicate = Array.from(complementLines.querySelectorAll('[name="invoice_uuid[]"]')).some((item) => item !== uuidInput && item.value.trim().toUpperCase() === String(invoice.uuid).toUpperCase());
            if (duplicate) throw new Error('Esta factura ya fue agregada al complemento.');
            uuidInput.value = invoice.uuid;
            manualToken.value = manualPaste ? invoice.manual_lookup_token : '';
            row.dataset.validated = 'true';
            row.dataset.balance = String(invoice.saldo);
            row.dataset.taxTreatment = taxTreatment;
            row.querySelector('[data-complement-invoice]').textContent = `#${invoice.id} · ${(invoice.serie || '')}${invoice.folio || ''} · ${invoice.cliente}`;
            row.querySelector('[data-complement-uuid]').textContent = invoice.uuid;
            row.querySelector('[data-complement-balance]').textContent = invoiceMoney.format(Number(invoice.saldo));
            const amount = row.querySelector('[name="amount[]"]');
            amount.disabled = false;
            const maximumForLine = complementLineLimitCents(row, complementTotalCents(row)) / 100;
            if (maximumForLine <= 0) throw new Error('El monto máximo del movimiento ya fue aplicado en otras facturas.');
            amount.value = complementAmountFormat.format(maximumForLine);
            row.querySelector('[data-complement-installment]').value = String(invoice.siguiente_parcialidad || 1);
            row.querySelector('[data-complement-tax-treatment]').textContent = invoice.tax_treatment_label || complementTreatmentLabels[taxTreatment];
            return true;
        } catch (error) {
            if (row.isConnected) showToast(error instanceof Error ? error.message : 'No fue posible consultar la factura.');
            return false;
        }
    };

    const addComplementLine = async (uuid, lookupMode = 'strict', fromSource = false) => {
        if (!complementLines) return null;
        const duplicate = Array.from(complementLines.querySelectorAll('[name="invoice_uuid[]"]'))
            .some((input) => input.value.toUpperCase() === uuid.toUpperCase());
        if (duplicate) {
            showToast('Esta factura ya está agregada o se está consultando.');
            return null;
        }
        const row = document.createElement('tr');
        row.dataset.complementLine = 'true';
        row.dataset.validated = 'false';
        row.dataset.balance = '0';
        row.hidden = true;
        row.innerHTML = '<td><input type="hidden" name="invoice_uuid[]"><input type="hidden" name="invoice_manual_token[]"><strong data-complement-uuid></strong><small data-complement-invoice></small></td><td data-complement-balance>—</td><td><input type="text" inputmode="decimal" name="amount[]" aria-label="Monto pagado" disabled></td><td><input type="text" data-complement-installment aria-label="Parcialidad calculada" readonly></td><td data-complement-remaining>—</td><td data-complement-tax-treatment>—</td><td><button type="button" class="button danger invoice-remove-line" data-complement-remove>×</button></td>';
        row.querySelector('[name="invoice_uuid[]"]').value = uuid;
        const amount = row.querySelector('[name="amount[]"]');
        amount.addEventListener('input', (event) => {
            if (event.isComposing) return;
            formatComplementAmountInput(event);
            limitComplementAmount(row, amount, complementTotalCents(row));
            recalculateComplement();
        });
        amount.addEventListener('blur', () => {
            const value = readComplementAmount(amount.value);
            if (Number.isFinite(value)) amount.value = complementAmountFormat.format(value);
        });
        const remove = row.querySelector('[data-complement-remove]');
        remove.disabled = fromSource;
        remove.addEventListener('click', () => {
            row.remove();
            recalculateComplement();
        });
        complementLines.appendChild(row);
        const added = await lookupComplementInvoice(row, lookupMode);
        if (added) row.hidden = false;
        else row.remove();
        recalculateComplement();
        return added ? row : null;
    };

    const renderPendingInvoices = (invoices) => {
        if (!pendingInvoicesBody || !pendingInvoicesSummary) return;
        pendingInvoicesBody.replaceChildren();
        const amountMatches = invoices.filter((invoice) => invoice.matches_movement_amount).length;
        pendingInvoicesSummary.textContent = `${invoices.length} factura${invoices.length === 1 ? '' : 's'} encontrada${invoices.length === 1 ? '' : 's'} para el RFC seleccionado${amountMatches > 0 ? ` · ${amountMatches} coincide${amountMatches === 1 ? '' : 'n'} con el total del movimiento` : ''}.`;
        if (invoices.length === 0) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 6;
            cell.className = 'pending-invoices-empty';
            cell.textContent = 'No hay facturas PPD pendientes ni coincidencias por total para el RFC seleccionado.';
            row.appendChild(cell);
            pendingInvoicesBody.appendChild(row);
            return;
        }

        invoices.forEach((invoice) => {
            const row = document.createElement('tr');
            const invoiceCell = document.createElement('td');
            const title = document.createElement('strong');
            title.textContent = `#${invoice.id} · ${(invoice.serie || '')}${invoice.folio || ''}`;
            const uuid = document.createElement('small');
            uuid.textContent = invoice.uuid;
            const party = document.createElement('small');
            party.textContent = `${invoice.cliente || 'Sin cliente'} · ${invoice.rfc || ''} · ${invoice.receptor || ''}`;
            const treatment = document.createElement('small');
            treatment.textContent = `Tratamiento fiscal: ${invoice.tax_treatment_label || complementTreatmentLabels[invoice.tax_treatment] || 'No identificado'}`;
            invoiceCell.append(title, uuid, party, treatment);
            if (invoice.matches_movement_amount) {
                const match = document.createElement('small');
                match.className = 'pending-invoice-amount-match';
                match.textContent = 'Coincide con el total del movimiento';
                invoiceCell.appendChild(match);
            }
            row.appendChild(invoiceCell);
            [
                [invoice.fecha_timbrado ? window.s14DisplayDate(invoice.fecha_timbrado) : 'Sin fecha', ''],
                [invoiceMoney.format(Number(invoice.total_iva)), 'pending-invoice-money'],
                [invoiceMoney.format(Number(invoice.pagado)), 'pending-invoice-money'],
                [invoiceMoney.format(Number(invoice.saldo)), 'pending-invoice-money'],
            ].forEach(([value, className]) => {
                const cell = document.createElement('td');
                cell.textContent = value;
                cell.className = className;
                row.appendChild(cell);
            });

            const actionCell = document.createElement('td');
            const apply = document.createElement('button');
            apply.type = 'button';
            apply.className = 'button compact';
            apply.dataset.pendingInvoiceAdd = 'true';
            apply.dataset.pendingInvoiceUuid = invoice.uuid;
            apply.dataset.pendingInvoiceComplete = String(Number(invoice.saldo) <= 0.005);
            apply.textContent = 'Aplicar';
            apply.addEventListener('click', async () => {
                if (!complementClient.value || !complementReceiver.value) {
                    showToast('Conserva seleccionado el cliente y la clave corta del complemento.');
                    return;
                }

                apply.dataset.applying = 'true';
                syncPendingInvoiceButtons();
                const targetRow = await addComplementLine(String(invoice.uuid).trim());
                delete apply.dataset.applying;
                syncPendingInvoiceButtons();
                if (targetRow?.isConnected) {
                    targetRow.scrollIntoView({block: 'center'});
                    targetRow.querySelector('[name="amount[]"]')?.focus();
                }
            });
            actionCell.appendChild(apply);
            row.appendChild(actionCell);
            pendingInvoicesBody.appendChild(row);
        });
        syncPendingInvoiceButtons();
    };

    let pendingInvoicesRequest = null;

    const hidePendingInvoices = () => {
        if (!pendingInvoicesPanel) return;
        pendingInvoicesRequest?.abort();
        pendingInvoicesRequest = null;
        pendingInvoicesPanel.hidden = true;
        pendingInvoicesPanel.removeAttribute('aria-busy');
        pendingInvoicesBody?.replaceChildren();
    };

    const loadPendingInvoices = async () => {
        const paymentId = complementForm?.querySelector('[name="payment_id"]')?.value || '';
        const companyId = complementCompany?.value || '';
        const receiverId = complementReceiver?.value || '';
        if (!paymentId || !companyId || !receiverId || !pendingInvoicesPanel || !pendingInvoicesBody) return;

        pendingInvoicesRequest?.abort();
        const request = new AbortController();
        pendingInvoicesRequest = request;
        pendingInvoicesPanel.hidden = false;
        pendingInvoicesPanel.setAttribute('aria-busy', 'true');
        pendingInvoicesStatus.textContent = 'Consultando facturas pendientes…';
        pendingInvoicesBody.replaceChildren();
        try {
            const url = new URL(window.location.href);
            url.search = '';
            url.searchParams.set('complement', 'create');
            url.searchParams.set('data', 'pending_invoices');
            url.searchParams.set('payment_id', paymentId);
            url.searchParams.set('company_id', companyId);
            url.searchParams.set('receiver_id', receiverId);
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache: 'no-store', signal: request.signal});
            const result = await response.json().catch(() => null);
            if (request.signal.aborted) return;
            if (!response.ok || !result?.ok) throw new Error(result?.message || 'No fue posible consultar las facturas pendientes.');
            const updatedMaximum = Number(result.data.maximum);
            if (Number.isFinite(updatedMaximum)) complementPaymentMaximum = Math.max(0, updatedMaximum);
            if (complementPaymentMaximumValue) complementPaymentMaximumValue.value = invoiceMoney.format(complementPaymentMaximum);
            renderPendingInvoices(Array.isArray(result.data.invoices) ? result.data.invoices : []);
            recalculateComplement();
            pendingInvoicesStatus.textContent = 'Consulta actualizada.';
        } catch (error) {
            if (request.signal.aborted) return;
            pendingInvoicesStatus.textContent = error instanceof Error ? error.message : 'No fue posible consultar las facturas pendientes.';
            renderPendingInvoices([]);
        } finally {
            if (pendingInvoicesRequest === request) {
                pendingInvoicesRequest = null;
                pendingInvoicesPanel.removeAttribute('aria-busy');
            }
        }
    };

    const prefillUuid = complementForm?.dataset.prefillInvoiceUuid;
    const hasLinkedPaymentInvoice = Boolean(prefillUuid && complementForm?.dataset.prefillPaymentMaximum);
    const clearComplementLines = () => {
        const sourceInvoice = complementForm?.querySelector('[name="source_invoice_id"]');
        if (sourceInvoice && !hasLinkedPaymentInvoice) sourceInvoice.value = '0';
        complementLines?.replaceChildren();
        recalculateComplement();
    };

    complementClient?.addEventListener('change', () => {
        if (!complementReceiver) return;
        clearComplementLines();
        void loadInvoiceCatalog('receivers', complementClient.value, complementReceiver);
        hidePendingInvoices();
    });
    complementCompany?.addEventListener('change', () => {
        clearComplementLines();
        if (complementReceiver && complementClient?.value) {
            void loadInvoiceCatalog('receivers', complementClient.value, complementReceiver);
        }
        hidePendingInvoices();
    });
    complementReceiver?.addEventListener('change', () => {
        clearComplementLines();
        if (pendingInvoicesPanel && complementCompany.value && complementReceiver.value) {
            void loadPendingInvoices();
            if (hasLinkedPaymentInvoice) void addComplementLine(prefillUuid, 'strict', true);
        } else {
            hidePendingInvoices();
        }
    });
    if (complementLines) {
        void loadPendingInvoices();
        if (prefillUuid && complementReceiver?.value) void addComplementLine(prefillUuid, 'strict', true);

        const capture = document.getElementById('complementUuidCapture');
        const uuid = document.getElementById('complementManualUuid');
        const consult = document.getElementById('complementLookupUuid');
        let pasted = false;
        let pastePending = false;
        uuid.addEventListener('paste', () => { pastePending = true; });
        uuid.addEventListener('input', (event) => {
            pasted = event.inputType === 'insertFromPaste' || pastePending;
            pastePending = false;
        });
        consult.addEventListener('click', async () => {
            consult.disabled = true;
            uuid.readOnly = true;
            try {
                const row = await addComplementLine(uuid.value.trim(), pasted ? 'manual' : 'strict');
                if (row?.isConnected) {
                    uuid.value = '';
                    pasted = false;
                    capture.open = false;
                    row.querySelector('[name="amount[]"]').focus();
                }
            } finally {
                consult.disabled = false;
                uuid.readOnly = false;
            }
        });
        uuid.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            consult.click();
        });
    }
    complementForm?.addEventListener('formdata', ({formData}) => {
        const fields = ['invoice_uuid[]', 'invoice_manual_token[]', 'amount[]'];
        fields.forEach((name) => formData.delete(name));
        complementLines.querySelectorAll('tr[data-complement-line][data-validated="true"]').forEach((row) => {
            fields.forEach((name) => {
                const value = row.querySelector(`[name="${name}"]`).value;
                formData.append(name, name === 'amount[]' ? readComplementAmount(value).toFixed(2) : value);
            });
        });
    });
    complementForm?.addEventListener('submit', (event) => {
        if (complementFromPayment && !complementCoversPayment(complementTotalCents())) {
            event.preventDefault();
            event.stopImmediatePropagation();
            showToast('Para guardar el complemento, aplica la totalidad del saldo disponible del movimiento.');
            return;
        }
        const rows = Array.from(complementLines.querySelectorAll('tr[data-complement-line]'))
            .filter((row) => row.querySelector('[name="invoice_uuid[]"]').value.trim() !== '');
        if (rows.length === 0 || rows.some((row) => row.dataset.validated !== 'true')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            showToast('Consulta y valida todas las facturas antes de guardar el complemento.');
            return;
        }
        for (const row of rows) {
            const input = row.querySelector('[name="amount[]"]');
            const amount = readComplementAmount(input.value);
            const balance = Number(row.dataset.balance);
            if (Number.isFinite(amount) && amount >= 0.01 && amount <= balance + 0.001) continue;
            event.preventDefault();
            event.stopImmediatePropagation();
            input.focus();
            showToast(`Captura un monto válido entre 0.01 y ${complementAmountFormat.format(balance)}.`);
            return;
        }
    });

    const backdrop = document.getElementById('confirmationModal');
    const title = document.getElementById('confirmationTitle');
    const message = document.getElementById('confirmationMessage');
    const accept = document.getElementById('confirmationAccept');
    const cancel = document.getElementById('confirmationCancel');
    const details = document.getElementById('confirmationDetails');
    const modal = backdrop.querySelector('.glass-modal');
    let pendingForm = null;
    let pendingDocumentSubmitter = null;
    let pendingCaptureLoad = null;

    const money = new Intl.NumberFormat('es-MX', {
        style: 'currency', currency: 'MXN', minimumFractionDigits: 2, maximumFractionDigits: 6
    });

    const showToast = (text, type = 'error', persistent = false) => {
        let stack = document.querySelector('.toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'toast-stack';
            stack.setAttribute('aria-live', 'polite');
            document.body.appendChild(stack);
        }
        const toast = document.createElement('div');
        toast.className = `glass-toast ${type}`;
        if (persistent) toast.classList.add('toast-persistent');
        const icon = document.createElement('span');
        icon.className = 'toast-icon';
        icon.textContent = '!';
        const copy = document.createElement('div');
        const heading = document.createElement('strong');
        heading.textContent = type === 'success' ? 'Operación completada' : 'No se pudo completar la operación';
        const paragraph = document.createElement('p');
        paragraph.textContent = text;
        copy.append(heading, paragraph);
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'toast-close';
        close.setAttribute('aria-label', 'Cerrar notificación');
        close.textContent = '×';
        const dismiss = () => {
            if (toast.classList.contains('is-leaving')) return;
            toast.classList.add('is-leaving');
            window.setTimeout(() => toast.remove(), 240);
        };
        close.addEventListener('click', dismiss);
        toast.append(icon, copy, close);
        stack.appendChild(toast);
        if (!persistent) window.setTimeout(dismiss, 6500);
    };

    const submitInvoiceStamp = async (form, submitter) => {
        if (form.dataset.stampSubmitting === 'true') return;
        form.dataset.stampSubmitting = 'true';
        const [title, message] = thirdPartyOperations.invoice_stamp;
        showSystemLoader(title, message, {delay: 80});
        try {
            const payload = new FormData(form);
            if (submitter?.name) payload.set(submitter.name, submitter.value);
            const response = await fetch(form.getAttribute('action') || window.location.href, {
                method: 'POST', body: payload, headers: {'Accept': 'application/json'}
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || !result?.ok || typeof result.redirect !== 'string') {
                throw new Error(result?.message || `El sistema devolvió una respuesta inesperada (HTTP ${response.status}). Revisa el estado de la factura antes de volver a timbrar.`);
            }
            window.location.assign(result.redirect);
        } catch (error) {
            showToast(error instanceof Error && error.name !== 'TypeError' ? error.message
                : 'Se perdió la conexión durante el timbrado. Revisa el estado de la factura antes de volver a intentarlo.', 'error', true);
        } finally {
            delete form.dataset.stampSubmitting;
            hideSystemLoader();
        }
    };

    const appendCalculatorCell = (row, text, tag = 'td', className = '') => {
        const cell = document.createElement(tag);
        cell.textContent = text;
        if (className) cell.className = className;
        row.appendChild(cell);
        return cell;
    };

    let activeCalculatorModal = null;
    const closeCalculatorModal = (modal = activeCalculatorModal) => {
        if (!modal) return;
        modal.classList.remove('is-visible');
        if (activeCalculatorModal === modal) activeCalculatorModal = null;
        document.body.classList.remove('has-calculator-modal');
        window.setTimeout(() => {
            if (!modal.classList.contains('is-visible')) modal.hidden = true;
        }, 220);
    };

    document.querySelectorAll('[data-calculator-open]').forEach((button) => {
        button.addEventListener('click', () => {
            const modal = document.querySelector(`[data-calculator-modal="${button.dataset.calculatorOpen}"]`);
            if (!modal) return;
            if (activeCalculatorModal && activeCalculatorModal !== modal) closeCalculatorModal(activeCalculatorModal);
            activeCalculatorModal = modal;
            modal.hidden = false;
            document.body.classList.add('has-calculator-modal');
            window.requestAnimationFrame(() => {
                modal.classList.add('is-visible');
                modal.querySelector('select, input, button')?.focus();
            });
        });
    });

    document.querySelectorAll('[data-calculator-modal]').forEach((modal) => {
        modal.querySelectorAll('[data-calculator-close]').forEach((button) => {
            button.addEventListener('click', () => closeCalculatorModal(modal));
        });
        modal.addEventListener('click', (event) => {
            if (event.target === modal) closeCalculatorModal(modal);
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && activeCalculatorModal) closeCalculatorModal();
    });

    const fondeadoraModal = document.getElementById('fondeadoraMailboxModal');
    const fondeadoraStatus = fondeadoraModal?.querySelector('[data-fondeadora-status]');
    const fondeadoraSummary = fondeadoraModal?.querySelector('[data-fondeadora-summary]');
    const fondeadoraTable = fondeadoraModal?.querySelector('[data-fondeadora-table]');
    const fondeadoraRows = fondeadoraModal?.querySelector('[data-fondeadora-rows]');
    const fondeadoraInitialNode = fondeadoraModal?.querySelector('[data-fondeadora-initial]');
    const fondeadoraInitialData = (() => {
        if (!fondeadoraInitialNode) return null;
        try {
            return JSON.parse(fondeadoraInitialNode.textContent || 'null');
        } catch (_error) {
            return null;
        }
    })();
    let fondeadoraData = fondeadoraInitialData
        ? JSON.parse(JSON.stringify(fondeadoraInitialData))
        : null;
    const fondeadoraLoading = new Set();

    const mailboxDate = (value) => {
        if (!value) return 'Sin correo registrado';
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return String(value);
        const formatted = new Intl.DateTimeFormat('es-MX', {
            weekday: 'long', day: '2-digit', month: 'long', year: 'numeric',
            hour: '2-digit', minute: '2-digit',
        }).format(date);
        return formatted.charAt(0).toUpperCase() + formatted.slice(1);
    };

    const mailboxSummaryItem = (label, value) => {
        const item = document.createElement('div');
        const amount = document.createElement('strong');
        const caption = document.createElement('span');
        amount.textContent = Number(value || 0).toLocaleString('es-MX');
        caption.textContent = label;
        item.append(amount, caption);
        return item;
    };

    const renderFondeadoraMailboxes = (data) => {
        fondeadoraSummary.replaceChildren(
            mailboxSummaryItem('Empresas', data.summary?.companies),
            mailboxSummaryItem('Conectadas', data.summary?.connected),
            mailboxSummaryItem('Correos no leídos', data.summary?.unread),
            mailboxSummaryItem('Códigos nuevos', data.summary?.inserted),
            mailboxSummaryItem('Con error', data.summary?.errors),
        );
        fondeadoraSummary.hidden = false;
        fondeadoraRows.replaceChildren();
        (data.rows || []).forEach((item) => {
            const row = document.createElement('tr');
            const company = document.createElement('td');
            const companyName = document.createElement('strong');
            const companyRfc = document.createElement('small');
            companyName.textContent = item.razon || `Empresa ${item.id}`;
            companyRfc.textContent = item.rfc || '';
            company.append(companyName, companyRfc);
            appendCalculatorCell(row, item.correo_contacto || 'Sin correo');
            const code = appendCalculatorCell(row, item.last_code || 'Sin código');
            code.className = item.last_code ? 'fondeadora-code' : 'fondeadora-code is-empty';
            appendCalculatorCell(row, item.last_type === 'correo_ingreso'
                ? 'Inicio de sesión'
                : (item.last_type === 'correo_alta' ? 'Alta de cuenta destino' : 'Sin registro'));
            appendCalculatorCell(row, mailboxDate(item.last_date));
            const status = document.createElement('td');
            const badge = document.createElement('span');
            const refreshStatus = item.refresh_status || 'pending';
            badge.className = `fondeadora-status-badge ${refreshStatus === 'ok' ? 'is-ok' : (refreshStatus === 'error' ? 'is-error' : 'is-pending')}`;
            badge.textContent = refreshStatus === 'ok'
                ? 'Actualizado'
                : (refreshStatus === 'error' ? 'Error' : (refreshStatus === 'loading' ? 'Consultando' : 'Guardado'));
            const detail = document.createElement('small');
            detail.textContent = item.refresh_message || '';
            const refreshButton = document.createElement('button');
            refreshButton.type = 'button';
            refreshButton.className = 'button fondeadora-company-refresh';
            refreshButton.dataset.fondeadoraCompanyRefresh = item.id;
            refreshButton.disabled = refreshStatus === 'loading';
            refreshButton.textContent = refreshStatus === 'loading' ? 'Consultando…' : 'Consultar';
            status.append(badge, detail, refreshButton);
            row.prepend(company);
            row.append(status);
            fondeadoraRows.appendChild(row);
        });
        if ((data.rows || []).length === 0) {
            const row = document.createElement('tr');
            const cell = appendCalculatorCell(row, 'No hay empresas con correo de contacto y contraseña configurados.');
            cell.colSpan = 6;
            cell.className = 'fondeadora-empty';
            fondeadoraRows.appendChild(row);
        }
        fondeadoraTable.hidden = false;
    };

    const updateFondeadoraSummary = () => {
        const rows = fondeadoraData?.rows || [];
        const summary = {
            companies: rows.length,
            connected: 0,
            unread: 0,
            inserted: 0,
            duplicates: 0,
            omitted: 0,
            errors: 0,
        };
        rows.forEach((row) => {
            const rowSummary = row.refresh_summary || {};
            ['connected', 'unread', 'inserted', 'duplicates', 'omitted', 'errors'].forEach((key) => {
                summary[key] += Number(rowSummary[key] || 0);
            });
            if (row.refresh_status === 'error' && !rowSummary.errors) summary.errors++;
        });
        fondeadoraData.summary = summary;
    };

    const refreshFondeadoraCompany = async (companyId) => {
        const id = Number(companyId || 0);
        const row = fondeadoraData?.rows?.find((item) => Number(item.id) === id);
        if (!fondeadoraModal || !row || fondeadoraLoading.has(id)) return;
        fondeadoraLoading.add(id);
        row.refresh_status = 'loading';
        row.refresh_message = 'Conectando con este buzón…';
        renderFondeadoraMailboxes(fondeadoraData);
        fondeadoraStatus.classList.add('is-loading');
        fondeadoraStatus.classList.remove('is-warning');
        fondeadoraStatus.textContent = `Consultando el buzón de ${row.razon || `empresa ${id}`}…`;
        const body = new FormData();
        body.set('csrf_token', fondeadoraModal.querySelector('[data-fondeadora-csrf]').value);
        body.set('company_id', id);
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch('?fondeadora_mail=refresh', {
                method: 'POST',
                body,
                headers: {'Accept': 'application/json'},
                signal: controller.signal,
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No fue posible actualizar el buzón.');
            const updated = result.data?.rows?.[0];
            if (updated) Object.assign(row, updated);
            row.refresh_summary = result.data?.summary || {};
        } catch (error) {
            row.refresh_status = 'error';
            row.refresh_message = error?.name === 'AbortError'
                ? 'La conexión superó el límite de 20 segundos.'
                : (error instanceof Error ? error.message : 'No fue posible actualizar el buzón.');
            row.refresh_summary = {errors: 1};
        } finally {
            window.clearTimeout(timeout);
            fondeadoraLoading.delete(id);
            updateFondeadoraSummary();
            renderFondeadoraMailboxes(fondeadoraData);
            const stillLoading = fondeadoraLoading.size;
            fondeadoraStatus.classList.toggle('is-loading', stillLoading > 0);
            fondeadoraStatus.classList.toggle('is-warning', row.refresh_status === 'error');
            fondeadoraStatus.textContent = stillLoading > 0
                ? `${stillLoading} buzón(es) continúan consultándose…`
                : (row.refresh_status === 'error'
                    ? `No fue posible actualizar ${row.razon || `la empresa ${id}`}. Consulta el detalle de la fila.`
                    : `El buzón de ${row.razon || `empresa ${id}`} fue actualizado.`);
        }
    };

    document.querySelectorAll('[data-fondeadora-open]').forEach((button) => {
        button.addEventListener('click', () => {
            if (fondeadoraData) {
                renderFondeadoraMailboxes(fondeadoraData);
                fondeadoraStatus.textContent = fondeadoraData.message;
                fondeadoraStatus.classList.remove('is-warning');
            }
        });
    });
    fondeadoraRows?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-fondeadora-company-refresh]');
        if (button) refreshFondeadoraCompany(button.dataset.fondeadoraCompanyRefresh);
    });

    document.querySelectorAll('[data-dashboard-calculator]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const type = form.dataset.dashboardCalculator;
            const button = form.querySelector('button[type="submit"]');
            const originalLabel = button.textContent;
            button.disabled = true;
            button.textContent = 'Calculando…';
            try {
                const response = await fetch(`?calculator=${encodeURIComponent(type)}`, {
                    method: 'POST', body: new FormData(form), headers: {'Accept': 'application/json'},
                });
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'No fue posible realizar el cálculo.');
                const output = form.parentElement.querySelector('[data-calculator-result]');
                output.hidden = false;
                if (type === 'balance') {
                    output.querySelector('[data-balance-result]').textContent = invoiceMoney.format(Number(result.data.result));
                    output.querySelector('[data-balance-detail]').textContent = `${result.data.scheme} · Comisión total ${Number(result.data.percentage).toFixed(2)}%`;
                } else if (type === 'banking') {
                    const body = output.querySelector('[data-banking-rows]');
                    body.replaceChildren();
                    result.data.rows.forEach((item) => {
                        const row = document.createElement('tr');
                        appendCalculatorCell(row, item.provider);
                        appendCalculatorCell(row, invoiceMoney.format(Number(item.amount)));
                        appendCalculatorCell(row, `${Number(item.calculated_percentage).toFixed(4)}%`);
                        appendCalculatorCell(row, `${Number(item.suggested_percentage).toFixed(2)}%`);
                        body.appendChild(row);
                    });
                    output.querySelector('[data-banking-total]').textContent = invoiceMoney.format(Number(result.data.total));
                } else if (type === 'dispersal') {
                    const body = output.querySelector('[data-dispersal-rows]');
                    body.replaceChildren();
                    result.data.rows.forEach((item) => {
                        const parent = document.createElement('tr');
                        parent.className = 'calculator-parent-row';
                        appendCalculatorCell(parent, `Banca ${item.name}`);
                        appendCalculatorCell(parent, invoiceMoney.format(Number(item.amount)));
                        body.appendChild(parent);
                        item.accounts.forEach((account) => {
                            const child = document.createElement('tr');
                            child.className = 'calculator-child-row';
                            appendCalculatorCell(child, account.name);
                            appendCalculatorCell(child, invoiceMoney.format(Number(account.amount)));
                            body.appendChild(child);
                        });
                    });
                    output.querySelector('[data-dispersal-total]').textContent = invoiceMoney.format(Number(result.data.total));
                }
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'No fue posible realizar el cálculo.');
            } finally {
                button.disabled = false;
                button.textContent = originalLabel;
            }
        });
    });

    const captureAnalyzer = document.getElementById('captureAnalyzer');
    const captureEditor = document.getElementById('captureEditor');
    const captureResult = document.getElementById('captureAnalysisResult');
    const captureRows = document.getElementById('captureAnalysisRows');
    const captureSummary = document.getElementById('captureAnalysisSummary');
    const captureMessage = document.getElementById('captureAnalysisMessage');
    const captureBankBalance = document.getElementById('captureBankBalance');
    const captureBankBalanceBefore = document.getElementById('captureBankBalanceBefore');
    const captureBankBalanceBeforeDetail = document.getElementById('captureBankBalanceBeforeDetail');
    const captureBankBalanceAfter = document.getElementById('captureBankBalanceAfter');
    const captureBankBalanceChange = document.getElementById('captureBankBalanceChange');
    const analyzeCaptureButton = document.getElementById('analyzeCapture');
    const captureCommissionSummary = document.getElementById('captureCommissionSummary');
    const captureCommissionTotal = document.getElementById('captureCommissionTotal');
    const captureCommissionMovements = document.getElementById('captureCommissionMovements');
    const captureCommissionCount = document.getElementById('captureCommissionCount');
    const captureCommissionRows = document.getElementById('captureCommissionRows');
    const loadCaptureButton = document.getElementById('loadCaptureMovements');
    const captureLoadTitle = document.getElementById('captureLoadTitle');
    const captureLoadStatus = document.getElementById('captureLoadStatus');
    let analyzedCapture = '';
    let currentCaptureAnalysis = null;

    const captureSummaryIcons = {
        detected: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l4 4v14H6V3Zm9 0v5h5M9 12h7m-7 4h7"/></svg>',
        new: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h15m0 0-3-3m3 3-3 3M20 17H5m0 0 3 3m-3-3 3-3"/></svg>',
        key: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="8" cy="15" r="4"/><path d="m11 12 8-8m-3 3 2 2m-5 1 2 2"/></svg>',
        missing: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4 3 20h18L12 4Zm0 6v4m0 3h.01"/></svg>',
    };

    const appendCaptureSummary = (kind, label, value, detail) => {
        const card = document.createElement('article');
        const icon = document.createElement('span');
        const copy = document.createElement('div');
        const labelNode = document.createElement('span');
        const valueNode = document.createElement('strong');
        const detailNode = document.createElement('small');
        card.className = `capture-summary-card is-${kind}`;
        icon.className = 'capture-summary-icon';
        icon.innerHTML = captureSummaryIcons[kind] || captureSummaryIcons.detected;
        labelNode.textContent = label;
        valueNode.textContent = String(value);
        detailNode.className = 'movement-detail-text';
        detailNode.textContent = detail;
        copy.append(labelNode, valueNode, detailNode);
        card.append(icon, copy);
        captureSummary.appendChild(card);
    };

    const resetCaptureResult = (message = 'La carga volverá a validar todos los datos en el servidor.') => {
        analyzedCapture = '';
        currentCaptureAnalysis = null;
        captureRows?.replaceChildren();
        captureSummary?.replaceChildren();
        captureCommissionRows?.replaceChildren();
        if (captureResult) captureResult.hidden = true;
        if (captureBankBalance) captureBankBalance.hidden = true;
        if (captureCommissionSummary) captureCommissionSummary.hidden = true;
        if (loadCaptureButton) {
            loadCaptureButton.disabled = true;
            loadCaptureButton.querySelector('span').textContent = 'Cargar movimientos al sistema';
        }
        if (captureLoadTitle) captureLoadTitle.textContent = 'Revisa el resultado antes de cargar';
        if (captureLoadStatus) captureLoadStatus.textContent = message;
    };

    const renderCaptureCommissions = (preview) => {
        captureCommissionRows.replaceChildren();
        const movementCount = Number(preview?.movementCount) || 0;
        if (movementCount < 1) {
            captureCommissionSummary.hidden = true;
            return;
        }
        captureCommissionSummary.hidden = false;
        captureCommissionTotal.textContent = invoiceMoney.format(Number(preview.commissionTotal) || 0);
        captureCommissionMovements.textContent = String(movementCount);
        captureCommissionCount.textContent = String(Number(preview.commissionCount) || 0);
        const distributed = Array.isArray(preview.distributed) ? preview.distributed : [];
        if (distributed.length === 0) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 2;
            cell.className = 'empty';
            cell.textContent = 'Las claves fueron identificadas, pero sus carteras no tienen una comisión configurada.';
            row.appendChild(cell);
            captureCommissionRows.appendChild(row);
            return;
        }
        distributed.forEach((recipient) => {
            const row = document.createElement('tr');
            const name = document.createElement('td');
            const amount = document.createElement('td');
            name.textContent = recipient.recipientName || `Cartera #${recipient.recipientId}`;
            amount.textContent = invoiceMoney.format(Number(recipient.amount) || 0);
            row.append(name, amount);
            captureCommissionRows.appendChild(row);
        });
    };

    captureAnalyzer?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const capture = captureEditor.innerHTML.trim();
        if (capture === '' || capture === '<br>') {
            showToast('Pega primero el contenido de la captura bancaria.');
            captureEditor.focus();
            return;
        }
        if (capture.length > 2_000_000) {
            showToast('La captura supera el límite de 2 MB para el análisis.');
            return;
        }

        const analyzeLabel = analyzeCaptureButton.querySelector('span');
        analyzeCaptureButton.disabled = true;
        analyzeLabel.textContent = 'Analizando…';
        resetCaptureResult('Analizando claves cortas y comisiones…');
        try {
            const parserPayload = new FormData();
            parserPayload.set('csrf_token', captureAnalyzer.querySelector('[name="csrf_token"]').value);
            parserPayload.set('capture', capture);
            parserPayload.set('account_id', captureAnalyzer.dataset.accountId);
            const parserResponse = await fetch(captureAnalyzer.dataset.parserUrl, {
                method: 'POST', body: parserPayload, headers: {'Accept': 'application/json'}
            });
            const parserResult = await parserResponse.json();
            if (!parserResponse.ok || !parserResult.ok) throw new Error(parserResult.message || 'No se detectaron movimientos válidos.');
            const analysis = parserResult.analysis;

            const movementCount = analysis.movements.length;
            if (movementCount < 1) throw new Error('No se detectaron movimientos en la captura.');

            captureRows.replaceChildren();
            captureSummary.replaceChildren();
            analysis.movements.forEach((movement, index) => {
                const match = movement.short_key || {associated: false};
                const description = [movement.description, movement.detail, movement.reference].filter(Boolean).join(' ');
                const row = document.createElement('tr');
                const cells = [
                    String(index + 1),
                    movement.date ? window.s14DisplayDate([movement.date, movement.time].filter(Boolean).join(' ')) : '—',
                    description || 'Sin descripción',
                    movement.type || '—',
                    invoiceMoney.format(Number(movement.amount) || 0),
                    match.associated ? `Sí · ${match.key} · ${match.client}` : 'No · Sin clave asociada',
                ];
                cells.forEach((value, cellIndex) => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    if (cellIndex === 2) cell.classList.add('movement-description-text');
                    if (cellIndex === 5) cell.className = match.associated ? 'short-key-found' : 'short-key-missing';
                    row.appendChild(cell);
                });
                captureRows.appendChild(row);
            });

            const newCount = Number(analysis.summary.new) || 0;
            const associated = Number(analysis.summary.with_key) || 0;
            const withoutKey = Number(analysis.summary.without_key) || 0;
            appendCaptureSummary('detected', 'Detectados', movementCount, 'Movimientos leídos');
            appendCaptureSummary('new', 'Por cargar', newCount, 'Todos los renglones detectados');
            appendCaptureSummary('key', 'Con clave corta', associated, 'Asociación encontrada');
            appendCaptureSummary('missing', 'Sin clave corta', withoutKey, 'Se cargarán sin asignar');
            const bankBalance = analysis.bank_balance;
            if (captureBankBalance && bankBalance) {
                let bankMoney = invoiceMoney;
                try {
                    bankMoney = new Intl.NumberFormat('es-MX', {
                        style: 'currency', currency: bankBalance.currency || 'MXN'
                    });
                } catch (_) {
                    bankMoney = invoiceMoney;
                }
                const change = Number(bankBalance.change) || 0;
                const projectedMovements = Number(bankBalance.movement_count) || 0;
                captureBankBalanceBefore.textContent = bankMoney.format(Number(bankBalance.before) || 0);
                captureBankBalanceAfter.textContent = bankMoney.format(Number(bankBalance.after) || 0);
                captureBankBalanceBeforeDetail.textContent = 'Saldo registrado antes de cargar';
                captureBankBalanceChange.textContent = `${projectedMovements} movimiento${projectedMovements === 1 ? '' : 's'} nuevo${projectedMovements === 1 ? '' : 's'} · ${change >= 0 ? 'aumento' : 'disminución'} de ${bankMoney.format(Math.abs(change))}`;
                captureBankBalance.hidden = false;
            }
            captureMessage.textContent = `${associated} de ${movementCount} movimientos tienen una clave corta asociada en la tabla claves_cortas.`;
            renderCaptureCommissions(analysis.commission_preview || {});
            analyzedCapture = capture;
            currentCaptureAnalysis = analysis;
            loadCaptureButton.disabled = newCount < 1;
            loadCaptureButton.querySelector('span').textContent = newCount === 1
                ? 'Cargar 1 movimiento al sistema'
                : `Cargar ${newCount} movimientos al sistema`;
            captureLoadTitle.textContent = newCount > 0 ? 'Análisis listo para cargar' : 'No hay movimientos nuevos';
            captureLoadStatus.textContent = newCount > 0
                ? `${associated} con clave corta; ${withoutKey} sin clave; se cargarán todos, incluso si son idénticos.`
                : 'No se detectaron movimientos válidos para cargar.';
            captureResult.hidden = false;
            captureResult.scrollIntoView({
                behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
                block: 'start'
            });
        } catch (error) {
            showToast(error instanceof Error ? error.message : 'No fue posible analizar la captura.');
        } finally {
            analyzeCaptureButton.disabled = false;
            analyzeLabel.textContent = 'Analizar antes de cargar';
        }
    });

    loadCaptureButton?.addEventListener('click', () => {
        const capture = captureEditor.innerHTML.trim();
        const analysis = currentCaptureAnalysis;
        if (!analysis || capture !== analyzedCapture || !analysis.invoice_preview?.signature) {
            resetCaptureResult('Analiza nuevamente antes de cargar.');
            showToast('Analiza nuevamente la captura antes de cargarla.');
            return;
        }
        const preview = analysis.invoice_preview;
        const total = Number(preview.total) || 0;
        pendingForm = null;
        clearDetails();
        title.textContent = 'Confirmar captura de saldos';
        const invoiceNotice = total === 1
            ? 'Al guardar se generará 1 factura automática pendiente de timbrado.'
            : `Al guardar se generarán ${total} facturas automáticas pendientes de timbrado.`;
        message.textContent = preview.blocking_reason || (total > 0
            ? invoiceNotice : 'Esta captura no generará facturas automáticas.');
        if (total > 0) {
            const table = document.createElement('table');
            table.className = 'capture-commission-table';
            const header = table.createTHead().insertRow();
            appendCalculatorCell(header, 'Cliente / cartera', 'th');
            appendCalculatorCell(header, 'Facturas', 'th');
            const body = table.createTBody();
            (preview.clients || []).forEach((client) => {
                const row = body.insertRow();
                appendCalculatorCell(row, client.name || `Cartera #${client.id}`);
                appendCalculatorCell(row, String(client.count));
            });
            details.appendChild(table);
            details.hidden = false;
            modal.classList.add('has-commission-preview');
        }
        accept.textContent = 'Guardar captura';
        accept.disabled = Boolean(preview.blocking_reason);
        pendingCaptureLoad = () => saveAnalyzedCapture(analysis);
        openModal();
    });

    const saveAnalyzedCapture = async (analysis) => {
        const capture = captureEditor.innerHTML.trim();
        if (currentCaptureAnalysis !== analysis || capture !== analyzedCapture) {
            resetCaptureResult('El contenido cambió. Analiza nuevamente antes de cargar.');
            showToast('Analiza nuevamente la captura antes de cargarla.');
            return;
        }
        const label = loadCaptureButton.querySelector('span');
        const originalLabel = label.textContent;
        loadCaptureButton.disabled = true;
        label.textContent = 'Cargando…';
        captureLoadTitle.textContent = 'Guardando movimientos';
        captureLoadStatus.textContent = 'No cierres esta ventana mientras se aplican saldos y comisiones.';
        try {
            const payload = new FormData();
            payload.set('csrf_token', captureAnalyzer.querySelector('[name="csrf_token"]').value);
            payload.set('capture', capture);
            payload.set('account_id', captureAnalyzer.dataset.accountId);
            payload.set('invoice_preview_signature', analysis.invoice_preview.signature);
            const response = await fetch(captureAnalyzer.dataset.loaderUrl, {
                method: 'POST', body: payload, headers: {'Accept': 'application/json'}
            });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No fue posible cargar los movimientos.');
            const result = data.result;
            captureLoadTitle.textContent = 'Carga completada';
            const automaticInvoices = Number(result.automaticInvoices) || 0;
            captureLoadStatus.textContent = `${result.loaded} movimientos cargados: ${result.assigned} asignados y ${result.unassigned} sin asignar. ${result.commissions} comisiones por ${invoiceMoney.format(Number(result.commissionTotal) || 0)}. ${automaticInvoices} factura${automaticInvoices === 1 ? '' : 's'} automática${automaticInvoices === 1 ? '' : 's'} generada${automaticInvoices === 1 ? '' : 's'}.`;
            label.textContent = 'Carga completada';
            showToast('Los movimientos se cargaron correctamente.');
            window.setTimeout(() => {
                window.location.assign(`?companies=capture&id=${encodeURIComponent(captureAnalyzer.dataset.companyId)}&capture_id=${encodeURIComponent(result.captureId)}`);
            }, 900);
        } catch (error) {
            captureLoadTitle.textContent = 'No se completó la carga';
            captureLoadStatus.textContent = error instanceof Error ? error.message : 'No fue posible cargar los movimientos.';
            label.textContent = originalLabel;
            loadCaptureButton.disabled = false;
            showToast(captureLoadStatus.textContent);
        }
    };

    captureEditor?.addEventListener('input', () => {
        if (!currentCaptureAnalysis) return;
        resetCaptureResult('El contenido cambió. Analiza nuevamente antes de cargar.');
    });

    document.getElementById('clearCaptureAnalysis')?.addEventListener('click', () => {
        captureEditor.replaceChildren();
        resetCaptureResult();
        captureEditor.focus();
    });

    const openModal = () => {
        backdrop.hidden = false;
        window.requestAnimationFrame(() => backdrop.classList.add('is-visible'));
        (accept.disabled ? cancel : accept).focus();
    };

    const closeModal = () => {
        pendingDocumentSubmitter = null;
        pendingCaptureLoad = null;
        accept.disabled = false;
        backdrop.classList.remove('is-visible');
        window.setTimeout(() => { backdrop.hidden = true; }, 220);
    };

    const clearDetails = () => {
        details.replaceChildren();
        details.hidden = true;
        modal.classList.remove('has-commission-preview');
        accept.textContent = 'Confirmar';
    };

    const renderCommissionPreview = (preview) => {
        details.replaceChildren();
        details.hidden = false;
        modal.classList.add('has-commission-preview');

        const totals = document.createElement('div');
        totals.className = 'commission-preview-totals';
        [
            ['Movimientos', preview.movementCount],
            ['Registros de comisión', preview.commissionCount],
            ['Comisión total', money.format(preview.commissionTotal)]
        ].forEach(([label, value]) => {
            const item = document.createElement('div');
            const small = document.createElement('span');
            const strong = document.createElement('strong');
            small.textContent = label;
            strong.textContent = value;
            item.append(small, strong);
            totals.appendChild(item);
        });
        details.appendChild(totals);

        preview.rows.forEach((row) => {
            const card = document.createElement('article');
            card.className = 'commission-preview-card';
            const heading = document.createElement('div');
            heading.className = 'commission-preview-heading';
            const name = document.createElement('strong');
            name.textContent = `Movimiento #${row.paymentId} → ${row.clientName}`;
            const amount = document.createElement('span');
            amount.textContent = `${row.movementType} · ${money.format(row.amount)}`;
            heading.append(name, amount);
            card.appendChild(heading);

            const credit = document.createElement('p');
            credit.textContent = `Acreditable a la cartera: ${money.format(row.mainCredit)} · Esquema: ${row.scheme}`;
            card.appendChild(credit);

            const list = document.createElement('ul');
            if (row.commissions.length === 0) {
                const item = document.createElement('li');
                item.textContent = 'Este movimiento no genera comisiones.';
                list.appendChild(item);
            } else {
                row.commissions.forEach((commission) => {
                    const item = document.createElement('li');
                    const label = document.createElement('span');
                    const value = document.createElement('strong');
                    label.textContent = `${commission.type} · ${commission.recipientName} (${commission.rate}%)`;
                    value.textContent = money.format(commission.amount);
                    item.append(label, value);
                    list.appendChild(item);
                });
            }
            card.appendChild(list);
            details.appendChild(card);
        });

        if (preview.distributed.length > 0) {
            const heading = document.createElement('h3');
            heading.textContent = 'Total repartido por cartera';
            const list = document.createElement('ul');
            list.className = 'commission-distribution';
            preview.distributed.forEach((recipient) => {
                const item = document.createElement('li');
                const label = document.createElement('span');
                const value = document.createElement('strong');
                label.textContent = recipient.recipientName;
                value.textContent = money.format(recipient.amount);
                item.append(label, value);
                list.appendChild(item);
            });
            details.append(heading, list);
        }
    };

    const renderInvoicePreview = (form) => {
        details.replaceChildren();
        details.hidden = false;
        modal.classList.add('has-commission-preview');

        const totals = document.createElement('div');
        totals.className = 'commission-preview-totals';
        const rows = Array.from(form.querySelectorAll('tr[data-invoice-line]'));
        const amounts = [['Conceptos', rows.length], ['Subtotal', document.getElementById('invoiceSubtotal').textContent],
            ['IVA', document.getElementById('invoiceTax').textContent]];
        if (invoiceRetention.value === 'Si') amounts.push(['Retención', document.getElementById('invoiceRetainedTax').textContent]);
        amounts.push(['Total', document.getElementById('invoiceTotal').textContent]);
        amounts.forEach(([label, value]) => {
            const item = document.createElement('div');
            const small = document.createElement('span');
            const strong = document.createElement('strong');
            small.textContent = label;
            strong.textContent = value;
            item.append(small, strong);
            totals.appendChild(item);
        });
        details.appendChild(totals);

        rows.forEach((row) => {
            const quantity = Number(row.querySelector('[name="quantity[]"]').value) || 0;
            const unitPrice = Number(row.querySelector('[name="unit_price[]"]').value) || 0;
            const taxRate = Number(row.querySelector('[name="tax_rate[]"]').value) || 0;
            const card = document.createElement('article');
            card.className = 'commission-preview-card';
            const heading = document.createElement('div');
            heading.className = 'commission-preview-heading';
            const name = document.createElement('strong');
            name.textContent = row.querySelector('[name="description[]"]').value;
            const amount = document.createElement('span');
            amount.textContent = invoiceMoney.format(quantity * unitPrice);
            heading.append(name, amount);
            const copy = document.createElement('p');
            copy.textContent = `${quantity} × ${invoiceMoney.format(unitPrice)} · IVA ${taxRate}%`;
            card.append(heading, copy);
            details.appendChild(card);
        });
    };

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.confirmed === 'true') {
                delete form.dataset.confirmed;
                return;
            }
            event.preventDefault();
            pendingForm = form;
            clearDetails();
            title.textContent = form.dataset.confirmTitle || 'Confirmar operación';
            message.textContent = form.dataset.confirm || '¿Deseas continuar?';
            if (form.dataset.confirmAccept) accept.textContent = form.dataset.confirmAccept;
            const isInvoiceForm = form.id === 'invoiceForm';
            const isComplementForm = form.id === 'complementForm';
            pendingDocumentSubmitter = isInvoiceForm || isComplementForm ? event.submitter : null;
            if (isInvoiceForm) renderInvoicePreview(form);
            if (isInvoiceForm || isComplementForm) {
                if (pendingDocumentSubmitter?.name === 'stamp_on_save' && pendingDocumentSubmitter.value === '1') {
                    title.textContent = isInvoiceForm ? 'Guardar y timbrar factura' : 'Guardar y timbrar complemento';
                    message.textContent = isInvoiceForm
                        ? 'Al confirmar, se guardará la factura y se solicitará el timbrado fiscal del CFDI.'
                        : 'Al confirmar, se guardará el complemento y se solicitará el timbrado fiscal del CFDI.';
                    accept.textContent = 'Confirmar y timbrar';
                } else if (isInvoiceForm) {
                    accept.textContent = 'Aceptar y guardar';
                }
            }
            openModal();
        });
    });

    document.querySelectorAll('form[data-assignment-batch]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            if (form.dataset.confirmed === 'true') {
                delete form.dataset.confirmed;
                return;
            }
            event.preventDefault();
            const submitter = event.submitter;
            if (submitter) {
                submitter.disabled = true;
                submitter.textContent = 'Calculando comisiones…';
            }
            try {
                const payload = new FormData(form);
                payload.set('action', 'movement_assignment_preview');
                const response = await fetch(form.getAttribute('action') || window.location.href, {
                    method: 'POST', body: payload, headers: {'Accept': 'application/json'}
                });
                const result = await response.json();
                if (!response.ok || !result.ok) {
                    throw new Error(result.message || 'No fue posible calcular las comisiones.');
                }
                pendingForm = form;
                title.textContent = 'Revisar asignación por lote';
                message.textContent = 'Verifica el reparto. Al aceptar se asignarán únicamente los movimientos seleccionados; los demás permanecerán sin cambios.';
                renderCommissionPreview(result.preview);
                accept.textContent = 'Aceptar y asignar';
                openModal();
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'No fue posible calcular las comisiones.');
            } finally {
                if (submitter) {
                    submitter.disabled = false;
                    submitter.textContent = 'Guardar asignaciones seleccionadas';
                }
            }
        });
    });

    cancel.addEventListener('click', () => {
        pendingForm = null;
        closeModal();
        clearDetails();
    });

    accept.addEventListener('click', () => {
        if (pendingCaptureLoad) {
            const save = pendingCaptureLoad;
            closeModal();
            void save();
            return;
        }
        if (!pendingForm) return;
        const form = pendingForm;
        const submitter = pendingDocumentSubmitter?.form === form ? pendingDocumentSubmitter : null;
        pendingForm = null;
        closeModal();
        form.dataset.confirmed = 'true';
        if (submitter) form.requestSubmit(submitter);
        else form.requestSubmit();
    });

    backdrop.addEventListener('click', (event) => {
        if (event.target === backdrop) {
            pendingForm = null;
            closeModal();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !backdrop.hidden) {
            pendingForm = null;
            closeModal();
        }
    });
})();
</script>
<script nonce="<?= e(csp_nonce()) ?>">
(() => {
    const filterButtons = Array.from(document.querySelectorAll('[data-wallet-filter]'));
    const walletCards = Array.from(document.querySelectorAll('.wallet-card[data-wallet-available]'));
    const filterEmpty = document.querySelector('.wallet-filter-empty');
    const walletSearch = document.getElementById('wallet-search');
    const walletSearchResult = document.querySelector('[data-wallet-search-result]');
    const walletHideTimers = new WeakMap();
    if (filterButtons.length && walletCards.length) {
        let activeWalletFilter = 'all';
        const normalizeWalletSearch = (value) => String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLocaleLowerCase('es-MX')
            .trim();
        const setWalletVisibility = (card, visible) => {
            const previousTimer = walletHideTimers.get(card);
            if (previousTimer) window.clearTimeout(previousTimer);
            if (visible) {
                card.hidden = false;
                window.requestAnimationFrame(() => card.classList.remove('is-filtering-out'));
                return;
            }
            if (card.hidden) return;
            card.classList.add('is-filtering-out');
            walletHideTimers.set(card, window.setTimeout(() => {
                card.hidden = true;
                walletHideTimers.delete(card);
            }, 180));
        };
        const applyWalletFilters = () => {
            const query = normalizeWalletSearch(walletSearch?.value);
            let visibleCount = 0;
            walletCards.forEach((card) => {
                const categoryMatches = activeWalletFilter === 'all'
                    || card.dataset[`wallet${activeWalletFilter[0].toUpperCase()}${activeWalletFilter.slice(1)}`] === 'true';
                const textMatches = query === ''
                    || normalizeWalletSearch(card.dataset.walletSearch).includes(query);
                const visible = categoryMatches && textMatches;
                setWalletVisibility(card, visible);
                if (visible) visibleCount++;
            });
            if (filterEmpty) filterEmpty.hidden = visibleCount !== 0;
            if (walletSearchResult) {
                walletSearchResult.textContent = `${visibleCount.toLocaleString('es-MX')} de ${walletCards.length.toLocaleString('es-MX')} carteras visibles`;
            }
        };
        filterButtons.forEach((button) => {
            button.addEventListener('click', () => {
                activeWalletFilter = button.dataset.walletFilter;
                filterButtons.forEach((item) => {
                    const active = item === button;
                    item.classList.toggle('is-active', active);
                    item.setAttribute('aria-pressed', String(active));
                });
                applyWalletFilters();
            });
        });
        walletSearch?.addEventListener('input', applyWalletFilters);
    }

    const movementTypeFilter = document.querySelector('[data-movement-type-filter]');
    const documentFilters = document.querySelectorAll('[data-document-filter]');
    const syncDocumentFiltersWithMovementType = () => {
        const withdrawalsSelected = movementTypeFilter?.value === 'withdrawal';
        documentFilters.forEach((input) => {
            if (input.value === '') {
                if (withdrawalsSelected) input.checked = true;
            } else {
                input.disabled = withdrawalsSelected;
            }
        });
    };
    movementTypeFilter?.addEventListener('change', syncDocumentFiltersWithMovementType);

    documentFilters.forEach((input) => {
        input.addEventListener('change', () => {
            if (movementTypeFilter && input.checked && input.value !== '') {
                movementTypeFilter.value = 'deposit';
            }
            syncDocumentFiltersWithMovementType();
        });
    });
    syncDocumentFiltersWithMovementType();
})();
</script>
<script src="assets/date-display.js"></script>
<script src="<?= e(versioned_asset('assets/ui-motion.js')) ?>"></script>
<script src="assets/movement-highlights.js"></script>
<script src="assets/wallet-balance.js"></script>
<script src="assets/global-search.js"></script>
<script src="<?= e(versioned_asset('assets/chat.js')) ?>"></script>
<script src="assets/company-directory.js"></script>
<script src="<?= e(versioned_asset('assets/searchable-select.js')) ?>"></script>
<?php if ($invoiceListView): ?><script src="<?= e(versioned_asset('assets/invoice-list.js')) ?>"></script><?php endif; ?>
<?php if ($invoiceView === 'desahogo'): ?><script src="<?= e(versioned_asset('assets/invoice-distribution.js')) ?>"></script><?php endif; ?>
<script src="<?= e(versioned_asset('assets/manual-email.js')) ?>"></script>
<?php if ($movementKey === 'notificador'): ?><script src="assets/payment-notifier.js"></script><?php endif; ?>
<script src="<?= e(versioned_asset('assets/transfer.js')) ?>"></script>
<script src="assets/apexcharts.js"></script>
<script src="assets/statistics.js"></script>
<?php if ($catalog && $key === 'usuarios' && $action === 'form'): ?><script src="<?= e(versioned_asset('assets/user-editor.js')) ?>"></script><?php endif; ?>
<?php if ($catalog && $key === 'carteras' && $action === 'form'): ?><script src="<?= e(versioned_asset('assets/wallet-form.js')) ?>"></script><?php endif; ?>
<?php if ($bankingModule): ?><script src="assets/banking-editor.js"></script><?php endif; ?>
<?php if ($securityModule): ?><script src="assets/passkeys.js"></script><?php endif; ?>
</body>
</html>
