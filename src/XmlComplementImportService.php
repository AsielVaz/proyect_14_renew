<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DOMElement;
use DOMXPath;
use PDO;
use RuntimeException;
use Throwable;

final class XmlComplementImportService
{
    public function __construct(private readonly PDO $pdo) {}

    public function parse(string $xml): array
    {
        $document = XmlInvoiceImportService::loadDocument($xml);
        $root = $document->documentElement;
        $version = $root->getAttribute('Version');
        if ($root->localName !== 'Comprobante' || !in_array($version, ['3.3', '4.0'], true)
            || $root->namespaceURI !== 'http://www.sat.gob.mx/cfd/' . $version[0]
            || $root->getAttribute('TipoDeComprobante') !== 'P') {
            throw new RuntimeException('Selecciona un CFDI de recepción de pagos, de tipo P.');
        }

        $data = (new XmlInvoiceImportService($this->pdo))->parseDocument($document);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('cfdi', $root->namespaceURI);
        $xpath->registerNamespace('pagos', $version === '4.0' ? 'http://www.sat.gob.mx/Pagos20' : 'http://www.sat.gob.mx/Pagos');
        $xpath->registerNamespace('tfd', 'http://www.sat.gob.mx/TimbreFiscalDigital');
        $complement = $xpath->query('/cfdi:Comprobante/cfdi:Complemento[pagos:Pagos]')->item(0);
        $stamp = $xpath->query('/cfdi:Comprobante/cfdi:Complemento/tfd:TimbreFiscalDigital')->item(0);
        if (!$complement instanceof DOMElement || !$stamp instanceof DOMElement
            || $data['seal'] === '' || $data['stamp']['sat_seal'] === '' || $data['seal'] !== $data['stamp']['cfd_seal']) {
            throw new RuntimeException('El XML debe contener el complemento de pagos y un timbre con los sellos correspondientes.');
        }

        $payments = [];
        $relations = [];
        $seen = [];
        $totalMxn = 0.0;
        foreach ($xpath->query('./pagos:Pagos/pagos:Pago', $complement) as $payment) {
            $date = self::dateTime($payment->getAttribute('FechaPago'));
            $form = $payment->getAttribute('FormaDePagoP');
            $currency = $payment->getAttribute('MonedaP');
            $amount = self::amount($payment, 'Monto', true);
            if (!preg_match('/^\d{2}$/D', $form) || !preg_match('/^[A-Z]{3}$/D', $currency) || $currency === 'XXX') {
                throw new RuntimeException('Un pago del XML tiene forma de pago o moneda inválida.');
            }
            $rate = $currency === 'MXN' ? 1.0 : self::amount($payment, 'TipoCambioP', true);
            $totalMxn += $amount * $rate;
            $payments[] = ['date' => $date, 'form' => $form, 'currency' => $currency, 'amount' => $amount,
                'operation' => $payment->getAttribute('NumOperacion'), 'account' => $payment->getAttribute('CtaBeneficiario')];

            $documents = $xpath->query('./pagos:DoctoRelacionado', $payment);
            if ($documents->length === 0) {
                throw new RuntimeException('Cada pago debe incluir al menos una factura relacionada.');
            }
            foreach ($documents as $related) {
                $uuid = strtoupper(trim($related->getAttribute('IdDocumento')));
                $installment = $related->getAttribute('NumParcialidad');
                if (!preg_match('/^[0-9A-F]{8}(?:-[0-9A-F]{4}){3}-[0-9A-F]{12}$/D', $uuid)
                    || !ctype_digit($installment) || (int) $installment < 1 || (int) $installment > 2147483647) {
                    throw new RuntimeException('Un documento relacionado tiene UUID o parcialidad inválidos.');
                }
                $key = $uuid . ':' . (int) $installment;
                if (isset($seen[$key])) {
                    throw new RuntimeException('El XML contiene una parcialidad duplicada para el UUID ' . $uuid . '.');
                }
                $seen[$key] = true;
                $documentCurrency = $related->getAttribute('MonedaDR');
                if (!preg_match('/^[A-Z]{3}$/D', $documentCurrency) || $documentCurrency === 'XXX') {
                    throw new RuntimeException('Una factura relacionada tiene una moneda inválida en el XML.');
                }
                $relations[] = ['uuid' => $uuid, 'date' => $date, 'installment' => (int) $installment,
                    'currency' => $documentCurrency,
                    'previous' => self::amount($related, 'ImpSaldoAnt', true),
                    'paid' => self::amount($related, 'ImpPagado', true),
                    'remaining' => self::amount($related, 'ImpSaldoInsoluto')];
            }
        }
        if ($relations === []) {
            throw new RuntimeException('El complemento no contiene pagos con facturas relacionadas.');
        }
        $totals = $xpath->query('./pagos:Pagos/pagos:Totales', $complement)->item(0);
        if ($version === '4.0' && !$totals instanceof DOMElement) {
            throw new RuntimeException('El XML de Pagos 2.0 no contiene el resumen de totales.');
        }
        $data['total_mxn'] = $totals instanceof DOMElement ? self::amount($totals, 'MontoTotalPagos', true) : round($totalMxn, 2);
        $data['issued_at'] = self::dateTime($data['issued_at']);
        $data['stamp']['stamped_at'] = self::dateTime($data['stamp']['stamped_at']);
        $data['complement_xml'] = $document->saveXML($complement);
        $data['payments'] = $payments;
        $data['relations'] = $relations;
        return $data;
    }

