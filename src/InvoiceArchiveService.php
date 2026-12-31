<?php

declare(strict_types=1);

namespace App;

use RuntimeException;
use ZipArchive;

final class InvoiceArchiveService
{
    public const MAX_INVOICES = 100;

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly PdfDocumentService $pdf,
    ) {}

    public function write(string $path, array $selection, int $operatorId, ?int $createdBy = null, ?int $companyId = null): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('El servidor necesita la extensión ZIP de PHP para descargar facturas.');
        }
        if (!$selection || count($selection) > self::MAX_INVOICES) {
            throw new RuntimeException('Selecciona entre 1 y ' . self::MAX_INVOICES . ' facturas.');
        }
        $ids = [];
        foreach ($selection as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) throw new RuntimeException('La selección de facturas no es válida.');
            $ids[$id] = $id;
        }
        $rows = $this->invoices->archiveRows($ids, $operatorId, $createdBy, $companyId);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo ZIP.');
        }

        // ZipArchive lee los archivos al cerrar. Mantenerlos en disco evita acumular todos los PDF en memoria.
        $files = [];
        try {
            foreach (array_chunk($rows, 5) as $batch) {
                $xml = InvoiceXmlSource::forArchive($batch);
                foreach ($batch as $row) {
                    $id = (int) $row['id'];
                    $folio = trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $row['serie'] . $row['folio']), '-');
                    $name = 'Factura-' . $id . ($folio !== '' ? '-' . substr($folio, 0, 80) : '');
                    if (trim((string) $row['uuid']) === '') $name .= '-PREVIO';
                    $pdf = $this->pdf->invoice($id);
                    if (!str_starts_with($pdf['bytes'], '%PDF-')) {
                        throw new RuntimeException("No se pudo generar el PDF de la factura #{$id}.");
                    }
                    foreach (['xml' => $xml[$id], 'pdf' => $pdf['bytes']] as $extension => $bytes) {
                        $file = tmpfile();
                        if (!$file || fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)
                            || !$zip->addFile(stream_get_meta_data($file)['uri'], "{$name}.{$extension}")) {
                            throw new RuntimeException("No se pudo agregar la factura #{$id} al ZIP.");
                        }
                        $files[] = $file;
                    }
                }
            }
            if (!$zip->close()) throw new RuntimeException('No se pudo completar el ZIP de facturas.');
        } finally {
            unset($zip);
            foreach ($files as $file) fclose($file);
        }
    }
}
