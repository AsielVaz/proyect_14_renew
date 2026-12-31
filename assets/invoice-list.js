(() => {
    'use strict';

    const list = document.querySelector('[data-invoice-list]');
    if (!list) return;
    const bar = list.querySelector('#invoiceArchive');
    const start = list.querySelector('[data-archive-start]');
    const cancel = bar.querySelector('[data-archive-cancel]');
    const download = bar.querySelector('[data-archive-download]');
    const all = bar.querySelector('[data-archive-all]');
    const count = bar.querySelector('[data-archive-count]');
    const message = list.querySelector('[data-archive-message]');
    const items = Array.from(list.querySelectorAll('[data-archive-item]'));
    const limit = Number(bar.dataset.limit);
    const storageKey = 's14-invoice-selection';
    const selection = new Set();
    let active = false;
    let busy = false;

    const notify = (text = '', error = false) => {
        message.hidden = !text;
        message.classList.toggle('is-error', error);
        message.textContent = text;
        if (error) message.scrollIntoView({block: 'nearest'});
    };

    const render = () => {
        let visible = 0;
        for (const item of items) {
            item.hidden = !active;
            item.disabled = busy;
            item.checked = selection.has(item.value);
            item.closest('tr').classList.toggle('is-selected', item.checked);
            if (item.checked) visible++;
        }
        start.hidden = active || !items.length;
        start.setAttribute('aria-expanded', String(active));
        bar.hidden = !active;
        list.classList.toggle('is-selecting', active);
        all.checked = items.length > 0 && visible === items.length;
        all.indeterminate = visible > 0 && visible < items.length;
        all.disabled = busy || !items.length;
        cancel.disabled = busy;
        download.disabled = busy || !selection.size;
        download.textContent = busy ? 'Preparando ZIP…' : 'Descargar ZIP';
        count.textContent = selection.size === 1 ? '1 factura seleccionada' : selection.size + ' facturas seleccionadas';
        if (selection.size > visible) count.textContent += ' · ' + (selection.size - visible) + ' de otras páginas';
        try {
            if (active) sessionStorage.setItem(storageKey, JSON.stringify({scope: bar.dataset.scope, ids: [...selection]}));
            else sessionStorage.removeItem(storageKey);
        } catch { /* La selección en esta página funciona sin almacenamiento. */ }
    };

    const restore = () => {
        // El alcance cambia con el usuario, los filtros o el módulo, pero no con la página.
        try {
            const saved = JSON.parse(sessionStorage.getItem(storageKey));
            active = saved?.scope === bar.dataset.scope && Array.isArray(saved.ids);
            selection.clear();
            if (active) saved.ids.forEach(id => selection.add(id));
        } catch { /* El almacenamiento puede estar desactivado. */ }
        render();
    };

    start.addEventListener('click', () => {
        active = true;
        notify();
        render();
        all.focus();
    });
    cancel.addEventListener('click', () => {
        active = false;
        selection.clear();
        notify();
        render();
        start.focus();
    });

    const choose = (controls, checked) => {
        notify();
        const ids = controls.map(item => item.value);
        if (checked && new Set([...selection, ...ids]).size > limit) {
            notify('Puedes descargar hasta ' + limit + ' facturas por ZIP. Reduce la selección.', true);
        } else {
            for (const id of ids) checked ? selection.add(id) : selection.delete(id);
        }
        render();
    };
    all.addEventListener('change', () => choose(items, all.checked));
    for (const item of items) {
        item.addEventListener('change', () => choose([item], item.checked));
        item.closest('tr').addEventListener('click', event => {
            if (!active || busy || event.target.closest('input, a, button, label, select, textarea')) return;
            if (!window.getSelection()?.toString()) item.click();
        });
    }

    download.addEventListener('click', async () => {
        if (busy || !selection.size) return;
        busy = true;
        notify();
        render();
        const payload = new FormData();
        payload.set('action', 'invoice_archive');
        payload.set('csrf_token', bar.querySelector('[name="csrf_token"]').value);
        for (const id of selection) payload.append('invoices[]', id);
        try {
            const response = await fetch(window.location.href, {method: 'POST', body: payload});
            const type = response.headers.get('Content-Type') || '';
            if (!response.ok || !type.startsWith('application/zip')) {
                const result = type.includes('application/json') ? await response.json() : null;
                throw new Error(result?.message || 'No se pudo descargar el ZIP. Verifica tu sesión e inténtalo de nuevo.');
            }
            const link = document.createElement('a');
            link.href = URL.createObjectURL(await response.blob());
            link.download = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'facturas.zip';
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            notify(selection.size === 1 ? 'Descarga iniciada para 1 factura.' : 'Descarga iniciada para ' + selection.size + ' facturas.');
            active = false;
            selection.clear();
        } catch (error) {
            notify(error instanceof TypeError ? 'No se pudo conectar. Reintenta la descarga.' : error.message, true);
        } finally {
            busy = false;
            render();
            (active ? download : start).focus({preventScroll: true});
            if (!active) message.scrollIntoView({block: 'nearest'});
        }
    });
    window.addEventListener('pageshow', event => { if (event.persisted) restore(); });
    restore();
})();