    public function inspect(string $xml): array
    {
        return $this->resolve($this->parse($xml));
    }

    private function resolve(array $data, bool $lock = false): array
    {
        // En guardado se bloquean por llave primaria las facturas encontradas en la primera lectura.
        $values = $lock
            ? array_column(array_column($data['relations'], 'invoice'), 'id')
            : array_column($data['relations'], 'uuid');
        $values = array_values(array_unique($values));
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $lookup = $lock ? 'f.id' : 'UPPER(TRIM(f.uuid))';
        $query = $this->pdo->prepare("SELECT f.id, f.uuid, f.nombre AS client_id, f.razon AS company_id,
                cc.id AS receiver_id, c.nombre AS client, e.razon AS company,
                e.rfc AS issuer_rfc, cc.rfc AS receiver_rfc, f.metodo_pago, f.folio, f.serie
            FROM facturas f
            LEFT JOIN empresas e ON e.id = f.razon
            LEFT JOIN clientes c ON c.id = f.nombre
            LEFT JOIN claves_cortas cc ON cc.id = f.id_clave_corta
            WHERE {$lookup} IN ({$placeholders}) ORDER BY f.id" . ($lock ? ' FOR UPDATE' : ''));
        $query->execute($values);
        $matches = [];
        foreach ($query->fetchAll() as $invoice) {
            $matches[strtoupper(trim($invoice['uuid']))][] = $invoice;
        }

        $issues = [];
        $companies = $clients = [];
        foreach ($data['relations'] as &$relation) {
            $candidates = $matches[$relation['uuid']] ?? [];
            $invoice = count($candidates) === 1 ? $candidates[0] : null;
            $issue = match (true) {
                $candidates === [] => 'La factura aún no está registrada.',
                $invoice === null => 'Hay más de una factura con este UUID.',
                (int) $invoice['metodo_pago'] !== 2 => 'La factura relacionada debe ser PPD.',
                self::rfc($invoice['issuer_rfc']) !== $data['issuer']['rfc'] => 'El RFC emisor no coincide.',
                self::rfc($invoice['receiver_rfc']) !== $data['receiver']['rfc'] => 'El RFC receptor no coincide.',
                (int) $invoice['client_id'] <= 0 || $invoice['client'] === null => 'La factura no tiene una cartera válida.',
                default => null,
            };
            $relation['invoice'] = $invoice;
            $relation['issue'] = $issue;
            if ($issue !== null) {
                $issues[] = $relation['uuid'] . ' · ' . $issue;
            } else {
                $companies[(int) $invoice['company_id']] = true;
                $clients[(int) $invoice['client_id']] = true;
            }
        }
        unset($relation);
        if (count($companies) > 1 || count($clients) > 1) {
            $issues[] = 'Las facturas están en distintas empresas o carteras. El sistema requiere una sola empresa y cartera por complemento.';
        }
        $duplicate = $this->pdo->prepare('SELECT id FROM facturas_complementos WHERE UPPER(TRIM(uuid)) = :uuid LIMIT 1');
        $duplicate->execute(['uuid' => $data['stamp']['uuid']]);
        if ($duplicate->fetchColumn() !== false) {
            $issues[] = 'Este UUID de complemento ya está registrado.';
        }
        $data['issues'] = array_values(array_unique($issues));
        return $data;
    }

    public function save(string $xml, int $operatorId): int
    {
        if ($operatorId <= 0) {
            throw new RuntimeException('La sesión autenticada no es válida.');
        }
        $data = $this->parse($xml);
        $lockName = 's14:xml-complement:' . $data['stamp']['uuid'];
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $lock->execute(['lock_name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Este complemento se está importando en otra solicitud.');
        }

        $startedTransaction = false;
        try {
            $data = $this->resolve($data);
            if ($data['issues'] !== []) {
                throw new RuntimeException($data['issues'][0]);
            }
            $this->pdo->beginTransaction();
            $startedTransaction = true;
            $data = $this->resolve($data, true);
            if ($data['issues'] !== []) {
                throw new RuntimeException($data['issues'][0]);
            }
            $invoice = $data['relations'][0]['invoice'];
            $payment = $data['payments'][0];
            $singlePayment = count($data['payments']) === 1;
            $formId = null;
            if (count(array_unique(array_column($data['payments'], 'form'))) === 1) {
                $form = $this->pdo->prepare('SELECT id FROM formas_pago WHERE clave = :code ORDER BY id LIMIT 1');
                $form->execute(['code' => ltrim($payment['form'], '0')]);
                $formId = $form->fetchColumn() ?: null;
            }
            $use = $this->pdo->prepare('SELECT id FROM catalogo_usos_cfdi WHERE cod_sat = :code LIMIT 1');
            $use->execute(['code' => $data['receiver']['cfdi_use']]);
            $currency = $this->pdo->query("SELECT id FROM catalogo_monedas WHERE clave_moneda = 'MXN' LIMIT 1")->fetchColumn();
            $stamp = $data['stamp'];
            $insert = $this->pdo->prepare("INSERT INTO facturas_complementos
                (fecha, nombre, razon, empresa, id_clave_corta, metodo_pago, forma_pago, moneda, tipo_factura,
                 tipo_comprobante, uso_cfdi, estatus_cert, factura_manual, status, token, total_factura, fecha_pago,
                 num_operacion, cta_beneficiario, folio, serie, uuid, fecha_timbrado, hora_timbrado, sello_cfd,
                 num_certificado, certificado_fact, num_certificado_sat, sello_sat, complemento, xml_firmado)
                VALUES (:issued, :client, :company, :company_legacy, :receiver, 1, :form, :currency, 'P',
                 'P', :use, 'Timbrada', 1, 'Timbrada', :token, :total, :paid_at,
                 :operation, :account, :folio, :series, :uuid, :stamp_date, :stamp_time, :cfd_seal,
                 :certificate_number, :certificate, :sat_certificate, :sat_seal, :complement, :xml)");
            $insert->execute([
                'issued' => substr($data['issued_at'], 0, 10), 'client' => $invoice['client_id'],
                'company' => $invoice['company_id'], 'company_legacy' => $invoice['company_id'], 'receiver' => $invoice['receiver_id'],
                'form' => $formId, 'currency' => $currency ?: null, 'use' => $use->fetchColumn() ?: null,
                'token' => bin2hex(random_bytes(20)), 'total' => $data['total_mxn'], 'paid_at' => $payment['date'],
                'operation' => $singlePayment ? (mb_substr($payment['operation'], 0, 100) ?: null) : null,
                'account' => $singlePayment ? (mb_substr($payment['account'], 0, 100) ?: null) : null,
                'folio' => ctype_digit($data['folio']) && (int) $data['folio'] <= 2147483647 ? (int) $data['folio'] : null,
                'series' => mb_substr($data['series'], 0, 10), 'uuid' => $stamp['uuid'],
                'stamp_date' => substr($stamp['stamped_at'], 0, 10), 'stamp_time' => substr($stamp['stamped_at'], 11),
                'cfd_seal' => $stamp['cfd_seal'], 'certificate_number' => $data['certificate_number'],
                'certificate' => $data['certificate'], 'sat_certificate' => $stamp['sat_certificate'],
                'sat_seal' => $stamp['sat_seal'], 'complement' => $data['complement_xml'], 'xml' => $xml,
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $relate = $this->pdo->prepare('INSERT INTO facturar_rel_complementos
                (id_complemento, id_factura, uuid_rel, monto, num_pago, saldo, restante, folio, serie, fecha_pago)
                VALUES (:complement, :invoice, :uuid, :paid, :installment, :previous, :remaining, :folio, :series, :paid_at)');
            foreach ($data['relations'] as $relation) {
                $relate->execute([
                    'complement' => $id, 'invoice' => $relation['invoice']['id'], 'uuid' => $relation['uuid'],
                    'paid' => $relation['paid'], 'installment' => $relation['installment'], 'previous' => $relation['previous'],
                    'remaining' => $relation['remaining'], 'folio' => (int) $relation['invoice']['folio'],
                    'series' => (string) $relation['invoice']['serie'], 'paid_at' => $relation['date'],
                ]);
            }
            GeneralLog::record($this->pdo, $operatorId, 'Dev / Carga de complementos XML', 'Importó el complemento #' . $id . '.');
            $this->pdo->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    private static function amount(DOMElement $element, string $field, bool $positive = false): float
    {
        $value = $element->getAttribute($field);
        if (!preg_match('/^\d+(?:\.\d+)?$/D', $value) || !is_finite((float) $value) || ($positive && (float) $value <= 0)) {
            throw new RuntimeException('El XML contiene un importe inválido en ' . $field . '.');
        }
        return (float) $value;
    }

    private static function dateTime(string $value): string
    {
        $value = str_replace('T', ' ', $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new RuntimeException('El XML contiene una fecha u hora inválida.');
        }
        return $value;
    }

    private static function rfc(?string $value): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $value) ?? '');
    }
}
