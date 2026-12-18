document.querySelectorAll('.ticket-detail__cancellation-form').forEach((form) => {
    const selectAll = form.querySelector('[data-cancel-all]');
    const items = [...form.querySelectorAll('[data-cancel-item]:not(:disabled)')];
    if (!selectAll || !items.length) return;

    const sync = () => {
        const selected = items.filter((item) => item.checked).length;
        selectAll.checked = selected === items.length;
        selectAll.indeterminate = selected > 0 && selected < items.length;
    };

    selectAll.addEventListener('change', () => {
        items.forEach((item) => { item.checked = selectAll.checked; });
        sync();
    });
    items.forEach((item) => item.addEventListener('change', sync));
    sync();
});
