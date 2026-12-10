<?php

declare(strict_types=1);

return [
    'topics' => [
        'acceso' => [
            'title' => 'Acceso y permisos',
            'sections' => [
                [
                    'title' => 'Inicia sesión con tu cuenta de Sistema 14',
                    'paragraphs' => [
                        'Usa el mismo usuario y contraseña que utilizas en el sistema. Si tu cuenta requiere un segundo factor, captura el código vigente de tu aplicación de autenticación. Si ya registraste una passkey y la opción está habilitada, puedes entrar con tu huella, rostro o PIN del dispositivo.',
                        'El acceso a esta guía comparte la sesión de Sistema 14. Si tu sesión vence por inactividad, vuelve a entrar. En un equipo compartido, cierra la sesión al terminar.',
                    ],
                ],
                [
                    'title' => 'Qué puedes consultar y emitir',
                    'paragraphs' => [
                        'Con el rol Cliente puedes consultar los movimientos, facturas y complementos de tu cartera. Para emitir documentos necesitas que un administrador autorice la empresa emisora para tu usuario. Puedes consultar tu cartera aunque todavía no tengas empresas autorizadas para emitir.',
                        'Los operadores internos ven los módulos y acciones que permite su perfil. La cartera, la empresa emisora y el usuario son datos distintos. Elegir una cartera identifica al cliente de la operación, mientras que la empresa indica quién emite el documento.',
                    ],
                ],
            ],
        ],
        'inicio' => [
            'title' => 'Panel principal y carteras',
            'internal' => true,
            'sections' => [
                [
                    'title' => 'Lee los indicadores del inicio',
                    'paragraphs' => [
                        'Saldos internos resume la cartera interna 13. Movimientos pendientes muestra el importe y la cantidad de registros pendientes de asignación. Pulsa esa tarjeta para abrir Movimientos sin asignar. Diferencia de saldos compara los estados de cuenta capturados con los pagos registrados.',
                        'Las tarjetas de STP muestran el último saldo recibido de Umbrella y de Código y Chips. En Umbrella, Diferencia resta al saldo del API el saldo registrado de la cuenta bancaria 166. Revisa la fecha de actualización antes de comparar saldos.',
                    ],
                ],
                [
                    'title' => 'Encuentra una cartera y consulta sus movimientos',
                    'steps' => [
                        'En Carteras de clientes, escribe el nombre o la clave corta. La lista se ajusta mientras escribes. Puedes combinar la búsqueda con los filtros de saldo y movimientos.',
                        'Revisa el saldo acreditable y los indicadores de movimientos, cheques y facturas pendientes. Usa el control de actualización de la cartera cuando necesites consultar su saldo.',
                        'Abre Ver movimientos para consultar el histórico de la cartera. En Grupos de carteras puedes revisar los saldos de las carteras que comparten un grupo.',
                    ],
                ],
                [
                    'title' => 'Usa los accesos del encabezado',
                    'paragraphs' => [
                        'La calculadora de saldos estima cuánto necesitas o cuánto queda al aplicar las comisiones de una cartera. La calculadora de banking reparte un importe conforme a los porcentajes configurados para la empresa. El acceso de Fondeadora muestra los códigos disponibles y permite consultar por empresa.',
                    ],
                ],
            ],
        ],
        'movimientos' => [
            'title' => 'Movimientos y búsqueda',
            'sections' => [
                [
                    'title' => 'Busca movimientos asignados',
                    'steps' => [
                        'Escribe un importe, una descripción o un detalle. Mientras escribes se filtra la página visible. Pulsa Enter o Buscar para consultar el historial con los filtros seleccionados.',
                        'Para buscar únicamente en el nombre del cliente, escribe el texto entre comillas dobles. Por ejemplo, "Cartera Alfa" limita ese texto al nombre de la cartera.',
                        'Usa el rango de fechas y elige Fecha de banco o Fecha de asignación. La primera indica cuándo ocurrió la operación en el banco. La segunda indica cuándo se asignó en Sistema 14.',
                        'Combina los filtros de empresas, depósitos o retiros y documento según lo que necesites. En retiros, los filtros de con o sin documento se desactivan.',
                    ],
                ],
                [
                    'title' => 'Revisa y exporta un movimiento',
                    'paragraphs' => [
                        'Detalle reúne el detalle, la descripción detallada y la descripción. Si existe un documento relacionado, el menú de la fila permite abrirlo cuando tienes permiso. Para los retiros, la lista omite las acciones de factura y complemento.',
                        'Exportar a Excel usa la búsqueda, cartera, empresas y demás filtros. Descarga los resultados de todas las páginas con cliente, empresa, monto original, datos bancarios, fechas y descripciones. Los usuarios con rol Cliente descargan únicamente los movimientos de su cartera.',
                    ],
                ],
            ],
        ],
        'asignacion' => [
            'title' => 'Asignación y conciliación',
            'internal' => true,
            'sections' => [
                [
                    'title' => 'Asigna movimientos pendientes a una cartera',
                    'steps' => [
                        'Abre Movimientos sin asignar. Busca por los datos del depósito o retiro y selecciona la cartera destino en las filas que quieras procesar.',
                        'Pulsa Guardar asignaciones seleccionadas. Revisa la previsión de comisiones y el saldo acreditable antes de confirmar.',
                        'Los movimientos sin cartera seleccionada siguen pendientes. En Movimientos asignados puedes consultar el resultado y, según tus permisos, desasignar o reasignar.',
                    ],
                ],
                [
                    'title' => 'Relaciona un depósito con un documento',
                    'paragraphs' => [
                        'En un depósito asignado que aún necesita documento, el menú puede ofrecer Crear factura, Crear complemento o Asignar documento. Para relacionar uno existente, busca entre las facturas y complementos de la misma empresa dentro de la tolerancia de diez pesos. La fecha del documento no limita esa búsqueda.',
                        'El administrador puede marcar un depósito como Movimiento sin documento cuando no necesita comprobante. Usa Ver captura, si está disponible, para consultar la tabla del banco que originó el movimiento. Los usuarios con rol Cliente no tienen permiso para desasignar.',
                    ],
                ],
            ],
        ],
        'capturas' => [
            'title' => 'Empresas, bancos y capturas',
            'internal' => true,
            'sections' => [
                [
                    'title' => 'Carga una captura bancaria',
                    'steps' => [
                        'En Panel de empresas, abre la empresa y elige la cuenta donde ocurrió la operación. Copia la tabla del banco con sus encabezados y pega el contenido en el analizador.',
                        'Pulsa Analizar antes de cargar. Revisa los cargos, abonos, referencias, claves cortas detectadas y movimientos sin cartera. El análisis no registra movimientos.',
                        'Revisa el saldo anterior y el saldo proyectado. El sistema toma el saldo registrado y le suma los abonos y le resta los cargos de la captura.',
                        'Si el resumen coincide, guarda la captura. Antes de confirmar, verifica el número de facturas automáticas previstas y a qué clientes se asignarán.',
                    ],
                ],
                [
                    'title' => 'Registra o consulta una captura manual',
                    'paragraphs' => [
                        'En Movimientos → Capturas manuales, selecciona empresa y cuenta activa, captura fecha bancaria, tipo, monto, saldo y detalle. Desde el historial puedes consultar las capturas y los registros eliminados. El menú de movimientos puede abrir el contenido original de una captura.',
                        'Si el banco muestra la tabla junto a encabezados o elementos de presentación, conserva el encabezado de la tabla de movimientos. En BanBajío el analizador reconoce fechas como 07-Dic-2026 y separa cargos y abonos.',
                    ],
                ],
            ],
        ],
        'facturas' => [
            'title' => 'Facturas',
            'sections' => [
                [
                    'title' => 'Consulta facturas por método, fecha o saldo',
                    'paragraphs' => [
                        'En Facturación → Facturas puedes buscar por folio, UUID, cliente, RFC o monto. El selector Método de pago permite ver Todos, PPD o PUE. La etiqueta al inicio de la columna Pago identifica el método y el texto siguiente muestra su nombre completo.',
                        'El filtro de saldo distingue facturas liquidadas, pendientes y sin pagos. En una PUE con pago relacionado se muestra Liquidada. En una PPD se restan los complementos aplicados al total y se considera liquidada una diferencia de hasta diez pesos a favor o en contra. La lista también muestra cuántos pagos tiene aplicados una PPD.',
                        'Ver facturas pendientes filtra el timbrado, no el saldo. Incluye las facturas sin sello SAT desde el 1 de noviembre de 2026 y excluye los UUID con la palabra Error. El contador y el Excel de pendientes usan el mismo criterio. Solo automáticas filtra las facturas generadas por el sistema.',
                    ],
                ],
                [
                    'title' => 'Prepara y timbra una factura',
                    'steps' => [
                        'Abre la creación de factura disponible para tu perfil, por ejemplo desde un depósito elegible. Confirma empresa emisora, cartera, razón social de la clave corta y datos fiscales del receptor.',
                        'Elige método y forma de pago y el uso de CFDI. Agrega los conceptos en la ventana de edición. En facturación manual capturas el total con IVA de la partida y la cantidad para que el sistema calcule el precio unitario.',
                        'Revisa montos e impuestos. Guardar deja la factura disponible para revisión. Timbrar la guarda y solicita su emisión fiscal. Desde el listado también puedes timbrar una factura pendiente con el menú de la fila, si tienes autorización.',
                        'Cuando esté timbrada, consulta el PDF y el XML desde las acciones de la factura. Usa el envío o reenvío disponible tras revisar el destinatario.',
                    ],
                ],
            ],
        ],
        'complementos' => [
            'title' => 'Complementos de pago',
            'sections' => [
                [
                    'title' => 'Identifica las facturas PPD con saldo disponible',
                    'paragraphs' => [
                        'Al seleccionar la empresa y la clave corta, el sistema consulta las PPD pendientes del RFC receptor para esa emisora. Puede mostrar facturas del mismo RFC registradas en otra cartera. Una clave sin documentos disponibles para ese RFC aparece desactivada.',
                        'Si llegas desde un movimiento asignado, el formulario sugiere empresa y cartera. Verifica que correspondan al pago. La relación con una factura aporta su tratamiento fiscal y conserva la cartera elegida en el complemento.',
                    ],
                ],
                [
                    'title' => 'Aplica el pago y emite el comprobante',
                    'steps' => [
                        'Selecciona las facturas que recibieron el pago. El sistema propone la parcialidad y limita el importe aplicable al saldo pendiente de cada factura.',
                        'Revisa la distribución por factura. Si el complemento procede de un movimiento, el total aplicado tiene que cubrir el importe de ese movimiento.',
                        'Verifica el tratamiento fiscal mostrado por cada factura relacionada. Usa Guardar complemento para dejarlo preparado o Timbrar para guardarlo y solicitar la emisión.',
                        'Después del timbrado, el detalle del complemento permite consultar las facturas relacionadas y abrir el PDF o el XML.',
                    ],
                ],
            ],
        ],
        'operacion' => [
            'title' => 'Catálogos, reportes y avisos',
            'internal' => true,
            'sections' => [
                [
                    'title' => 'Configura carteras y empresas autorizadas',
                    'paragraphs' => [
                        'El administrador mantiene las carteras, claves cortas, empresas, bancos y conceptos desde Catálogos. La clave corta identifica al receptor fiscal y se usa para reconocer movimientos durante una captura. Activa la facturación automática únicamente para las claves que deban generar facturas durante la carga.',
                        'En la edición de usuarios, Características de facturación permite elegir Facturación particular, Facturación proveedor o Sin relación para cada empresa. Revisa los permisos del usuario y la empresa antes de guardar los cambios.',
                    ],
                ],
                [
                    'title' => 'Consulta los registros de operación',
                    'paragraphs' => [
                        'Usa Log Capturas para revisar el historial de capturas, Log de movimientos para localizar un registro y Log Timbres para consultar el timbrado. Movimientos STP permite revisar retiros y abrir los comprobantes disponibles. Los reportes y estadísticas tienen filtros propios.',
                        'En la ficha de la cartera, la configuración de avisos de saldos distingue sin notificación, por movimiento y al final del día. Revisa los correos de saldos y el modo configurado al investigar un aviso faltante.',
                    ],
                ],
                [
                    'title' => 'Prepara un correo operativo',
                    'paragraphs' => [
                        'Si tu perfil permite usar Correos manuales, elige empresa y plantilla, revisa destinatario y asunto y comprueba los adjuntos antes de enviar. En el Notificador puedes seleccionar destinatarios agrupados por teléfono y dejar el mensaje en la cola de avisos.',
                    ],
                ],
            ],
        ],
    ],
    'questions' => [
        ['title' => '¿Por qué el buscador en Movimientos solo filtra la página visible?', 'answer' => 'La búsqueda al escribir sirve para revisar la página actual. Pulsa Enter o Buscar para consultar el historial completo y aplicar los otros filtros.'],
        ['title' => '¿Qué hago si no encuentro un movimiento por fecha?', 'answer' => 'Prueba con Fecha de banco si conoces el día del depósito o retiro, o con Fecha de asignación si buscas cuándo se registró en la cartera. Revisa el rango, la empresa y el tipo de movimiento.'],
        ['title' => '¿Por qué el monto original y el saldo acreditable son distintos?', 'answer' => 'El monto original es el importe de la operación. El saldo acreditable refleja lo que se aplica a la cartera según el tipo de movimiento y las comisiones configuradas.'],
        ['title' => '¿Por qué no veo una empresa al preparar una factura?', 'answer' => 'La emisión depende de las empresas autorizadas para tu usuario. Pide al administrador que revise tu cartera y la configuración de Características de facturación.'],
        ['title' => '¿Por qué no aparece una factura con error en Pendientes de timbrado?', 'answer' => 'Las facturas cuyo UUID contiene Error se conservan en el listado general. Quita el filtro de pendientes y localízalas por folio para revisar el mensaje.'],
        ['title' => '¿Cuál es la diferencia entre Guardar y Timbrar?', 'answer' => 'Guardar registra los datos para revisión. Timbrar inicia la emisión fiscal. Antes de repetir una acción de timbrado, consulta el estado del documento para confirmar si ya tiene UUID.'],
        ['title' => '¿Por qué no puedo seleccionar una clave corta en Complementos?', 'answer' => 'Verifica la empresa emisora y el RFC. El selector habilita las claves para las que hay facturas PPD con saldo pendiente en la empresa elegida.'],
        ['title' => '¿Por qué el complemento pide usar todo el saldo del movimiento?', 'answer' => 'Si el formulario se abrió desde un movimiento asignado, la suma de los importes aplicados debe cubrirlo. Revisa la distribución y el saldo disponible de cada factura.'],
        ['title' => '¿Qué hago si una captura de banco no reconoce la tabla?', 'answer' => 'Vuelve a copiar la tabla con la fila que contiene los encabezados de fecha y cargo, abono o importe. Revisa que hayas elegido la cuenta del banco al que pertenece la tabla.', 'internal' => true],
        ['title' => '¿Dónde reviso el CEP de un retiro STP?', 'answer' => 'Busca el retiro en Movimientos STP. Usa el botón CEP para consultar Banxico o S14 cuando el comprobante interno esté disponible.', 'internal' => true],
        ['title' => '¿Por qué no aparece el botón para desasignar o crear un documento?', 'answer' => 'La acción depende del rol, del tipo de movimiento y de los documentos que ya tenga vinculados. En el portal Cliente se permite consultar la cartera propia, pero la desasignación corresponde al personal autorizado.'],
        ['title' => '¿Qué conviene enviar al reportar una incidencia?', 'answer' => 'Indica el módulo, la acción, la fecha aproximada y el mensaje mostrado. Comparte los identificadores necesarios únicamente por el canal interno autorizado y evita incluir contraseñas, códigos de acceso o documentos completos.'],
    ],
];
