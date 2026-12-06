// Lỗi giữ chặt: ô không có nhãn / chữ tối trên nền tối; đóng mất bước nhận mã; hết lượt tự mở form và bật lại nút quay.
const { JSDOM } = require('jsdom');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');

function markup(count = 4) {
    return execFileSync('php', ['-r', `
        define('ABSPATH', __DIR__);
        function add_action(...$args) {} function add_filter(...$args) {}
        function is_admin() { return false; } function is_front_page() { return true; }
        function thean_lw_trigger_config() { return ['vertical'=>'bottom','horizontal'=>'right','display'=>'both','custom_class'=>'']; }
        function thean_lw_active_rewards() { return array_map(fn($i)=>['label'=>'Ưu đãi '.$i], range(1, ${count})); }
        function thean_lw_reward_wheel_label($r) { return $r['label']; }
        function thean_lw_coupon_hold_hours() { return 24; }
        function esc_attr($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
        function esc_html($s) { return esc_attr($s); }
        require 'custom-functions/marketing/lucky-wheel/ui.php';
        thean_lw_render_widget();
    `], { encoding: 'utf8' });
}

const html = markup();
if (process.argv.includes('--fixture')) {
    process.stdout.write(html);
    process.exit(0);
}

async function run(file) {
    const dom = new JSDOM(html, { url: 'https://hithean.test/', runScripts: 'outside-only' });
    const w = dom.window;
    const doc = w.document;
    const q = s => doc.querySelector(s);
    let state = { prizes: [], spins_left: 3 };
    let requests = [];
    w.TheanLuckyWheel = { nonce: 'test', ajaxUrl: '/mock', maxSpins: 3, autoOpen: false, couponHoldHours: 24 };
    w.setTimeout = cb => { queueMicrotask(cb); return 1; };
    w.fetch = async (url, options) => {
        const body = new URLSearchParams(options.body);
        const action = body.get('action');
        requests.push(action);
        let data = state;
        if (action === 'thean_lw_spin') {
            const index = state.prizes.length;
            const prize = { label: 'Giảm ' + (index + 1) + '%', segment_index: index, claim_token: 'token-' + index };
            state = { prizes: state.prizes.concat(prize), spins_left: 2 - index, spins_used: index + 1, max_spins: 3 };
            data = { ...state, claim_token: prize.claim_token, prize };
        } else if (action === 'thean_lw_claim') {
            assert.equal(body.get('claim_token'), 'token-0');
            state = { ...state, coupon_code: 'LW-TEST', coupon_expires: Math.floor(Date.now() / 1000) + 3600 };
            data = state;
        }
        return { json: async () => ({ success: true, data: JSON.parse(JSON.stringify(data)) }) };
    };
    const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); };
    const click = s => q(s).click();
    const escape = () => doc.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    const modal = q('.thean-lw-modal');
    const warning = q('[data-thean-lw-close-warning]');
    const form = q('form');
    w.eval(fs.readFileSync(file, 'utf8'));
    await settle();
    click('.thean-lw-trigger');
    click('[data-thean-lw-dismiss]');
    assert.equal(modal.hidden, true, 'Chưa quay: đóng trực tiếp');
    w.sessionStorage.removeItem('thean_lw_dismissed');
    click('.thean-lw-trigger');
    for (let i = 0; i < 3; i++) {
        click('[data-thean-lw-spin]');
        await settle();
        assert.equal(form.hidden, true, 'Chỉ mở form sau khi khách bấm chọn');
    }
    assert.equal(q('[data-thean-lw-spin]').disabled, true);
    assert.equal(q('[data-thean-lw-result-list]').textContent.includes('Bấm vào một ưu đãi bạn muốn nhận'), true);
    for (const close of ['[data-thean-lw-dismiss]', '.thean-lw-close', '.thean-lw-backdrop', 'escape']) {
        if (close === 'escape') escape(); else click(close);
        assert.equal(modal.hidden, false);
        assert.equal(warning.hidden, false);
        assert.equal(w.sessionStorage.getItem('thean_lw_dismissed'), null);
        click('[data-thean-lw-continue]');
        assert.equal(warning.hidden, true);
        assert.equal(doc.activeElement, q('[data-token]'));
    }
    click('[data-token="token-0"]');
    assert.equal(form.hidden, false);
    assert.match(q('#thean-lw-contact-help').textContent, /cần tạo mã.*Nhận mã ưu đãi/);
    escape();
    assert.equal(warning.hidden, false);
    escape();
    assert.equal(warning.hidden, true);
    assert.equal(modal.hidden, false);
    click('[data-thean-lw-dismiss]');
    click('[data-thean-lw-confirm-close]');
    assert.equal(modal.hidden, true);
    assert.equal(w.sessionStorage.getItem('thean_lw_dismissed'), '1');
    click('.thean-lw-trigger');
    assert.equal(q('[data-token="token-0"]').getAttribute('aria-pressed'), 'true');
    q('[name="contact"]').value = 'test@example.com';
    form.dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    assert.equal(q('[data-thean-lw-coupon]').hidden, false);
    click('[data-thean-lw-dismiss]');
    assert.equal(modal.hidden, true, 'Đã có mã: đóng không cảnh báo');
    assert.equal(requests.filter(a => a === 'thean_lw_claim').length, 1);
    dom.window.close();
}

(async () => {
    for (const count of [4, 5, 6]) {
        const doc = new JSDOM(markup(count)).window.document;
        const wheel = doc.querySelector('.thean-lw-wheel');
        assert.equal(wheel.querySelectorAll('.thean-lw-wheel__label').length, count);
        assert.equal((wheel.getAttribute('style').match(/deg/g) || []).length, count * 2);
        assert.ok(doc.querySelector('svg.thean-lw-pointer path'));
        assert.match(wheel.children[3].getAttribute('style'), /--lw-label-color: var\(--lw-navy\)/);
        if (count >= 5) assert.match(wheel.children[4].getAttribute('style'), /--lw-label-color: #fff/);
    }
    for (const name of ['lucky-wheel.js', 'lucky-wheel.min.js']) await run('custom-functions/marketing/lucky-wheel/' + name);
    console.log('PASS: Lucky Wheel rendering, selection, 3 spins, close warnings, claim; source + minified JS');
})().catch(error => { console.error(error); process.exit(1); });
