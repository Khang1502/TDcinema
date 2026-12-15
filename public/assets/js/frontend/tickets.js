const detailButtons = document.querySelectorAll('.btn-detail');
const modal = document.getElementById('ticketModal');
const modalClose = document.getElementById('modalClose');
let returnFocus = null;

detailButtons.forEach((btn) => {
    btn.addEventListener('click', () => {
        returnFocus = btn;
        document.getElementById('modalTitle').textContent = btn.dataset.title || '';
        document.getElementById('modalFormat').textContent = (btn.dataset.format || '2D') + ' \u00B7 ' + (btn.dataset.age || 'T13');
        document.getElementById('modalCinema').textContent = btn.dataset.cinema ? `Rạp: ${btn.dataset.cinema}` : '';
        document.getElementById('modalRoom').textContent = btn.dataset.room ? `Phòng: ${btn.dataset.room}` : '';
        document.getElementById('modalTime').textContent = btn.dataset.time || '';
        document.getElementById('modalStatus').textContent = btn.dataset.status || '';
        document.getElementById('modalSeat').textContent = btn.dataset.seat || '';
        document.getElementById('modalCode').textContent = btn.dataset.code || '';
        document.getElementById('modalPrice').textContent = btn.dataset.price || '';
        const foodOrders = JSON.parse(btn.dataset.foodOrders || '[]');
        const foodSection = document.getElementById('modalFoodOrders');
        const foodList = document.getElementById('modalFoodOrdersList');
        foodList.replaceChildren();
        foodOrders.forEach((order) => {
            const item = document.createElement('div');
            item.className = 'modal-food-orders__item';
            if (order.qr) {
                const qr = document.createElement('img');
                qr.className = 'modal-food-orders__qr';
                qr.src = order.qr;
                qr.alt = `QR nhận bắp nước ${order.code}`;
                qr.width = 176;
                qr.height = 176;
                item.append(qr);
            }
            const code = document.createElement('strong');
            code.textContent = `Mã dự phòng: ${order.code}`;
            const status = document.createElement('span');
            status.textContent = order.received ? 'Đã nhận đủ' : order.fulfilled > 0
                ? `Đã nhận ${order.fulfilled}/${order.total} phần` : 'Chưa nhận';
            item.append(code, status);
            foodList.append(item);
        });
        foodSection.hidden = foodOrders.length === 0;
        document.getElementById('modalNote').textContent = btn.dataset.note || '';
        document.getElementById('modalPoster').src = btn.dataset.poster || '';
        document.getElementById('modalQr').src = btn.dataset.qr || '';
        document.getElementById('modalCheckin').hidden = !btn.dataset.code || !btn.dataset.qr;
        const save = document.getElementById('modalSaveTicket');
        const printUrl = btn.dataset.printUrl || '';
        if (printUrl) {
            save.href = printUrl;
            save.removeAttribute('aria-disabled');
            save.removeAttribute('tabindex');
        } else {
            save.removeAttribute('href');
            save.setAttribute('aria-disabled', 'true');
            save.setAttribute('tabindex', '-1');
        }
        const emailUrl = btn.dataset.emailUrl || '';
        document.getElementById('modalEmailForm').action = emailUrl || '#';
        document.getElementById('modalEmailTicket').disabled = !emailUrl;
        document.getElementById('modalActionsNote').hidden = !!(printUrl || emailUrl);
        modal.style.display = 'flex';
        modalClose.focus();
    });
});

function closeTicketModal() {
    modal.style.display = 'none';
    returnFocus?.focus();
}

modalClose?.addEventListener('click', closeTicketModal);
modal?.addEventListener('click', (event) => {
    if (event.target === modal) closeTicketModal();
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && modal?.style.display === 'flex') closeTicketModal();
});
