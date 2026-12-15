<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use PDO;
use PDOException;

final class ChatQueries
{
    public const NOT_FOUND = 'No encontré un registro accesible con esos datos';
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 25;
    public const MAX_PAGE = 10000;
    private const INVOICE_CREATOR_NAME = "NULLIF(TRIM(CONCAT_WS(' ',
        NULLIF(NULLIF(TRIM(u.nombre),''),'0'),
        NULLIF(NULLIF(TRIM(u.appat),''),'0'),
        NULLIF(NULLIF(TRIM(u.apmat),''),'0'))),'')";
    private const PAYMENT_DATE = "COALESCE(NULLIF(p.fecha_banco, ''), p.fecha_operacion, p.fecha_captura)";
    private const PAYMENT_COMPANY = 'COALESCE(NULLIF(c.razon, 0), NULLIF(CAST(p.empresa AS UNSIGNED), 0))';
    private const BANK_CLIENT = "COALESCE(NULLIF(CAST(ce.cliente_asignado AS UNSIGNED), 0),
        (SELECT CASE WHEN MIN(CAST(bp.nombre AS UNSIGNED)) = MAX(CAST(bp.nombre AS UNSIGNED))
            THEN MIN(CAST(bp.nombre AS UNSIGNED)) END FROM pagos bp WHERE bp.id_captura_edo_cta = ce.id))";
    private const BANK_COMPANY = 'COALESCE(NULLIF(bc.razon, 0), NULLIF(b.razon, 0))';
    private const STP_COMPANY = 'COALESCE(NULLIF(sc.razon, 0), NULLIF(b.razon, 0), '
        . 'NULLIF(c.razon, 0), NULLIF(CAST(p.empresa AS UNSIGNED), 0))';
    private const STP_CODE = "UPPER(TRIM(COALESCE(s.estado, '')))";
    private const STP_INCIDENT = "(COALESCE(s.causa_devolucion, '') REGEXP '[^[:space:]]'
        OR COALESCE(s.status_pre, '') REGEXP '[^[:space:]]')";
    public const STP_LABELS = [
        'liquidado' => 'Liquidado',
        'devuelto' => 'Devuelto',
        'cancelado' => 'Cancelado',
        'en_espera' => 'En espera',
        'desconocido' => 'Estado no reconocido',
    ];
    private const COMPLEMENT_REF = "CASE WHEN TRIM(LEADING '0' FROM TRIM(p.id_factura_res)) REGEXP '^[0-9]{1,10}$'
        THEN NULLIF(CAST(TRIM(p.id_factura_res) AS UNSIGNED), 0) END";

    private const RECORD_TOOLS = [
        'factura' => 'detalle_factura',
        'complemento' => 'detalle_complemento',
        'movimiento' => 'detalle_movimiento',
        'banco' => 'consultar_banco',
        'stp' => 'consultar_stp',
        'traspaso' => 'consultar_traspasos',
    ];

    public function __construct(private readonly PDO $pdo, private readonly ?SatCfdiStatus $sat = null) {}

    private static function definitions(?ChatAccess $access = null): array
    {
        $common = [
            'id' => ['type' => 'integer', 'description' => 'ID interno exacto del registro'],
            'folio' => ['type' => 'string', 'description' => 'Serie y folio juntos o folio exacto'],
            'cliente' => ['type' => 'string', 'description' => 'Nombre de la cartera o cliente'],
            'empresa' => ['type' => 'string', 'description' => 'Nombre de la empresa'],
            'empresa_id' => ['type' => 'integer', 'description' => 'ID exacto de la empresa en Sistema 14'],
            'desde' => ['type' => 'string', 'description' => 'Fecha inicial YYYY-MM-DD inclusive'],
            'hasta' => ['type' => 'string', 'description' => 'Fecha final YYYY-MM-DD inclusive'],
        ];
        $amount = ['monto' => ['type' => 'number', 'description' => 'Importe solicitado con hasta dos decimales. Nunca se interpreta como ID']];
        $listing = [
            'limite' => ['type' => 'integer', 'description' => 'Cantidad de registros por página, entre 1 y 25. Usa 1 para el más reciente'],
            'pagina' => ['type' => 'integer', 'description' => 'Página desde 1. Omite para consultar la primera'],
            'orden' => ['type' => 'string', 'enum' => ['recientes', 'antiguos']],
            'contar' => ['type' => 'boolean', 'description' => 'Cuenta todos los registros autorizados que coinciden con los filtros, sin límite de listado'],
            'totalizar' => ['type' => 'boolean', 'description' => 'Devuelve conteo y sumas del conjunto autorizado completo, por moneda'],
        ];
        $text = ['texto' => ['type' => 'string', 'description' => 'Texto en descripción, detalle o referencia bancaria']];
        $noFolio = array_diff_key($common, ['folio' => true]);
        $id = ['id' => $common['id']];
        $uuid = ['uuid' => ['type' => 'string', 'description' => 'UUID fiscal exacto, distinto del folio y del ID interno']];
        $definitions = [
            'facturacion_mensual' => ['Suma el total con IVA de facturas timbradas por mes y moneda. Filtra por una cartera exacta o por un grupo. Para solo carteras activas usa solo_activas=true.', [
                'cliente_id' => ['type'=>'integer','description'=>'ID de una cartera'],
                'grupo_id' => ['type'=>'integer','description'=>'ID de un grupo, no cantidad de carteras'],
                'grupo' => ['type'=>'string','description'=>'Nombre de un grupo de carteras'],
                'solo_activas' => ['type'=>'boolean'],
            ] + array_intersect_key($common, array_flip(['cliente','empresa_id','desde','hasta'])), []],
            'buscar_facturas' => ['Lista, cuenta o busca facturas por ID, folio, UUID, importe o filtros. Para saber quién creó la factura usa creador=true. Para la factura más reciente usa limite=1 y orden=recientes sin fechas, salvo que el usuario indique un periodo.', [
                'creador' => ['type' => 'boolean', 'description' => 'Incluye el usuario que creó la factura'],
                'referencia_factura' => ['type' => 'string', 'description' => 'Número sin etiqueta. Busca tanto el ID interno como el folio numérico y conserva las coincidencias ambiguas'],
            ] + $common + $uuid + $amount + $listing, []],
            'consultar_estatus_sat' => ['Verifica en el SAT el estado fiscal actual de una o varias facturas autorizadas. Usa referencias para IDs, folios o UUID. Para las últimas facturas usa orden=recientes y limite. Admite hasta 10 por consulta.', [
                'referencias' => ['type' => 'string', 'description' => 'Hasta 10 referencias separadas por comas. Escribe id:123, folio:A42 o uuid:... según el identificador indicado.'],
            ] + array_diff_key($common, ['folio' => true]) + $uuid + array_diff_key($listing, ['contar' => true, 'totalizar' => true]), []],
            'detalle_factura' => ['Factura exacta, usuario creador, conceptos, tratamiento fiscal, complementos, pagos y saldo PPD si es verificable.', $id, ['id']],
            'buscar_complementos' => ['Busca complementos de pago por ID, folio, UUID, importe o filtros.', $common + $uuid + $amount + $listing, []],
            'detalle_complemento' => ['Complemento exacto, facturas, montos aplicados y movimiento asociado.', $id, ['id']],
            'consultar_pagos' => ['Busca depósitos, retiros y comisiones en Movimientos por ID de pago, monto, referencia, cartera o documento autorizado. La búsqueda por monto en asignados admite una diferencia de hasta cinco centavos.', [
                'factura_id' => ['type' => 'integer', 'description' => 'ID exacto de la factura previamente identificada'],
                'cliente_id' => ['type' => 'integer', 'description' => 'ID interno exacto de la cartera'],
                'vista' => ['type' => 'string', 'enum' => ['asignados', 'sin-asignar', 'cartera'],
                    'description' => 'En cartera usa fecha de asignación y saldo acreditable'],
                'pendientes_documento' => ['type' => 'boolean', 'description' => 'Depósitos asignados o sin asignar que siguen sin documento relacionado'],
                'tipo' => ['type' => 'string', 'enum' => ['deposito', 'retiro', 'comision'],
                    'description' => 'Para retiros de una cartera usa retiro, vista=cartera y cliente_id o cliente. Incluye salidas STP y traspasos registrados en pagos.'],
            ] + $noFolio + $amount + $listing + $text, []],
            'consultar_catalogos' => ['Busca, enumera o cuenta registros autorizados de los catálogos del Sistema 14. Para miembros o líderes de un grupo, usa carteras con grupo_id o grupo. Para claves de una cartera, usa cartera_id o cartera. Código SAT y código de clave corta son distintos del ID interno. Para carteras visibles en el panel usa panel=true.', ChatCatalogs::properties()
                + array_intersect_key($listing, array_flip(['limite','pagina','contar'])), ['catalogo']],
            'consultar_saldos_carteras' => ['Suma el saldo acreditable actual de todas las carteras activas autorizadas por grupo, por texto en el nombre o de todas las carteras activas. Si hay varios grupos con el mismo criterio, devuelve candidatos para elegir.', [
                'grupo_id' => ['type' => 'integer', 'description' => 'ID interno del grupo de carteras'],
                'grupo_nombre' => ['type' => 'string', 'description' => 'Nombre completo o parcial del grupo'],
                'cartera_nombre' => ['type' => 'string', 'description' => 'Texto literal que debe aparecer en el nombre de la cartera'],
                'todas_activas' => ['type' => 'boolean', 'description' => 'Suma todas las carteras activas autorizadas'],
                'panel' => ['type' => 'boolean', 'description' => 'Para todas_activas, limita la suma a las carteras visibles en el panel'],
            ] + array_intersect_key($listing, ['limite'=>true,'pagina'=>true]), []],
            'consultar_traspasos' => ['Traspasos entre carteras (banco 99). Busca por ID de cualquiera de los movimientos, importe, cartera o fecha. Muestra origen negativo y destino positivo si ambos son accesibles.', [
                'cliente_id' => ['type' => 'integer', 'description' => 'ID de la cartera de origen o destino'],
            ] + $noFolio + $amount + $listing + $text, []],
            'detalle_movimiento' => ['Detalle de pago o movimiento contable por su ID exacto, con documentos y líneas bancarias autorizadas.', $id, ['id']],
            'consultar_banco' => ['Líneas de estado de cuenta. El ID de línea bancaria es distinto del ID de pago. Busca por referencia, importe o filtros.', [
                'pago_id' => ['type' => 'integer', 'description' => 'ID interno del pago para consultar su línea bancaria relacionada'],
                'cuenta_id' => ['type' => 'integer', 'description' => 'ID en el catálogo bancos de la cuenta para filtrar el estado de cuenta'],
            ] + $noFolio + $amount + $listing + $text, []],
            'consultar_stp' => ['Órdenes STP por fecha de creación, folio, importe, estado e incidencias. Para la última orden usa limite=1.', [
                'estado_stp' => ['type' => 'string', 'enum' => array_keys(self::STP_LABELS)],
                'referencia_stp' => ['type' => 'string', 'description' => 'Número sin etiqueta. Busca coincidencia exacta como ID interno o folio numérico'],
                'resumir_estados' => ['type' => 'boolean', 'description' => 'Cuenta por estado todas las órdenes autorizadas que cumplen los filtros'],
                'solo_problemas' => ['type' => 'boolean', 'description' => 'Incluye devoluciones y órdenes con causa_devolucion o status_pre no vacío'],
            ] + $common + $amount + $listing, []],
            'pendientes_ppd' => ['Facturas vigentes con saldo PPD por empresa emisora y RFC de la clave corta autorizada.', [
                'empresa_id' => ['type' => 'integer', 'description' => 'ID de la empresa emisora'],
                'clave_corta_id' => ['type' => 'integer', 'description' => 'ID de la clave corta'],
                'clave_corta' => ['type' => 'string', 'description' => 'Código exacto de la clave corta cuando no se conoce su ID'],
                'rfc' => ['type' => 'string', 'description' => 'RFC exacto del receptor cuando la consulta ya indica el RFC'],
            ] + $listing, ['empresa_id']],
            'consultar_correos' => ['Consulta los registros de Dev de correo de facturas o correos contextuales. Distingue envío, cola y fecha programada.', [
                'tipo_correo' => ['type' => 'string', 'enum' => ['factura', 'contextual']],
                'destinatario' => ['type' => 'boolean', 'description' => 'Incluye el destinatario del log solo si se solicita expresamente'],
                'factura_id' => ['type' => 'integer', 'description' => 'ID interno de la factura previamente identificada'],
            ] + array_diff_key($noFolio, ['cliente' => true]) + array_diff_key($listing, ['totalizar' => true]), ['tipo_correo']],
            'generar_reporte' => ['Consulta los reportes Conta14, Relación depósitos documentos o Banking (proveedores fuera de rango).', [
                'reporte' => ['type' => 'string', 'enum' => ['conta', 'pagos-saldo', 'banking']],
                'con_diferencia' => ['type' => 'boolean', 'description' => 'Solo para pagos-saldo. Depósitos vinculados con diferencia distinta de cero'],
            ] + $listing + $noFolio, ['reporte']],
        ];
        if ($access?->invoicePaymentsOnly()) {
            $definitions['consultar_pagos'][0] = 'Busca pagos vinculados a facturas de la cartera. Usa factura_id si la factura ya está identificada. Admite importe, periodo, conteo y total.';
            $definitions['consultar_pagos'][1] = array_diff_key($definitions['consultar_pagos'][1],
                array_flip(['vista', 'pendientes_documento', 'texto', 'tipo', 'cliente', 'cliente_id']));
            $definitions['detalle_movimiento'][0] = 'Detalle de un pago asociado a una factura, identificado por su ID interno.';
        }
        return $definitions;
    }

    public static function isTool(string $name): bool
    {
        return isset(self::definitions()[$name]);
    }

    public static function isCollection(string $tool): bool
    {
        return isset(self::definitions()[$tool][1]['pagina']);
    }

    public static function tools(ChatAccess $access): array
    {
        $tools = [];
        foreach (self::definitions($access) as $name => [$description, $properties, $required]) {
            if ($access->allows($name)) {
                $tools[] = ['type' => 'function', 'function' => [
                    'name' => $name,
                    'description' => $description,
                    'parameters' => [
                        'type' => 'object', 'properties' => $properties, 'required' => $required,
                        'additionalProperties' => false,
                    ],
                ]];
            }
        }
        return $tools;
    }

    public function filters(string $tool, array $input, ChatAccess $access): array
    {
        if (!$access->allows($tool)) {
            throw new ChatException('Tu cuenta no tiene permiso para esta consulta.', 403);
        }
        [, $properties, $required] = self::definitions($access)[$tool];
        $filters = [];
        foreach ($input as $key => $value) {
            $value = is_string($value) ? trim($value) : $value;
            if ($value === null || $value === '') {
                continue;
            }
            $property = $properties[$key] ?? [];
            $valid = match ($property['type'] ?? null) {
                'integer' => is_int($value) && $value > 0 && $value <= 4294967295,
                'number' => (is_int($value) || is_float($value)) && is_finite($value)
                    && abs($value) <= 999999999999 && abs(round($value, 2) - $value) < 0.000001,
                'boolean' => is_bool($value),
                'string' => is_string($value) && mb_strlen($value) <= ($key === 'referencias' ? 450 : 120),
                default => false,
            };
            if (!$valid || (isset($property['enum']) && !in_array($value, $property['enum'], true))) {
                throw new ChatException('Los filtros de la consulta no son válidos.');
            }
            $filters[$key] = $key === 'monto' ? number_format($value, 2, '.', '') : $value;
        }
        if (array_diff($required, array_keys($filters)) !== []
            || ($tool === 'pendientes_ppd' && !isset($filters['clave_corta_id']) && !isset($filters['clave_corta']) && !isset($filters['rfc']))) {
            throw new ChatException('Falta un identificador requerido para esta consulta.');
        }
        if ($tool === 'pendientes_ppd' && isset($filters['rfc'])) {
            $filters['rfc'] = mb_strtoupper($filters['rfc']);
            if (!preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/uD', $filters['rfc'])) {
                throw new ChatException('Indica el RFC completo del receptor.');
            }
        }
        if (($filters['con_diferencia'] ?? false) && ($filters['reporte'] ?? null) !== 'pagos-saldo') {
            throw new ChatException('El filtro de diferencias corresponde a Relación depósitos documentos.');
        }
        if ($tool === 'facturacion_mensual') {
            $wallet = isset($filters['cliente_id']) || isset($filters['cliente']);
            $group = isset($filters['grupo_id']) || isset($filters['grupo']);
            if ($wallet === $group) {
                throw new ChatException('Indica una cartera o un grupo para consultar su facturación mensual.');
            }
        }
        if ($tool === 'consultar_saldos_carteras' && !($filters['todas_activas'] ?? false)
            && array_intersect_key($filters, array_flip(['grupo_id','grupo_nombre','cartera_nombre'])) === []) {
            throw new ChatException('Indica el grupo, el texto del nombre o si quieres todas las carteras activas.');
        }
        if (in_array($tool, ['buscar_facturas', 'buscar_complementos', 'consultar_estatus_sat'], true)) {
            $uuidPattern = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD';
            if (!isset($filters['uuid']) && preg_match($uuidPattern, $filters['folio'] ?? '')) {
                $filters['uuid'] = $filters['folio'];
                unset($filters['folio']);
            }
            if (isset($filters['uuid'])) {
                if (!preg_match($uuidPattern, $filters['uuid'])) {
                    throw new ChatException('El UUID debe tener el formato fiscal de 36 caracteres.');
                }
                $filters['uuid'] = strtoupper($filters['uuid']);
            }
        }
        if ($tool === 'consultar_estatus_sat') {
            $references = isset($filters['referencias']) ? self::satReferences($filters['referencias']) : [];
            if ($references === null || count($references) > SatCfdiStatus::MAX_BATCH
                || ($filters['limite'] ?? 1) > SatCfdiStatus::MAX_BATCH) {
                throw new ChatException('Indica hasta 10 facturas por consulta, con su ID, folio o UUID.');
            }
            if ($filters === []) {
                throw new ChatException('Indica el ID, folio o UUID de la factura, o cuáles facturas quieres verificar.');
            }
        }
        if (isset($filters['referencia_stp']) && !preg_match('/^[0-9]{1,20}$/D', $filters['referencia_stp'])) {
            throw new ChatException('La referencia numérica STP no es válida.');
        }
        foreach (['desde', 'hasta'] as $key) {
            if (isset($filters[$key])) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $filters[$key]);
                if (!$date || $date->format('Y-m-d') !== $filters[$key] || (int) $date->format('Y') < 1000 || (int) $date->format('Y') > 9998) {
                    throw new ChatException('Indica las fechas en formato AAAA-MM-DD.');
                }
            }
        }
        if (isset($filters['desde'], $filters['hasta']) && $filters['desde'] > $filters['hasta']) {
            throw new ChatException('La fecha inicial debe ser igual o anterior a la fecha final.');
        }

        if (($filters['limite'] ?? 1) > self::MAX_LIMIT || ($filters['pagina'] ?? 1) > self::MAX_PAGE) {
            throw new ChatException('El listado admite hasta 25 registros por página.');
        }
        if ($tool === 'generar_reporte' && ($filters['totalizar'] ?? false) && isset($filters['desde'], $filters['hasta'])) {
            $start = new DateTimeImmutable($filters['desde']);
            $end = new DateTimeImmutable($filters['hasta']);
            if ($end < $start || $start->diff($end)->days > 366) {
                throw new ChatException('Para totalizar un reporte indica un periodo de hasta un año.');
            }
        }
        return $filters;
    }

    public function run(string $tool, array $filters, ChatAccess $access): array
    {
        if (!$access->allows($tool)) {
            throw new ChatException('Tu cuenta no tiene permiso para esta consulta.', 403);
        }
        $result = match ($tool) {
            'facturacion_mensual' => $this->monthlyInvoicing($filters, $access),
            'buscar_facturas' => $this->invoices($filters, $access),
            'consultar_estatus_sat' => $this->invoiceSatStatus($filters, $access),
            'detalle_factura' => $this->invoiceDetail($filters['id'], $access),
            'buscar_complementos' => $this->complements($filters, $access),
            'detalle_complemento' => $this->complementDetail($filters['id'], $access),
            'consultar_pagos' => $this->payments($filters, $access),
            'consultar_catalogos' => $this->catalogs($filters, $access),
            'consultar_saldos_carteras' => $this->walletBalances($filters, $access),
            'consultar_traspasos' => $this->transfers($filters, $access),
            'detalle_movimiento' => $this->paymentDetail($filters['id'], $access),
            'consultar_banco' => $this->bank($filters, $access),
            'consultar_stp' => $this->stp($filters, $access),
            'pendientes_ppd' => $this->pendingInvoices($filters, $access),
            'consultar_correos' => (new ReportRepository($this->pdo))->runChatMail($filters, $access, self::DEFAULT_LIMIT),
            'generar_reporte' => (new ReportRepository($this->pdo))->runChatReport($filters, $access, self::DEFAULT_LIMIT),
        };
        if ($result['filas'] === [] && !isset($result['totales']) && !isset($result['mensaje'])) {
            $result['mensaje'] = self::NOT_FOUND;
        }
        return $result;
    }

    public function record(string $kind, int $id, ChatAccess $access): array
    {
        $tool = self::RECORD_TOOLS[$kind] ?? null;
        if ($tool === null) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
        $result = $this->run($tool, ['id' => $id], $access);
        if ($result['filas'] === []) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
        return $result;
    }

    public function assertDocument(string $kind, int $id, ChatAccess $access): void
    {
        $params = [];
        $table = match ($kind) {
            'factura' => 'facturas',
            'complemento' => 'facturas_complementos',
            default => throw new ChatException(self::NOT_FOUND, 404),
        };
        $scope = $access->conditions('d.razon', 'd.nombre', $params, false);
        $key = ChatAccess::bind($params, $id);
        $related = '';
        if ($kind === 'complemento') {
            if ($access->invoicePaymentsOnly()) {
                $related = ' AND ' . $this->invoiceComplementScope('d.id', $access, $params);
            } else {
                $invoiceScope = $access->conditions('f.razon', 'f.nombre', $params, false);
                $related = " AND NOT EXISTS (SELECT 1 FROM facturar_rel_complementos rel
                LEFT JOIN facturas f ON f.id = rel.id_factura
                WHERE rel.id_complemento = d.id AND (f.id IS NULL OR ({$invoiceScope}) IS NOT TRUE))";
            }
        }
        if ($this->fetch("SELECT d.id FROM {$table} d WHERE d.id = {$key} AND {$scope}{$related}", $params) === []) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
    }

    public function invoiceXml(int $id, ChatAccess $access): array
    {
        $params = [];
        $scope = $access->conditions('f.razon', 'f.nombre', $params, false);
        $key = ChatAccess::bind($params, $id);
        $row = $this->fetch("SELECT f.xml_firmado FROM facturas f WHERE f.id = {$key} AND {$scope}
            AND TRIM(COALESCE(f.uuid, '')) <> ''", $params)[0] ?? [];
        $bytes = trim((string) ($row['xml_firmado'] ?? ''));
        if (!str_starts_with($bytes, '<')) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
        return ['filename' => "Factura-{$id}.xml", 'bytes' => $bytes];
    }

    public static function satReferences(string $value): ?array
    {
        $items = preg_split('/\s*[,;]\s*|\s+y\s+/iu', trim($value));
        $references = [];
        $kind = '';
        $uuid = SatCfdiStatus::UUID;
        foreach ($items as $item) {
            $item = preg_replace('/^(?:(?:la|las) )?facturas?\s+/iu', '', $item) ?? $item;
            if (preg_match('/^(ids?|folios?|uuids?)[:#\s]+(.+)$/iu', $item, $match)) {
                $kind = rtrim(strtolower($match[1]), 's');
                $item = trim($match[2]);
            }
            $type = str_starts_with($item, '#') ? 'id' : $kind;
            $item = ltrim($item, '# ');
            $type = $type ?: (preg_match("~^{$uuid}$~iD", $item) ? 'uuid' : (ctype_digit($item) ? 'numero' : 'folio'));
            $valid = match ($type) {
                'id' => ctype_digit($item) && (int) $item > 0 && (int) $item <= 4294967295,
                'uuid' => (bool) preg_match("~^{$uuid}$~iD", $item),
                default => (bool) preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/iD', $item),
            };
            if (!$valid) {
                return null;
            }
            $references[$type . ':' . strtoupper($item)] = [$type, strtoupper($item)];
        }
        return array_values($references);
    }

    private function invoiceSatStatus(array $filters, ChatAccess $access): array
    {
        $filters['limite'] ??= 5;
        $references = isset($filters['referencias']) ? self::satReferences($filters['referencias']) : [];
        $selected = [];
        $unresolved = [];
        $hasMore = false;
        if ($references === []) {
            $matches = $this->satInvoiceRows($filters, $access);
            $hasMore = count($matches) > $filters['limite'];
            $selected = array_column(array_slice($matches, 0, $filters['limite']), null, 'id');
        }
        foreach ($references as [$kind, $value]) {
            $matches = $this->satInvoiceRows($filters, $access, [$kind, $value]);
            $label = match ($kind) {
                'id' => 'ID #' . $value,
                'folio' => 'folio ' . $value,
                'uuid' => 'UUID ' . $value,
                default => 'referencia ' . $value,
            };
            if (count($matches) === 1) {
                $selected[$matches[0]['id']] = $matches[0];
            } else {
                $unresolved[] = ['referencia' => $label, 'coincidencias' => array_map(static fn (array $row): array =>
                    array_intersect_key($row, array_flip(['id', 'folio', 'uuid', 'fecha'])), $matches)];
            }
        }

        $statuses = ($this->sat ?? new SatCfdiStatus())->check($selected);
        $rows = [];
        foreach ($selected as $id => $row) {
            $rows[] = array_intersect_key($row, array_flip(['id', 'folio', 'uuid', 'fecha'])) + $statuses[$id]
                + ['enlace' => '?chat_registro=factura&id=' . (int) $id];
        }
        $result = ['filas' => $rows, 'hay_mas' => $hasMore, 'referencias_sin_resolver' => $unresolved];
        if ($references === []) {
            $result += ['pagina' => $filters['pagina'] ?? 1, 'limite' => $filters['limite']];
        }
        if ($unresolved !== []) {
            $result['mensaje'] = 'Algunas referencias requieren precisar el identificador o no tienen coincidencias accesibles.';
        }
        return $result;
    }

    private function satInvoiceRows(array $filters, ChatAccess $access, ?array $reference = null): array
    {
        $params = [];
        $where = $access->conditions('f.razon', 'f.nombre', $params, false);
        $folio = ["CONCAT_WS('', f.serie, f.folio)", 'CAST(f.folio AS CHAR)', "CONCAT_WS('-', f.serie, f.folio)"];
        $where .= self::condition($filters, [
            'id' => 'f.id', 'empresa_id' => 'f.razon', 'empresa' => 'e.razon', 'cliente' => 'c.nombre',
            'uuid' => 'UPPER(TRIM(f.uuid))', 'fecha' => 'f.fecha',
        ], $params);
        if ($reference !== null) {
            [$kind, $value] = $reference;
            $columns = match ($kind) {
                'id' => ['f.id'],
                'uuid' => ['UPPER(TRIM(f.uuid))'],
                'numero' => [...$folio, 'CAST(f.id AS CHAR)'],
                default => $folio,
            };
            $where .= self::condition(['folio' => $kind === 'id' ? (int) $value : $value], ['folio' => $columns], $params);
        }
        [$order, , $limit, $offset] = self::window($filters, 'f.fecha DESC, f.id DESC');
        $window = $reference === null ? 'LIMIT ' . ($limit + 1) . " OFFSET {$offset}" : 'LIMIT 2';
        return $this->fetch("SELECT f.id, CONCAT_WS('', f.serie, f.folio) AS folio, f.uuid, f.fecha,
                f.xml_firmado, f.sello_cfd, e.rfc AS empresa_rfc, cc.rfc AS receptor_rfc,
                CASE WHEN LOWER(TRIM(f.retencion_transporte)) = 'si' AND f.total_iva > 0 THEN f.total_iva
                    ELSE COALESCE(f.xml_total, f.total_iva) END AS total_sat
            FROM facturas f LEFT JOIN empresas e ON e.id = f.razon
            LEFT JOIN claves_cortas cc ON cc.id = f.id_clave_corta LEFT JOIN clientes c ON c.id = f.nombre
            WHERE {$where} ORDER BY {$order} {$window}", $params);
    }

    private function walletSelectionCandidates(array $filters, ChatAccess $access, bool $byGroup): array
    {
        $criterion = $byGroup ? 'grupo' : 'cliente';
        $key = $criterion . '_id';
        $params = [];
        $scope = $access->conditions('c.empresa', 'c.id', $params);
        $column = $byGroup ? 'g.nombre' : 'c.nombre';
        $idColumn = $byGroup ? 'g.id' : 'c.id';
        $match = isset($filters[$key]) ? "{$idColumn} = " . ChatAccess::bind($params, $filters[$key])
            : self::contains("LOWER({$column})", mb_strtolower($filters[$criterion]), $params);
        if (isset($filters[$key], $filters[$criterion])) {
            $match .= ' AND ' . self::contains("LOWER({$column})", mb_strtolower($filters[$criterion]), $params);
        }
        $from = $byGroup ? 'grupo g JOIN clientes c ON c.grupo=g.id' : 'clientes c LEFT JOIN grupo g ON g.id=c.grupo';
        $rank = isset($filters[$key]) ? '1' : "LOWER(TRIM({$column})) = "
            . ChatAccess::bind($params, mb_strtolower($filters[$criterion]));
        return $this->fetch("SELECT DISTINCT {$idColumn} AS id, {$column} AS nombre, g.id AS grupo_id, {$rank} AS exacta
            FROM {$from} WHERE {$scope} AND {$match} ORDER BY exacta DESC, nombre, id LIMIT 10", $params);
    }

    private function monthlyInvoicing(array $filters, ChatAccess $access): array
    {
        $byGroup = isset($filters['grupo_id']) || isset($filters['grupo']);
        $candidates = $this->walletSelectionCandidates($filters, $access, $byGroup);
        $result = ['filas'=>[], 'hay_mas'=>false];
        if ($candidates === []) {
            return $result + ['mensaje'=>self::NOT_FOUND];
        }
        if (isset($candidates[1]) && (!$candidates[0]['exacta'] || $candidates[1]['exacta'])) {
            return $result + ['candidatas'=>$candidates, 'tipo_seleccion'=>$byGroup ? 'grupo' : 'cartera'];
        }
        $selection = $candidates[0];
        $params = [];
        $scope = $access->conditions('f.razon', 'f.nombre', $params, false);
        $match = ($byGroup ? 'c.grupo' : 'f.nombre') . ' = ' . ChatAccess::bind($params, (int) $selection['id']);
        $active = !empty($filters['solo_activas']) ? ' AND c.activo=1' : '';
        $period = self::condition($filters, ['fecha'=>'f.fecha','empresa_id'=>'f.razon'], $params);
        $rows = $this->fetch("SELECT DATE_FORMAT(f.fecha,'%Y-%m') AS mes, NULLIF(cm.clave_moneda,'') AS moneda,
                COUNT(*) AS facturas, ROUND(SUM(COALESCE(f.total_iva,0)),2) AS total
            FROM facturas f JOIN clientes c ON c.id=f.nombre
            LEFT JOIN catalogo_monedas cm ON cm.id=f.moneda
            WHERE {$scope} AND {$match}{$active}{$period}
                AND f.fecha >= '1000-01-01' AND TRIM(COALESCE(f.uuid,'')) <> ''
                AND COALESCE(f.cancelado,0)=0 AND COALESCE(f.desactivado,0)=0
                AND UPPER(TRIM(COALESCE(f.status,''))) NOT IN ('CANCELADO','CAPDEL')
            GROUP BY mes, moneda ORDER BY mes, moneda", $params);

        if ($byGroup) {
            $params = [];
            $memberScope = $access->conditions('c.empresa', 'c.id', $params);
            $group = ChatAccess::bind($params, (int) $selection['id']);
            $selection['carteras'] = (int) $this->fetch("SELECT COUNT(*) AS total FROM clientes c
                WHERE {$memberScope} AND c.grupo={$group}{$active}", $params)[0]['total'];
        }
        $selection['tipo'] = $byGroup ? 'grupo' : 'cartera';
        return ['filas'=>$rows,'hay_mas'=>false,'seleccion'=>$selection,
            'periodo'=>array_intersect_key($filters, ['desde'=>true,'hasta'=>true]),
            'solo_activas'=>(bool) ($filters['solo_activas'] ?? false)];
    }

    private function invoices(array $filters, ChatAccess $access, bool $pending = false): array
    {
        $params = [];
        $where = $access->conditions('f.razon', 'f.nombre', $params, false);
        $where .= self::condition($filters, [
            'id' => 'f.id', 'empresa_id' => 'f.razon', 'uuid' => 'UPPER(TRIM(f.uuid))', 'folio' => ["CONCAT_WS('', f.serie, f.folio)", 'CAST(f.folio AS CHAR)', "CONCAT_WS('-', f.serie, f.folio)"],
            'empresa' => 'e.razon', 'cliente' => 'c.nombre', 'fecha' => 'f.fecha', 'monto' => ['f.total_iva'],
        ], $params, !$pending && self::looksUpAmount($filters) ? '1.00' : null);
        if (isset($filters['referencia_factura'])) {
            $reference = $filters['referencia_factura'];
            if (!ctype_digit($reference) || strlen($reference) > 10) {
                throw new ChatException('Indica un número de factura válido.');
            }
            $where .= ' AND (f.id = ' . ChatAccess::bind($params, (int) $reference)
                . ' OR f.folio = ' . ChatAccess::bind($params, (int) $reference) . ')';
        }
        $useInvoiceCatalogs = !$pending && !isset($filters['id']) && !isset($filters['folio'])
            && !isset($filters['uuid']) && !isset($filters['referencia_factura']);
        $narrow = 'FROM facturas f ' . ($useInvoiceCatalogs
            ? InvoiceRepository::catalogJoins()
            : (isset($filters['cliente']) ? ' LEFT JOIN clientes c ON c.id = f.nombre' : '')
                . (isset($filters['empresa']) ? ' LEFT JOIN empresas e ON e.id = f.razon' : ''));
        $totals = $filters['totalizar'] ?? false;
        if (!$pending && !$totals && ($filters['contar'] ?? false)) {
            return $this->countRows("SELECT f.id {$narrow} WHERE {$where}", $params, $filters);
        }
        if (!$pending && $totals) {
            return $this->rows("SELECT f.total_iva AS total, NULLIF(cm.clave_moneda, '') AS moneda
                {$narrow} LEFT JOIN catalogo_monedas cm ON cm.id = f.moneda WHERE {$where}",
                'fecha DESC, id DESC', $params, $filters, 'factura', ['total']);
        }

        $paginationInSource = !$pending;
        $source = 'facturas f';
        if ($paginationInSource) {
            [$sort, , $size, $offset] = self::window($filters, 'f.fecha DESC, f.id DESC');
            if (self::looksUpAmount($filters)) {
                $sort = self::amountDistance('f.total_iva', $filters['monto'], $params) . ", {$sort}";
            }
            $limit = $size + 1;
            // Primero limita los IDs, después consulta saldos y datos de cada factura de la página.
            $source = "(SELECT f.id {$narrow} WHERE {$where} ORDER BY {$sort} LIMIT {$limit} OFFSET {$offset}) lista
                JOIN facturas f ON f.id = lista.id";
            $where = '1=1';
        } else {
            $where .= ' AND UPPER(TRIM(cc.rfc)) = ' . ChatAccess::bind($params, $filters['rfc'])
                . " AND f.metodo_pago = 2 AND TRIM(COALESCE(f.uuid, '')) <> ''
                    AND COALESCE(f.status, '') NOT IN ('Cancelado', 'CAPDEL')
                    AND COALESCE(f.cancelado, 0) = 0 AND COALESCE(f.desactivado, 0) = 0";
        }
        if ($filters['creador'] ?? false) {
            $creator = self::INVOICE_CREATOR_NAME;
            $result = $this->rows("SELECT f.id, CONCAT_WS('', f.serie, f.folio) AS folio, f.uuid, f.fecha,
                    e.razon AS empresa, NULLIF(f.usuario_crea,0) AS creador_id, {$creator} AS creador
                FROM {$source}
                LEFT JOIN empresas e ON e.id=f.razon
                LEFT JOIN usuarios u ON u.id=f.usuario_crea
                WHERE {$where}", 'fecha DESC, id DESC', $params, $filters, 'factura', [], [], $paginationInSource);
            if (isset($filters['referencia_factura']) && (count($result['filas']) > 1 || $result['hay_mas'])) {
                $result['varias_coincidencias'] = true;
            }
            return $result;
        }
        $linkedScope = $access->conditions('fc.razon', 'fc.nombre', $params, false);

        $sql = "SELECT f.id, CONCAT_WS('', f.serie, f.folio) AS folio, f.uuid, f.fecha,
            e.razon AS empresa, f.razon AS empresa_id, c.nombre AS cliente,
            cc.id AS clave_corta_id, cc.clave_corta, cc.razon_social AS receptor, cc.rfc,
            f.total_iva AS total, NULLIF(cm.clave_moneda, '') AS moneda, mp.clave AS metodo_pago,
            f.status AS estado, f.status_pago AS estado_pago, f.cancelado, f.metodo_pago = 2 AS es_ppd,
            CASE WHEN f.metodo_pago = 2 AND NOT EXISTS (
                SELECT 1 FROM facturar_rel_complementos rel
                LEFT JOIN facturas_complementos fc ON fc.id = rel.id_complemento
                WHERE rel.id_factura = f.id AND (fc.id IS NULL OR ({$linkedScope}) IS NOT TRUE)
            ) THEN COALESCE((SELECT SUM(rel.monto) FROM facturar_rel_complementos rel WHERE rel.id_factura = f.id), 0)
            END AS aplicado_ppd
            FROM {$source}
            LEFT JOIN clientes c ON c.id = f.nombre
            LEFT JOIN empresas e ON e.id = f.razon
            LEFT JOIN claves_cortas cc ON CAST(cc.id AS CHAR) = TRIM(f.id_clave_corta)
            LEFT JOIN metodos_pago mp ON mp.id = f.metodo_pago
            LEFT JOIN catalogo_monedas cm ON cm.id = f.moneda
            WHERE {$where}";
        $sql = "SELECT facturas_autorizadas.*,
            GREATEST(ROUND(total - aplicado_ppd, 2), 0) AS saldo_ppd_registrado FROM ({$sql}) facturas_autorizadas"
            . ($pending ? ' WHERE total - aplicado_ppd > 0.005' : '');
        return $this->rows($sql, 'fecha DESC, id DESC', $params, $filters, 'factura', ['total'],
            $pending ? ['saldo_ppd_registrado'] : [], $paginationInSource);
    }

    private function pendingInvoices(array $filters, ChatAccess $access): array
    {
        $params = [];
        if (isset($filters['rfc']) && !isset($filters['clave_corta_id']) && !isset($filters['clave_corta'])) {
            return $this->invoices($filters, $access, true);
        }
        $scope = $access->conditions('e.id', 'cc.id_cliente', $params, false);
        $company = ChatAccess::bind($params, $filters['empresa_id']);
        $column = isset($filters['clave_corta_id']) ? 'cc.id' : 'cc.clave_corta';
        $key = ChatAccess::bind($params, $filters['clave_corta_id'] ?? $filters['clave_corta']);
        $keys = $this->fetch("SELECT DISTINCT UPPER(TRIM(cc.rfc)) AS rfc FROM claves_cortas cc
            JOIN empresas e ON e.id = {$company} WHERE {$column} = {$key} AND {$scope}
            AND TRIM(COALESCE(cc.rfc, '')) <> '' LIMIT 2", $params);
        if (count($keys) !== 1) {
            return ['filas' => [], 'hay_mas' => false, 'mensaje' => $keys === [] ? self::NOT_FOUND
                : 'La clave corta corresponde a más de un RFC. Indica el ID de la clave corta.'];
        }
        $filters['rfc'] = $keys[0]['rfc'];
        return $this->invoices($filters, $access, true);
    }

    private function complements(array $filters, ChatAccess $access): array
    {
        $params = [];
        $scope = $access->conditions('fc.razon', 'fc.nombre', $params, false);
        if ($access->invoicePaymentsOnly()) {
            $scope .= ' AND ' . $this->invoiceComplementScope('fc.id', $access, $params);
        }
        $where = $scope . self::condition($filters, [
            'id' => 'fc.id', 'empresa_id' => 'fc.razon', 'uuid' => 'UPPER(TRIM(fc.uuid))', 'folio' => ["CONCAT_WS('', fc.serie, fc.folio)", 'CAST(fc.folio AS CHAR)', "CONCAT_WS('-', fc.serie, fc.folio)"],
            'empresa' => 'e.razon', 'cliente' => 'cl.nombre', 'fecha' => 'fc.fecha_pago', 'monto' => ['fc.total_factura'],
        ], $params);
        return $this->rows("SELECT fc.id, CONCAT_WS('', fc.serie, fc.folio) AS folio, fc.uuid,
            fc.fecha_pago AS fecha, fc.total_factura AS total, fc.status AS estado,
            e.razon AS empresa, cl.nombre AS cliente, NULLIF(cm.clave_moneda, '') AS moneda
            FROM facturas_complementos fc LEFT JOIN empresas e ON e.id = fc.razon
            LEFT JOIN clientes cl ON cl.id = fc.nombre LEFT JOIN catalogo_monedas cm ON cm.id = fc.moneda
            WHERE {$where}", 'fecha DESC, id DESC', $params, $filters, 'complemento', ['total']);
    }

    private function payments(array $filters, ChatAccess $access, ?int $complement = null): array
    {
        $params = [];
        $company = self::PAYMENT_COMPANY;
        $invoiceOnly = $access->invoicePaymentsOnly();
        $date = ($filters['vista'] ?? null) === 'cartera' ? 'p.fecha_asignacion' : self::PAYMENT_DATE;
        $walletWithdrawal = ($filters['vista'] ?? null) === 'cartera' && ($filters['tipo'] ?? null) === 'retiro'
            && (isset($filters['cliente_id']) || isset($filters['cliente']));
        $bankCode = "UPPER(TRIM(COALESCE(p.banco,'')))";
        $bankCompany = self::BANK_COMPANY;
        $bankScope = $access->conditions($bankCompany, self::BANK_CLIENT, $params, false);
        $amountTolerance = ($filters['vista'] ?? 'asignados') === 'asignados' ? '0.05' : '1.00';
        $where = $this->paymentScope($access, $params) . self::condition($filters, [
            'id' => 'p.id', 'empresa_id' => $company, 'empresa' => 'e.razon', 'cliente' => 'cl.nombre', 'cliente_id' => 'CAST(p.nombre AS UNSIGNED)', 'fecha' => $date, 'monto' => ['p.monto'],
            'texto' => ['p.descripcion', 'p.descripcion_detallada', 'p.detalle', 'ce.referencia'],
        ], $params, self::looksUpAmount($filters) ? $amountTolerance : null);
        if ($walletWithdrawal && !isset($filters['cliente_id']) && isset($filters['cliente'])
            && $this->hasExactWalletName($filters['cliente'], $access)) {
            $exact = ChatAccess::bind($params, mb_strtolower($filters['cliente']));
            $where .= " AND REGEXP_REPLACE(LOWER(cl.nombre), '^[^[:alnum:]]+|[^[:alnum:]]+$', '') = {$exact}";
        }
        $unassigned = "((p.nombre = 0 OR p.nombre = '' OR p.nombre IS NULL)
            AND p.id <> 212733 AND p.monto NOT IN (7.5, 2.88, 8, 1.28, 1.2, 0.8, 5))";
        $assigned = "(p.status = 'asignado' AND p.tipo_movimiento <> 'Abono por comisión'
            AND p.banco NOT IN ('STP', '99'))";
        $where .= match ($filters['vista'] ?? null) {
            'sin-asignar' => " AND {$unassigned}",
            'asignados' => " AND {$assigned}",
            'cartera' => ' AND COALESCE(p.saldo_acreditable, 0) <> 0 AND p.fecha_asignacion IS NOT NULL',
            default => '',
        };
        $documentJoin = '';
        if ($filters['pendientes_documento'] ?? false) {
            $documentJoin = "LEFT JOIN (
                    SELECT f.id_pago FROM facturas f WHERE f.id_pago > 0
                    UNION SELECT fc.id_pago FROM facturas_complementos fc WHERE fc.id_pago > 0
                    UNION SELECT rp.id_pago FROM relacion_factura_pago rp
                        LEFT JOIN facturas f ON f.id = rp.id_factura
                        LEFT JOIN facturas_complementos fc ON fc.id = rp.id_factura_com
                        WHERE rp.id_pago > 0 AND (f.id IS NOT NULL OR fc.id IS NOT NULL)
                ) documentos ON documentos.id_pago = p.id";
            $where .= " AND ({$unassigned} OR {$assigned}) AND LOWER(p.tipo_movimiento) IN ('deposito', 'depósito')
                AND COALESCE(p.id_factura, 0) <> 2 AND documentos.id_pago IS NULL
                AND NOT EXISTS (SELECT 1 FROM facturas f WHERE f.id = p.id_factura)
                AND NOT EXISTS (SELECT 1 FROM facturas_complementos fc WHERE fc.id = " . self::COMPLEMENT_REF . ')';
        }
        if (isset($filters['tipo'])) {
            $where .= match ($filters['tipo']) {
                'deposito' => " AND LOWER(p.tipo_movimiento) IN ('deposito', 'depósito')",
                'retiro' => $walletWithdrawal
                    ? " AND p.saldo_acreditable < 0 AND (
                        {$bankCode} = '99' OR LOWER(TRIM(p.tipo_movimiento)) = 'retiro'
                        OR ({$bankCode} = 'STP' AND LOWER(TRIM(p.tipo_movimiento)) = 'retiro stp'))"
                    : " AND LOWER(p.tipo_movimiento) = 'retiro' AND {$bankCode} NOT IN ('99','STP')",
                'comision' => " AND LOWER(p.tipo_movimiento) LIKE 'abono por comisi%'",
            };
        }
        $sources = '';
        if (isset($filters['factura_id']) || $invoiceOnly) {
            $related = $this->invoicePaymentSources($filters['factura_id'] ?? null, $access, $params, $complement);
            $sources = $related['with'];
            $where .= ' AND ' . $related['condition'];
        } elseif ($complement !== null) {
            $key = ChatAccess::bind($params, $complement);
            $scope = $access->conditions('fc.razon', 'fc.nombre', $params, false);
            $sources = "WITH chat_complementos AS (SELECT fc.id, fc.id_pago FROM facturas_complementos fc
                WHERE fc.id = {$key} AND {$scope}) ";
            $where .= ' AND (' . self::complementPaymentFilter() . ')';
        }
        if ($invoiceOnly) {
            $where .= " AND {$bankCode} NOT IN ('STP', '99')
                AND UPPER(COALESCE(p.tipo_movimiento, '')) NOT REGEXP '(^|[^[:alnum:]])STP([^[:alnum:]]|$)'
                AND NOT EXISTS (SELECT 1 FROM pre_ejecuta_plantilla s WHERE s.id_pago = p.id
                    AND s.cliente = CAST(p.nombre AS UNSIGNED))";
        }
        $type = $walletWithdrawal
            ? "CASE {$bankCode} WHEN '99' THEN 'Traspaso de salida' WHEN 'STP' THEN 'Retiro STP' ELSE 'Retiro' END"
            : 'p.tipo_movimiento';
        $fallbackCurrency = $walletWithdrawal ? ", CASE WHEN {$bankCode} IN ('99','STP') THEN 'MXN' END" : '';
        $movementFields = $invoiceOnly
            ? "p.tipo_movimiento, p.status AS estado, p.fecha_banco, p.fecha_asignacion"
            : "p.saldo_acreditable, {$type} AS tipo_movimiento, p.status AS estado, p.id_factura = 2 AS sin_documento,
            LEFT(p.descripcion, 350) AS descripcion, LEFT(p.descripcion_detallada, 350) AS descripcion_detallada,
            LEFT(p.detalle, 350) AS detalle, LEFT(ce.referencia, 130) AS referencia,
            p.fecha_banco, p.fecha_asignacion, ce.id AS linea_bancaria_id";
        return $this->rows("{$sources}SELECT p.id, {$date} AS fecha, e.razon AS empresa,
            cl.nombre AS cliente, p.monto, COALESCE(NULLIF(pb.moneda, ''), NULLIF(b.moneda, ''){$fallbackCurrency}) AS moneda,
            {$movementFields}
            FROM pagos p {$documentJoin}
            LEFT JOIN captura c ON c.id = p.id_captura
            LEFT JOIN bancos pb ON pb.id = CAST(COALESCE(c.nombre_corto, p.nombre_corto) AS UNSIGNED)
            LEFT JOIN (captura_edo_cta ce LEFT JOIN captura bc ON bc.id = ce.id_captura
                LEFT JOIN bancos b ON b.id = ce.cuenta)
                ON ce.id = p.id_captura_edo_cta AND {$bankScope}
            LEFT JOIN empresas e ON e.id = {$company}
            LEFT JOIN clientes cl ON cl.id = CAST(p.nombre AS UNSIGNED)
            WHERE {$where}", 'fecha DESC, id DESC', $params, $filters, 'movimiento',
            $invoiceOnly ? ['monto'] : ['monto', 'saldo_acreditable']);
    }

    private function transfers(array $filters, ChatAccess $access): array
    {
        // La tabla auxiliar puede faltar en instalaciones con movimientos históricos.
        $links = 'SELECT pago_entrada_id, pago_salida_id FROM s14_traspaso_links';
        try {
            $this->pdo->query($links . ' LIMIT 0');
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') {
                throw $error;
            }
            $links = 'SELECT NULL AS pago_entrada_id, NULL AS pago_salida_id WHERE 1=0';
        }
        $params = [];
        $scope = $this->paymentScope($access, $params);
        $company = self::PAYMENT_COMPANY;
        $date = 'COALESCE(p.fecha_asignacion, p.fecha_captura)';
        $where = self::condition($filters, ['fecha' => 'mov.fecha', 'monto' => ['mov.monto']], $params);
        foreach (['id' => ['mov.origen_id', 'mov.destino_id'],
            'cliente_id' => ['mov.cartera_origen_id', 'mov.cartera_destino_id'],
            'empresa_id' => ['mov.empresa_origen_id', 'mov.empresa_destino_id'],
            'cliente' => ['mov.origen', 'mov.destino'],
            'empresa' => ['mov.empresa_origen', 'mov.empresa_destino']] as $key => [$origin, $destination]) {
            if (isset($filters[$key])) {
                $byName = in_array($key, ['cliente', 'empresa'], true);
                $left = $byName
                    ? self::contains($origin, $filters[$key], $params)
                    : $origin . ' = ' . ChatAccess::bind($params, $filters[$key]);
                $right = $byName
                    ? self::contains($destination, $filters[$key], $params)
                    : $destination . ' = ' . ChatAccess::bind($params, $filters[$key]);
                $where .= " AND ({$left} OR {$right})";
            }
        }

        // Usa el vínculo registrado y exige una única mejor coincidencia por cada lado en el histórico.
        $sql = "WITH registrados AS ({$links}),
            opciones AS (
                SELECT d.id AS destino_id, o.id AS origen_id, ABS(salto.paso) AS distancia,
                    TRIM(COALESCE(d.detalle,'')) = TRIM(COALESCE(o.detalle,'')) AS detalle_igual
                FROM pagos d
                CROSS JOIN (SELECT -3 paso UNION ALL SELECT -2 UNION ALL SELECT -1
                            UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3) salto
                JOIN pagos o ON o.id = CAST(d.id AS SIGNED) + salto.paso
                LEFT JOIN registrados rd ON rd.pago_entrada_id = d.id
                LEFT JOIN registrados ro ON ro.pago_salida_id = o.id
                WHERE d.banco = '99' AND o.banco = '99'
                    AND d.saldo_acreditable > 0 AND o.saldo_acreditable < 0
                    AND ABS(d.saldo_acreditable + o.saldo_acreditable) < 0.00001
                    AND CAST(d.nombre AS UNSIGNED) > 0 AND CAST(o.nombre AS UNSIGNED) > 0
                    AND CAST(d.nombre AS UNSIGNED) <> CAST(o.nombre AS UNSIGNED)
                    AND COALESCE(d.fecha_asignacion,d.fecha_captura) = COALESCE(o.fecha_asignacion,o.fecha_captura)
                    AND (COALESCE(d.origen_traspaso,0) = 0 OR d.origen_traspaso = CAST(o.nombre AS UNSIGNED))
                    AND (COALESCE(o.origen_traspaso,0) = 0 OR o.origen_traspaso = CAST(o.nombre AS UNSIGNED))
                    AND (COALESCE(d.destino_traspaso,0) = 0 OR d.destino_traspaso = CAST(d.nombre AS UNSIGNED))
                    AND (COALESCE(o.destino_traspaso,0) = 0 OR o.destino_traspaso = CAST(d.nombre AS UNSIGNED))
                    AND (ABS(salto.paso) = 1 OR (
                        d.origen_traspaso > 0 AND d.destino_traspaso > 0 AND o.origen_traspaso > 0 AND o.destino_traspaso > 0
                        AND TRIM(COALESCE(d.detalle,'')) = TRIM(COALESCE(o.detalle,''))))
                    AND rd.pago_entrada_id IS NULL AND ro.pago_salida_id IS NULL
            ), preferidos AS (
                SELECT opciones.*,
                    RANK() OVER (PARTITION BY destino_id ORDER BY distancia, detalle_igual DESC) AS orden_destino,
                    RANK() OVER (PARTITION BY origen_id ORDER BY distancia, detalle_igual DESC) AS orden_origen,
                    COUNT(*) OVER (PARTITION BY destino_id, distancia, detalle_igual) AS candidatos_destino,
                    COUNT(*) OVER (PARTITION BY origen_id, distancia, detalle_igual) AS candidatos_origen
                FROM opciones
            ), pares AS (
                SELECT pago_entrada_id AS destino_id, pago_salida_id AS origen_id FROM registrados
                UNION ALL
                SELECT destino_id, origen_id FROM preferidos
                WHERE orden_destino = 1 AND orden_origen = 1 AND candidatos_destino = 1 AND candidatos_origen = 1
            ), completos AS (
                SELECT pares.destino_id, pares.origen_id
                FROM pares JOIN pagos d ON d.id = pares.destino_id
                JOIN pagos o ON o.id = pares.origen_id
                WHERE d.banco = '99' AND o.banco = '99' AND d.saldo_acreditable > 0 AND o.saldo_acreditable < 0
                    AND ABS(d.saldo_acreditable + o.saldo_acreditable) < 0.00001
                    AND CAST(d.nombre AS UNSIGNED) > 0 AND CAST(o.nombre AS UNSIGNED) > 0
                    AND CAST(d.nombre AS UNSIGNED) <> CAST(o.nombre AS UNSIGNED)
            ), visibles AS (
                SELECT p.id, {$date} AS fecha, CAST(p.nombre AS UNSIGNED) AS cartera_id, cl.nombre AS cartera,
                    p.saldo_acreditable, {$company} AS empresa_id, e.razon AS empresa
                FROM pagos p LEFT JOIN captura c ON c.id = p.id_captura
                LEFT JOIN clientes cl ON cl.id = CAST(p.nombre AS UNSIGNED)
                LEFT JOIN empresas e ON e.id = {$company}
                WHERE p.banco = '99' AND p.saldo_acreditable <> 0 AND {$scope}
            ), movimientos AS (
                SELECT vis.*, enlace.contraparte_id
                FROM visibles vis
                LEFT JOIN (
                    SELECT CASE WHEN lados.es_origen THEN completos.origen_id ELSE completos.destino_id END AS movimiento_id,
                        MIN(CASE WHEN lados.es_origen THEN completos.destino_id ELSE completos.origen_id END) AS contraparte_id
                    FROM completos CROSS JOIN (SELECT 0 AS es_origen UNION ALL SELECT 1) lados
                    GROUP BY movimiento_id HAVING COUNT(*) = 1
                ) enlace ON enlace.movimiento_id = vis.id
            )
            SELECT a.id, COALESCE(a.fecha, b.fecha) AS fecha, ABS(a.saldo_acreditable) AS monto, 'MXN' AS moneda,
                CASE WHEN a.saldo_acreditable < 0 THEN a.id ELSE b.id END AS origen_id,
                CASE WHEN a.saldo_acreditable > 0 THEN a.id ELSE b.id END AS destino_id,
                CASE WHEN a.saldo_acreditable < 0 THEN a.cartera_id ELSE b.cartera_id END AS cartera_origen_id,
                CASE WHEN a.saldo_acreditable > 0 THEN a.cartera_id ELSE b.cartera_id END AS cartera_destino_id,
                CASE WHEN a.saldo_acreditable < 0 THEN a.cartera ELSE b.cartera END AS origen,
                CASE WHEN a.saldo_acreditable > 0 THEN a.cartera ELSE b.cartera END AS destino,
                CASE WHEN a.saldo_acreditable < 0 THEN a.empresa_id ELSE b.empresa_id END AS empresa_origen_id,
                CASE WHEN a.saldo_acreditable > 0 THEN a.empresa_id ELSE b.empresa_id END AS empresa_destino_id,
                CASE WHEN a.saldo_acreditable < 0 THEN a.empresa ELSE b.empresa END AS empresa_origen,
                CASE WHEN a.saldo_acreditable > 0 THEN a.empresa ELSE b.empresa END AS empresa_destino,
                CASE WHEN a.saldo_acreditable < 0 THEN a.saldo_acreditable ELSE b.saldo_acreditable END AS saldo_origen,
                CASE WHEN a.saldo_acreditable > 0 THEN a.saldo_acreditable ELSE b.saldo_acreditable END AS saldo_destino
            FROM movimientos a LEFT JOIN visibles b ON b.id = a.contraparte_id
            WHERE b.id IS NULL OR a.saldo_acreditable > 0";
        $sql = "SELECT * FROM ({$sql}) mov WHERE 1=1{$where}";
        if (($filters['contar'] ?? false) || ($filters['totalizar'] ?? false)) {
            $count = $this->fetch("SELECT COUNT(CASE WHEN origen_id IS NOT NULL AND destino_id IS NOT NULL THEN 1 END) AS pares,
                COUNT(*) AS visibles, SUM(CASE WHEN origen_id IS NOT NULL AND destino_id IS NOT NULL THEN monto ELSE 0 END) AS monto
                FROM ({$sql}) traspasos", $params)[0];
            return ['filas' => [], 'hay_mas' => false, 'periodo' => array_intersect_key($filters, ['desde'=>true, 'hasta'=>true]),
                'totales' => ['registros' => (int) $count['pares'], 'sin_contrapartida' => (int) $count['visibles'] - (int) $count['pares'],
                    'monto' => round((float) $count['monto'], 2), 'moneda' => 'MXN']];
        }
        return $this->rows($sql, 'fecha DESC, id DESC', $params, $filters, 'traspaso');
    }

    public function hasExactWalletName(string $name, ChatAccess $access): bool
    {
        if (!$access->allows('consultar_catalogos')) {
            return false;
        }
        $params = [];
        $selection = ChatCatalogs::query(['catalogo' => 'carteras', 'nombre' => $name], $access, $params);
        $exact = ChatAccess::bind($params, mb_strtolower($name));
        return $this->fetch("SELECT id FROM ({$selection}) candidatas
            WHERE REGEXP_REPLACE(LOWER(nombre), '^[^[:alnum:]]+|[^[:alnum:]]+$', '') = {$exact} LIMIT 1", $params) !== [];
    }

    private function catalogs(array $filters, ChatAccess $access): array
    {
        $params = [];
        $catalog = array_intersect_key($filters, ['catalogo'=>true,'configuracion'=>true]);
        if (isset($filters['correo'])) {
            $catalog = ['catalogo' => $filters['catalogo'], 'busqueda_correo_cartera' => true];
        }
        if ($filters['catalogo'] === 'carteras' && !empty($filters['contar']) && (isset($filters['grupo_id']) || isset($filters['grupo']))) {
            $groups = $this->walletSelectionCandidates($filters, $access, true);
            if ($groups === []) {
                return $catalog + ['filas'=>[],'hay_mas'=>false,'mensaje'=>self::NOT_FOUND];
            }
            if (isset($groups[1]) && (!$groups[0]['exacta'] || $groups[1]['exacta'])) {
                return $catalog + ['filas'=>[],'hay_mas'=>false,'grupos_candidatos'=>$groups,'mensaje'=>'El nombre del grupo es ambiguo.'];
            }
            $catalog['grupo_conteo'] = $groups[0];
            $filters['grupo_id'] = (int) $groups[0]['id'];
            unset($filters['grupo']);
        }
        $sql = ChatCatalogs::query($filters, $access, $params);
        if ($filters['contar'] ?? false) {
            return $this->countRows($sql, $params, $filters) + $catalog;
        }
        $phone = $filters['telefono'] ?? false;
        if ($phone) {
            $catalog['detalle_telefono'] = true;
        }
        if (isset($filters['nombre']) && ($phone || ($filters['configuracion'] ?? null) === 'correo_principal')) {
            $exact = ChatAccess::bind($params, mb_strtolower(trim($filters['nombre'])));
            $sql = "WITH candidatas AS ({$sql}), exactas AS (
                SELECT id FROM candidatas WHERE LOWER(TRIM(nombre)) = {$exact}
            ) SELECT candidatas.* FROM candidatas
                WHERE id IN (SELECT id FROM exactas) OR NOT EXISTS (SELECT 1 FROM exactas)";
        }
        if (!$phone && !isset($filters['configuracion']) && !isset($filters['correo']) && $filters['catalogo'] === 'carteras'
            && (isset($filters['nombre']) || isset($filters['id']) || isset($filters['rfc']))) {
            return $this->walletReport($sql, $params, $filters, $access) + $catalog;
        }
        [$order, $page, $size, $offset] = self::window($filters, 'nombre ASC, id ASC');
        $limit = $size + 1;
        $rows = $this->fetch("{$sql} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}", $params);
        return $catalog + ['filas' => array_slice($rows, 0, $size), 'hay_mas' => count($rows) > $size,
            'pagina' => $page, 'limite' => $size];
    }

    private function walletReport(string $selection, array $params, array $filters, ChatAccess $access): array
    {
        $scope = $this->paymentScope($access, $params, true, 'cap');
        [, $page, $size, $offset] = self::window($filters, 'nombre ASC, id ASC');
        $limit = $size + 1;
        $name = $filters['nombre'] ?? $filters['cartera_nombre'] ?? null;
        $exact = $name !== null
            ? "(REGEXP_REPLACE(LOWER(nombre), '^[^[:alnum:]]+|[^[:alnum:]]+$', '') = "
                . ChatAccess::bind($params, mb_strtolower($name)) . ') DESC, '
            : '';
        $rows = $this->fetch("WITH fichas AS ({$selection}), saldos AS (
                SELECT w.*, (SELECT ROUND(COALESCE(SUM(p.saldo_acreditable),0), 2)
                    FROM pagos p LEFT JOIN captura cap ON cap.id=p.id_captura
                    WHERE p.nombre=CAST(w.id AS CHAR) AND {$scope}) AS saldo_acreditable
                FROM fichas w
            )
            SELECT saldos.*, COUNT(*) OVER() AS reporte_registros,
                SUM(estado='Activa') OVER() AS reporte_activas,
                SUM(saldo_acreditable) OVER() AS reporte_total,
                SUM(CASE WHEN estado='Activa' THEN saldo_acreditable ELSE 0 END) OVER() AS reporte_saldo_activas
            FROM saldos ORDER BY (estado='Activa') DESC, {$exact}nombre ASC, id ASC LIMIT {$limit} OFFSET {$offset}", $params);
        $result = ['filas' => [], 'hay_mas' => false, 'pagina' => $page, 'limite' => $size];
        if ($rows === []) {
            return $result;
        }
        $summary = [
            'registros' => (int) $rows[0]['reporte_registros'],
            'activas' => (int) $rows[0]['reporte_activas'],
            'saldo_acreditable' => round((float) $rows[0]['reporte_total'], 2),
            'saldo_activas' => round((float) $rows[0]['reporte_saldo_activas'], 2),
            'moneda' => 'MXN',
        ];
        $internal = array_flip(['reporte_registros','reporte_activas','reporte_total','reporte_saldo_activas']);
        $result['filas'] = array_map(static fn (array $row): array => array_diff_key($row, $internal), array_slice($rows, 0, $size));
        $result['hay_mas'] = count($rows) > $size;
        $result['resumen_carteras'] = $summary;
        return $result;
    }

    private function walletBalances(array $filters, ChatAccess $access): array
    {
        $params = [];
        $allActive = $filters['todas_activas'] ?? false;
        if ($allActive && !$access->allows('consultar_catalogos')) {
            throw new ChatException('Tu cuenta no tiene permiso para esta consulta.', 403);
        }
        $groupId = $filters['grupo_id'] ?? null;
        $groupName = $filters['grupo_nombre'] ?? null;
        $walletName = $filters['cartera_nombre'] ?? null;
        $byGroup = $groupId !== null || $groupName !== null;
        // Las carteras del subtotal por nombre conservan el alcance y la visibilidad del panel.
        if ($walletName !== null && !$byGroup && $access->allows('consultar_catalogos')) {
            $condition = $access->walletConditions($params, !$allActive || ($filters['panel'] ?? false));
            $name = self::contains('LOWER(c.nombre)', mb_strtolower($walletName), $params);
            $result = $this->walletReport("SELECT c.id, c.nombre, 'Activa' AS estado, g.nombre AS grupo
                FROM clientes c LEFT JOIN grupo g ON g.id=c.grupo WHERE {$condition} AND {$name}", $params, $filters, $access);
            if (isset($result['resumen_carteras'])) {
                return $result + ['totales' => array_intersect_key($result['resumen_carteras'],
                    array_flip(['registros','saldo_acreditable','moneda']))];
            }
            return $result + ['mensaje' => 'No encontré carteras activas accesibles con «' . $walletName . '» en el nombre.'];
        }
        $paymentScope = $this->paymentScope($access, $params, true, 'cap');
        $conditions = [$access->walletConditions($params, !$allActive || ($filters['panel'] ?? false))];
        if ($groupId !== null) {
            $conditions[] = 'g.id = ' . ChatAccess::bind($params, $groupId);
        }
        if ($groupName !== null) {
            $conditions[] = self::contains('LOWER(TRIM(g.nombre))', mb_strtolower($groupName), $params);
        }
        if ($walletName !== null) {
            $conditions[] = self::contains('LOWER(c.nombre)', mb_strtolower($walletName), $params);
        }
        $exact = $groupName === null ? '0' : 'MAX(LOWER(TRIM(g.nombre)) = ' . ChatAccess::bind($params, mb_strtolower($groupName)) . ')';
        $groupFields = $byGroup ? "g.id AS grupo_id, g.nombre AS grupo_nombre, {$exact} AS exacto" : 'NULL AS grupo_id, NULL AS grupo_nombre, 0 AS exacto';
        $groupJoin = $byGroup ? 'INNER JOIN grupo g ON g.id = c.grupo' : '';
        $groupBy = $byGroup ? ', g.id, g.nombre' : '';
        $where = implode(' AND ', $conditions);
        $rows = $this->fetch("SELECT grupo_id, grupo_nombre, exacto, COUNT(*) AS carteras, SUM(saldo) AS saldo
            FROM (
                SELECT c.id, {$groupFields}, COALESCE(SUM(p.saldo_acreditable), 0) AS saldo
                FROM clientes c
                {$groupJoin}
                LEFT JOIN (pagos p LEFT JOIN captura cap ON cap.id = p.id_captura)
                    ON p.nombre = CAST(c.id AS CHAR) AND {$paymentScope}
                WHERE {$where}
                GROUP BY c.id{$groupBy}
            ) carteras
            GROUP BY grupo_id, grupo_nombre, exacto
            ORDER BY exacto DESC, grupo_nombre, grupo_id", $params);

        $result = ['filas' => [], 'hay_mas' => false];
        if ($rows === []) {
            return $result + ['mensaje' => $byGroup
                ? 'No encontré carteras activas accesibles para ese grupo.'
                : ($walletName === null ? 'No encontré carteras activas accesibles.'
                    : 'No encontré carteras activas accesibles con «' . $walletName . '» en el nombre.')];
        }
        if (count($rows) > 1 && ((int) $rows[0]['exacto'] === 0 || (int) $rows[1]['exacto'] === 1)) {
            $result['grupos'] = array_map(static fn (array $row): array => [
                'id' => (int) $row['grupo_id'], 'nombre' => $row['grupo_nombre'],
            ], array_slice($rows, 0, self::MAX_LIMIT));
            return $result + ['mensaje' => 'Encontré varios grupos. Indica el ID del grupo que quieres consultar.'];
        }
        $row = $rows[0];
        return $result + [
            'grupo' => $byGroup ? ['id' => (int) $row['grupo_id'], 'nombre' => $row['grupo_nombre']] : null,
            'totales' => ['registros' => (int) $row['carteras'], 'saldo_acreditable' => round((float) $row['saldo'], 2), 'moneda' => 'MXN'],
        ];
    }

    private function paymentScope(ChatAccess $access, array &$params, bool $allowUnknownCompany = false, string $captureAlias = 'c'): string
    {
        $company = str_replace('c.razon', $captureAlias . '.razon', self::PAYMENT_COMPANY);
        return $access->conditions($company, 'CAST(p.nombre AS UNSIGNED)', $params, $allowUnknownCompany);
    }

    private function invoiceComplementScope(string $complementId, ChatAccess $access, array &$params): string
    {
        $scope = $access->conditions('cf.razon', 'cf.nombre', $params, false);
        return "EXISTS (SELECT 1 FROM facturar_rel_complementos r WHERE r.id_complemento = {$complementId})
            AND NOT EXISTS (SELECT 1 FROM facturar_rel_complementos r LEFT JOIN facturas cf ON cf.id = r.id_factura
                WHERE r.id_complemento = {$complementId} AND ({$scope}) IS NOT TRUE)";
    }

    private function invoicePaymentSources(?int $id, ChatAccess $access, array &$params, ?int $complement = null): array
    {
        $invoiceScope = $access->conditions('f.razon', 'f.nombre', $params, false);
        if ($id !== null) {
            $invoiceScope .= ' AND f.id = ' . ChatAccess::bind($params, $id);
        }
        $complementScope = $access->conditions('fc.razon', 'fc.nombre', $params, false);
        if ($access->invoicePaymentsOnly()) {
            $complementScope .= ' AND ' . $this->invoiceComplementScope('fc.id', $access, $params);
        }
        if ($complement !== null) {
            $complementScope .= ' AND fc.id = ' . ChatAccess::bind($params, $complement);
        }
        $source = "WITH chat_factura AS (
            SELECT f.id, f.id_pago FROM facturas f WHERE {$invoiceScope}
        ), chat_complementos AS (
            SELECT DISTINCT fc.id, fc.id_pago FROM chat_factura f
            JOIN facturar_rel_complementos rel ON rel.id_factura = f.id
            JOIN facturas_complementos fc ON fc.id = rel.id_complemento WHERE {$complementScope}
        ) ";
        $condition = $complement !== null ? '(' . self::complementPaymentFilter() . ')' : 'EXISTS (SELECT 1 FROM chat_factura) AND (
            (p.id_factura <> 2 AND p.id_factura IN (SELECT id FROM chat_factura))
            OR p.id IN (SELECT id_pago FROM chat_factura)
            OR p.id IN (SELECT rp.id_pago FROM relacion_factura_pago rp JOIN chat_factura f ON f.id = rp.id_factura)
            OR ' . self::complementPaymentFilter() . ')';
        return ['with' => $source, 'condition' => $condition];
    }

    private static function complementPaymentFilter(): string
    {
        return 'p.id IN (SELECT id_pago FROM chat_complementos) OR ' . self::COMPLEMENT_REF . ' IN (SELECT id FROM chat_complementos)
            OR p.id IN (SELECT rp.id_pago FROM relacion_factura_pago rp JOIN chat_complementos fc ON fc.id = rp.id_factura_com)';
    }

    private function bank(array $filters, ChatAccess $access): array
    {
        $params = [];
        $company = self::BANK_COMPANY;
        $payment = $this->paymentScope($access, $params);
        $where = $access->conditions($company, self::BANK_CLIENT, $params, false)
            . self::condition($filters, [
                'id' => 'ce.id', 'empresa_id' => $company, 'empresa' => 'e.razon', 'cliente' => 'cl.nombre', 'fecha' => 'COALESCE(ce.fecha, ce.fecha_operacion, ce.fecha_sistema)',
                'monto' => ['ce.deposito', 'ce.retiro'], 'texto' => ['ce.referencia', 'ce.descripcion', 'ce.descrip_det'],
            ], $params);
        if (isset($filters['pago_id'])) {
            $requested = ChatAccess::bind($params, $filters['pago_id']);
            $where .= " AND ce.id = (SELECT p.id_captura_edo_cta FROM pagos p LEFT JOIN captura c ON c.id = p.id_captura
                WHERE p.id = {$requested} AND " . $this->paymentScope($access, $params) . ')';
        }
        if (isset($filters['cuenta_id'])) {
            $where .= ' AND b.id = ' . ChatAccess::bind($params, $filters['cuenta_id']);
        }
        $client = self::BANK_CLIENT;
        $balance = $access->canSeeBankBalance() ? 'ce.saldo' : 'NULL';
        return $this->rows("SELECT ce.id, ce.id_captura AS captura_id, b.id AS cuenta_id, ce.fecha AS fecha_banco, ce.fecha_operacion, ce.fecha_sistema,
            COALESCE(ce.fecha, ce.fecha_operacion, ce.fecha_sistema) AS fecha,
            LEFT(ce.referencia, 130) AS referencia, LEFT(ce.descripcion, 350) AS descripcion,
            LEFT(ce.descrip_det, 350) AS descripcion_detallada, ce.deposito, ce.retiro, {$balance} AS saldo_bancario,
            ce.tipo_movimiento, b.banco, NULLIF(b.moneda, '') AS moneda, cl.nombre AS cliente, e.razon AS empresa,
            (SELECT GROUP_CONCAT(p.id ORDER BY p.id LIMIT 10) FROM pagos p LEFT JOIN captura c ON c.id = p.id_captura
                WHERE p.id_captura_edo_cta = ce.id AND {$payment}) AS pagos_asociados
            FROM captura_edo_cta ce LEFT JOIN captura bc ON bc.id = ce.id_captura
            LEFT JOIN bancos b ON b.id = ce.cuenta LEFT JOIN empresas e ON e.id = {$company}
            LEFT JOIN clientes cl ON cl.id = {$client}
            WHERE {$where}", 'fecha DESC, id DESC', $params, $filters, 'banco', ['deposito', 'retiro']);
    }

    private function stp(array $filters, ChatAccess $access): array
    {
        $params = [];
        $company = self::STP_COMPANY;

        $where = $access->conditions($company, 's.cliente', $params, false);
        if (isset($filters['folio'])) {
            $filters['folio'] = strtoupper($filters['folio']);
        }
        $where .= self::condition($filters, [
            'id' => 's.id', 'empresa_id' => $company, 'folio' => ['UPPER(TRIM(s.folio))'], 'empresa' => 'e.razon',
            'cliente' => 'cl.nombre', 'fecha' => 's.fecha_creacion', 'monto' => ['s.monto'],
        ], $params);
        if (isset($filters['referencia_stp'])) {
            $value = $filters['referencia_stp'];
            $reference = ChatAccess::bind($params, $value);
            $match = "TRIM(s.folio) = {$reference}";
            $id = (int) $value;
            if ($id > 0 && $id <= 4294967295) {
                $match .= ' OR s.id = ' . ChatAccess::bind($params, $id);
            }
            $where .= " AND ({$match})";
        }
        if (isset($filters['pago_id'])) {
            $where .= ' AND p.id = ' . ChatAccess::bind($params, $filters['pago_id']);
        }
        $code = self::STP_CODE;
        $incident = self::STP_INCIDENT;
        $problem = "({$code} = 'D' OR {$incident})";
        $state = "CASE {$code}
            WHEN 'LQ' THEN 'liquidado' WHEN 'CONFIRMADO' THEN 'liquidado'
            WHEN 'D' THEN 'devuelto' WHEN 'C' THEN 'cancelado' WHEN '' THEN 'en_espera'
            ELSE 'desconocido' END";
        if (isset($filters['estado_stp'])) {
            $where .= " AND ({$state}) = " . ChatAccess::bind($params, $filters['estado_stp']);
        }
        if ($filters['solo_problemas'] ?? false) {
            $where .= " AND {$problem}";
        }

        $source = "FROM pre_ejecuta_plantilla s
            LEFT JOIN pagos p ON p.id = s.id_pago AND CAST(p.nombre AS UNSIGNED) = s.cliente AND p.monto = s.monto
            LEFT JOIN captura c ON c.id = p.id_captura
            LEFT JOIN captura_edo_cta ce ON ce.id = s.id_captura_edo AND ce.referencia = s.folio
            LEFT JOIN captura sc ON sc.id = ce.id_captura
            LEFT JOIN bancos b ON b.id = ce.cuenta
            LEFT JOIN empresas e ON e.id = {$company}
            LEFT JOIN clientes cl ON cl.id = s.cliente
            WHERE {$where}";
        if ($filters['resumir_estados'] ?? false) {
            $groups = $this->fetch("SELECT {$state} AS estado_stp, COUNT(*) AS cantidad,
                SUM({$problem}) AS problemas {$source} GROUP BY estado_stp", $params);
            $states = array_fill_keys(array_keys(self::STP_LABELS), 0);
            foreach ($groups as $group) {
                $states[$group['estado_stp']] = (int) $group['cantidad'];
            }
            return ['filas' => [], 'hay_mas' => false,
                'periodo' => array_intersect_key($filters, ['desde' => true, 'hasta' => true]),
                'totales' => ['registros' => array_sum($states), 'por_estado' => $states,
                    'con_problemas' => (int) array_sum(array_column($groups, 'problemas'))]];
        }

        $payment = $this->paymentScope($access, $params);
        $result = $this->rows("SELECT s.id, s.folio, s.monto, s.fecha_creacion, s.fecha_ejecucion,
            s.status AS codigo_estado, s.estado AS estado_codigo, s.status_banxico, cl.nombre AS cliente, e.razon AS empresa,
            NULLIF(LEFT(TRIM(s.causa_devolucion), 250), '') AS causa_devolucion,
            NULLIF(LEFT(TRIM(s.status_pre), 250), '') AS status_pre,
            {$state} AS estado_stp, ({$code} = 'CONFIRMADO') AS confirmado,
            {$incident} AS posible_incidencia, 'MXN' AS moneda,
            CASE WHEN {$payment} THEN p.id END AS pago_id
            {$source}", 'fecha_creacion DESC, id DESC', $params, $filters, 'stp', ['monto']);
        $result['filas'] = array_map(self::interpretStp(...), $result['filas']);
        return $result;
    }

    private static function interpretStp(array $row): array
    {
        $state = $row['estado_stp'];
        $row['estado'] = self::STP_LABELS[$state];
        $row['liquidada'] = match ($state) {
            'liquidado' => true,
            'devuelto', 'cancelado' => false,
            default => null,
        };
        $row['comprobante_enviado'] = $row['confirmado'] ? true : null;
        $row['posible_incidencia'] = (bool) $row['posible_incidencia'];
        unset($row['confirmado']);
        return $row;
    }

    private function invoiceDetail(int $id, ChatAccess $access): array
    {
        $result = $this->invoices(['id' => $id], $access);
        if ($result['filas'] === []) {
            return $result;
        }
        $params = [];
        $scope = $access->conditions('f.razon', 'f.nombre', $params, false);
        $key = ChatAccess::bind($params, $id);
        $creator = self::INVOICE_CREATOR_NAME;
        $fiscal = $this->fetch("SELECT f.id, f.xml_firmado, f.xml_total, f.xml_subtotal, f.total_iva,
            f.retencion_transporte, f.retencion_iva_tasa, f.uuid, NULLIF(f.usuario_crea,0) AS creador_id, {$creator} AS creador
            FROM facturas f LEFT JOIN usuarios u ON u.id=f.usuario_crea WHERE f.id = {$key} AND {$scope}", $params)[0] ?? null;
        if ($fiscal === null) {
            return ['filas' => [], 'hay_mas' => false];
        }

        $result['filas'][0]['creador_id'] = $fiscal['creador_id'];
        $result['filas'][0]['creador'] = $fiscal['creador'];
        $tax = new PaymentComplementRepository($this->pdo);
        $result['filas'][0]['tratamiento_fiscal'] = $tax->taxTreatmentLabel($fiscal) ?? 'No determinado';
        $result['filas'][0]['tratamiento_iva_en_xml'] = $tax->stampedTaxTreatmentLabel($fiscal);
        if (trim((string) $fiscal['uuid']) !== '') {
            $result['filas'][0]['pdf'] = '?document=invoice_pdf&id=' . $id;
            if (trim((string) $fiscal['xml_firmado']) !== '') {
                $result['filas'][0]['xml'] = '?document=invoice_xml&id=' . $id;
            }
        }

        $concepts = $this->fetch("SELECT d.id, LEFT(COALESCE(NULLIF(d.concepto, ''), c.concepto), 350) AS concepto,
            d.cantidad, d.precio_unitario AS precio_unitario_sin_iva, d.precio_con_iva AS precio_unitario_con_iva,
            d.precio_neto AS subtotal, d.iva AS tasa_iva_registrada, d.precio_neto_iva AS total
            FROM detalle_factura d JOIN facturas f ON f.id = d.id_factura
            LEFT JOIN conceptos c ON c.id = d.id_producto AND CAST(c.razon AS UNSIGNED) = f.razon
            WHERE f.id = {$key} AND {$scope} ORDER BY d.id LIMIT 11", $params);
        $result['secciones'] = [
            'conceptos' => ['filas' => array_map(self::safeText(...), array_slice($concepts, 0, self::DEFAULT_LIMIT)), 'hay_mas' => count($concepts) > self::DEFAULT_LIMIT],
            'complementos' => $this->allocations($id, true, $access),
            'movimientos' => $this->payments(['factura_id' => $id], $access),
        ];
        return $result;
    }

    private function complementDetail(int $id, ChatAccess $access): array
    {
        $result = $this->complements(['id' => $id], $access);
        if ($result['filas'] === []) {
            return $result;
        }
        $downloadAllowed = true;
        try {
            $this->assertDocument('complemento', $id, $access);
        } catch (ChatException) {
            $downloadAllowed = false;
        }
        if ($downloadAllowed && trim((string) $result['filas'][0]['uuid']) !== '') {
            $result['filas'][0]['pdf'] = '?document=complement_pdf&id=' . $id;
            $params = [];
            $scope = $access->conditions('fc.razon', 'fc.nombre', $params, false);
            $key = ChatAccess::bind($params, $id);
            if ($this->fetch("SELECT fc.id FROM facturas_complementos fc WHERE fc.id = {$key} AND {$scope}
                AND TRIM(COALESCE(fc.xml_firmado, '')) <> ''", $params) !== []) {
                $result['filas'][0]['xml'] = '?document=complement_xml&id=' . $id;
            }
        }
        $result['secciones'] = [
            'facturas' => $this->allocations($id, false, $access),
            'movimientos' => $this->payments([], $access, $id),
        ];
        return $result;
    }

    private function allocations(int $id, bool $byInvoice, ChatAccess $access): array
    {
        $params = [];
        $invoice = $access->conditions('f.razon', 'f.nombre', $params, false);
        $complement = $access->conditions('fc.razon', 'fc.nombre', $params, false);
        if ($access->invoicePaymentsOnly()) {
            $complement .= ' AND ' . $this->invoiceComplementScope('fc.id', $access, $params);
        }
        $key = ChatAccess::bind($params, $id);
        $from = $byInvoice ? 'f' : 'fc';
        $record = $byInvoice ? 'fc' : 'f';
        $kind = $byInvoice ? 'complemento' : 'factura';
        return $this->rows("SELECT {$record}.id, CONCAT_WS('', {$record}.serie, {$record}.folio) AS folio,
            {$record}.uuid, {$record}.status AS estado, e.razon AS empresa, cl.nombre AS cliente,
            rel.monto AS monto_aplicado, rel.num_pago AS parcialidad,
            rel.saldo AS saldo_anterior_registrado, rel.restante AS saldo_restante_registrado,
            rel.fecha_pago
            FROM facturar_rel_complementos rel JOIN facturas f ON f.id = rel.id_factura
            JOIN facturas_complementos fc ON fc.id = rel.id_complemento
            LEFT JOIN empresas e ON e.id = {$record}.razon LEFT JOIN clientes cl ON cl.id = {$record}.nombre
            WHERE {$from}.id = {$key} AND {$invoice} AND {$complement}",
            'parcialidad ASC, fecha_pago ASC, id ASC', $params, [], $kind);
    }

    private function paymentDetail(int $id, ChatAccess $access): array
    {
        $result = $this->payments(['id' => $id], $access);
        if ($result['filas'] === []) {
            return $result;
        }
        $result['secciones'] = [
            'facturas' => $this->paymentDocuments($id, true, $access),
            'complementos' => $this->paymentDocuments($id, false, $access),
        ];
        if ($access->allows('consultar_stp')) {
            $result['secciones']['ordenes_stp'] = $this->stp(['pago_id' => $id], $access);
        }
        if ($access->allows('consultar_banco')) {
            $result['secciones']['lineas_bancarias'] = $this->bank(['pago_id' => $id], $access);
        }
        return $result;
    }

    private function paymentDocuments(int $id, bool $invoice, ChatAccess $access): array
    {
        $params = [];
        $kind = $invoice ? 'factura' : 'complemento';
        $alias = $invoice ? 'f' : 'fc';
        $table = $invoice ? 'facturas' : 'facturas_complementos';
        $amount = $invoice ? 'f.total_iva' : 'fc.total_factura';
        $date = $invoice ? 'f.fecha' : 'fc.fecha_pago';
        $complementRef = self::COMPLEMENT_REF;
        $paymentScope = $this->paymentScope($access, $params);
        $key = ChatAccess::bind($params, $id);
        $complementScope = $access->conditions('fc.razon', 'fc.nombre', $params, false);
        if ($access->invoicePaymentsOnly()) {
            $complementScope .= ' AND ' . $this->invoiceComplementScope('fc.id', $access, $params);
        }
        $documentScope = $invoice ? $access->conditions('f.razon', 'f.nombre', $params, false) : '1=1';
        $related = $invoice ? 'chat_facturas' : 'chat_complementos';
        $invoiceSources = $invoice ? ', chat_facturas AS (
            SELECT id_factura AS id FROM chat_pago WHERE id_factura <> 2
            UNION SELECT f.id FROM facturas f JOIN chat_pago p ON p.id = f.id_pago
            UNION SELECT rp.id_factura FROM relacion_factura_pago rp JOIN chat_pago p ON p.id = rp.id_pago
            UNION SELECT rel.id_factura FROM facturar_rel_complementos rel JOIN chat_complementos fc ON fc.id = rel.id_complemento
        )' : '';
        return $this->rows("WITH chat_pago AS (
            SELECT p.id, p.id_factura, {$complementRef} AS complemento_id
            FROM pagos p LEFT JOIN captura c ON c.id = p.id_captura WHERE p.id = {$key} AND {$paymentScope}
        ), chat_complementos AS (
            SELECT DISTINCT fc.id FROM facturas_complementos fc WHERE {$complementScope} AND (
                fc.id IN (SELECT complemento_id FROM chat_pago)
                OR fc.id_pago IN (SELECT id FROM chat_pago)
                OR fc.id IN (SELECT rp.id_factura_com FROM relacion_factura_pago rp JOIN chat_pago p ON p.id = rp.id_pago)
            )
        ){$invoiceSources}
            SELECT {$alias}.id, CONCAT_WS('', {$alias}.serie, {$alias}.folio) AS folio,
                {$alias}.uuid, {$alias}.status AS estado, {$amount} AS total, {$date} AS fecha,
                e.razon AS empresa, cl.nombre AS cliente
            FROM {$related} related JOIN {$table} {$alias} ON {$alias}.id = related.id
            LEFT JOIN empresas e ON e.id = {$alias}.razon LEFT JOIN clientes cl ON cl.id = {$alias}.nombre
            WHERE {$documentScope}",
            'fecha DESC, id DESC', $params, [], $kind);
    }

    private static function looksUpAmount(array $filters): bool
    {
        return isset($filters['monto']) && empty($filters['contar']) && empty($filters['totalizar']) && empty($filters['creador']);
    }

    private static function amountDistance(string $column, string $amount, array &$params): string
    {
        $target = ChatAccess::bind($params, $amount);
        return "ABS(CAST({$column} AS DECIMAL(24,2)) - CAST({$target} AS DECIMAL(24,2)))";
    }

    public static function condition(array $filters, array $columns, array &$params, ?string $amountTolerance = null): string
    {
        $conditions = [];
        foreach ($filters as $key => $value) {
            if (in_array($key, ['folio', 'monto', 'texto'], true) && isset($columns[$key])) {
                $matches = [];
                foreach ($columns[$key] as $column) {
                    $matches[] = match ($key) {
                        'folio' => $column . ' = ' . ChatAccess::bind($params, $value),
                        'monto' => $amountTolerance !== null
                            ? self::amountDistance($column, $value, $params)
                                . ' <= CAST(' . ChatAccess::bind($params, $amountTolerance) . ' AS DECIMAL(24,2))'
                            : 'ROUND(' . $column . ', 2) = CAST(' . ChatAccess::bind($params, $value) . ' AS DECIMAL(15,2))',
                        'texto' => self::contains($column, $value, $params),
                    };
                }
                $conditions[] = '(' . implode(' OR ', $matches) . ')';
            } elseif (in_array($key, ['cliente', 'empresa'], true) && isset($columns[$key])) {
                $conditions[] = self::contains($columns[$key], $value, $params);
            } elseif (in_array($key, ['id', 'empresa_id', 'cliente_id', 'uuid'], true) && isset($columns[$key])) {
                $conditions[] = $columns[$key] . ' = ' . ChatAccess::bind($params, $value);
            } elseif ($key === 'desde' && isset($columns['fecha'])) {
                $conditions[] = $columns['fecha'] . ' >= ' . ChatAccess::bind($params, $value);
            } elseif ($key === 'hasta' && isset($columns['fecha'])) {
                $exclusive = (new DateTimeImmutable($value))->modify('+1 day')->format('Y-m-d');
                $conditions[] = $columns['fecha'] . ' < ' . ChatAccess::bind($params, $exclusive);
            }
        }
        return $conditions === [] ? '' : ' AND ' . implode(' AND ', $conditions);
    }

    public static function contains(string $column, string $value, array &$params): string
    {
        $value = strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
        return $column . ' LIKE ' . ChatAccess::bind($params, '%' . $value . '%') . " ESCAPE '!'";
    }

    private static function safeText(array $row): array
    {
        foreach (['descripcion', 'descripcion_detallada', 'detalle', 'concepto', 'referencia', 'status_banxico', 'causa_devolucion', 'status_pre'] as $key) {
            if (is_string($row[$key] ?? null)) {
                $row[$key] = preg_replace([
                    '~https?://\S+~iu',
                    '/\b(?:clabe|cuenta|tarjeta|cvv|token|contrase(?:ñ|n)a|secret[oa]|api[_ -]?key)\s*[:=#]?\s*(?:[A-Za-z0-9_-]{8,}|\d(?:[ -]?\d){7,19})/iu',
                    '/(?<!\d)\d(?:[ -]?\d){12,}(?!\d)/u',
                ], '[dato omitido]', $row[$key]) ?? '[dato omitido]';
            }
        }
        return $row;
    }

    private function fetch(string $sql, array $params): array
    {
        try {
            $query = $this->pdo->prepare('SET STATEMENT max_statement_time=8 FOR ' . $sql);
            $query->execute($params);
            return $query->fetchAll();
        } catch (\PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1969) {
                throw new ChatException('La consulta tardó demasiado. Acota el periodo o indica un identificador exacto.');
            }
            throw $error;
        }
    }

    private function countRows(string $sql, array $params, array $filters): array
    {
        $row = $this->fetch("SELECT COUNT(*) AS registros FROM ({$sql}) autorizados", $params)[0];
        return ['filas' => [], 'hay_mas' => false, 'periodo' => array_intersect_key($filters, ['desde' => true, 'hasta' => true]),
            'totales' => ['registros' => (int) $row['registros']]];
    }

    private static function window(array $filters, string $order): array
    {
        $page = $filters['pagina'] ?? 1;
        $size = $filters['limite'] ?? self::DEFAULT_LIMIT;
        if (($filters['orden'] ?? 'recientes') === 'antiguos') {
            $order = str_replace(' DESC', ' ASC', $order);
            $date = explode(' ', $order, 2)[0];
            $order = "{$date} IS NULL ASC, {$order}";
        }
        return [$order, $page, $size, ($page - 1) * $size];
    }

    private function rows(
        string $sql, string $order, array $params, array $filters, string $kind,
        array $amounts = [], array $extraTotals = [], bool $paginationInSource = false
    ): array {
        $period = array_intersect_key($filters, ['desde' => true, 'hasta' => true]);
        if (($filters['contar'] ?? false) && !($filters['totalizar'] ?? false)) {
            return $this->countRows($sql, $params, $filters);
        }
        if ($filters['totalizar'] ?? false) {
            $sums = array_map(static fn (string $name): string => "ROUND(SUM({$name}), 2) AS {$name}", [...$amounts, ...$extraTotals]);
            $group = $kind === 'movimiento' ? 'moneda, tipo_movimiento' : 'moneda';
            $columns = implode(', ', [$group, 'COUNT(*) AS registros', ...$sums]);
            $totals = $this->fetch("SELECT {$columns} FROM ({$sql}) autorizados GROUP BY {$group} ORDER BY {$group}", $params);
            return ['filas' => [], 'hay_mas' => false, 'periodo' => $period, 'totales' => [
                'registros' => array_sum(array_column($totals, 'registros')), 'por_moneda' => $totals,
            ]];
        }

        [$order, $page, $pageSize, $offset] = self::window($filters, $order);
        $amountColumn = match ($kind) {
            'factura' => 'total',
            'movimiento' => 'monto',
            default => null,
        };
        $amountLookup = $amountColumn !== null && self::looksUpAmount($filters);
        if ($amountLookup) {
            $order = self::amountDistance($amountColumn, $filters['monto'], $params) . ", {$order}";
        }
        $limit = $pageSize + 1;
        $window = $paginationInSource ? '' : " LIMIT {$limit} OFFSET {$offset}";
        $rows = $this->fetch("{$sql} ORDER BY {$order}{$window}", $params);
        $data = array_slice($rows, 0, $pageSize);
        foreach ($data as &$row) {
            $row = self::safeText($row);
            $row['enlace'] = '?chat_registro=' . $kind . '&id=' . (int) $row['id'];
            if ($amountLookup) {
                $row['coincidencia_monto_exacta'] = round((float) $row[$amountColumn], 2) === (float) $filters['monto'];
            }
        }
        unset($row);
        return ['filas' => $data, 'hay_mas' => count($rows) > $pageSize, 'pagina' => $page, 'limite' => $pageSize,
            'varias_coincidencias' => count($rows) > 1 && (isset($filters['folio']) || isset($filters['uuid']) || isset($filters['monto']) || isset($filters['referencia_stp'])),
            'periodo' => $period] + ($amountLookup ? ['monto_buscado' => $filters['monto']] : []);
    }
}

