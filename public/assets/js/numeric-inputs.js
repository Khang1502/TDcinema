(() => {
    const fieldFor = (target) => target instanceof HTMLInputElement
        && (target.type === 'number' || target.type === 'tel' || target.name === 'phone'
            || (target.type === 'text' && target.inputMode === 'numeric'));

    const optionsFor = (field) => {
        const step = field.getAttribute('step');
        return {
            decimal: field.type === 'number' && (step === 'any' || (step !== null && Number(step) % 1 !== 0)),
            signed: field.type === 'number' && Number(field.getAttribute('min')) < 0,
        };
    };

    const clean = (value, field) => {
        const { decimal, signed } = optionsFor(field);
        const sign = signed && value.startsWith('-') ? '-' : '';
        const unsigned = value.replace(/-/g, '');
        if (!decimal) return sign + unsigned.replace(/[^0-9]/g, '');
        const parts = unsigned.replace(/[^0-9.]/g, '').split('.');
        return sign + parts[0] + (parts.length > 1 ? '.' + parts.slice(1).join('') : '');
    };

    const flagInvalid = (field) => field.dispatchEvent(new CustomEvent('numeric-invalid', {
        bubbles: true,
        detail: { message: 'Chỉ nhập số hợp lệ.' },
    }));

    const prepare = (field) => {
        if (!fieldFor(field) || field.dataset.numericPrepared) return;
        field.dataset.numericPrepared = 'true';
        const { decimal } = optionsFor(field);
        field.inputMode = decimal ? 'decimal' : 'numeric';
        if (field.type === 'tel' || field.name === 'phone' || (field.type === 'text' && field.inputMode === 'numeric')) field.pattern = '[0-9]*';
    };

    document.querySelectorAll('input').forEach(prepare);

    document.addEventListener('focusin', (event) => prepare(event.target));
    document.addEventListener('keydown', (event) => {
        const field = event.target;
        if (!fieldFor(field) || event.ctrlKey || event.metaKey || event.altKey || event.key.length !== 1) return;
        const { decimal, signed } = optionsFor(field);
        if (/[0-9]/.test(event.key)) return;
        if (decimal && event.key === '.' && !field.value.includes('.')) return;
        if (signed && event.key === '-' && !field.value.includes('-')) return;
        event.preventDefault();
        flagInvalid(field);
    });

    document.addEventListener('beforeinput', (event) => {
        const field = event.target;
        if (!fieldFor(field) || !event.inputType.startsWith('insert') || event.data === null) return;
        if (clean(event.data, field) !== event.data) {
            event.preventDefault();
            flagInvalid(field);
        }
    });

    document.addEventListener('paste', (event) => {
        const field = event.target;
        if (!fieldFor(field)) return;
        event.preventDefault();
        const original = event.clipboardData?.getData('text') ?? '';
        const value = clean(original, field);
        if (field.type === 'number') {
            field.value = value;
        } else {
            field.setRangeText(value, field.selectionStart, field.selectionEnd, 'end');
        }
        field.dispatchEvent(new Event('input', { bubbles: true }));
        if (value !== original) flagInvalid(field);
    });

    document.addEventListener('input', (event) => {
        const field = event.target;
        if (!fieldFor(field) || event.isComposing) return;
        if (field.type === 'number') {
            const value = clean(field.value, field);
            if (field.validity.badInput || field.value !== value) field.value = value;
            return;
        }
        const position = field.selectionStart ?? field.value.length;
        const before = clean(field.value.slice(0, position), field);
        const value = clean(field.value, field);
        if (field.value !== value) {
            field.value = value;
            field.setSelectionRange(before.length, before.length);
        }
    }, true);

    document.addEventListener('compositionend', (event) => {
        const field = event.target;
        if (!fieldFor(field)) return;
        field.value = clean(field.value, field);
        field.dispatchEvent(new Event('input', { bubbles: true }));
    });
})();
