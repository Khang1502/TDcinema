document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('[data-counter-form]');
    if (!form) return;
    const maxSeats = Number(form.dataset.maxSeats || 8);
    const preferredCinemaId = form.dataset.shiftCinemaId || '';
    const saleModeInputs = [...form.querySelectorAll('input[name="sale_mode"]')];
    const isFoodOnly = () => saleModeInputs.some(input => input.value === 'food' && input.checked);

    const filters = Object.fromEntries(
        ['movie', 'cinema', 'room', 'date', 'showtime'].map(key => [key, form.querySelector(`[data-filter="${key}"]`)])
    );
    const originalShowtimeId = filters.showtime.value;
    const initialFilters = Object.fromEntries(Object.entries(filters).map(([key, select]) => [key, select.value]));
    const stages = [
        { key: 'cinema', stage: 'cinemas', placeholder: 'Chọn rạp' },
        { key: 'room', stage: 'rooms', placeholder: 'Chọn phòng' },
        { key: 'date', stage: 'dates', placeholder: 'Chọn ngày' },
        { key: 'showtime', stage: 'showtimes', placeholder: 'Chọn giờ chiếu' },
    ];
    const loadError = form.querySelector('[data-showtime-load-error]');
    let filterVersion = 0;

    function fillSelect(select, placeholder, options, selected = '') {
        select.replaceChildren(new Option(placeholder, ''));
        options.forEach(({ value, label }) => select.add(new Option(label, value)));
        select.value = options.some(option => String(option.value) === String(selected)) ? String(selected) : '';
        select.disabled = options.length === 0;
    }

    function updateSeatVisibility() {
        const seatContent = form.querySelector('[data-seat-content]');
        const seatPlaceholder = form.querySelector('[data-seat-placeholder]');
        const seatAvailability = form.querySelector('[data-seat-availability]');
        if (seatContent && seatPlaceholder) {
            const showingOriginal = !originalShowtimeId || filters.showtime.value === originalShowtimeId;
            seatContent.hidden = !showingOriginal;
            seatPlaceholder.hidden = showingOriginal;
            if (seatAvailability) seatAvailability.hidden = !showingOriginal;
        }
    }

    async function loadFrom(index, selected = {}) {
        const version = ++filterVersion;
        loadError.hidden = true;
        for (const { key, placeholder } of stages.slice(index)) fillSelect(filters[key], placeholder, []);
        updateSeatVisibility();

        for (const { key, stage, placeholder } of stages.slice(index)) {
            if (!filters.movie.value || (key !== 'cinema' && !filters.cinema.value)
                || (['date', 'showtime'].includes(key) && !filters.room.value)
                || (key === 'showtime' && !filters.date.value)) break;
            const url = new URL(form.dataset.showtimeOptionsUrl, window.location.href);
            url.searchParams.set('stage', stage);
            url.searchParams.set('movie_id', filters.movie.value);
            if (filters.cinema.value) url.searchParams.set('cinema_id', filters.cinema.value);
            if (filters.room.value) url.searchParams.set('room_id', filters.room.value);
            if (filters.date.value) url.searchParams.set('date', filters.date.value);
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!response.ok) throw new Error('Unable to load showtimes');
                const data = await response.json();
                if (version !== filterVersion) return;
                let options = data.options || [];
                if (key === 'cinema' && preferredCinemaId) {
                    options = [...options].sort((first, second) =>
                        Number(String(second.value) === preferredCinemaId) - Number(String(first.value) === preferredCinemaId)
                    ).map(option => String(option.value) === preferredCinemaId
                        ? { ...option, label: `${option.label} · Ca đang trực` } : option);
                }
                fillSelect(filters[key], placeholder, options,
                    selected[key] || (key === 'cinema' ? preferredCinemaId : ''));
                updateSeatVisibility();
                if (!filters[key].value) break;
            } catch (error) {
                if (version !== filterVersion) return;
                loadError.hidden = false;
                break;
            }
        }
    }

    filters.movie.disabled = filters.movie.options.length <= 1;
    if (filters.movie.value) loadFrom(0, initialFilters);
    else stages.forEach(({ key, placeholder }) => fillSelect(filters[key], placeholder, []));
    filters.movie.addEventListener('change', () => loadFrom(0));
    filters.cinema.addEventListener('change', () => loadFrom(1));
    filters.room.addEventListener('change', () => loadFrom(2));
    filters.date.addEventListener('change', () => loadFrom(3));
    filters.showtime.addEventListener('change', () => {
        updateSeatVisibility();
        if (filters.showtime.value) {
            const url = new URL(form.dataset.createUrl, window.location.href);
            url.searchParams.set('showtime_id', filters.showtime.value);
            window.location.assign(url);
        }
    });

    const moviePicker = form.querySelector('[data-movie-picker]');
    const movieMenu = form.querySelector('[data-movie-menu]');
    const movieSearch = form.querySelector('[data-movie-search]');
    const movieResults = form.querySelector('[data-movie-results]');
    const movieEmpty = form.querySelector('[data-movie-empty]');
    if (moviePicker && movieMenu && movieSearch && movieResults && movieEmpty) {
        const movieOptions = [...filters.movie.options].filter(option => option.value);
        const normalizeMovieName = name => name.normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .replace(/đ/gi, 'd').toLocaleLowerCase('vi').trim();
        const visibleMovieOptions = () => [...movieResults.querySelectorAll('[role="option"]:not([hidden])')];
        let restoringFocus = false;
        const filterMovieOptions = () => {
            const query = normalizeMovieName(movieSearch.value);
            movieResults.querySelectorAll('[role="option"]').forEach(option => {
                option.hidden = !normalizeMovieName(option.textContent).includes(query);
            });
            movieEmpty.hidden = visibleMovieOptions().length > 0;
        };
        const closeMovieMenu = () => {
            movieMenu.hidden = true;
            movieSearch.setAttribute('aria-expanded', 'false');
        };
        const openMovieMenu = () => {
            if (movieSearch.disabled) return;
            movieMenu.hidden = false;
            movieSearch.setAttribute('aria-expanded', 'true');
            filterMovieOptions();
        };
        const chooseMovie = value => {
            filters.movie.value = value;
            movieSearch.value = filters.movie.selectedOptions[0]?.textContent.trim() || '';
            movieResults.querySelectorAll('[role="option"]').forEach(option => {
                option.setAttribute('aria-selected', String(option.dataset.value === value));
            });
            closeMovieMenu();
            restoringFocus = true;
            movieSearch.focus();
            restoringFocus = false;
            filters.movie.dispatchEvent(new Event('change', { bubbles: true }));
        };
        movieOptions.forEach((option, index) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.id = `counter-movie-option-${index}`;
            item.className = 'counter-movie-option';
            item.dataset.value = option.value;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', String(option.value === filters.movie.value));
            item.textContent = option.textContent.trim();
            item.addEventListener('click', () => chooseMovie(option.value));
            item.addEventListener('keydown', event => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeMovieMenu();
                    restoringFocus = true;
                    movieSearch.focus();
                    restoringFocus = false;
                } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    const items = visibleMovieOptions();
                    const current = items.indexOf(item);
                    if (items.length) items[(current + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
                }
            });
            movieResults.append(item);
        });
        movieSearch.addEventListener('input', () => {
            const selectedName = filters.movie.selectedOptions[0]?.textContent.trim() || '';
            if (filters.movie.value && normalizeMovieName(movieSearch.value) !== normalizeMovieName(selectedName)) {
                filters.movie.value = '';
                filters.movie.dispatchEvent(new Event('change', { bubbles: true }));
            }
            openMovieMenu();
        });
        movieSearch.addEventListener('keydown', event => {
            const items = visibleMovieOptions();
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                items[event.key === 'ArrowDown' ? 0 : items.length - 1]?.focus();
            } else if (event.key === 'Enter') {
                event.preventDefault();
                if (items.length) chooseMovie(items[0].dataset.value);
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closeMovieMenu();
                movieSearch.value = filters.movie.value ? filters.movie.selectedOptions[0]?.textContent.trim() || '' : '';
            }
        });
        movieSearch.value = filters.movie.value ? filters.movie.selectedOptions[0]?.textContent.trim() || '' : '';
        movieSearch.disabled = movieOptions.length === 0;
        moviePicker.classList.add('is-enhanced');
        movieSearch.hidden = false;
        movieSearch.addEventListener('focus', () => {
            if (restoringFocus) return;
            openMovieMenu();
            if (filters.movie.value) movieSearch.select();
        });
        movieSearch.addEventListener('click', () => {
            openMovieMenu();
            if (filters.movie.value) movieSearch.select();
        });
        moviePicker.addEventListener('focusout', () => {
            window.setTimeout(() => { if (!moviePicker.contains(document.activeElement)) closeMovieMenu(); }, 0);
        });
        document.addEventListener('click', event => {
            if (!moviePicker.contains(event.target)) closeMovieMenu();
        });
    }

    const seatInputs = [...form.querySelectorAll('input[name="seat_ids[]"]')];
    const foodInputs = [...form.querySelectorAll('[data-food-quantity]')];
    const money = value => `${new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 2 }).format(value)}đ`;
    function setSeatPrices(prices = {}) {
        seatInputs.forEach(input => {
            const quoted = prices[String(input.value)];
            const price = Number.isSafeInteger(quoted) && quoted >= 0 ? quoted : Number(input.dataset.guestPrice);
            input.dataset.price = String(price);
            const label = input.closest('.counter-seat');
            const code = input.dataset.code;
            if (label) {
                label.title = `${code} · ${money(price)}${input.disabled ? ' · Không khả dụng' : ''}`;
                const displayed = label.querySelector('.counter-seat__price');
                if (displayed && !input.disabled) displayed.textContent = money(price);
            }
            input.setAttribute('aria-label', `Ghế ${code}, ${new Intl.NumberFormat('vi-VN').format(price)} đồng${input.disabled ? ', không khả dụng' : ''}`);
        });
        updateSeats();
    }
    let seatTotal = 0;
    let foodTotal = 0;
    let promotions = [];
    let membershipBenefit = null;
    let amountDue = 0;
    let transferHasFraction = false;
    const cashInput = form.querySelector('[data-counter-cash-received]');
    const paymentMethods = [...form.querySelectorAll('[data-counter-payment-method]')];
    const transferMethodInput = paymentMethods.find(input => input.value === 'bank_transfer');
    let transferAvailable = !!transferMethodInput && !transferMethodInput.disabled;
    const cashPanel = form.querySelector('[data-counter-cash-panel]');
    const transferPanel = form.querySelector('[data-counter-transfer-panel]');
    const transferQr = form.querySelector('[data-counter-transfer-qr]');
    const transferAmount = form.querySelector('[data-counter-transfer-amount]');
    const transferConfirmed = form.querySelector('[data-counter-transfer-confirmed]');
    function selectedPaymentMethod() {
        return paymentMethods.find(input => input.checked && !input.disabled)?.value || '';
    }
    function updatePayment() {
        const method = selectedPaymentMethod();
        const isCash = method === 'cash';
        const isTransfer = method === 'bank_transfer';
        const isComplimentary = (seatTotal > 0 || foodTotal > 0) && amountDue === 0;
        transferHasFraction = amountDue > 0 && Math.round(amountDue * 100) % 100 !== 0;
        const complimentaryNotice = form.querySelector('[data-counter-complimentary]');
        if (complimentaryNotice) complimentaryNotice.hidden = !isComplimentary;
        if (cashPanel) cashPanel.hidden = !isCash || isComplimentary;
        if (cashInput) {
            cashInput.disabled = !isCash;
            cashInput.required = isCash && !isComplimentary;
            if (isCash && isComplimentary) cashInput.value = '0';
        }
        if (transferPanel) transferPanel.hidden = !isTransfer || isComplimentary;
        if (transferConfirmed) {
            transferConfirmed.disabled = !isTransfer || isComplimentary || transferHasFraction;
            transferConfirmed.required = isTransfer && !isComplimentary && !transferHasFraction;
        }
        if (transferAmount) transferAmount.value = isTransfer && amountDue > 0 && !transferHasFraction ? String(Math.round(amountDue)) : '';
        const fractionalNotice = form.querySelector('[data-counter-transfer-fractional]');
        if (fractionalNotice) fractionalNotice.hidden = !isTransfer || !transferHasFraction;
        const due = form.querySelector('[data-counter-transfer-due]');
        if (due) due.textContent = money(amountDue);
        if (transferQr && transferPanel?.dataset.qrTemplate) {
            const showQr = isTransfer && amountDue > 0 && !transferHasFraction;
            transferQr.hidden = !showQr;
            form.querySelector('[data-counter-transfer-empty]').hidden = showQr || transferHasFraction;
            form.querySelector('[data-counter-transfer-error]').hidden = true;
            if (showQr) {
                const url = new URL(transferPanel.dataset.qrTemplate);
                url.searchParams.set('amount', String(Math.round(amountDue)));
                const nextQrUrl = url.toString();
                if (transferQr.getAttribute('src') !== nextQrUrl) {
                    if (transferConfirmed) transferConfirmed.checked = false;
                    transferQr.src = nextQrUrl;
                }
            } else {
                if (transferConfirmed) transferConfirmed.checked = false;
                transferQr.removeAttribute('src');
            }
        }
        const submit = form.querySelector('[data-counter-submit]');
        if (submit) submit.textContent = isFoodOnly() ? (isComplimentary ? 'Xác nhận đơn bắp nước 0 đ'
            : (isTransfer ? 'Xác nhận đã nhận chuyển khoản và tạo đơn bắp nước' : 'Xác nhận đã thu tiền và tạo đơn bắp nước'))
            : (isComplimentary ? 'Xác nhận đơn 0 đ và tạo vé'
                : (isTransfer ? 'Xác nhận đã nhận chuyển khoản và tạo vé' : 'Xác nhận đã thu tiền và tạo vé'));
    }
    paymentMethods.forEach(input => input.addEventListener('change', () => { updatePayment(); syncSaleSubmit(); }));
    transferQr?.addEventListener('error', () => {
        transferQr.hidden = true;
        form.querySelector('[data-counter-transfer-error]').hidden = false;
    });
    const bankSettings = document.querySelector('[data-counter-bank-settings]');
    const bankSettingsForm = bankSettings?.querySelector('[data-counter-bank-form]');
    form.querySelector('[data-open-transfer-settings]')?.addEventListener('click', () => bankSettings?.showModal());
    bankSettings?.querySelectorAll('[data-close-transfer-settings]').forEach(button => {
        button.addEventListener('click', () => bankSettings.close());
    });
    bankSettingsForm?.addEventListener('submit', async event => {
        event.preventDefault();
        const status = bankSettingsForm.querySelector('[data-counter-bank-status]');
        const saveButton = bankSettingsForm.querySelector('[data-counter-bank-save]');
        status.textContent = 'Đang lưu thông tin chuyển khoản…';
        status.classList.remove('is-error');
        saveButton.disabled = true;
        try {
            const response = await fetch(bankSettingsForm.dataset.updateUrl, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body: new FormData(bankSettingsForm),
            });
            const result = await response.json();
            if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Không lưu được thông tin chuyển khoản.');
            const transferChoice = paymentMethods.find(input => input.value === 'bank_transfer');
            if (transferChoice) {
                transferAvailable = !!result.enabled;
                transferChoice.disabled = !transferAvailable;
                transferChoice.checked = transferAvailable;
            }
            if (!result.enabled) {
                const cashChoice = paymentMethods.find(input => input.value === 'cash' && !input.disabled);
                if (cashChoice) cashChoice.checked = true;
            }
            if (transferPanel) {
                if (result.qr_template) transferPanel.dataset.qrTemplate = result.qr_template;
                else delete transferPanel.dataset.qrTemplate;
            }
            if (transferConfirmed) transferConfirmed.checked = false;
            form.querySelector('[data-counter-bank-bin]').textContent = result.bank_bin;
            form.querySelector('[data-counter-transfer-bank-bin]').value = result.bank_bin;
            form.querySelector('[data-counter-bank-account]').textContent = result.bank_account;
            form.querySelector('[data-counter-bank-name]').textContent = result.bank_account_name;
            form.querySelector('[data-counter-transfer-bank-account]').value = result.bank_account;
            form.querySelector('[data-counter-transfer-choice-status]').textContent = result.enabled
                ? 'Quét VietQR có sẵn số tiền cần trả.' : 'Đang tạm dừng.';
            if (!result.enabled && transferQr) transferQr.removeAttribute('src');
            updatePayment();
            syncSaleSubmit();
            status.textContent = result.message;
        } catch (error) {
            status.classList.add('is-error');
            status.textContent = error.message || 'Không lưu được thông tin chuyển khoản.';
        } finally {
            saveButton.disabled = false;
        }
    });
    function updateCash() {
        if (!cashInput) return;
        const received = Math.max(0, Number(cashInput.value) || 0);
        form.querySelector('[data-counter-cash-due]').textContent = money(amountDue);
        form.querySelector('[data-counter-cash-change]').textContent = money(Math.max(0, received - amountDue));
        const short = Math.max(0, amountDue - received);
        form.querySelector('[data-counter-cash-short]').textContent = money(short);
        form.querySelector('[data-counter-cash-short-line]').hidden = short === 0;
    }
    cashInput?.addEventListener('input', updateCash);
    function estimatedPromoDiscount(promotion, subtotal, memberDiscount = 0) {
        const basis = Math.max(0, subtotal - (promotion.stack_with_membership ? memberDiscount : 0));
        return Math.round(Math.min(basis, promotion.maximum_discount_amount || Infinity,
            promotion.type === 'percent' ? basis * promotion.value / 100 : promotion.value));
    }
    function updateGrandTotal() {
        const ticketSubtotal = isFoodOnly() ? 0 : seatTotal;
        const subtotal = ticketSubtotal + foodTotal;
        form.querySelector('[data-counter-seat-subtotal]').textContent = money(ticketSubtotal);
        form.querySelector('[data-counter-food-subtotal]').textContent = money(foodTotal);
        form.querySelector('[data-counter-subtotal]').textContent = money(subtotal);
        const isMember = form.querySelector('input[name="customer_type"][value="member"]')?.checked
            && form.querySelector('[data-member-id]')?.value;
        const tierDiscount = isMember ? Math.round(subtotal * (membershipBenefit?.discount_percent || 0) / 100) : 0;
        const promotionInputs = form.querySelectorAll('input[name="promo_code"]');
        promotionInputs.forEach(input => {
            const item = promotions.find(promo => promo.code === input.value);
            input.disabled = !!item && (subtotal < Number(item.minimum_order_amount || 0)
                || (item.cinema_id && String(item.cinema_id) !== String(isFoodOnly() ? preferredCinemaId : filters.cinema.value))
                || (item.budget_limit_amount !== null
                    && Number(item.budget_spent_amount || 0) + estimatedPromoDiscount(item, subtotal, tierDiscount) > Number(item.budget_limit_amount)));
            input.closest('label')?.classList.toggle('is-unavailable', input.disabled);
            if (input.disabled) input.checked = false;
        });
        if (promotionInputs.length && !form.querySelector('input[name="promo_code"]:checked')) promotionInputs[0].checked = true;
        const code = form.querySelector('input[name="promo_code"]:checked')?.value || '';
        const promotion = isMember ? promotions.find(item => item.code === code) : null;
        const discount = promotion
            ? (promotion.stack_with_membership ? tierDiscount : 0) + estimatedPromoDiscount(promotion, subtotal, tierDiscount)
            : tierDiscount;
        const line = form.querySelector('[data-counter-discount-line]');
        line.hidden = !promotion && discount <= 0;
        form.querySelector('[data-counter-discount-label]').textContent = promotion
            ? `${promotion.stack_with_membership ? 'Ưu đãi hạng + ' : ''}Mã ${promotion.code}` : `Ưu đãi hạng ${membershipBenefit?.level || 'thành viên'}`;
        form.querySelector('[data-counter-discount]').textContent = `−${money(discount)}`;
        amountDue = Math.round(Math.max(0, subtotal - discount) * 100) / 100;
        const quotedAmount = form.querySelector('[data-counter-quoted-amount]');
        if (quotedAmount) quotedAmount.value = String(Math.round(amountDue));
        form.querySelector('[data-counter-grand-total]').textContent = money(amountDue);
        updateCash();
        updatePayment();
    }
    function updateSeats() {
        const selected = seatInputs.filter(input => input.checked && !input.disabled);
        const names = selected.map(input => input.dataset.code);
        seatTotal = selected.reduce((sum, input) => sum + Number(input.dataset.price), 0);
        const selectedText = form.querySelector('[data-counter-selected-seats]');
        const countText = form.querySelector('[data-counter-seat-count]');
        const totalText = form.querySelector('[data-counter-total]');
        if (selectedText) selectedText.textContent = names.length ? names.join(', ') : 'Chưa chọn ghế';
        if (countText) countText.textContent = `${selected.length} ghế`;
        if (totalText) totalText.textContent = money(seatTotal);
        updateGrandTotal();
    }
    seatInputs.forEach(input => input.addEventListener('change', () => {
        if (seatInputs.filter(seat => seat.checked).length > maxSeats) {
            input.checked = false;
            window.alert(`Chỉ có thể chọn tối đa ${maxSeats} ghế.`);
        }
        updateSeats();
    }));
    updateSeats();
    function updateFood() {
        const foodTotalCents = foodInputs.reduce((sum, input) => {
            const unitCents = isFoodOnly() ? Number(input.dataset.priceCents) : Number(input.dataset.price) * 100;
            const label = input.closest('.counter-food-card')?.querySelector('[data-food-unit-price]');
            if (label) label.textContent = `${money(unitCents / 100)} / phần`;
            return sum + Math.max(0, Number(input.value) || 0) * unitCents;
        }, 0);
        foodTotal = foodTotalCents / 100;
        form.querySelector('[data-counter-food-total]').textContent = money(foodTotal);
        updateGrandTotal();
    }
    foodInputs.forEach(input => input.addEventListener('input', () => { updateFood(); syncSaleSubmit(); }));
    updateFood();

    const guestRadio = form.querySelector('input[name="customer_type"][value="guest"]');
    const memberRadio = form.querySelector('input[name="customer_type"][value="member"]');
    const guestOptions = form.querySelector('[data-guest-options]');
    const registrationToggle = form.querySelector('[data-guest-register-toggle]');
    const registrationPanel = form.querySelector('[data-guest-registration]');
    const registrationInputs = [...form.querySelectorAll('[data-register-field]')];
    const registerCustomerButton = form.querySelector('[data-register-customer]');
    const registrationStatus = form.querySelector('[data-register-status]');
    const memberPanel = form.querySelector('[data-member-panel]');
    const memberInput = form.querySelector('[data-member-input]');
    const memberId = form.querySelector('[data-member-id]');
    const results = form.querySelector('[data-member-results]');
    const status = form.querySelector('[data-member-status]');
    const promotionPanel = form.querySelector('[data-member-promotions]');
    const promotionList = form.querySelector('[data-promo-list]');
    const promoEmpty = form.querySelector('[data-promo-empty]');
    const promoLoading = form.querySelector('[data-promo-loading]');
    const promoLoadError = form.querySelector('[data-promo-load-error]');
    let searchTimer;
    let searchController;
    let promotionController;
    let activeIndex = -1;
    let registrationPending = false;
    let memberPricingStatus = memberRadio.checked && memberId.value ? 'loading' : 'idle';

    function syncSaleSubmit() {
        const submit = form.querySelector('[data-counter-submit]');
        if (!submit) return;
        if (isFoodOnly()) {
            submit.disabled = !preferredCinemaId || !paymentMethods.some(input => !input.disabled)
                || (selectedPaymentMethod() === 'bank_transfer' && transferHasFraction)
                || registrationPending || (guestRadio.checked && registrationToggle.checked)
                || (memberRadio.checked && (!memberId.value || memberPricingStatus !== 'ready'));
            return;
        }
        submit.disabled = !preferredCinemaId || !paymentMethods.some(input => !input.disabled)
            || (selectedPaymentMethod() === 'bank_transfer' && transferHasFraction)
            || registrationPending || (guestRadio.checked && registrationToggle.checked)
            || (memberRadio.checked && (!memberId.value || memberPricingStatus !== 'ready'));
    }

    syncSaleSubmit();

    function closeResults() {
        results.hidden = true;
        memberInput.setAttribute('aria-expanded', 'false');
        memberInput.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    }

    function setStatus(message, isError = false) {
        status.textContent = message;
        status.classList.toggle('is-error', isError);
    }

    function clearRegistrationErrors() {
        form.querySelectorAll('[data-register-error]').forEach(error => {
            error.textContent = '';
            error.hidden = true;
        });
        registrationStatus.textContent = '';
        registrationStatus.classList.remove('is-error');
    }

    function setRegistrationOpen(open) {
        registrationToggle.checked = open;
        registrationPanel.hidden = !open;
        registrationInputs.forEach(input => { input.disabled = !open; });
        clearRegistrationErrors();
        if (!open) registrationInputs.filter(input => input.type === 'password').forEach(input => { input.value = ''; });
        syncSaleSubmit();
    }

    registrationToggle.addEventListener('change', () => {
        setRegistrationOpen(registrationToggle.checked);
        if (registrationToggle.checked) registrationInputs[0]?.focus();
    });

    registerCustomerButton.addEventListener('click', async () => {
        clearRegistrationErrors();
        const invalid = registrationInputs.find(input => !input.checkValidity());
        if (invalid) {
            invalid.reportValidity();
            return;
        }
        registerCustomerButton.disabled = true;
        registrationPending = true;
        guestRadio.disabled = true;
        memberRadio.disabled = true;
        registrationToggle.disabled = true;
        if (transferConfirmed) transferConfirmed.checked = false;
        syncSaleSubmit();
        registrationStatus.textContent = 'Đang tạo tài khoản thành viên...';
        try {
            const fields = Object.fromEntries(registrationInputs.map(input => [input.dataset.registerField, input.value]));
            const response = await fetch(form.dataset.registerCustomerUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                credentials: 'same-origin',
                body: JSON.stringify(fields),
            });
            const result = await response.json();
            if (!response.ok) {
                for (const [field, messages] of Object.entries(result.errors || {})) {
                    const error = form.querySelector(`[data-register-error="${field}"]`);
                    if (error) {
                        error.textContent = messages[0];
                        error.hidden = false;
                    }
                }
                throw new Error(response.status === 422
                    ? 'Vui lòng kiểm tra lại thông tin đăng ký.'
                    : (result.message || 'Không tạo được tài khoản. Vui lòng thử lại.'));
            }
            setRegistrationOpen(false);
            guestOptions.hidden = true;
            memberRadio.checked = true;
            memberPanel.hidden = false;
            selectMember(result.customer, true);
        } catch (error) {
            registrationStatus.classList.add('is-error');
            registrationStatus.textContent = error.message || 'Không tạo được tài khoản. Vui lòng thử lại.';
        } finally {
            registrationPending = false;
            guestRadio.disabled = false;
            memberRadio.disabled = false;
            registrationToggle.disabled = false;
            registerCustomerButton.disabled = false;
            syncSaleSubmit();
        }
    });

    function clearPromotions() {
        promotionController?.abort();
        memberPricingStatus = 'idle';
        promotions = [];
        membershipBenefit = null;
        setSeatPrices();
        promotionList.replaceChildren();
        promotionPanel.hidden = true;
        promoEmpty.hidden = true;
        promoLoading.hidden = true;
        promoLoadError.hidden = true;
        updateGrandTotal();
        syncSaleSubmit();
    }

    function promotionChoice(code, name, detail, badge = '') {
        const label = document.createElement('label');
        label.className = 'counter-promo-choice';
        const input = document.createElement('input');
        input.type = 'radio';
        input.name = 'promo_code';
        input.value = code;
        const text = document.createElement('span');
        const title = document.createElement('strong');
        title.textContent = name;
        const description = document.createElement('small');
        description.textContent = detail;
        text.append(title, description);
        label.append(input, text);
        if (badge) {
            const tag = document.createElement('b');
            tag.textContent = badge;
            label.append(tag);
        }
        return label;
    }

    function renderPromotions(preferredCode = '') {
        promotionList.replaceChildren();
        const tierText = membershipBenefit?.discount_percent > 0
            ? `Tự động giảm ${membershipBenefit.discount_percent}% theo hạng ${membershipBenefit.level}.`
            : (isFoodOnly() ? 'Thanh toán theo giá bắp nước hiện tại.' : 'Thanh toán theo giá vé và combo hiện tại.');
        promotionList.append(promotionChoice('', 'Không dùng mã khuyến mãi', tierText));
        promotions.forEach(promotion => {
            if (promotion.cinema_id && String(promotion.cinema_id) !== String(isFoodOnly() ? preferredCinemaId : filters.cinema.value)) return;
            promotionList.append(promotionChoice(promotion.code, promotion.name,
                `${promotion.code} · Hạn ${promotion.end_date}${promotion.stack_with_membership ? ' · Cộng dồn ưu đãi hạng' : ''}${promotion.minimum_order_amount ? ' · Đơn từ '+money(promotion.minimum_order_amount) : ''}${promotion.maximum_discount_amount ? ' · Giảm tối đa '+money(promotion.maximum_discount_amount) : ''}${promotion.budget_limit_amount !== null ? ' · Ngân sách còn '+money(Math.max(0, promotion.budget_limit_amount - promotion.budget_spent_amount)) : ''}${promotion.description ? ' · '+promotion.description : ''}`,
                `Giảm ${promotion.discount_label}`));
        });
        const preferred = [...promotionList.querySelectorAll('input[name="promo_code"]')]
            .find(input => input.value === preferredCode);
        (preferred || promotionList.querySelector('input[name="promo_code"]')).checked = true;
        promoEmpty.hidden = promotionList.querySelectorAll('input[name="promo_code"]').length > 1;
        updateGrandTotal();
    }

    async function loadPromotions(userId, preferredCode = '') {
        promotionController?.abort();
        promotionController = new AbortController();
        const controller = promotionController;
        memberPricingStatus = 'loading';
        syncSaleSubmit();
        promotions = [];
        membershipBenefit = null;
        promotionPanel.hidden = false;
        promotionList.replaceChildren();
        promoEmpty.hidden = true;
        promoLoadError.hidden = true;
        promoLoading.hidden = false;
        updateGrandTotal();
        try {
            const url = new URL(form.dataset.memberPromotionsUrl, window.location.href);
            url.searchParams.set('user_id', userId);
            const showtimeId = form.querySelector('input[name="showtime_id"]')?.value;
            if (showtimeId && !isFoodOnly()) url.searchParams.set('showtime_id', showtimeId);
            const response = await fetch(url, { signal: controller.signal,
                headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) throw new Error('Unable to load promotions');
            const data = await response.json();
            if (controller.signal.aborted || memberId.value !== String(userId) || !memberRadio.checked) return;
            promotions = data.promotions || [];
            membershipBenefit = data.membership || null;
            setSeatPrices(data.seat_prices || {});
            promoLoading.hidden = true;
            renderPromotions(preferredCode);
            memberPricingStatus = 'ready';
            syncSaleSubmit();
        } catch (error) {
            if (controller.signal.aborted) return;
            promoLoading.hidden = true;
            promoLoadError.hidden = false;
            memberPricingStatus = 'error';
            updateGrandTotal();
            syncSaleSubmit();
        }
    }
    promotionList.addEventListener('change', updateGrandTotal);
    form.querySelector('[data-promo-retry]')?.addEventListener('click', () => {
        if (memberRadio.checked && memberId.value) loadPromotions(memberId.value);
    });

    function selectMember(member, justCreated = false) {
        memberId.value = member.id;
        memberInput.value = member.name;
        setStatus(`${justCreated ? 'Đã tạo tài khoản và chọn' : 'Đã chọn'}: ${member.name} · ${member.email}`);
        closeResults();
        loadPromotions(member.id);
        syncSaleSubmit();
        memberInput.focus();
    }

    function renderMembers(members) {
        results.replaceChildren();
        if (!members.length) {
            closeResults();
            setStatus('Không tìm thấy thành viên phù hợp.');
            return;
        }
        members.forEach((member, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.id = `counter-member-option-${index}`;
            button.className = 'counter-member-option';
            button.setAttribute('role', 'option');
            const name = document.createElement('strong');
            name.textContent = member.name;
            const details = document.createElement('span');
            details.textContent = [member.phone, member.email].filter(Boolean).join(' · ');
            button.append(name, details);
            button.addEventListener('click', () => selectMember(member));
            results.append(button);
        });
        results.hidden = false;
        memberInput.setAttribute('aria-expanded', 'true');
        activeIndex = -1;
        setStatus(`${members.length} thành viên phù hợp. Chọn một khách trong danh sách.`);
    }

    function searchMembers() {
        window.clearTimeout(searchTimer);
        searchController?.abort();
        closeResults();
        const query = memberInput.value.trim();
        memberId.value = '';
        clearPromotions();
        syncSaleSubmit();
        if (!memberRadio.checked || query.length < 2) {
            setStatus('Nhập ít nhất 2 ký tự để tìm thành viên.');
            return;
        }
        setStatus('Đang tìm thành viên...');
        searchTimer = window.setTimeout(async () => {
            searchController = new AbortController();
            try {
                const url = new URL(form.dataset.memberSearchUrl, window.location.href);
                url.searchParams.set('q', query);
                const response = await fetch(url, { signal: searchController.signal, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!response.ok) throw new Error('Search failed');
                const data = await response.json();
                if (memberInput.value.trim() === query && memberRadio.checked) renderMembers(data.members || []);
            } catch (error) {
                if (error.name !== 'AbortError') setStatus('Không thể tìm thành viên. Vui lòng thử lại.', true);
            }
        }, 250);
    }

    memberInput.addEventListener('input', searchMembers);
    memberInput.addEventListener('keydown', event => {
        const options = [...results.querySelectorAll('[role="option"]')];
        if (results.hidden || !options.length) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            activeIndex = (activeIndex + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length;
            options.forEach((option, index) => option.classList.toggle('is-active', index === activeIndex));
            memberInput.setAttribute('aria-activedescendant', options[activeIndex].id);
            options[activeIndex].scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter' && activeIndex >= 0) {
            event.preventDefault();
            options[activeIndex].click();
        } else if (event.key === 'Escape') {
            closeResults();
        }
    });
    document.addEventListener('click', event => {
        if (!memberPanel.contains(event.target)) closeResults();
    });
    guestRadio.addEventListener('change', () => {
        if (!guestRadio.checked) return;
        guestOptions.hidden = false;
        memberPanel.hidden = true;
        memberId.value = '';
        memberInput.value = '';
        clearPromotions();
        searchController?.abort();
        window.clearTimeout(searchTimer);
        closeResults();
        setStatus('Chọn một khách trong danh sách gợi ý.');
        syncSaleSubmit();
    });
    memberRadio.addEventListener('change', () => {
        memberPanel.hidden = !memberRadio.checked;
        guestOptions.hidden = memberRadio.checked;
        if (memberRadio.checked) setRegistrationOpen(false);
        if (memberRadio.checked) {
            if (memberId.value) loadPromotions(memberId.value);
            memberInput.focus();
        }
        syncSaleSubmit();
    });
    if (memberRadio.checked && memberId.value) loadPromotions(memberId.value, form.dataset.initialPromoCode);

    const ticketSections = [...form.querySelectorAll('[data-counter-ticket-section]')];
    const ticketSeatDisabled = new Map(seatInputs.map(input => [input, input.disabled]));
    const showtimeIdInput = form.querySelector('input[name="showtime_id"]');
    function applySaleMode() {
        const foodOnly = isFoodOnly();
        form.action = foodOnly ? form.dataset.foodOnlyUrl : form.dataset.ticketSaleUrl;
        ticketSections.forEach(section => { section.hidden = foodOnly; });
        seatInputs.forEach(input => { input.disabled = foodOnly || ticketSeatDisabled.get(input); });
        if (showtimeIdInput) showtimeIdInput.disabled = foodOnly;
        if (transferMethodInput) transferMethodInput.disabled = !transferAvailable;
        form.querySelector('[data-counter-food-optional]').hidden = foodOnly;
        form.querySelector('[data-counter-ticket-total-line]').hidden = foodOnly;
        form.querySelector('[data-counter-payment-description]').textContent = 'Kiểm tra số tiền sau ưu đãi, rồi chọn tiền mặt hoặc chuyển khoản.';
        form.querySelector('[data-counter-transfer-empty]').textContent = foodOnly
            ? 'Chọn bắp nước để hiển thị QR với đúng số tiền cần thanh toán.'
            : 'Chọn ghế để hiển thị QR với đúng số tiền cần thanh toán.';
        form.querySelector('[data-counter-cart-description]').textContent = foodOnly ? 'Các sản phẩm đã chọn' : 'Vé và bắp nước đã chọn';
        form.querySelector('[data-counter-guest-description]').textContent = foodOnly
            ? 'Bán bắp nước không cần tài khoản'
            : 'Bán vé không cần tài khoản';
        form.querySelector('[data-counter-due-label]').textContent = foodOnly ? 'Tổng cần thu' : 'Sau khi trừ ưu đãi';
        const cancel = form.querySelector('[data-counter-cancel]');
        cancel.href = foodOnly ? cancel.dataset.foodUrl : cancel.dataset.ticketUrl;
        document.querySelector('[data-counter-heading]').textContent = foodOnly ? 'Bán bắp nước tại quầy' : 'Bán vé tại quầy';
        document.querySelector('[data-counter-intro]').textContent = foodOnly
            ? 'Chọn khách hàng, bắp nước và cách thanh toán trong cùng màn hình bán hàng.'
            : 'Chọn suất chiếu, ghế ngồi, khách hàng và cách thanh toán để hoàn tất giao dịch.';
        form.querySelector('[data-counter-food-description]').textContent = foodOnly
            ? `Chọn ít nhất một sản phẩm, tối đa ${form.dataset.maxFoodQuantity} phần mỗi loại.`
            : `Chọn tối đa ${form.dataset.maxFoodQuantity} phần mỗi loại nếu khách muốn mua cùng vé. Để 0 nếu không mua.`;
        form.querySelector('[data-counter-footer-note]').textContent = foodOnly
            ? 'Giá, ưu đãi và tồn kho bắp nước được kiểm tra lại khi xác nhận. Thu ngân cần kiểm tra giao dịch chuyển khoản thực tế.'
            : 'Giá và ưu đãi được xác minh lại khi xác nhận. Thu ngân cần kiểm tra giao dịch chuyển khoản thực tế trước khi tạo vé.';
        form.querySelector('#counter-customer-title').closest('section').querySelector('.counter-sale__step').textContent = foodOnly ? '01' : '03';
        form.querySelector('#counter-food-title').closest('section').querySelector('.counter-sale__step').textContent = foodOnly ? '02' : '04';
        form.querySelector('#counter-cash-title').closest('section').querySelector('.counter-sale__step').textContent = foodOnly ? '03' : '05';
        updateFood();
        updateSeats();
        updatePayment();
        syncSaleSubmit();
    }
    saleModeInputs.forEach(input => input.addEventListener('change', applySaleMode));
    if (saleModeInputs.length) applySaleMode();

    form.addEventListener('submit', event => {
        if (registrationPending) {
            event.preventDefault();
            return;
        }
        if (guestRadio.checked && registrationToggle.checked) {
            event.preventDefault();
            registrationStatus.classList.add('is-error');
            registrationStatus.textContent = 'Hãy tạo tài khoản thành viên trước khi xác nhận đơn.';
            registerCustomerButton.focus();
            return;
        }
        if (memberRadio.checked && !memberId.value) {
            event.preventDefault();
            setStatus('Vui lòng chọn thành viên từ danh sách gợi ý.', true);
            memberInput.focus();
            return;
        }
        if (memberRadio.checked && memberPricingStatus !== 'ready') {
            event.preventDefault();
            setStatus('Đang kiểm tra ưu đãi của thành viên. Vui lòng đợi hoàn tất.', true);
            return;
        }
        if (isFoodOnly()) {
            if (!foodInputs.some(input => Number(input.value) > 0)) {
                event.preventDefault();
                window.alert('Vui lòng chọn ít nhất một sản phẩm.');
                return;
            }
        } else if (!seatInputs.some(input => input.checked && !input.disabled) || filters.showtime.value !== originalShowtimeId) {
            event.preventDefault();
            window.alert('Vui lòng chọn suất chiếu và ít nhất một ghế.');
            return;
        }
        if (selectedPaymentMethod() === 'cash' && cashInput && Number(cashInput.value) < amountDue) {
            event.preventDefault();
            cashInput.focus();
            return;
        }
        if (amountDue > 0 && selectedPaymentMethod() === 'bank_transfer' && (!transferConfirmed?.checked || !transferAmount?.value
            || !transferQr?.getAttribute('src') || transferQr.hidden || !transferQr.complete || transferQr.naturalWidth === 0)) {
            event.preventDefault();
            transferConfirmed?.focus();
            return;
        }
        form.querySelector('[data-counter-submit]').disabled = true;
    });
});
