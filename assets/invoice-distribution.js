(() => {
    'use strict';

    const root = document.querySelector('[data-distribution]');
    if (!root) return;

    const form = root.querySelector('#distributionForm');
    const amount = form.elements.amount;
    const calculate = form.querySelector('button[type="submit"]');
    const preview = root.querySelector('.distribution-preview');
    const empty = root.querySelector('.distribution-empty');
    const count = root.querySelector('.distribution-count');
    const total = root.querySelector('.distribution-total');
    const rows = root.querySelector('tbody');
    const actions = root.querySelector('.distribution-actions');
    const save = actions.querySelector('button');
    const back = actions.querySelector('a');
    const status = root.querySelector('.distribution-status');
    const error = root.querySelector('.distribution-error');
    const currency = new Intl.NumberFormat('es-MX', {style: 'currency', currency: 'MXN'});
    const money = cents => currency.format(cents / 100);
    let batch = null;
    let busy = false;

    async function post(data) {
        data.set('csrf_token', form.elements.csrf_token.value);
        const response = await fetch(form.getAttribute('action'), {
            method: 'POST', body: data, headers: {Accept: 'application/json'},
        });
        if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
            throw new Error('No se pudo verificar la sesión. Revisa el listado antes de volver a calcular.');
        }
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.message || 'Operación no disponible.');
        return result.data;
    }

    function lock(locked) {
        for (const control of [form.elements.issuer, form.elements.receiver, amount, calculate]) {
            control.disabled = locked;
        }
    }

    function reset() {
        if (busy) return;
        batch = null;
        preview.hidden = count.hidden = total.hidden = error.hidden = true;
        empty.hidden = false;
        status.textContent = '';
        status.classList.remove('is-error');
        calculate.querySelector('span').textContent = 'Calcular distribución';
        rows.replaceChildren();
    }

    // No reinterpretar comas mal colocadas como separadores de miles.
    function formatAmount() {
        const value = amount.value.replace(/^\s*\$?\s*/, '').trimEnd();
        if (!/^(?:\d{1,10}|\d{1,3}(?:,\d{3}){1,3})(?:\.\d{0,2})?$/.test(value)) return;
        const offset = amount.value.length - amount.selectionStart;
        const [whole, decimals] = value.replaceAll(',', '').split('.');
        const grouped = whole.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        amount.value = decimals === undefined ? grouped : grouped + '.' + decimals;
        const position = Math.max(0, amount.value.length - offset);
        amount.setSelectionRange(position, position);
    }
    amount.addEventListener('beforeinput', () => {
        const value = amount.value;
        if (!/^\d{1,3}(?:,\d{3}){1,3}(?:\.\d{0,2})?$/.test(value)) return;
        const ungrouped = index => value.slice(0, index).replaceAll(',', '').length;
        const start = ungrouped(amount.selectionStart);
        const end = ungrouped(amount.selectionEnd);
        amount.value = value.replaceAll(',', '');
        amount.setSelectionRange(start, end);
    });
    amount.addEventListener('input', formatAmount);
    amount.addEventListener('input', reset);
    form.elements.issuer.addEventListener('change', reset);
    form.elements.receiver.addEventListener('change', reset);

    function display(data) {
        batch = data;
        count.textContent = data.amounts.length === 1 ? '1 factura' : data.amounts.length + ' facturas';
        total.textContent = 'Total ' + money(data.total);
        root.querySelector('tfoot td').textContent = money(data.total);
        const fragment = document.createDocumentFragment();
        data.amounts.forEach((cents, i) => {
            const row = document.createElement('tr');
            for (const value of [i + 1, data.issuer, data.receiver, money(cents)]) {
                row.insertCell().textContent = value;
            }
            row.lastElementChild.appendChild(document.createElement('small'));
            fragment.appendChild(row);
        });
        rows.replaceChildren(fragment);
        empty.hidden = true;
        preview.hidden = count.hidden = total.hidden = false;
        actions.dataset.confirm = (data.amounts.length === 1 ? 'Se guardará 1 factura' : 'Se guardarán ' + data.amounts.length + ' facturas')
            + ' de ' + data.issuer + ' para ' + data.receiver + ' por un total de ' + money(data.total)
            + '. Quedarán pendientes de procesamiento, sin timbrar.';
        calculate.querySelector('span').textContent = 'Recalcular distribución';
        if (root.querySelector('.distribution-results').getBoundingClientRect().top > window.innerHeight * 0.75) {
            root.querySelector('.distribution-results').scrollIntoView({block: 'start'});
        }
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        reset();
        if (!form.checkValidity()) {
            error.textContent = 'Selecciona las dos empresas y escribe el monto a desahogar.';
            error.hidden = false;
            const missing = form.querySelector(':invalid');
            (missing.closest('.search-select')?.querySelector('button') || missing).focus();
            return;
        }
        formatAmount();
        const data = new FormData(form);
        busy = true;
        lock(true);
        calculate.querySelector('span').textContent = 'Calculando…';
        try {
            display(await post(data));
        } catch (e) {
            error.textContent = e.message;
            error.hidden = false;
            calculate.querySelector('span').textContent = 'Calcular distribución';
        } finally {
            busy = false;
            lock(false);
        }
    });

    // El primer envío lo intercepta la confirmación común de Sistema 14.
    actions.addEventListener('submit', async event => {
        if (event.defaultPrevented) return;
        event.preventDefault();
        if (busy || !batch) return;
        busy = true;
        lock(true);
        save.disabled = true;
        back.hidden = true;
        const label = save.querySelector('span');
        const failures = [];
        const size = batch.amounts.length;
        status.classList.remove('is-error');
        status.textContent = '';
        for (let i = 0; i < size; i++) {
            const note = rows.rows[i].querySelector('small');
            if (note.classList.contains('is-saved')) continue;
            label.textContent = 'Guardando ' + (i + 1) + ' de ' + size + '…';
            const data = new FormData();
            data.set('action', 'distribution_save');
            data.set('batch', batch.token);
            data.set('index', String(i));
            try {
                const result = await post(data);
                note.className = 'is-saved';
                note.textContent = 'Guardada #' + result.id;
            } catch (e) {
                note.className = 'is-error';
                note.textContent = 'Sin confirmar';
                failures.push({index: i + 1, message: e.message});
            }
        }
        if (!failures.length) {
            label.textContent = 'Guardado completo';
            location.assign('?invoice=list');
            return;
        }
        status.classList.add('is-error');
        status.textContent = 'Guardadas ' + (size - failures.length) + ' de ' + size + '. Revisa las filas '
            + failures.map(item => '#' + item.index).join(', ') + '. ' + failures[0].message;
        actions.dataset.confirm = 'Se reintentarán solo las filas sin confirmar de esta distribución.';
        label.textContent = 'Reintentar pendientes';
        back.hidden = false;
        save.disabled = false;
        busy = false;
    });
})();
