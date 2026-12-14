(() => {
    'use strict';

    const form = document.querySelector('[data-wallet-validation]');
    if (!form) return;

    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let firstInvalid = null;
    let feedback = null;

    const clearFeedback = () => {
        if (!feedback) return;
        const {target, message, description} = feedback;
        target.removeAttribute('data-wallet-invalid');
        target.removeAttribute('aria-invalid');
        if (description === null) target.removeAttribute('aria-describedby');
        else target.setAttribute('aria-describedby', description);
        message.remove();
        feedback = null;
    };

    form.addEventListener('invalid', (event) => {
        const field = event.target;
        const label = field.closest('label.field');
        if (!label) return;

        event.preventDefault();
        event.stopPropagation();
        if (firstInvalid) return;
        firstInvalid = field;

        window.requestAnimationFrame(() => {
            firstInvalid = null;
            if (field.validity.valid) return;

            const target = field.closest('.search-select')?.querySelector('.search-select-trigger') ?? field;
            const retry = feedback?.target === target;
            clearFeedback();
            if (retry) target.getBoundingClientRect();
            const message = document.createElement('small');
            message.id = field.id + '-validation';
            message.className = 'wallet-field-error';
            message.setAttribute('role', 'alert');

            const description = target.getAttribute('aria-describedby');
            feedback = {field, target, message, description};
            target.setAttribute('aria-describedby', [description, message.id].filter(Boolean).join(' '));
            target.setAttribute('aria-invalid', 'true');
            target.setAttribute('data-wallet-invalid', '');
            label.appendChild(message);
            message.textContent = field.validity.valueMissing ? 'Completa este campo.' : field.validationMessage;
            target.focus({preventScroll: true});
            label.scrollIntoView({behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'center'});
        });
    }, true);

    const clearCorrectedField = (event) => {
        if (feedback?.field === event.target && event.target.validity.valid) clearFeedback();
    };
    form.addEventListener('input', clearCorrectedField);
    form.addEventListener('change', clearCorrectedField);
})();
