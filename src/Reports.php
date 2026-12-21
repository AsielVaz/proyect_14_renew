<?php

declare(strict_types=1);

namespace App;

final class Reports
{
    public static function all(): array
    {
        return [
            'ingreso-stp' => [
                'label' => 'Reportes de ingreso STP',
                'description' => 'Operaciones de ingreso registradas por STP.',
                'exportCsv' => false,
                'columns' => [
                    'fechaOperacion' => ['label' => 'Fecha', 'format' => 'date'],
                    'claveRastreo' => 'Clave de rastreo',
                    'nombreOrdenante' => 'Nombre del ordenante',
                    'cuentaOrdenante' => 'Cuenta del ordenante',
                    'nombreBeneficiario' => 'Nombre del beneficiario',
                    'cuentaBeneficiario' => 'Cuenta del beneficiario',
                    'monto' => ['label' => 'Monto', 'format' => 'money'],
                ],
            ],
            'accesos' => [
                'label' => 'Acceso al sistema',
                'description' => 'Inicios correctos, errores, bloqueos y vencimientos con su explicación técnica.',
                'columns' => [
                    'usuario' => 'Usuario', 'resultado' => 'Resultado', 'evento' => 'Evento',
                    'metodo' => 'Método', 'dispositivo' => 'Dispositivo', 'ip' => 'Dirección IP',
                    'fecha' => 'Fecha', 'hora_i' => 'Hora', 'detalle' => 'Explicación detallada',
                    'activa' => 'Sesión activa',
                ],
            ],
            'bitacora' => [
                'label' => 'Log Capturas',
                'description' => 'Actividad registrada por usuario y empresa.',
                'columns' => [
                    'usuario' => 'Usuario', 'hora' => 'Hora', 'fecha' => 'Fecha', 'accion' => 'Acción',
                    'monto' => ['label' => 'Monto', 'format' => 'money'], 'empresa' => 'Empresa',
                ],
            ],
            'log-general' => [
                'label' => 'Log General',
                'description' => 'Cambios registrados en el sistema y el usuario que realizó cada acción.',
                'columns' => [
                    'fecha' => ['label' => 'Fecha y hora', 'format' => 'datetime'],
                    'usuario' => 'Usuario', 'modulo' => 'Módulo', 'accion' => 'Acción',
                ],
            ],
            'disparador' => [
                'label' => 'Ejecuciones del disparador',
                'description' => 'Movimientos automáticos entre bancas.',
                'columns' => [
                    'id' => 'ID', 'fecha' => 'Fecha', 'banca_nueva' => 'Banca nueva',
                    'banca_original' => 'Banca original', 'monto' => ['label' => 'Monto', 'format' => 'money'],
                    'usuario_registro' => 'Usuario', 'sistema' => 'Sistema',
                ],
            ],
            'conta' => [
                'label' => 'Conta14',
                'description' => 'Depósitos que tienen una factura, un complemento de pago o ambos, junto con el registro documental correspondiente.',
                'columns' => [
                    'pago_id' => 'ID pago', 'documentos' => 'Documentos relacionados',
                    'empresa' => 'Empresa', 'cliente' => 'Cliente', 'cuenta' => 'Cuenta',
                    'tipo_movimiento' => 'Tipo de movimiento',
                    'monto' => ['label' => 'Monto del pago', 'format' => 'money'],
                    'fecha_pago' => 'Fecha de banco', 'fecha_asignacion' => 'Fecha de asignación',
                    'detalle_pago' => 'Detalle del pago',
                    'factura_id' => 'ID factura', 'factura_folio' => 'Serie / folio factura',
                    'factura_uuid' => 'UUID factura',
                    'factura_total' => ['label' => 'Total factura', 'format' => 'money'],
                    'factura_estado' => 'Registro de factura',
                    'complemento_id' => 'ID complemento', 'complemento_folio' => 'Serie / folio complemento',
                    'complemento_uuid' => 'UUID complemento',
                    'complemento_total' => ['label' => 'Total complemento', 'format' => 'money'],
                    'complemento_fecha' => 'Fecha de pago del complemento',
                    'complemento_estado' => 'Registro de complemento',
                ],
            ],
            'conta-interno' => [
                'label' => 'Conta 14 (interno)',
                'description' => 'Facturas internas emparejadas con pagos por importe exacto.',
                'columns' => [
                    'factura_id' => 'Factura', 'fecha_factura' => 'Fecha factura', 'uuid' => 'Folio fiscal',
                    'importe_factura' => ['label' => 'Importe factura', 'format' => 'money'],
                    'pago_id' => 'Pago', 'monto_pago' => ['label' => 'Monto pago', 'format' => 'money'],
                    'fecha_pago' => 'Fecha pago', 'empresa' => 'Empresa', 'cuenta' => 'Cuenta',
                    'detalles' => 'Detalles del pago',
                ],
            ],
            'pagos-saldo' => [
                'label' => 'Relación depósitos documentos',
                'description' => 'Pagos relacionados con facturas y su importe restante.',
                'columns' => [
                    'id' => 'ID', 'empresa' => 'Empresa', 'banco' => 'Banco',
                    'monto' => ['label' => 'Monto', 'format' => 'money'], 'tipo_movimiento' => 'Tipo de movimiento',
                    'descripcion' => 'Descripción', 'descripcion_detallada' => 'Descripción detallada',
                    'fecha_banco' => 'Fecha de banco', 'restante' => ['label' => 'Restante', 'format' => 'money'],
                    'folios_asociados' => 'Folios asociados',
                ],
            ],
            'timbres' => [
                'label' => 'Log Timbres',
                'description' => 'Intentos de timbrado agrupados por factura.',
                'columns' => [
                    'id' => 'ID', 'id_factura' => 'ID factura', 'uuid' => 'Folio fiscal timbrado',
                    'usuario_timbro' => 'Usuario timbró', 'fecha_timbrado' => 'Hora de timbrado',
                    'conteo' => 'Cantidad de timbres',
                ],
            ],
            'facturas-eliminadas' => [
                'label' => 'Facturas canceladas',
                'description' => 'Últimas 1,000 facturas trasladadas al histórico de eliminadas.',
                'columns' => self::invoiceColumns(true),
            ],
            'facturas-captura-eliminada' => [
                'label' => 'Facturas eliminadas por captura',
                'description' => 'Facturas marcadas con el estado CAPDEL.',
                'columns' => self::invoiceColumns(false),
            ],
            'facturas-canceladas' => [
                'label' => 'Facturas canceladas',
                'description' => 'Facturas eliminadas que conservan folio fiscal.',
                'columns' => self::invoiceColumns(true),
            ],
            'banking' => [
                'label' => 'Banking',
                'description' => 'Registros del periodo con un porcentaje real fuera del rango aceptable por proveedor.',
                'dateFilter' => true,
                'columns' => [
                    'empresa_origen' => 'Empresa', 'proveedor' => 'Proveedor',
                    'total' => ['label' => 'Total facturado', 'format' => 'money'],
                    'porcentaje_real' => ['label' => 'Porcentaje real', 'format' => 'percent'],
                    'porcentaje_sugerido' => ['label' => 'Porcentaje sugerido', 'format' => 'percent'],
                    'rango' => 'Rango aceptable', 'estado' => 'Estado',
                ],
            ],
            'correos-factura' => [
                'label' => 'Log de correos de facturas',
                'description' => 'Peticiones y respuestas de facturas y complementos enviados por correo.',
                'columns' => [
                    'origen' => 'Correo de origen', 'destino' => 'Correo destino',
                    'peticion' => 'Mensaje de petición', 'respuesta' => 'Mensaje respuesta',
                    'fecha_envia' => 'Hora de petición', 'fecha_recibe' => 'Hora de respuesta',
                ],
            ],
            'correos-contexto' => [
                'label' => 'Log de correos contextuales',
                'description' => 'Mensajes contextuales separados en petición y respuesta.',
                'columns' => [
                    'empresa_origen' => 'Empresa origen', 'empresa_destino' => 'Empresa destino',
                    'mensaje' => 'Mensaje', 'respuesta' => 'Respuesta',
                    'fecha_entrega' => 'Hora de petición', 'fecha_respuesta' => 'Hora de respuesta',
                ],
            ],
        ];
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    private static function invoiceColumns(bool $users): array
    {
        $columns = [
            'id' => 'ID factura', 'folio_interno' => 'Folio interno', 'metodo_pago' => 'Método de pago',
            'forma_pago' => 'Forma de pago', 'empresa' => 'Empresa que factura',
            'total_iva' => ['label' => 'Total con IVA', 'format' => 'money'], 'cliente' => 'Cliente',
            'fecha_timbrado' => 'Fecha de timbrado', 'uuid' => 'Folio fiscal', 'rfc' => 'RFC',
        ];
        if ($users) {
            $columns['usuarios'] = 'Usuarios';
        }
        return $columns;
    }
}
