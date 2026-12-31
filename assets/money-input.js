(() => {
    'use strict';

    // Trabajar con texto conserva los centavos y el punto mientras se escribe.
    const decimal = /^-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d*)?$/;
    const ungroup = value => value.replaceAll(',', '');
    const group = value => value.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    function raw(input) {
        const value = input.value;
        return decimal.test(value) && !/\.\d{3}/.test(value) ? ungroup(value).replace(/\.$/, '') : '';
    }

    function number(input) {
        return Number(raw(input) || NaN);
    }

    function format(input, regroup = false) {
        let value = input.value.trim().replace(/^\$\s*/, '').replace(/^(-?)\./, (_, sign) => sign + '0.');
        if (regroup) value = ungroup(value);
        const amount = Number(ungroup(value));
        if (!decimal.test(value) || !Number.isFinite(amount)) {
            input.setCustomValidity(input.value ? 'Escribe un importe válido, por ejemplo 1,234.56.' : '');
            return;
        }

        const [whole, cents] = ungroup(value).split('.');
        let error = '';
        if (cents?.length > 2) {
            error = 'Usa hasta dos decimales en el importe.';
        } else if (input.min && amount < Number(input.min)) {
            error = 'El importe mínimo es ' + group(input.min) + '.';
        } else if (input.max && amount > Number(input.max)) {
            error = 'El importe máximo es ' + group(input.max) + '.';
        }
        input.setCustomValidity(error);

        const grouped = group(whole.replace(/^(-?)0+(?=\d)/, '$1'));
        const display = cents === undefined ? grouped : grouped + '.' + cents;
        if (input.value === display) return;

        // Mantener a la derecha del cursor los mismos dígitos al editar en medio.
        let remaining = ungroup(input.value.slice(input.selectionStart)).trimEnd().length;
        let caret = display.length;
        while (remaining > 0 && caret > 0) {
            if (display[--caret] !== ',') remaining--;
        }
        input.value = display;
        input.setSelectionRange(caret, caret);
    }

    function set(input, value) {
        input.value = value;
        format(input);
    }

    function init(input) {
        // El tipo numérico queda como respaldo si no se carga este script.
        input.type = 'text';
        input.inputMode = 'decimal';
        format(input);

        let regroup = false;
        input.addEventListener('beforeinput', event => {
            const {value, selectionStart: start, selectionEnd: end} = input;
            // Las comas nuevas, incluso al pegar, deben estar bien agrupadas.
            regroup = value.includes(',') && decimal.test(value)
                && (event.inputType.startsWith('delete') || (event.data != null && !event.data.includes(',')));
            if (!regroup || start !== end || event.isComposing) return;
            // Si se borra junto a una coma, borrar el dígito contiguo en la misma operación.
            if (event.inputType === 'deleteContentBackward' && value[start - 1] === ',') {
                input.setSelectionRange(start - 2, start);
            } else if (event.inputType === 'deleteContentForward' && value[start] === ',') {
                input.setSelectionRange(start, start + 2);
            }
        });
        input.addEventListener('input', event => {
            if (!event.isComposing) format(input, regroup);
            regroup = false;
        });
        input.addEventListener('change', () => format(input));

        // Los complementos arman sus propias listas de facturas validadas e importes.
        if (input.name && !input.name.endsWith('[]')) {
            input.form.addEventListener('formdata', ({formData}) => {
                if (formData.has(input.name)) formData.set(input.name, raw(input));
            });
            input.form.addEventListener('reset', () => queueMicrotask(() => format(input)));
        }
    }

    window.MoneyInput = {init, set, raw, number};
    document.querySelectorAll('input[data-money]').forEach(init);
})();
