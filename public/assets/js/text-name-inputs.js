(() => {
    const nameField = (field) => field instanceof HTMLInputElement
        && !['hidden', 'submit', 'button'].includes(field.type)
        && (['name', 'title', 'director', 'actors', 'bank_account_name', 'brand_name',
            'company_name', 'about_title', 'support_title', 'editorial_title', 'contact_title'].includes(field.name)
            || field.name.endsWith('[label]')
            || field.dataset.registerField === 'name');
    const startsWithName = (value) => /^[\p{L}\p{N}]/u.test(value);
    const message = 'Tên phải bắt đầu bằng chữ hoặc số, không dùng khoảng trắng hay ký tự đặc biệt ở đầu.';

    const validate = (field) => {
        if (field instanceof HTMLTextAreaElement && field.name === 'components_text') {
            const invalid = field.value.split(/\r?\n/u).some((line) =>
                line.trim() !== '' && !/^\s*[0-9]+\s*\|\s*[\p{L}\p{N}]/u.test(line));
            field.setCustomValidity(invalid ? 'Mỗi thành phần cần nhập theo dạng số lượng|tên; tên bắt đầu bằng chữ hoặc số.' : '');
            if (invalid) field.setAttribute('aria-invalid', 'true');
            else field.removeAttribute('aria-invalid');
            return;
        }
        if (!nameField(field)) return;
        const parts = field.name === 'actors' ? field.value.split(',') : [field.value];
        const invalid = field.value !== '' && parts.some((part, index) =>
            !startsWithName(index === 0 ? part : part.trimStart()));
        field.setCustomValidity(invalid ? message : '');
        if (invalid) field.setAttribute('aria-invalid', 'true');
        else field.removeAttribute('aria-invalid');
    };

    document.querySelectorAll('input, textarea[name="components_text"]').forEach(validate);
    document.addEventListener('input', (event) => validate(event.target), true);
    document.addEventListener('change', (event) => validate(event.target), true);
    document.addEventListener('submit', (event) => {
        event.target.querySelectorAll('input, textarea[name="components_text"]').forEach(validate);
    }, true);
})();
