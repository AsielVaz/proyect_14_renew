<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class FiscalDocumentService
{
    private const API_BASE = 'https://ultra.sistema14.com/api';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function stampInvoice(int $id, int $operatorId): string
    {
        $this->prepareLongRunningStamp();
        $this->assertInvoice($id, false);
        $response = $this->post('/apiFactura.php', [
            'accion' => 'facturar', 'id' => $id, 'usuario' => $operatorId,
            'nota' => 'Timbrado desde Sistema 14',
            'skip_automatic_email' => '1',
        ], invoiceStamp: true);
        $this->assertRemoteSuccess($response, 'No fue posible timbrar la factura.');
        return (string) ($response['mensaje'] ?? $response['message'] ?? 'La factura fue enviada a timbrado.');
    }

    public function resendInvoice(int $id): string
    {
        $this->assertInvoice($id, true);
        $response = $this->post('/apiFactura.php', ['accion' => 'reenviar', 'id' => $id]);
        $this->assertRemoteSuccess($response, 'No fue posible reenviar la factura.');
        return (string) ($response['message'] ?? $response['mensaje'] ?? 'La factura fue reenviada.');
    }

    public function stampComplement(int $id, string $treatment): string
    {
        $this->prepareLongRunningStamp();
        $this->assertComplement($id, false);
        $action = match ($treatment) {
            'T' => 'timbrar',
            'T0' => 'timbrarTcero',
            'SV' => 'timbrarSinIva',
            default => throw new RuntimeException('Selecciona un tratamiento fiscal disponible para timbrar.'),
        };
        $response = $this->post('/apiComplementos.php', ['accion' => $action, 'id' => $id]);
        $this->assertRemoteSuccess($response, 'No fue posible timbrar el complemento.');
        return (string) ($response['message'] ?? $response['mensaje'] ?? 'El complemento fue enviado a timbrado.');
    }

    public function resendComplement(int $id): string
    {
        $this->assertComplement($id, true);
        $response = $this->post('/apiComplementos.php', ['accion' => 'reenviar', 'id' => $id]);
        $this->assertRemoteSuccess($response, 'No fue posible reenviar el complemento.');
        return (string) ($response['message'] ?? $response['mensaje'] ?? 'El complemento fue reenviado.');
    }

    private function assertInvoice(int $id, bool $mustBeStamped): void
    {
        $query = $this->pdo->prepare('SELECT uuid, nombre AS client_id, usuario_crea, cuadrado FROM facturas WHERE id = :id');
        $query->execute(['id' => $id]);
        $invoice = $query->fetch();
        if (!$invoice) throw new RuntimeException('La factura solicitada no existe.');
        if (InvoiceDistributionService::pending($invoice)) {
            throw new RuntimeException('El desahogo sigue pendiente. Espera a que se procesen los conceptos reales.');
        }
        $stamped = trim((string) $invoice['uuid']) !== '';
        if ($mustBeStamped && !$stamped) throw new RuntimeException('La factura todavía no está timbrada.');
        if (!$mustBeStamped && $stamped) throw new RuntimeException('La factura ya fue timbrada anteriormente.');
    }

    private function assertComplement(int $id, bool $mustBeStamped): void
    {
        $query = $this->pdo->prepare('SELECT uuid FROM facturas_complementos WHERE id = :id');
        $query->execute(['id' => $id]);
        $uuid = $query->fetchColumn();
        if ($uuid === false) throw new RuntimeException('El complemento solicitado no existe.');
        $stamped = trim((string) $uuid) !== '';
        if ($mustBeStamped && !$stamped) throw new RuntimeException('El complemento todavía no está timbrado.');
        if (!$mustBeStamped && $stamped) throw new RuntimeException('El complemento ya fue timbrado anteriormente.');
    }

    private function post(string $path, array $fields, bool $invoiceStamp = false): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('La extensión cURL es necesaria para comunicarse con el servicio fiscal.');
        }
        $handle = curl_init(self::API_BASE . $path);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            // El PAC puede tardar mientras procesa y firma el CFDI. Cero indica
            // que cURL no debe cancelar la conexión por límite de tiempo.
            CURLOPT_CONNECTTIMEOUT => 0,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'Sistema14/1.0',
        ]);
        $body = curl_exec($handle);
        $this->refreshSessionActivity();
        if ($body === false) {
            $message = curl_error($handle);
            curl_close($handle);
            throw new RuntimeException('No fue posible conectar con el servicio fiscal: ' . $message);
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $body = trim((string) $body);
        $data = $this->extractRemoteResult($body);
        if ($invoiceStamp && !$this->invoiceStampSucceeded($status, $data)) {
            throw new RuntimeException($this->invoiceStampDiagnostic($status, $data, $body));
        }
        if (($status < 200 || $status >= 300) && !($data['useful_result'] ?? false)) {
            throw new RuntimeException('El servicio fiscal devolvió una respuesta no válida.');
        }
        if (!is_array($data)) {
            throw new RuntimeException('El servicio fiscal devolvió una respuesta no válida.');
        }
        return $data;
    }

    private function invoiceStampSucceeded(int $status, ?array $data): bool
    {
        if ($data['useful_result'] ?? false) return true;
        $result = $data['status'] ?? $data['estatus'] ?? '';
        return $status >= 200 && $status < 300 && is_scalar($result)
            && in_array(strtolower(trim((string) $result)), ['success', 'ok'], true);
    }

    private function invoiceStampDiagnostic(int $status, ?array $data, string $body): string
    {
        $result = $data['status'] ?? $data['estatus'] ?? '';
        $knownError = is_scalar($result) && in_array(strtolower(trim((string) $result)), ['error', 'failed', 'failure'], true);
        $lines = [$knownError ? 'El servicio fiscal rechazó el timbrado.' : 'El servicio fiscal devolvió una respuesta que el sistema no pudo interpretar.'];
        $lines[] = 'HTTP ' . $status . ' · ' . strlen($body) . ' bytes de respuesta.';
        $code = $data['codigo'] ?? $data['Codigo'] ?? $data['code'] ?? null;
        if (is_scalar($code) && preg_match('/^[A-Z0-9_-]{1,24}$/iD', (string) $code)) {
            $lines[] = 'Código fiscal: ' . $code;
        }
        foreach (['message', 'mensaje', 'Mensaje', 'subMensaje', 'error'] as $key) {
            $message = self::safeInvoiceStampDiagnostic($data[$key] ?? null);
            if ($message !== '' && !in_array($message, $lines, true)) $lines[] = $message;
        }
        if ($data === null && ($message = self::safeInvoiceStampDiagnostic($body)) !== '') {
            $lines[] = $message;
        }
        return implode("\n", $lines);
    }

    private static function safeInvoiceStampDiagnostic(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 1200
            || preg_match('~[<>{}\[\]]|https?://|(?:SELECT|INSERT INTO|UPDATE|DELETE FROM)\s|SQLSTATE|stack trace|(?:password|contrase[ñn]a|token|api[_ -]?key|authorization|secret|sello|certificado|clave privada|cookie)\s*[:=]|\b[A-Z]{3,4}\d{6}[A-Z0-9]{3}\b|[A-Z0-9+/]{40,}~iu', $value) !== 0) {
            return '';
        }
        return trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '');
    }

    private function prepareLongRunningStamp(): void
    {
        ignore_user_abort(true);
        @set_time_limit(0);
        $this->refreshSessionActivity();
    }

    private function refreshSessionActivity(): void
    {
        if (is_array($_SESSION['auth_user'] ?? null)) {
            $_SESSION['auth_user']['last_activity'] = time();
        }
    }

    private function extractRemoteResult(string $body): ?array
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            return $this->normalizeRemoteResult($decoded);
        }

        // Algunas respuestas del servicio fiscal mezclan cálculos, URLs, SQL y hasta
        // errores PHP después de un JSON válido. Se extraen objetos JSON completos
        // sin depender de que estén al inicio o al final de la respuesta.
        $failure = null;
        if (preg_match_all('/\{(?:[^{}"]|"(?:\\\\.|[^"\\\\])*")*\}/s', $body, $matches)) {
            foreach ($matches[0] as $candidate) {
                $decoded = json_decode($candidate, true);
                if (is_array($decoded) && $this->hasRemoteSignal($decoded)) {
                    $normalized = $this->normalizeRemoteResult($decoded);
                    if (($normalized['status'] ?? '') !== 'error') {
                        return $normalized;
                    }
                    $failure = $normalized;
                }
            }
        }

        // El timbrado puede haber terminado y actualizado la factura antes de que
        // falle una tarea secundaria, como la generación del PDF. Un UUID fiscal
        // explícito es evidencia suficiente para no reportar un falso negativo.
        if (preg_match('/\buuid\s*=\s*["\']([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})["\']/i', $body, $match)
            || preg_match('/"DatoAdicional"\s*:\s*"([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})"/i', $body, $match)) {
            return [
                'status' => 'success',
                'uuid' => strtoupper($match[1]),
                'useful_result' => true,
                'message' => 'El documento fue timbrado correctamente. UUID: ' . strtoupper($match[1]),
            ];
        }
        return $failure;
    }

    private function hasRemoteSignal(array $response): bool
    {
        return array_key_exists('Respuesta', $response)
            || array_key_exists('respuesta', $response)
            || array_key_exists('status', $response)
            || array_key_exists('estatus', $response)
            || array_key_exists('uuid', $response)
            || array_key_exists('DatoAdicional', $response)
            || array_key_exists('datoAdicional', $response);
    }

    private function normalizeRemoteResult(array $response): array
    {
        $answer = $response['Respuesta'] ?? $response['respuesta'] ?? null;
        $uuid = '';
        foreach ([$response['DatoAdicional'] ?? $response['datoAdicional'] ?? null, $response['uuid'] ?? null] as $candidate) {
            if (is_string($candidate) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', trim($candidate))) {
                $uuid = strtoupper(trim($candidate));
                break;
            }
        }
        $normalizedAnswer = is_scalar($answer) ? strtolower((string) $answer) : '';
        if ($answer === true || in_array($normalizedAnswer, ['1', 'true'], true) || $uuid !== '') {
            $response['status'] = 'success';
            $response['useful_result'] = true;
            if ($uuid !== '') {
                $response['uuid'] = $uuid;
            }
        } elseif ($answer === false || in_array($normalizedAnswer, ['0', 'false'], true)) {
            $response['status'] = 'error';
        }
        return $response;
    }

    private function assertRemoteSuccess(array $response, string $fallback): void
    {
        $status = strtolower((string) ($response['status'] ?? $response['estatus'] ?? 'success'));
        if (in_array($status, ['error', 'failed', 'failure'], true)) {
            throw new RuntimeException(trim((string) ($response['message'] ?? $response['mensaje'] ?? $response['Mensaje'] ?? '')) ?: $fallback);
        }
    }
}
