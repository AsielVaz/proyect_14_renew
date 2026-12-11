# Chat de Sistema 14 para portales de clientes

La URL del iframe es `<APP_URL>/?chat_iframe=1&origin=<origen del portal>`. En Laragon la base es `http://localhost/proyec_14/proyect_14/?chat_iframe=1`. Si el portal comparte el origen de Sistema 14, puede omitir `origin`. El chat integrado en el panel conserva su propia entrada y sesión.

El iframe usa el motor de consultas de Sistema 14, DeepSeek Flash y la variable `DEEPSEEK_API_KEY` del servidor de Sistema 14. El portal anfitrión solicita acceso con una API key compartida. El historial se guarda en las tablas `s14_chat_conversaciones`, `s14_chat_mensajes` y `s14_chat_consultas`, separado por origen del portal, usuario y cartera. El cliente puede consultar, contar y sumar sus facturas y sus pagos asociados, incluidos los complementos vinculados y el estado fiscal en el SAT.

## Configuración

Configura el mismo valor de `S14_CHAT_IFRAME_API_KEY` en los archivos `.env` de Sistema 14 y del servidor del portal. Genera la clave con `bin2hex(random_bytes(32))`. Usa HTTPS fuera de localhost.

```dotenv
S14_CHAT_IFRAME_API_KEY=REEMPLAZAR_POR_CLAVE_ALEATORIA_PRIVADA
```

La clave autoriza al servidor del portal a identificar clientes de Sistema 14. Mantenla en el servidor. Si hay un proxy, conserva la cabecera HTTP `Authorization` al enviar la solicitud a PHP. El webhook de revisión utiliza `S14_CHAT_REVIEW_WEBHOOK_URL` cuando está configurado.

## Endpoint del portal

En el portal crea `GET /api/chat-ticket`. Exige una sesión autenticada del rol cliente y obtiene `usuarios.id` de esa sesión. Usa el origen público configurado del portal (esquema, host y puerto cuando corresponda). El servidor envía esos dos datos a Sistema 14 como formulario URL-encoded y devuelve el ticket de corta duración al navegador. La cartera se obtiene en Sistema 14 a partir de `usuarios.cliente → clientes.id`. Un ID o un origen enviado por el navegador no debe controlar esta petición del servidor.

```php
$key = getenv('S14_CHAT_IFRAME_API_KEY');
if (!is_string($key) || strlen($key) < 32) {
    http_response_code(503);
    exit;
}
$request = curl_init('https://sistema14.ejemplo.com/?chat_iframe=1&chat_api=ticket');
curl_setopt_array($request, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'user_id' => $idUsuarioAutenticado,
        'origin' => 'https://clientes.ejemplo.com',
    ]),
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 8,
]);
$response = curl_exec($request);
$status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
$data = is_string($response) ? json_decode($response, true) : null;
header('Cache-Control: no-store, private');
if ($status !== 200 || !is_string($data['ticket'] ?? null)) {
    http_response_code($status === 403 ? 403 : 502);
    exit;
}
header('Content-Type: application/json; charset=UTF-8');
echo json_encode(['ticket' => $data['ticket']], JSON_THROW_ON_ERROR);
```

Sistema 14 emite el ticket por cinco minutos. El navegador lo pasa al iframe mediante `postMessage` con un origen explícito y el iframe lo conserva en memoria. Evita poner el ticket en la URL, almacenamiento local o logs. El iframe solo recibe mensajes de la ventana padre del origen indicado en su URL. El servidor comprueba la firma, el vencimiento, el rol `cliente` y la cartera asignada en cada consulta. Las órdenes y los pagos STP, los traspasos, los movimientos sin factura, los saldos de cartera y los reportes internos quedan fuera del alcance. Los hilos creados antes de aplicar esta restricción permanecen fuera del historial del iframe para evitar que vuelvan a mostrar información anterior.

## Integración en la página

Ejecuta este JavaScript desde el portal. Ajusta la URL de Sistema 14 y la ruta del endpoint que firma el ticket. Crea el iframe después de registrar el evento para capturar el mensaje inicial.

```html
<div id="chat-s14"></div>
<script>
const chatUrl = new URL('https://sistema14.ejemplo.com/?chat_iframe=1');
chatUrl.searchParams.set('origin', window.location.origin);
const frame = document.createElement('iframe');
frame.title = 'Asistente de consultas de Sistema 14';
frame.style.cssText = 'width:100%;height:min(700px,85dvh);border:0';
frame.src = chatUrl.href;
let requesting = false;
let lastTicketAt = 0;

window.addEventListener('message', async (event) => {
    if (event.origin !== chatUrl.origin || event.source !== frame.contentWindow
        || !['s14:chat:ready', 's14:chat:auth-required'].includes(event.data?.type)
        || requesting || Date.now() - lastTicketAt < 2000) return;
    requesting = true;
    try {
        const response = await fetch('/api/chat-ticket', { credentials: 'same-origin', cache: 'no-store' });
        if (!response.ok) throw new Error('No se pudo autorizar el chat.');
        const { ticket } = await response.json();
        lastTicketAt = Date.now();
        frame.contentWindow.postMessage({ type: 's14:chat:authorize', ticket }, chatUrl.origin);
    } catch {
        document.getElementById('chat-s14').textContent = 'Vuelve a iniciar sesión para acceder al asistente.';
    } finally {
        requesting = false;
    }
});
document.getElementById('chat-s14').append(frame);
</script>
```

Cuando un ticket caduca, el iframe solicita uno nuevo y abre una conversación en blanco. El cliente puede continuar el hilo desde **Conversaciones**. El botón **Ver registro** conserva el permiso de cartera y los botones PDF/XML descargan solo documentos autorizados. Si el portal aplica CSP propia, permite el origen de Sistema 14 en `frame-src`.
