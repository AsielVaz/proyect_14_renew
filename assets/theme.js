(() => {
    'use strict';

    const key = 's14-theme';
    const root = document.documentElement;
    let toggle;

    const apply = (dark) => {
        root.dataset.theme = dark ? 'dark' : 'light';
        if (toggle) {
            toggle.setAttribute('aria-checked', String(dark));
            toggle.title = dark ? 'Activar modo claro' : 'Activar modo oscuro';
        }
    };

    const restore = () => {
        try {
            apply(localStorage.getItem(key) === 'dark');
        } catch {
            // El navegador puede bloquear el almacenamiento incluso al leerlo.
        }
    };

    // Se ejecuta en el head, antes de que se pinte la página.
    restore();
    document.addEventListener('DOMContentLoaded', () => {
        toggle = document.querySelector('[data-theme-switch]');
        if (!toggle) return;
        apply(root.dataset.theme === 'dark');
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            apply(root.dataset.theme !== 'dark');
            try {
                localStorage.setItem(key, root.dataset.theme);
            } catch {
                // El cambio sigue disponible en esta página.
            }
        });
    });

    window.addEventListener('storage', (event) => {
        if (event.key === key || event.key === null) restore();
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) restore();
    });
})();
