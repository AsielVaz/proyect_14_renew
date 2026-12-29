<?php

declare(strict_types=1);

namespace App;

final class BillingEmailTemplate
{
    // Fondo exterior, papel, texto, acento y recuadro de importe de cada plantilla.
    private const COLORS = [
        'codigo'      => ['#ececec', '#ffffff', '#171717', '#222222', '#f2f2f2'],
        'fapa'        => ['#f1f4f8', '#ffffff', '#152441', '#ba2312', '#f2f5fa'],
        'delment'     => ['#eef2ff', '#ffffff', '#1e1b4b', '#5732bd', '#f5f3ff'],
        'edworld'     => ['#edf0f3', '#ffffff', '#0d1b2e', '#83601b', '#f8f5ed'],
        'picamue'     => ['#e2d7c7', '#fffaf2', '#3a2028', '#5c2d4a', '#f4ecdf'],
        'kulindra'    => ['#242424', '#f5f3f0', '#1e1e1e', '#9a3b0d', '#ffffff'],
        'enclenci'    => ['#e8edf2', '#ffffff', '#0a2540', '#155b88', '#edf5fb'],
        'toki'        => ['#dde8dc', '#ffffff', '#1b4332', '#256346', '#edf7ef'],
        'redtrade'    => ['#0d0d0d', '#161616', '#f8f8f8', '#ff8088', '#252525'],
        'agrocompost' => ['#f2f5ec', '#ffffff', '#17452b', '#126235', '#f2f6e8'],
        'z4'          => ['#ded1b8', '#fffaf0', '#3c331d', '#3a5a2a', '#f5edd8'],
        'vostokoff'   => ['#e9eef4', '#ffffff', '#051e35', '#115880', '#eaf4fa'],
        'maguire'     => ['#e9e9e9', '#ffffff', '#1a1a1a', '#864108', '#fff5df'],
        'marcaviva'   => ['#efeee9', '#ffffff', '#0f0f0f', '#ae173a', '#fff0ed'],
        'vistalomas'  => ['#faf7ef', '#ffffff', '#462c1b', '#895307', '#fff6e4'],
        'umbrella'    => ['#0b0c0e', '#17191e', '#f5f5f5', '#e0c38a', '#25282f'],
        'caudal'      => ['#f4f4f4', '#ffffff', '#0f2b46', '#765616', '#f8f5ee'],
    ];

    public static function invoice(array $invoice, string $folio): array
    {
        return self::render($invoice, $folio, false);
    }

    public static function complement(array $complement, string $folio): array
    {
        return self::render($complement, $folio, true);
    }

