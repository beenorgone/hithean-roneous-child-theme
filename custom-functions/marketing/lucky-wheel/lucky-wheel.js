(function () {
    'use strict';

    const root = document.getElementById('thean-lw-root');
    if (!root || typeof TheanLuckyWheel === 'undefined') return;

    const modal = root.querySelector('.thean-lw-modal');
    const trigger = root.querySelector('.thean-lw-trigger');
    const spinBtn = root.querySelector('[data-thean-lw-spin]');
    const saveBtn = root.querySelector('[data-thean-lw-save]');
    const form = root.querySelector('[data-thean-lw-form]');
    const list = root.querySelector('[data-thean-lw-result-list]');
    const coupon = root.querySelector('[data-thean-lw-coupon]');
    const spins = root.querySelector('[data-thean-lw-spins]');
    const message = root.querySelector('[data-thean-lw-message]');
    const wheel = root.querySelector('.thean-lw-wheel');
    const triggerText = trigger ? trigger.querySelector('.thean-lw-trigger__text') : null;
    const submitBtn = form ? form.querySelector('[type="submit"]') : null;
    const contactInput = form ? form.querySelector('[name="contact"]') : null;
    const honeypotInput = form ? form.querySelector('[name="website"]') : null;
    const closeNodes = root.querySelectorAll('[data-thean-lw-close]');
    const dismissBtn = root.querySelector('[data-thean-lw-dismiss]');
    const closeWarning = root.querySelector('[data-thean-lw-close-warning]');
    const continueBtn = root.querySelector('[data-thean-lw-continue]');
    const confirmCloseBtn = root.querySelector('[data-thean-lw-confirm-close]');
    const html = document.documentElement;

    if (!modal || !trigger || !spinBtn || !form || !list || !coupon || !spins || !message || !submitBtn || !contactInput || !honeypotInput) {
        return;
    }

    let currentToken = '';
    let currentSegmentIndex = 0;
    let lastState = null;
    let countdownTimer = null;
    let openedAutomatically = window.sessionStorage.getItem('thean_lw_auto_opened') === '1';
    let dismissed = window.sessionStorage.getItem('thean_lw_dismissed') === '1';
    let formUnlocked = false;
    let spinPending = false;
    let warningOpener = null;
    const segmentCount = Math.max(1, Number(root.getAttribute('data-segments') || 1));

    function setInteractiveReady(isReady) {
        if (!isReady) {
            spinBtn.disabled = true;
            return;
        }

        updateSpinButton(lastState || { spins_left: TheanLuckyWheel.maxSpins || 3 });
    }

    function post(action, data) {
        const body = new URLSearchParams(Object.assign({ action: action, nonce: TheanLuckyWheel.nonce }, data || {}));
        return fetch(TheanLuckyWheel.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (response) {
            return response.json().then(function (json) {
                if (!json.success) {
                    throw new Error((json.data && json.data.message) || 'Không xử lý được yêu cầu.');
                }
                return json.data;
            });
        });
    }

    function setMessage(text) {
        message.textContent = text || '';
    }

    function openModal() {
        modal.hidden = false;
        html.classList.add('thean-lw-open');
    }

    function closeModal() {
        if (closeWarning) closeWarning.hidden = true;
        modal.hidden = true;
        html.classList.remove('thean-lw-open');
    }

    function dismissModalForSession() {
        if (closeWarning && !(lastState && lastState.coupon_code) &&
            (spinPending || (lastState && lastState.prizes && lastState.prizes.length))) {
            warningOpener = document.activeElement;
            closeWarning.hidden = false;
            continueBtn.focus();
            return;
        }
        confirmDismissModal();
    }

    function confirmDismissModal() {
        window.sessionStorage.setItem('thean_lw_dismissed', '1');
        dismissed = true;
        closeModal();
    }

    function contextTriggerText() {
        if (TheanLuckyWheel.context === 'cart') return 'Giữ ưu đãi ' + TheanLuckyWheel.couponHoldHours + 'h';
        return 'Nhận ưu đãi';
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (char) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[char];
        });
    }

    function escapeAttr(value) {
        return escapeHtml(value).replace(/`/g, '&#096;');
    }

    function selectedPrizeFromState(state) {
        if (!state || !Array.isArray(state.prizes) || !state.prizes.length) {
            return null;
        }

        return state.prizes.find(function (prize) {
            return prize.claim_token === currentToken || (!currentToken && prize.selected);
        }) || state.prizes[state.prizes.length - 1];
    }

    function renderCoupon(state) {
        if (!state || !state.coupon_code) {
            coupon.hidden = true;
            coupon.innerHTML = '';
            return;
        }

        const selectedPrize = selectedPrizeFromState(state);
        const selectedIndex = selectedPrize && Array.isArray(state.prizes)
            ? state.prizes.indexOf(selectedPrize) + 1
            : 0;
        const selectedNotice = selectedIndex > 0
            ? '<p class="thean-lw-coupon__selected">Mã này sẽ áp dụng ưu đãi trong lượt quay số ' + String(selectedIndex) + ' bạn đã chọn</p>'
            : '';

        coupon.hidden = false;
        coupon.innerHTML = [
            '<strong>Mã ưu đãi của bạn</strong>',
            '<span class="thean-lw-code">' + escapeHtml(state.coupon_code) + '</span>',
            selectedNotice,
            '<p class="thean-lw-coupon__time" data-thean-lw-countdown></p>',
            '<div class="thean-lw-actions">',
            '<button class="thean-lw-btn thean-lw-btn--secondary" type="button" data-thean-lw-copy>Sao chép mã</button>',
            TheanLuckyWheel.isCart ? '<button class="thean-lw-btn thean-lw-btn--primary" type="button" data-thean-lw-apply>Áp dụng vào giỏ</button>' : '<a class="thean-lw-btn thean-lw-btn--primary" href="' + escapeAttr(TheanLuckyWheel.cartUrl) + '">Dùng trong giỏ hàng</a>',
            '</div>'
        ].join('');

        updateCountdown(Number(state.coupon_expires || 0) * 1000);
    }

    function updateCountdown(expiresAt) {
        const target = coupon.querySelector('[data-thean-lw-countdown]');
        if (!target) return;

        if (countdownTimer) {
            window.clearInterval(countdownTimer);
        }

        function tick() {
            const diff = Math.max(0, expiresAt - Date.now());
            const hours = Math.floor(diff / 3600000);
            const minutes = Math.floor((diff % 3600000) / 60000);
            target.textContent = diff > 0
                ? 'Mã có hiệu lực trong ' + hours + ' giờ ' + minutes + ' phút.'
                : 'Mã ưu đãi đã hết hạn.';
        }

        tick();
        countdownTimer = window.setInterval(tick, 60000);
    }

    function spinToSegment(segmentIndex) {
        if (!wheel) return;

        const segmentAngle = 360 / segmentCount;
        const targetAngle = 360 - ((segmentIndex * segmentAngle) + (segmentAngle / 2));
        const extraTurns = 5 * 360;
        const finalAngle = extraTurns + targetAngle;

        wheel.style.setProperty('--lw-final-rotation', finalAngle + 'deg');
        root.classList.add('is-spinning');
    }

    function stopSpin() {
        root.classList.remove('is-spinning');
    }

    function renderPrizeList(prizes) {
        if (!prizes || !prizes.length) {
            list.hidden = true;
            list.innerHTML = '';
            return;
        }

        list.hidden = false;
        list.innerHTML = [
            '<p class="thean-lw-result-list__title">Bấm vào một ưu đãi bạn muốn nhận</p>',
            prizes.map(function (prize, index) {
                const selected = prize.claim_token === currentToken || (!currentToken && prize.selected);
                const locked = lastState && lastState.coupon_code;
                const dismissed = locked && !selected;
                return [
                    '<button class="thean-lw-prize-choice" type="button" data-token="', escapeAttr(prize.claim_token), '" data-segment-index="', escapeAttr(prize.segment_index), '" aria-pressed="', selected ? 'true' : 'false', '" data-dismissed="', dismissed ? 'true' : 'false', '"', locked ? ' disabled' : '', '>',
                    '<span class="thean-lw-prize-choice__index">Lượt ', String(index + 1), '</span>',
                    '<strong>', escapeHtml(prize.label), '</strong>',
                    '</button>'
                ].join('');
            }).join('')
        ].join('');
    }

    function updateSelectedPrize() {
        list.querySelectorAll('[data-token]').forEach(function (node) {
            node.setAttribute('aria-pressed', node.getAttribute('data-token') === currentToken ? 'true' : 'false');
        });
    }

    function updateSpinButton(state) {
        if (state && Number(state.spins_left || 0) <= 0) {
            spinBtn.disabled = true;
            spinBtn.textContent = 'Đã quay đủ 3 lần hôm nay';
            return;
        }

        spinBtn.disabled = false;
        spinBtn.textContent = state && state.prizes && state.prizes.length ? 'Quay tiếp' : 'Quay ngay';
    }

    function renderState(state) {
        lastState = state;
        root.setAttribute('data-has-results', state.prizes && state.prizes.length ? '1' : '0');
        if (triggerText) {
            triggerText.textContent = contextTriggerText();
        }
        spins.textContent = 'Tối đa 3 lượt quay, chọn 1 ưu đãi rồi nhập email hoặc số điện thoại để nhận mã';
        updateSpinButton(state);

        if (state.prizes && state.prizes.length) {
            const selected = selectedPrizeFromState(state);
            currentToken = currentToken || selected.claim_token;
            currentSegmentIndex = Number(selected.segment_index || 0);
            renderPrizeList(state.prizes);
            updateSelectedPrize();
        } else {
            currentToken = '';
            currentSegmentIndex = 0;
            renderPrizeList([]);
        }

        renderCoupon(state);

        if (state.coupon_code) {
            if (closeWarning) closeWarning.hidden = true;
            spinBtn.hidden = true;
            form.hidden = true;
        } else {
            spinBtn.hidden = false;
            form.hidden = !(formUnlocked && currentToken);
        }
    }

    function spin() {
        if (spinPending) return;
        if (lastState && Number(lastState.spins_left || 0) <= 0) {
            updateSpinButton(lastState);
            setMessage('Bạn đã quay đủ 3 lần cho hôm nay.');
            return;
        }

        spinBtn.disabled = true;
        spinPending = true;
        setMessage('');

        post('thean_lw_spin').then(function (data) {
            currentToken = data.claim_token;
            currentSegmentIndex = Number(data.prize.segment_index || 0);
            formUnlocked = false;
            spinToSegment(currentSegmentIndex);

            window.setTimeout(function () {
                stopSpin();
                spinPending = false;
                if (lastState && Array.isArray(lastState.prizes)) {
                    lastState.prizes = lastState.prizes.concat([{
                        label: data.prize.label,
                        claim_token: data.claim_token,
                        claimed: false,
                        selected: true,
                        segment_index: currentSegmentIndex
                    }]);
                    lastState.spins_used = data.spins_used;
                    lastState.spins_left = data.spins_left;
                    lastState.max_spins = data.max_spins;
                    renderState(lastState);
                }

                setMessage('Đã thêm một kết quả mới. Bạn có thể quay tiếp hoặc chọn 1 ưu đãi để lưu.');
            }, 2600);
        }).catch(function (error) {
            stopSpin();
            spinPending = false;
            if (error.message && error.message.indexOf('dùng hết lượt quay') !== -1) {
                if (!lastState) {
                    lastState = { spins_left: 0, max_spins: TheanLuckyWheel.maxSpins || 3, prizes: [] };
                }
                lastState.spins_left = 0;
                updateSpinButton(lastState);
                setMessage('Bạn đã quay đủ 3 lần cho hôm nay.');
                return;
            }

            spinBtn.disabled = false;
            setMessage(error.message);
        });
    }

    function claim(event) {
        event.preventDefault();

        if (!currentToken) {
            setMessage('Hãy chọn một ưu đãi trước khi nhận mã.');
            return;
        }

        submitBtn.disabled = true;
        setMessage('');

        post('thean_lw_claim', {
            claim_token: currentToken,
            contact: contactInput.value,
            website: honeypotInput.value,
            context: TheanLuckyWheel.context,
            source_url: TheanLuckyWheel.currentUrl
        }).then(function (state) {
            renderState(state);
            setMessage('Mã ưu đãi đã được tạo.');
            submitBtn.disabled = false;
        }).catch(function (error) {
            setMessage(error.message);
            submitBtn.disabled = false;
        });
    }

    setInteractiveReady(false);

    trigger.addEventListener('click', openModal);
    spinBtn.addEventListener('click', spin);
    form.addEventListener('submit', claim);

    list.addEventListener('click', function (event) {
        const node = event.target.closest('[data-token]');
        if (!node || spinPending || (lastState && lastState.coupon_code)) {
            return;
        }

        currentToken = node.getAttribute('data-token') || '';
        currentSegmentIndex = Number(node.getAttribute('data-segment-index') || 0);
        updateSelectedPrize();
        formUnlocked = true;
        form.hidden = false;
        spinToSegment(currentSegmentIndex);
        window.setTimeout(stopSpin, 2600);
        setMessage('Đã chọn ưu đãi. Nhập email hoặc số điện thoại để nhận mã.');
    });

    coupon.addEventListener('click', function (event) {
        const copyBtn = event.target.closest('[data-thean-lw-copy]');
        const applyBtn = event.target.closest('[data-thean-lw-apply]');

        if (copyBtn) {
            if (navigator.clipboard) {
                navigator.clipboard.writeText((lastState && lastState.coupon_code) || '');
            }
            setMessage('Đã sao chép mã ưu đãi.');
            return;
        }

        if (!applyBtn) {
            return;
        }

        applyBtn.disabled = true;
        post('thean_lw_apply_coupon').then(function (data) {
            setMessage(data.message || 'Đã áp dụng mã.');
            window.location.href = data.checkout_url || TheanLuckyWheel.checkoutUrl;
        }).catch(function (error) {
            setMessage(error.message);
            applyBtn.disabled = false;
        });
    });

    closeNodes.forEach(function (node) {
        node.addEventListener('click', dismissModalForSession);
    });

    if (dismissBtn) {
        dismissBtn.addEventListener('click', dismissModalForSession);
    }

    if (closeWarning && continueBtn && confirmCloseBtn) {
        continueBtn.addEventListener('click', function () {
            closeWarning.hidden = true;
            const target = form.hidden ? list.querySelector('[data-token]:not(:disabled)') : contactInput;
            (target || spinBtn).focus();
        });
        confirmCloseBtn.addEventListener('click', confirmDismissModal);
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.hidden) {
            event.preventDefault();
            if (closeWarning && !closeWarning.hidden) {
                closeWarning.hidden = true;
                if (warningOpener) warningOpener.focus();
                return;
            }
            dismissModalForSession();
        }
    });

    post('thean_lw_status').then(function (state) {
        renderState(state);
        setInteractiveReady(true);
        // wp_localize_script sends false as "", so test truthiness rather than strict false.
        if (TheanLuckyWheel.autoOpen && !openedAutomatically && !dismissed && !state.coupon_code && TheanLuckyWheel.context !== 'cart') {
            window.sessionStorage.setItem('thean_lw_auto_opened', '1');
            openedAutomatically = true;
            window.setTimeout(openModal, TheanLuckyWheel.context === 'offer' ? 900 : 2200);
        }
    }).catch(function () {
        setInteractiveReady(true);
        spins.textContent = '';
    });
})();
