/**
 * Widget 🧭 Hỏi cách dùng (staff-assistant/assets/staff-assistant.js): mở / đóng, chọn vai trò, gửi câu hỏi đúng
 * tham số (kèm ảnh), hiện câu trả lời an toàn (không chèn HTML), nguồn, câu hỏi tiếp, lỗi máy chủ, 👎 báo sai,
 * 📥 quản lý xử lý; không hiện trong iframe.
 * Chạy: node tests/staff-assistant-ui.cjs
 * Regression: mô phỏng iframe bằng JSDOM.reconfigure; window.top không cho phép defineProperty.
 */
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const src = fs.readFileSync(path.join(__dirname, '../custom-functions/staff-assistant/assets/staff-assistant.js'), 'utf8');
const baseCfg = { ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'n1', page: '/tien-ich-admin', role: 'order_ops', maxImages: 2, canSave: true, roles: [
    { key: 'cskh', label: '💬 CSKH', description: 'Tư vấn', starters: ['Câu A', 'Câu B'] },
    { key: 'order_ops', label: '📦 Xử lý đơn', description: 'Kho', starters: ['Up ảnh nhiều đơn?', 'Cuối ngày?'] },
] };
const tick = () => new Promise(r => setTimeout(r, 20));
const json = body => ({ status: 200, json: async () => body });

function boot(opts) {
    const dom = new JSDOM(opts.html || '<!doctype html><body></body>', { url: 'https://x.test/tien-ich-admin/', runScripts: 'outside-only' });
    const w = dom.window;
    w.theanStaffAssistant = Object.assign({}, baseCfg, opts.cfg || {});
    w.URL.createObjectURL = () => 'blob:x';
    w.URL.revokeObjectURL = () => {};
    const calls = [];
    w.fetch = async (url, o) => {
        const fields = {};
        for (const [k, v] of o.body.entries()) if (k !== 'images[]') fields[k] = v;
        fields._images = o.body.getAll('images[]').length;
        calls.push(fields);
        return opts.responder(fields, calls.length);
    };
    if (opts.framed) dom.reconfigure({ windowTop: {} });
    if (opts.mobile) {
        w.matchMedia = () => ({ matches: true, addEventListener() {} });
        const vvh = {};
        w.visualViewport = { height: 640, offsetTop: 0, addEventListener: (t, f) => { vvh[t] = f; } };
        w.__vv = vvh;
        // jsdom bỏ qua biến CSS (--x) — giả lập để kiểm giá trị JS ghi
        const P = w.CSSStyleDeclaration.prototype, set = P.setProperty, get = P.getPropertyValue, rm = P.removeProperty;
        P.setProperty = function (k, v) { if (k.startsWith('--')) { (this.__vars = this.__vars || {})[k] = v; return; } return set.apply(this, arguments); };
        P.getPropertyValue = function (k) { return k.startsWith('--') ? ((this.__vars || {})[k] || '') : get.apply(this, arguments); };
        P.removeProperty = function (k) { if (k.startsWith('--')) { if (this.__vars) delete this.__vars[k]; return ''; } return rm.apply(this, arguments); };
    }
    w.eval(src);
    return { w, d: w.document, calls };
}
function pickFiles(w, input, files) {
    Object.defineProperty(input, 'files', { value: files, configurable: true });
    input.dispatchEvent(new w.Event('change'));
}

