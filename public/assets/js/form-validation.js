(() => {
    const serverErrors = (() => {
        try { return JSON.parse(document.getElementById('form-validation-errors')?.textContent || '{}'); }
        catch { return {}; }
    })();
    const controls = 'input:not([type="hidden"]):not([type="button"]):not([type="submit"]),select,textarea';
    const fieldKey = (name) => name.replace(/\[([^\]]+)\]/g, '.$1');
    const canValidate = (field) => field instanceof HTMLInputElement
        || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement;

    const feedbackHost = (field) => {
        const parent = field.parentElement;
        if (!parent || parent.matches('[data-link-list], .settings-link-row, .fe-link-row')) return null;
        return parent;
    };

    const messageFor = (field) => {
        if (field.validity.customError) return field.validationMessage;
        if (field.validity.valueMissing) return 'Vui lòng nhập thông tin này.';
        if (field.validity.badInput || field.validity.stepMismatch) return 'Vui lòng nhập số hợp lệ.';
        if (field.validity.patternMismatch && (field.type === 'tel' || field.inputMode === 'numeric')) return 'Chỉ nhập chữ số.';
        if (field.validity.typeMismatch || field.validity.patternMismatch) return 'Giá trị chưa đúng định dạng.';
        if (field.validity.rangeUnderflow || field.validity.rangeOverflow) return 'Giá trị nằm ngoài phạm vi cho phép.';
        return 'Vui lòng kiểm tra lại giá trị.';
    };

    const show = (field, message) => {
        field.classList.add('has-input-error');
        field.setAttribute('aria-invalid', 'true');
        const host = feedbackHost(field);
        if (!host) return;
        let note = [...host.querySelectorAll(':scope > .field-validation-error')]
            .find((candidate) => candidate.dataset.for === field.name);
        if (!note) {
            note = document.createElement('small');
            note.className = 'field-validation-error';
            note.dataset.for = field.name;
            host.append(note);
        }
        note.textContent = message;
        note.hidden = false;
    };

    const clear = (field) => {
        field.classList.remove('has-input-error');
        field.removeAttribute('aria-invalid');
        const host = feedbackHost(field);
        if (!host) return;
        [...host.querySelectorAll(':scope > .field-validation-error')]
            .filter((note) => note.dataset.for === field.name)
            .forEach((note) => note.remove());
    };

    document.querySelectorAll(controls).forEach((field) => {
        const key = fieldKey(field.name);
        const message = Object.prototype.hasOwnProperty.call(serverErrors, key) ? serverErrors[key] : null;
        if (typeof message === 'string' && message !== '') show(field, message);
        else if (field.getAttribute('aria-invalid') === 'true') show(field, messageFor(field));
    });

    document.addEventListener('invalid', (event) => {
        if (canValidate(event.target)) show(event.target, messageFor(event.target));
    }, true);
    document.addEventListener('focusout', (event) => {
        const field = event.target;
        if (!canValidate(field) || !field.matches(controls) || field.disabled) return;
        if (!field.validity.valid) show(field, messageFor(field));
    }, true);
    document.addEventListener('input', (event) => {
        const field = event.target;
        if (!canValidate(field) || !field.matches(controls)) return;
        if (field.validity.valid) clear(field);
        else if (field.classList.contains('has-input-error') || field.value !== '') show(field, messageFor(field));
    });
    document.addEventListener('numeric-invalid', (event) => {
        if (canValidate(event.target)) show(event.target, event.detail?.message || 'Chỉ nhập số hợp lệ.');
    });
})();
