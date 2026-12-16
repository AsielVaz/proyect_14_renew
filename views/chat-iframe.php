<!doctype html>
<html lang="es-MX">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Asistente de consultas · Sistema 14</title>
    <script src="<?= e(versioned_asset('assets/theme.js')) ?>"></script>
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/theme.css')) ?>">
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/app.css')) ?>">
    <link rel="stylesheet" href="<?= e(versioned_asset('assets/chat.css')) ?>">
</head>
<body>
    <div class="s14-chat-embed-launcher">
        <?php require __DIR__ . '/chat-launcher.php'; ?>
    </div>
    <?php require __DIR__ . '/chat.php'; ?>
    <dialog class="s14-chat-embed-detail" aria-labelledby="s14-chat-embed-title" data-chat-embed-detail>
        <header>
            <h2 id="s14-chat-embed-title">Detalle del registro</h2>
            <button type="button" class="button" data-chat-embed-close>Cerrar</button>
        </header>
        <p class="s14-chat-status" role="status" data-chat-embed-status></p>
        <div class="s14-chat-record" data-chat-embed-body></div>
    </dialog>
    <script src="<?= e(versioned_asset('assets/chat.js')) ?>"></script>
</body>
</html>
