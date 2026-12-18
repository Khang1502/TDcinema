(() => {
    const menu = document.querySelector('[data-staff-request-menu]');
    if (!menu) return;

    const trigger = menu.querySelector('summary');
    const list = menu.querySelector('[data-staff-request-list]');
    let latestId = Number(menu.dataset.latestId || 0);
    let lastHtml = null;
    let refreshing = false;

    document.addEventListener('click', event => {
        if (!menu.contains(event.target)) menu.open = false;
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menu.open) {
            menu.open = false;
            trigger.focus();
        }
    });

    function showToast(title, url) {
        document.querySelector('.staff-request-toast')?.remove();
        const toast = document.createElement('div');
        toast.className = 'staff-request-toast';
        toast.setAttribute('role', 'status');
        const heading = document.createElement('strong');
        heading.textContent = 'Có yêu cầu mới';
        const description = document.createElement('p');
        description.textContent = title;
        const link = document.createElement('a');
        link.href = url;
        link.textContent = 'Mở để xử lý →';
        const close = document.createElement('button');
        close.type = 'button';
        close.setAttribute('aria-label', 'Đóng thông báo');
        close.textContent = '×';
        close.addEventListener('click', () => toast.remove());
        toast.append(heading, description, link, close);
        document.body.append(toast);
        window.setTimeout(() => toast.remove(), 12000);
    }

    async function refresh() {
        if (refreshing || document.visibilityState === 'hidden') return;
        refreshing = true;
        try {
            const response = await fetch(menu.dataset.summaryUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!response.ok) return;
            const data = await response.json();
            const count = Number(data.count || 0);
            document.querySelectorAll('[data-staff-request-count]').forEach(element => {
                element.textContent = String(count);
                element.classList.toggle('has-requests', count > 0);
                element.setAttribute('aria-label', `${count} yêu cầu cần xử lý`);
            });
            trigger.classList.toggle('has-requests', count > 0);
            trigger.setAttribute('aria-label', `Yêu cầu: ${count} cần xử lý`);
            if (lastHtml !== data.html) {
                list.innerHTML = data.html;
                lastHtml = data.html;
            }
            const newId = Number(data.latest_id || 0);
            if (newId > latestId && data.latest_url) showToast(data.latest_title, data.latest_url);
            latestId = newId;
        } catch (_) {
            // A temporary network failure must not interrupt the admin page.
        } finally {
            refreshing = false;
        }
    }

    window.setInterval(refresh, 20000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refresh();
    });
})();
