# Chat de Sistema 14 para portales de clientes

La URL del iframe es `<APP_URL>/?chat_iframe=1`. En Laragon corresponde a `http://localhost/proyec_14/proyect_14/?chat_iframe=1`. El chat integrado en el panel conserva su propia entrada y sesión.

El iframe usa el motor de consultas de Sistema 14, DeepSeek Flash y la variable `DEEPSEEK_API_KEY` del servidor de Sistema 14. El portal anfitrión solo firma el acceso. El historial se guarda en las tablas `s14_chat_conversaciones`, `s14_chat_mensajes` y `s14_chat_consultas`, separado por origen del portal, usuario y cartera. El iframe habilita búsquedas, conteos, importes, saldo de cartera, STP, complementos y verificación del SAT según el alcance del cliente.

## Configuración

En el `.env` de Sistema 14 configura el origen exacto del portal y una clave HMAC aleatoria diferente para cada origen. Usa HTTPS fuera de localhost. Un origen consta de esquema, nombre de host y puerto si corresponde. Escribe el nombre de host en minúsculas y omite la barra final y los puertos predeterminados.

```dotenv
S14_CHAT_IFRAME_KEYS='{"https://clientes.ejemplo.com":"REEMPLAZAR_POR_CLAVE_ALEATORIA_PRIVADA"}'
```

Genera la clave con `bin2hex(random_bytes(32))`. Guarda el mismo valor como `S14_CHAT_IFRAME_SECRET` en **el servidor del portal anfitrión**. La clave autoriza a ese servidor a identificar clientes del Sistema 14. Usa un portal de confianza que autentique a cada cliente. Si hay un proxy, conserva la cabecera HTTP `Authorization` al enviar la solicitud a PHP. El webhook de revisión utiliza `S14_CHAT_REVIEW_WEBHOOK_URL` cuando está configurado.

## Endpoint del portal

En el portal crea un endpoint de solo lectura que exige una sesión autenticada del cliente, deriva `usuarios.id` y `usuarios.cliente` de esa sesión y de una consulta autorizada a la base compartida, y responde con `Cache-Control: no-store` y el siguiente JSON. El endpoint debe rechazar llamadas sin sesión o con un usuario distinto de `cliente`. Los identificadores se obtienen en el backend, fuera del control del navegador.

```php
$payload = [
    'aud' => 's14-chat-iframe',
    'origin' => 'https://clientes.ejemplo.com',
    'user_id' => (int) $idUsuarioAutenticado,
    'wallet_id' => (int) $idCarteraAsignada,
    'exp' => time() + 300,
];
$encoded = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
$signature = hash_hmac('sha256', $encoded, getenv('S14_CHAT_IFRAME_SECRET'));
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
echo json_encode(['ticket' => $encoded . '.' . $signature], JSON_THROW_ON_ERROR);
```

Comprueba que `S14_CHAT_IFRAME_SECRET` esté configurada antes de firmar. El ticket admite como máximo 10 minutos, viaja de navegador a navegador mediante `postMessage` con origen explícito y se conserva en memoria en el iframe. Evita poner el ticket en la URL, almacenamiento local o logs. Sistema 14 verifica la firma, el origen autorizado, el vencimiento, el rol `cliente` y la cartera asignada en la base de datos antes de cada solicitud. Los catálogos, reportes administrativos, saldos bancarios y líneas de estado de cuenta quedan fuera del alcance del iframe.

## Integración en la página

Ejecuta este JavaScript desde el portal. Ajusta la URL de Sistema 14 y la ruta del endpoint que firma el ticket. Crea el iframe después de registrar el evento para capturar el mensaje inicial.

```html
<div id="chat-s14"></div>
<script>
const chatUrl = new URL('https://sistema14.ejemplo.com/?chat_iframe=1');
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
