<?php

declare(strict_types=1);

namespace App;

final class Movements
{
    public static function all(): array
    {
        return [
            'sin-asignar' => [
                'label' => 'Movimientos sin asignar',
                'description' => 'Asigna depósitos o retiros a una cartera y calcula sus comisiones.',
                'action' => 'assign',
                'columns' => self::baseColumns(false, true, true),
            ],
            'asignados' => [
                'label' => 'Movimientos asignados',
                'description' => 'Movimientos con cartera asignada. Al desasignar se revierten sus comisiones.',
                'action' => 'unassign',
                'columns' => self::baseColumns(true, false),
            ],
            'consiliador-manual' => [
                'label' => 'Consiliador manual',
                'description' => 'Identifica al receptor de los depósitos internos pendientes de factura.',
                'columns' => [],
            ],
            'reasignar' => [
                'label' => 'Reasignación de movimientos',
                'description' => 'Revierte la asignación actual y vuelve a calcularla para otra cartera.',
                'action' => 'reassign',
                'columns' => self::baseColumns(true),
            ],
            'totales' => [
                'label' => 'Log de movimientos',
                'description' => 'Consulta general de movimientos capturados.',
                'columns' => [
                    'id' => 'ID',
                    'cliente' => ['label' => 'Cartera / empresa', 'secondary' => ['empresa' => 'Empresa']],
                    'monto' => ['label' => 'Monto', 'format' => 'money'],
                    'tipo_movimiento' => ['label' => 'Movimiento', 'secondary' => ['banco' => 'Banco']],
                    'fecha_banco' => ['label' => 'Fechas', 'secondary' => ['fecha_asignacion' => 'Asignado', 'fecha_captura' => 'Capturado']],
                    'asigno' => 'Asignó',
                ],
            ],
            'cartera' => [
                'label' => 'Movimientos por cartera',
                'description' => 'Consulta histórica de movimientos acreditables por cartera.',
                'columns' => [
                    'id' => 'ID',
                    'empresa' => ['label' => 'Origen', 'secondary' => ['cuenta' => 'Cuenta']],
                    'saldo_acreditable' => ['label' => 'Importes', 'format' => 'money', 'secondary' => ['monto' => 'Cantidad original'], 'secondaryFormat' => ['monto' => 'money']],
                    'tipo_movimiento' => ['label' => 'Movimiento', 'secondary' => ['detalles' => 'Detalle']],
                    'fecha_banco' => ['label' => 'Fechas', 'secondary' => ['fecha_asignacion' => 'Asignación']],
                    'origen_comision' => 'Origen comisión',
                ],
            ],
            'traspasos' => [
                'label' => 'Traspasos entre carteras',
                'description' => 'Entrada manual de una salida y una entrada compensadas.',
                'action' => 'transfer',
                'columns' => [
                    'id' => 'ID',
                    'origen' => ['label' => 'Ruta', 'secondary' => ['destino' => 'Destino']],
                    'monto' => ['label' => 'Monto', 'format' => 'money'],
                    'fecha' => 'Fecha', 'detalle' => 'Detalle',
                ],
            ],
            'capturas-manuales' => [
                'label' => 'Capturas manuales',
                'description' => 'Consulta capturas bancarias, registra movimientos manuales y revisa el historial de eliminaciones.',
                'action' => 'manual_capture',
                'columns' => [],
            ],
            'notificador' => [
                'label' => 'Notificador',
                'description' => 'Prepara mensajes pendientes para clientes con teléfono registrado.',
                'action' => 'notifier',
                'columns' => [],
            ],
            'stp' => [
                'label' => 'Movimientos STP',
                'description' => 'Órdenes registradas en la plantilla de ejecución STP.',
                'columns' => [
                    'id' => 'ID',
                    'cliente' => ['label' => 'Beneficiario', 'secondary' => ['nombre' => 'Nombre']],
                    'cuenta' => ['label' => 'Cuenta', 'secondary' => ['folio' => 'Folio']],
                    'monto' => ['label' => 'Monto', 'format' => 'money'],
                    'status' => ['label' => 'Estatus', 'secondary' => ['estado' => 'Estado', 'error' => 'Detalle']],
                    'fecha_creacion' => 'Fecha',
                    'cep' => ['label' => 'Comprobante', 'secondary' => ['notificado' => 'Enviado']],
                ],
            ],
            'correos-manuales' => [
                'label' => 'Cotizador por correo',
                'description' => 'Prepara cotizaciones con plantilla, revisa el HTML final y envía por correo.',
                'action' => 'manual_email',
                'restrictedTypes' => ManualEmailService::ALLOWED_USER_TYPES,
                'columns' => [],
            ],
        ];
    }

    public static function allowedFor(string $userType): array
    {
        $normalizedType = mb_strtolower(trim($userType), 'UTF-8');
        return array_filter(self::all(), static function (array $movement) use ($normalizedType): bool {
            $restricted = $movement['restrictedTypes'] ?? null;
            return !is_array($restricted) || in_array($normalizedType, $restricted, true);
        });
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function uniqueDetailText(mixed ...$values): string
    {
        return implode(' ', self::uniqueDetailParts(...$values));
    }

    public static function uniqueDetailParts(mixed ...$values): array
    {
        $unique = [];
        $seen = [];
        foreach ($values as $value) {
            $text = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
            if ($text === '') {
                continue;
            }
            $normalized = mb_strtolower($text, 'UTF-8');
            if (isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;
            $unique[] = $text;
        }
        return $unique;
    }

    public static function allowsNoDocumentOperator(int $operatorId): bool
    {
        $allowed = json_decode(\env_value('MOVEMENT_WITHOUT_DOCUMENT_USER_IDS', '[]'));
        return $operatorId > 0 && is_array($allowed) && in_array($operatorId, $allowed, true);
    }

    public static function invoiceDocumentId(mixed $value): int
    {
        $id = (int) $value;
        return $id > 0 && $id !== 2 ? $id : 0;
    }

    private static function baseColumns(
        bool $assigned,
        bool $showCreditable = true,
        bool $showReference = false
    ): array
    {
        $columns = ['id' => 'ID'];
        if ($assigned) {
            $columns['cliente'] = ['label' => 'Cartera', 'secondary' => ['asigno' => 'Asignó']];
        }
        $columns += [
            'empresa' => ['label' => 'Origen', 'secondary' => ['cuenta' => 'Cuenta', 'banco' => 'Banco']],
            'monto' => $assigned && $showCreditable
                ? ['label' => 'Importe', 'format' => 'money', 'secondary' => ['saldo_acreditable' => 'Acreditable'], 'secondaryFormat' => ['saldo_acreditable' => 'money']]
                : ['label' => $assigned ? 'Importe' : 'Monto', 'format' => 'money'],
            'tipo_movimiento' => ['label' => 'Movimiento', 'secondary' => ['detalles' => 'Detalle']],
        ];
        if ($showReference) {
            $columns['referencia'] = 'Referencia';
        }
        $columns['fecha_banco'] = $assigned
            ? ['label' => 'Fechas', 'secondary' => ['fecha_asignacion' => 'Asignado']]
            : 'Fecha';
        return $columns;
    }
}