    private static function render(array $document, string $folio, bool $payment): array
    {
        $type = $payment ? 'Complemento de pago' : 'Factura';
        $title = $type . ' ' . $folio;
        $company = BillingEmailSender::name($document['empresa'] ?? null);
        $receiver = trim((string) ($document['receptor'] ?? '')) ?: (trim((string) ($document['cliente'] ?? '')) ?: 'Cliente');
        $uuid = strtoupper(trim((string) ($document['uuid'] ?? '')));
        $amount = '$' . number_format((float) ($document[$payment ? 'total_factura' : 'total_iva'] ?? 0), 2);
        $label = $payment ? 'Monto del pago' : 'Total de la factura';
        $status = $uuid !== '' ? 'CFDI timbrado' : 'Vista previa sin timbrar';
        $intro = $payment ? 'Te enviamos el complemento de pago emitido por' : 'Te enviamos la factura emitida por';
        if ($uuid === '') $intro = 'Te enviamos la vista previa de la factura de';
        $period = str_ends_with($receiver, '.') ? '' : '.';
        $files = $uuid !== '' ? 'Se adjuntan el PDF y el XML timbrado.' : 'Se adjunta únicamente la vista previa en PDF.';
        $date = $payment ? self::paymentDate($document['fecha_pago'] ?? '') : '';

        $lines = [$title, 'Emisor: ' . $company, 'Receptor: ' . $receiver, $label . ': ' . $amount];
        if ($date !== '') $lines[] = 'Fecha de pago: ' . $date;
        $lines[] = $uuid === '' ? $status : 'UUID: ' . $uuid;
        $text = implode("\n", $lines) . "\n\n" . $files;

        $key = CompanyEmailTemplates::forIssuer($document);
        [$background, $paper, $ink, $accent, $panel] = self::COLORS[$key] ??
            ['#eef1f5', '#ffffff', '#172033', '#294f77', '#f1f5f9'];
        $header = self::header($key);
        $font = in_array($key, ['z4', 'vistalomas', 'caudal', 'enclenci'], true)
            ? 'Georgia,serif' : 'Arial,Helvetica,sans-serif';
        $company = self::escape($company);
        $receiver = self::escape($receiver);
        $title = self::escape($title);
        $folio = self::escape($folio);
        $dateCell = $date === '' ? '' : '<td class="payment-date" style="text-align:right;padding:18px 20px">
            <div style="font-size:13px;margin-bottom:5px">Fecha de pago</div>
            <strong style="font-size:17px">' . $date . '</strong></td>';
        $uuidLine = $uuid === '' ? '' : '<p style="margin:20px 0 0;font-size:13px;line-height:1.6">
            <strong>UUID</strong><br><span style="font-family:Consolas,monospace;overflow-wrap:anywhere;word-break:break-all">'
            . self::escape($uuid) . '</span></p>';
        $html = <<<HTML
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>$title — $company</title>
<style>
.brand img{max-width:100%;height:auto}
.brand a{color:inherit}
.brand-delment img{height:auto!important}
@media(max-width:640px){
    .outer{padding:12px!important}.content{padding:24px 20px!important}
    .brand td{padding-left:10px!important;padding-right:10px!important}
    .brand img{max-width:112px!important}.brand-kulindra td[align=right],.brand-delment td[align=right]{display:none!important}
    .brand-redtrade td{padding-left:6px!important;padding-right:6px!important}
    .brand-caudal td{display:block;text-align:center!important}.brand-caudal img{margin:0 auto 12px}
    .brand-agrocompost td,.brand-z4 td{padding-left:2px!important;padding-right:2px!important}
    .brand-agrocompost p{font-size:19px!important;letter-spacing:1px!important}
    .totals td{display:block;text-align:left!important;padding:14px 16px!important}
    .totals .payment-date{padding-top:0!important}
}
</style></head>
<body style="margin:0;padding:0;background:$background;color:$ink;font-family:Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:$background">
<tr><td class="outer" align="center" style="padding:28px 16px">
<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="width:100%;max-width:600px;background:$paper;color:$ink;text-align:left;table-layout:fixed;overflow-wrap:anywhere">
$header
<tr><td class="content" style="padding:32px 36px;border-bottom:4px solid $accent">
<p style="margin:0 0 8px;font-size:12px;font-weight:bold;letter-spacing:1.5px;text-transform:uppercase;color:$accent">$status</p>
<h1 style="margin:0 0 22px;font:700 26px/1.25 $font">$type <span style="display:inline-block;max-width:100%">$folio</span></h1>
<p style="margin:0 0 22px;line-height:1.6;font-size:15px">$intro <strong>$company</strong> a nombre de <strong>$receiver</strong>$period</p>
<table role="presentation" class="totals" cellspacing="0" cellpadding="0" width="100%" style="background:$panel;color:$ink;border-left:4px solid $accent">
<tr><td style="padding:18px 20px"><div style="font-size:13px;margin-bottom:5px">$label</div>
<strong style="font-size:23px">$amount</strong></td>$dateCell</tr></table>
$uuidLine
<p style="margin:22px 0 0;font-size:14px;line-height:1.5">$files</p>
</td></tr></table></td></tr></table></body></html>
HTML;
        return ['html' => $html, 'text' => $text];
    }

    private static function header(?string $key): string
    {
        if ($key === null) return '';
        CompanyEmailTemplates::load();
        $template = CompanyEmailTemplates::COMPANIES[$key]['template'];
        if (!function_exists($template)) return '';
        // La plantilla de presupuesto aporta su identidad, sin la sección de ventas.
        $header = $template('', soloEncabezado: true);
        $header = match ($key) {
            'fapa' => self::logoRow($header, '#ffffff', '#14243b', 'center'),
            'picamue' => self::logoRow($header, '#f5f0e8', '#5c2d4a'),
            'enclenci' => self::logoRow($header, '#0a2540', '#ffffff'),
            'toki' => self::logoRow($header, '#1b4332', '#ffffff'),
            'vostokoff' => self::logoRow($header, '#051e35', '#ffffff'),
            'marcaviva' => '<tr><td><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $header
                . '</table></td></tr>' . self::logoRow('<strong style="font-size:26px">MARCA <span style="color:#ff7189">VIVA</span></strong>', '#0f0f0f', '#ffffff'),
            'vistalomas' => self::logoRow('<strong style="font: bold 28px Georgia,serif">Vista Lomas</strong>' . $header, '#fffdf8', '#462c1b', 'center'),
            default => $header,
        };
        return '<tr><td class="brand brand-' . $key . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . $header . '</table></td></tr>';
    }

    private static function logoRow(string $content, string $background, string $color, string $align = 'left'): string
    {
        return '<tr><td align="' . $align . '" style="padding:24px 36px;background:' . $background . ';color:' . $color . '">'
            . $content . '</td></tr>';
    }

    private static function paymentDate(string $value): string
    {
        $day = substr(trim($value), 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        return $date && $date->format('Y-m-d') === $day ? $date->format('d/m/Y') : '';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
