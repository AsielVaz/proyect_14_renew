<?php

declare(strict_types=1);

$dailyLoginMessage = auth_daily_login_message();
if ($dailyLoginMessage === null) {
    return;
}
?>
<dialog open class="glass-modal daily-login-message" id="dailyLoginMessage" aria-labelledby="dailyLoginMessageTitle" aria-describedby="dailyLoginMessageText">
    <div class="glass-modal-icon" aria-hidden="true">!</div>
    <div class="glass-modal-copy">
        <h2 id="dailyLoginMessageTitle">Mensaje diario</h2>
        <p class="daily-login-message-text" id="dailyLoginMessageText"><?= e($dailyLoginMessage['text']) ?></p>
    </div>
    <form method="post" class="glass-modal-actions">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="daily_login_message_dismiss">
        <span role="timer" id="dailyLoginMessageTimer"<?= $dailyLoginMessage['seconds'] === 0 ? ' hidden' : '' ?>>
            Puedes cerrar en <strong><?= e($dailyLoginMessage['seconds']) ?></strong> s
        </span>
        <button type="submit" class="button primary" id="dailyLoginMessageClose"<?= $dailyLoginMessage['seconds'] > 0 ? ' disabled' : '' ?>>Cerrar</button>
    </form>
    <?php if ($dailyLoginMessage['seconds'] > 0): ?>
        <noscript>Recarga la página después de 10 segundos para habilitar el botón de cierre.</noscript>
    <?php endif; ?>
</dialog>
<script nonce="<?= e(csp_nonce()) ?>">
(() => {
    const dialog = document.getElementById('dailyLoginMessage');
    const timer = document.getElementById('dailyLoginMessageTimer');
    const seconds = timer.querySelector('strong');
    const close = document.getElementById('dailyLoginMessageClose');
    const deadline = performance.now() + Number(seconds.textContent) * 1000;

    dialog.addEventListener('cancel', (event) => event.preventDefault());
    close.form.addEventListener('submit', (event) => {
        if (close.disabled) {
            event.preventDefault();
            return;
        }
        dialog.close?.();
    });
    if (typeof dialog.showModal === 'function') {
        dialog.close();
        dialog.showModal();
    }

    const update = () => {
        const remaining = Math.max(0, Math.ceil((deadline - performance.now()) / 1000));
        seconds.textContent = String(remaining);
        timer.hidden = remaining === 0;
        close.disabled = remaining > 0;
        if (remaining > 0) window.setTimeout(update, 100);
    };
    update();
})();
</script>
