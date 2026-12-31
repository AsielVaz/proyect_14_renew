<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class InvoiceXmlSource
{
    public static function request(int $invoiceId, bool $preliminary): object
    {
        $url = $preliminary
            ? 'https://ultra.sistema14.com/api/xml/sinfirma/XML-factura-' . $invoiceId . '.xml'
            : 'https://ultra.sistema14.com/api/gateWayFactura.php?factura=' . $invoiceId;
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/xml, text/xml;q=0.9, */*;q=0.2'],
            CURLOPT_USERAGENT => 'Sistema14-InvoiceMailer/1.0',
        ]);
        return $handle;
    }

    /** Recupera los XML faltantes de un bloque de facturas ya autorizadas. */
    public static function forArchive(array $invoices): array
    {
        $documents = [];
        $missing = [];
        foreach ($invoices as $invoice) {
            $id = (int) $invoice['id'];
            $uuid = trim((string) $invoice['uuid']);
            $stored = (string) $invoice['xml_firmado'];
            if ($uuid !== '' && self::matches($stored, $uuid)) {
                $documents[$id] = $stored;
            } else {
                $missing[$id] = $uuid;
            }
        }
        if ($missing === []) return $documents;
        if (!function_exists('curl_multi_init')) {
            throw new RuntimeException('Se necesita cURL para obtener los XML que no están guardados localmente.');
        }

        $batch = curl_multi_init();
        $handles = [];
        try {
            foreach ($missing as $id => $uuid) {
                $handles[$id] = self::request($id, $uuid === '');
                curl_multi_add_handle($batch, $handles[$id]);
            }
            do {
                $code = curl_multi_exec($batch, $running);
                if ($running && $code === CURLM_OK && curl_multi_select($batch, 0.2) === -1) {
                    usleep(10000);
                }
            } while ($running && $code === CURLM_OK);

            foreach ($handles as $id => $handle) {
                $xml = (string) curl_multi_getcontent($handle);
                if ((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200 || !self::matches($xml, $missing[$id])) {
                    throw new RuntimeException("No se pudo obtener el XML de la factura #{$id}. Reintenta o quítala de la selección.");
                }
                $documents[$id] = $xml;
            }
        } finally {
            foreach ($handles as $handle) curl_multi_remove_handle($batch, $handle);
        }
        return $documents;
    }

    private static function matches(string $bytes, string $uuid): bool
    {
        if ($bytes === '') return false;
        try {
            $xml = XmlInvoiceImportService::loadDocument($bytes);
        } catch (RuntimeException) {
            return false;
        }
        if ($xml->documentElement->localName !== 'Comprobante') return false;
        $stamp = $xml->getElementsByTagNameNS('*', 'TimbreFiscalDigital')->item(0);
        return $uuid === '' ? $stamp === null : strcasecmp($stamp?->getAttribute('UUID') ?? '', $uuid) === 0;
    }
}