(async () => {
    assert.equal(boot({ framed: true, responder: () => json({}) }).d.getElementById('thean-sa'), null, 'không hiện trong iframe');

    // ----- Nhân viên: hỏi, ảnh, lỗi, báo sai
    const answer = { success: true, data: { answer: 'Làm như sau:\n1. Mở **Upload ảnh đơn hàng**\n2. Bấm <img src=x onerror=evil()>', sources: [{ id: 'a', title: 'HDSD kho', url: 'https://x.test/tien-ich-admin/' }], follow_ups: ['Hỏi tiếp?'], covered: true, admin_note: '' } };
    const { w, d, calls } = boot({ responder: f => {
        if (f.action === 'thean_staff_assistant_feedback') return json({ success: true, data: { id: 9 } });
        if (f.question === 'Câu thứ hai') return { status: 502, json: async () => ({ success: false, data: { message: 'AI lỗi: hết quota' } }) };
        if (f._images) return json({ success: true, data: { answer: 'Màn hình Ảnh chờ duyệt.', sources: [], follow_ups: [], covered: false, logged: true } });
        return json(answer);
    } });
    const fab = d.querySelector('.thean-sa__fab'), panel = d.getElementById('thean-sa-panel');
    assert.ok(fab && panel.hidden, 'nút nổi, khung đóng');
    assert.equal(d.querySelector('.thean-sa__inbox-btn'), null, 'nhân viên không có 📥');
    fab.click();
    assert.ok(!panel.hidden && fab.getAttribute('aria-expanded') === 'true', 'mở khung');
    assert.equal(d.querySelector('.thean-sa__role.is-on').dataset.role, 'order_ops', 'vai trò mặc định theo cấu hình');
    d.querySelector('[data-role="cskh"]').click();
    assert.deepEqual([...d.querySelectorAll('.thean-sa__chip')].map(c => c.textContent), ['Câu A', 'Câu B'], 'đổi vai trò đổi gợi ý');

    d.querySelectorAll('.thean-sa__chip')[0].click();
    await tick();
    assert.deepEqual([calls[0].action, calls[0].question, calls[0].role, calls[0].page, calls[0].nonce, calls[0].history, calls[0]._images], ['thean_staff_assistant_ask', 'Câu A', 'cskh', '/tien-ich-admin', 'n1', '[]', 0], 'tham số gửi');
    let bot = d.querySelector('.thean-sa__msg--bot');
    assert.equal(bot.querySelector('ol li b').textContent, 'Upload ảnh đơn hàng', 'markdown → danh sách + in đậm');
    assert.equal(bot.querySelectorAll('img').length, 0, 'không chèn HTML từ AI');
    assert.ok(bot.querySelector('.thean-sa__src a').href.endsWith('/tien-ich-admin/'), 'nguồn có link');
    assert.equal(d.querySelector('.thean-sa__chip').textContent, 'Hỏi tiếp?', 'câu hỏi tiếp');

    // 👎 báo sai
    bot.querySelector('.thean-sa__fb-btn').click();
    bot = d.querySelector('.thean-sa__msg--bot');
    bot.querySelector('.thean-sa__fb textarea').value = 'Nút tên khác';
    bot.querySelector('.thean-sa__fb-send').click();
    await tick();
    const fb = calls[1];
    assert.deepEqual([fb.action, fb.question, fb.role, fb.note, fb.source_ids], ['thean_staff_assistant_feedback', 'Câu A', 'cskh', 'Nút tên khác', '["a"]'], 'báo sai gửi câu hỏi, vai trò, ghi chú, nguồn');
    assert.ok(fb.answer.includes('Upload ảnh đơn hàng'), 'báo sai kèm câu trả lời');
    assert.ok(d.querySelector('.thean-sa__msg--bot .thean-sa__ok').textContent.includes('Đã báo quản lý'), 'xác nhận đã báo');
    assert.ok(![...d.querySelectorAll('.thean-sa__msg--bot button')].some(b => b.textContent.includes('👎')), 'không báo 2 lần');

    // Lỗi máy chủ + lịch sử
    const input = d.querySelector('.thean-sa__form textarea');
    input.value = 'Câu thứ hai';
    input.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await tick();
    assert.equal(JSON.parse(calls[2].history)[0].q, 'Câu A', 'gửi kèm lịch sử');
    assert.ok(d.querySelector('.thean-sa__msg.is-error').textContent.includes('hết quota'), 'hiện lỗi máy chủ');

    // Ảnh: chọn, giới hạn, loại sai, bỏ ảnh, gửi chỉ ảnh
    const fileInput = d.querySelector('.thean-sa__form input[type=file]');
    const img = (name, type, size) => { const f = new w.File(['x'.repeat(10)], name, { type }); Object.defineProperty(f, 'size', { value: size || 10 }); return f; };
    pickFiles(w, fileInput, [img('a.png', 'image/png'), img('b.pdf', 'application/pdf'), img('c.jpg', 'image/jpeg', 6 * 1024 * 1024)]);
    assert.equal(d.querySelectorAll('.thean-sa__thumb').length, 1, 'chỉ nhận ảnh hợp lệ ≤ 5MB');
    pickFiles(w, fileInput, [img('d.png', 'image/png'), img('e.png', 'image/png')]);
    assert.equal(d.querySelectorAll('.thean-sa__thumb').length, 2, 'tối đa maxImages ảnh');
    d.querySelectorAll('.thean-sa__thumb button')[1].click();
    assert.equal(d.querySelectorAll('.thean-sa__thumb').length, 1, 'bỏ ảnh');
    d.querySelector('.thean-sa__send').click();
    await tick();
    assert.deepEqual([calls[3].question, calls[3]._images], ['', 1], 'gửi chỉ ảnh (không chữ)');
    assert.ok(d.querySelector('.thean-sa__thumbs').hidden, 'gửi xong xóa ảnh chờ');
    const msgs = d.querySelectorAll('.thean-sa__msg--user');
    assert.ok(msgs[msgs.length - 1].textContent.includes('📷 1 ảnh'), 'tin của nhân viên ghi số ảnh');
    assert.ok(d.querySelector('.thean-sa__log').textContent.includes('đã ghi lại cho quản lý'), 'covered=false + logged → báo đã ghi lại');

    const saved = JSON.parse(w.sessionStorage.getItem('thean_sa_chat_v1'));
    assert.ok(saved.messages.length >= 6 && saved.messages[0].who === 'user', 'giữ hội thoại trong sessionStorage');
    panel.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.ok(panel.hidden, 'Escape đóng khung');

    // ----- Quản lý: 📥 mở thẳng từ link, xử lý, gửi lại
    const items = [
        { id: 5, kind: 'wrong', kind_label: 'Nhân viên báo sai', role: '💬 CSKH', page: '/tao-don', question: 'Q <b>x</b>', answer: 'A', staff_note: 'Sai', user: 'An', hits: 1, last_at: '2026-12-15 10:00:00', notify_error: 'Kênh Lark tắt', resolved_at: '' },
    ];
    const m = boot({ cfg: { manage: { open: 1, start: true } }, responder: f => {
        if (f.action === 'thean_staff_assistant_inbox') return json({ success: true, data: { items, open: 1 } });
        if (f.op === 'resend') return json({ success: true, data: { message: 'Đã gửi lại.' } });
        if (f.op === 'resolve') return json({ success: true, data: { open: 0 } });
        return json({});
    } });
    await tick();
    assert.ok(!m.d.getElementById('thean-sa-panel').hidden, '?thean_sa=inbox mở khung');
    assert.equal(m.calls[0].action, 'thean_staff_assistant_inbox', 'tải danh sách');
    const card = m.d.querySelector('.thean-sa__card--wrong');
    assert.ok(card && card.querySelectorAll('b').length === 0 && card.textContent.includes('Q <b>x</b>'), 'câu hỏi hiện nguyên chữ, không chèn HTML');
    assert.ok(m.d.querySelector('.thean-sa__fab').textContent.includes('📥 1'), 'đếm mục mở trên nút');
    card.querySelector('.thean-sa__warn .thean-sa__fb-btn').click();
    await tick();
    assert.deepEqual([m.calls[1].op, m.calls[1].id], ['resend', '5'], 'gửi lại thông báo lỗi');
    card.querySelector('[aria-label="Ghi chú xử lý"]').value = 'Đã bổ sung HDSD';
    card.querySelector('[aria-label="Câu trả lời đúng cho thư viện"]').value = 'Bấm **Lưu**';
    card.querySelector('.thean-sa__fb-send').click();
    await tick();
    assert.deepEqual([m.calls[2].op, m.calls[2].id, m.calls[2].resolution, m.calls[2].library_answer], ['resolve', '5', 'Đã bổ sung HDSD', 'Bấm **Lưu**'], 'đánh dấu đã xử lý + ghi câu đúng vào thư viện');
    assert.equal(m.d.querySelector('.thean-sa__card'), null, 'xử lý xong rời danh sách');
    assert.equal(m.d.querySelector('.thean-sa__inbox-btn').textContent, '📥', 'hết mục mở');

    // ----- 📚 Thư viện + tab 🤖 (/quan-ly-don)
    const lib = boot({ html: '<!doctype html><body><button data-order-workspace="assistant"><b data-thean-sa-badge hidden></b></button><section><div id="thean-sa-mount"></div></section></body>', cfg: { manage: { open: 1, drafts: 2 } }, responder: f => {
        if (f.action === 'thean_staff_assistant_library' && f.op === 'search') return json({ success: true, data: { items: [{ id: 7, question: 'Hủy đơn thế nào?', answer: '1. Bấm **Hủy**', score: 0.6 }] } });
        if (f.action === 'thean_staff_assistant_library' && f.op === 'list') return json({ success: true, data: { drafts: 1, items: [{ id: 8, question: 'Đổi size?', answer: 'Tạo đơn mới', role: 'cskh', role_label: '💬 CSKH', status: 'draft', uses: 0 }] } });
        if (f.action === 'thean_staff_assistant_library') return json({ success: true, data: { id: 9, status: 'publish', message: 'Đã lưu vào thư viện.', drafts: 0 } });
        if (f.skip_library) return json({ success: true, data: { answer: 'AI trả lời', sources: [], follow_ups: [], covered: true } });
        return json({ success: true, data: { answer: 'Bấm **Hủy**', sources: [], follow_ups: [], covered: true, library: { id: 7, question: 'Hủy đơn thế nào?', score: 1 }, similar: [] } });
    } });
    const L = lib.d;
    assert.equal(L.querySelector('.thean-sa__fab'), null, 'trong tab: không có nút nổi');
    assert.ok(L.getElementById('thean-sa-mount').contains(L.getElementById('thean-sa-panel')) && !L.getElementById('thean-sa-panel').hidden, 'khung gắn trong tab, luôn mở');
    assert.equal(L.querySelector('[data-thean-sa-badge]').textContent, '3', 'badge tab = mục 📥 + câu chờ duyệt');
    const li = L.querySelector('.thean-sa__form textarea');
    li.value = 'hủy đơn làm sao';
    li.dispatchEvent(new lib.w.Event('input'));
    await new Promise(r => setTimeout(r, 400));
    assert.deepEqual([lib.calls[0].op, lib.calls[0].q], ['search', 'hủy đơn làm sao'], 'đang gõ → tìm thư viện');
    assert.ok(!L.querySelector('.thean-sa__hints').hidden && L.querySelector('.thean-sa__hints summary').textContent === 'Hủy đơn thế nào?', 'gợi ý câu đã có');
    L.querySelector('.thean-sa__send').click();
    await tick();
    assert.ok(L.querySelector('.thean-sa__hints').hidden, 'gửi → ẩn gợi ý');
    assert.ok(L.querySelector('.thean-sa__libtag').textContent.includes('Từ thư viện'), 'câu trả lời từ thư viện có nhãn');
    assert.equal(L.querySelector('.thean-sa__save'), null, 'câu từ thư viện không có 💾');
    [...L.querySelectorAll('.thean-sa__msg--bot button')].find(b => b.textContent.includes('Vẫn hỏi AI')).click();
    await tick();
    assert.equal(lib.calls[2].skip_library, '1', 'Vẫn hỏi AI → bỏ qua thư viện');
    L.querySelector('.thean-sa__save').click();
    await tick();
    assert.deepEqual([lib.calls[3].op, lib.calls[3].answer, lib.calls[3].question], ['save', 'AI trả lời', 'hủy đơn làm sao'], '💾 lưu câu AI');
    assert.ok(L.querySelector('.thean-sa__log').textContent.includes('Đã lưu vào thư viện'), 'xác nhận đã lưu');
    L.querySelector('.thean-sa__lib-btn').click();
    await tick();
    assert.deepEqual([lib.calls[4].op, lib.calls[4].status], ['list', 'draft'], '📚 mở danh sách chờ duyệt');
    const libCard = L.querySelector('.thean-sa__card--lib.is-draft');
    libCard.querySelector('.thean-sa__fb-send').click();
    await tick();
    assert.deepEqual([lib.calls[5].op, lib.calls[5].id, lib.calls[5].status], ['update', '8', 'publish'], 'duyệt câu nháp');

    // ----- Mobile: khung bám vùng nhìn thấy, đang gõ thì gọn lại
    const mob = boot({ mobile: true, responder: () => json({}) });
    const MR = mob.d.getElementById('thean-sa');
    mob.d.querySelector('.thean-sa__fab').click();
    assert.equal(MR.style.getPropertyValue('--sa-vh'), '640px', 'chiều cao = vùng nhìn thấy');
    assert.ok(mob.d.documentElement.classList.contains('thean-sa-lock'), 'khóa cuộn trang nền khi mở');
    const mi = mob.d.querySelector('.thean-sa__form textarea');
    mi.blur(); mi.focus();
    assert.ok(MR.classList.contains('is-typing'), 'đang gõ → gọn');
    mob.w.visualViewport.height = 330; mob.w.visualViewport.offsetTop = 40; mob.w.__vv.resize();
    assert.deepEqual([MR.style.getPropertyValue('--sa-vh'), MR.style.getPropertyValue('--sa-top')], ['330px', '40px'], 'bàn phím bật → khung co theo, bám đỉnh vùng nhìn thấy');
    mi.blur();
    await new Promise(r => setTimeout(r, 300));
    assert.ok(!MR.classList.contains('is-typing'), 'rời ô nhập → bỏ chế độ gõ');
    mob.d.querySelector('.thean-sa__panel [aria-label="Đóng"]').click();
    assert.ok(!mob.d.documentElement.classList.contains('thean-sa-lock'), 'đóng → mở khóa cuộn');
    console.log('PASS staff-assistant-ui');
})().catch(e => { console.error(e); process.exit(1); });
