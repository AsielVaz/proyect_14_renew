<?php

declare(strict_types=1);

namespace App;

final class CompanyEmailTemplates
{
    public const COMPANIES = [
        'codigo' => ['name' => 'Código & Chips', 'email' => 'sales@codigoychips.com', 'template' => 'generaCorreoCodigo'],
        'fapa' => ['name' => 'Fapa', 'email' => 'presupuestos@fapa.mx', 'template' => 'generarCorreoFapa'],
        'delment' => ['name' => 'Delment Trading', 'email' => 'cotizaciones@delment-trading.com', 'template' => 'generaCorreoDelment'],
        'edworld' => ['name' => 'Edworld', 'email' => 'comercial@edworld.mx', 'template' => 'generaCorreoEdworld'],
        'picamue' => ['name' => 'Picamue', 'email' => 'ofertas@picamue.com', 'template' => 'generaCorreoPicamue'],
        'kulindra' => ['name' => 'Kulindra', 'email' => 'venta@kulindra.com', 'template' => 'generaCorreokulindra'],
        'enclenci' => ['name' => 'Enclenci', 'email' => 'ventas@enclenci.com', 'template' => 'generaCorreEnclenci'],
        'toki' => ['name' => 'Tokidoki Mick', 'email' => 'asesor@tokidoki-mick.com', 'template' => 'generaCorreoToki'],
        'redtrade' => ['name' => 'Redtrade', 'email' => 'ofertas@redtrade.mx', 'template' => 'generaCorreoRedTrade'],
        'agrocompost' => ['name' => 'Grupo Agrocompost', 'email' => 'ventas@grupoagrocompost.com', 'template' => 'generaCorreoAgro'],
        'z4' => ['name' => 'Agropecuaria Z4', 'email' => 'presupuestos@agropecuaria-z4.com', 'template' => 'generaCorreoZ4'],
        'vostokoff' => ['name' => 'Vostokoff', 'email' => 'ventas@vostokoff.com', 'template' => 'generaCorreoVos'],
        'maguire' => ['name' => 'Maguire', 'email' => 'pedidos@maguire.mx', 'template' => 'generaCorreoMaguire'],
        'marcaviva' => ['name' => 'Marca Viva', 'email' => 'cotizaciones@marcaviva.mx', 'template' => 'generaCorreMarcaViva'],
        'vistalomas' => ['name' => 'Banquetes Vistalomas', 'email' => 'ventas@banquetesvistalomas.com', 'template' => 'generaCorreoVistalomas'],
        'umbrella' => ['name' => 'Comercial Umbrella', 'email' => 'sales@comercialumbrella.com', 'template' => 'generaCorreoUmbrella'],
        'caudal' => ['name' => 'Caudal Legal', 'email' => 'presupuestos@caudallegal.com', 'template' => 'generaCorreoCaudal'],
    ];

    // Razones sociales que difieren del nombre comercial en presupuestos.
    private const ISSUERS = [
        'EDWORLD SOLUCIONES ADMINISTRATIVAS INTEGRALES' => 'edworld',
        'AC UMBRELLA' => 'umbrella',
        'ASESORIA COMERCIAL UMBRELLA' => 'umbrella',
        'COMMERCIAL SERVICES ENCLENCI' => 'enclenci',
        'ESTRUCTURAS PICAMUE' => 'picamue',
        'MAGUIRE RENTA DE MAQUINARIA' => 'maguire',
        'FAPA TRANSFERS' => 'fapa',
        'ALIMENTOS Y BANQUETES VISTA LOMAS' => 'vistalomas',
        'KULINDRA MANUFACTURA' => 'kulindra',
        'MARCA VIVA DE MEXICO' => 'marcaviva',
        'REDTRADE COMERCIO PROFESIONAL' => 'redtrade',
        'CODIGO & CHIPS DE MEXICO' => 'codigo',
        'CAUDAL LEGAL INTEGRAL' => 'caudal',
    ];

    public static function forIssuer(array $document): ?string
    {
        $name = self::normalizeName($document['empresa'] ?? '');
        if (isset(self::ISSUERS[$name])) return self::ISSUERS[$name];
        foreach (self::COMPANIES as $key => $company) {
            if (self::normalizeName($company['name']) === $name) return $key;
        }
        // El dominio sirve para elegir la plantilla, nunca para definir el remitente.
        foreach (['correo_ventas', 'correo_conta'] as $field) {
            $email = strtolower(trim((string) ($document[$field] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
            foreach (self::COMPANIES as $key => $company) {
                if (strrchr($email, '@') === strrchr($company['email'], '@')) return $key;
            }
        }
        return null;
    }

    private static function normalizeName(string $name): string
    {
        $name = strtr(mb_strtoupper(trim($name)), ['Á'=>'A', 'É'=>'E', 'Í'=>'I', 'Ó'=>'O', 'Ú'=>'U']);
        return trim((string) preg_replace('/[^A-Z0-9&]+/', ' ', $name));
    }

    public static function load(string $file = __DIR__ . '/manual-email-templates.php'): void
    {
        if (!is_file($file)) return;
        ob_start();
        try {
            require_once $file;
        } finally {
            ob_end_clean();
        }
    }
}
