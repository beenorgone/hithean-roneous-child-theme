/**
 * 🧭 Hỏi cách dùng — widget chat trợ lý hướng dẫn nhân sự (staff-assistant.php in cấu hình window.theanStaffAssistant).
 *  - Hỏi bằng chữ và / hoặc ảnh chụp màn hình (📷 chọn / chụp, dán Ctrl+V, kéo-thả; ≤ cfg.maxImages ảnh, ≤ 5MB, như AI tạo đơn).
 *  - 👎 Chưa đúng dưới mỗi câu trả lời → báo quản lý (AJAX thean_staff_assistant_feedback).
 *  - Quản lý (cfg.manage): 📥 danh sách câu chưa có hướng dẫn / bị báo sai, đánh dấu đã xử lý (kèm ghi câu đúng vào
 *    thư viện), gửi lại thông báo lỗi; 📚 duyệt / sửa / xóa câu trong thư viện.
 *  - 📚 Thư viện câu trả lời (library.php): đang gõ → gợi ý câu đã có; câu gần như trùng → máy chủ trả thẳng (nút "Vẫn hỏi
 *    AI"); 💾 lưu câu AI vào thư viện (nhân viên → chờ duyệt, quản lý → dùng ngay).
 *  - /quan-ly-don: gắn vào tab 🤖 (#thean-sa-mount, staff-assistant.php) thay cho nút nổi.
 * Hội thoại giữ trong sessionStorage của tab (chỉ chữ, ảnh không giữ). Nội dung server dựng bằng textContent — không innerHTML.
 */
(function () {
    'use strict';
    var cfg = window.theanStaffAssistant;
    if (!cfg || window.top !== window.self || document.getElementById('thean-sa')) return; // không hiện trong iframe

    var mount = document.getElementById('thean-sa-mount'); // có → khung gắn trong tab, luôn mở
    var STORE = 'thean_sa_chat_v1';
    var MAX_IMAGES = cfg.maxImages || 4;
    var MAX_BYTES = 5 * 1024 * 1024;
    var state = load();
    var images = []; // [{file, url}] — ảnh đang chờ gửi
    if (!state.role || !cfg.roles.some(function (r) { return r.key === state.role; })) state.role = cfg.role;

    function load() {
        try { return JSON.parse(sessionStorage.getItem(STORE)) || { open: false, role: '', messages: [] }; } catch (e) { return { open: false, role: '', messages: [] }; }
    }
    function save() {
        state.messages = state.messages.slice(-30);
        try { sessionStorage.setItem(STORE, JSON.stringify(state)); } catch (e) { /* hết chỗ / chế độ riêng tư: chỉ mất lịch sử */ }
    }
    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'class') node.className = attrs[k]; else node.setAttribute(k, attrs[k]);
        });
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    }
    function role() {
        return cfg.roles.filter(function (r) { return r.key === state.role; })[0] || cfg.roles[0];
    }
    function post(params, files) {
        var body = new FormData();
        params.nonce = cfg.nonce;
        Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
        (files || []).forEach(function (f) { body.append('images[]', f, f.name || 'anh.png'); });
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json().catch(function () { return { success: false, data: { message: 'Máy chủ trả lỗi (' + r.status + ').' } }; }); })
            .catch(function () { return { success: false, data: { message: 'Mất kết nối, thử lại.' } }; });
    }

    /** "**đậm**" trong một dòng → các node (chữ thường + <b>). */
    function inline(parent, text) {
        text.split(/(\*\*[^*]+\*\*)/g).forEach(function (part) {
            if (!part) return;
            var m = /^\*\*([^*]+)\*\*$/.exec(part);
            parent.appendChild(m ? el('b', {}, m[1]) : document.createTextNode(part));
        });
    }
    /** Markdown tối giản của AI → đoạn văn + danh sách đánh số / gạch đầu dòng. */
    function renderAnswer(container, text) {
        var list = null, listType = '';
        String(text).split('\n').forEach(function (raw) {
            var line = raw.trim();
            var ol = /^\d+[.)]\s+(.*)$/.exec(line), ul = /^[-•*]\s+(.*)$/.exec(line);
            var type = ol ? 'ol' : (ul ? 'ul' : '');
            if (!line) { list = null; return; }
            if (type) {
                if (!list || listType !== type) { list = el(type); listType = type; container.appendChild(list); }
                var li = el('li'); inline(li, (ol || ul)[1]); list.appendChild(li);
                return;
            }
            list = null;
            var p = el('p'); inline(p, line.replace(/^#+\s*/, '')); container.appendChild(p);
        });
    }

    // ---------- Khung ----------
    var root = el('div', { id: 'thean-sa', class: 'thean-sa' + (mount ? ' thean-sa--tab' : '') });
    var fab = el('button', { type: 'button', class: 'thean-sa__fab', 'aria-expanded': 'false', 'aria-controls': 'thean-sa-panel' }, '🧭 Hỏi cách dùng');
    var panel = el('section', { id: 'thean-sa-panel', class: 'thean-sa__panel', role: 'dialog', 'aria-label': 'Trợ lý hướng dẫn nhân sự', hidden: '' });
    var head = el('header', { class: 'thean-sa__head' });
    var headTitle = el('strong', {}, '🧭 Trợ lý hướng dẫn');
    head.appendChild(headTitle);
    var inboxBtn = null, libBtn = null;
    if (cfg.manage) {
        inboxBtn = el('button', { type: 'button', class: 'thean-sa__icon thean-sa__inbox-btn', title: 'Câu cần bổ sung hướng dẫn' }, '📥');
        libBtn = el('button', { type: 'button', class: 'thean-sa__icon thean-sa__lib-btn', title: '📚 Thư viện câu trả lời (duyệt / sửa)' }, '📚');
        head.appendChild(inboxBtn); head.appendChild(libBtn);
    }
    var clear = el('button', { type: 'button', class: 'thean-sa__icon', title: 'Cuộc trò chuyện mới' }, '↺');
    var close = el('button', { type: 'button', class: 'thean-sa__icon', 'aria-label': 'Đóng' }, '×');
    head.appendChild(clear); head.appendChild(close);
    var roleBar = el('div', { class: 'thean-sa__roles', role: 'radiogroup', 'aria-label': 'Vai trò của bạn' });
    var roleDesc = el('p', { class: 'thean-sa__desc' });
    var log = el('div', { class: 'thean-sa__log', 'aria-live': 'polite' });
    var inbox = el('div', { class: 'thean-sa__inbox', hidden: '' });
    var thumbs = el('div', { class: 'thean-sa__thumbs', hidden: '' });
    var hints = el('div', { class: 'thean-sa__hints', hidden: '', 'aria-live': 'polite' });
    var form = el('form', { class: 'thean-sa__form' });
    var attach = el('button', { type: 'button', class: 'thean-sa__attach', title: 'Gửi kèm ảnh chụp màn hình (hoặc dán Ctrl+V)', 'aria-label': 'Gửi kèm ảnh' }, '📷');
    var fileInput = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', multiple: '', hidden: '' });
    var input = el('textarea', { rows: '2', maxlength: '1500', placeholder: 'Hỏi cách làm một việc, hoặc dán ảnh màn hình… (Enter gửi, Shift+Enter xuống dòng)', 'aria-label': 'Câu hỏi' });
    var send = el('button', { type: 'submit', class: 'thean-sa__send' }, 'Gửi');
    [attach, fileInput, input, send].forEach(function (n) { form.appendChild(n); });
    var foot = el('p', { class: 'thean-sa__foot' }, 'AI trả lời từ HDSD nội bộ, có thể sai — đối chiếu nút 📖 hướng dẫn tại trang. Thấy sai bấm 👎 để báo quản lý.');
    [head, roleBar, roleDesc, log, inbox, hints, thumbs, form, foot].forEach(function (n) { panel.appendChild(n); });
    root.appendChild(panel);
    if (mount) { close.hidden = true; mount.appendChild(root); } else { root.appendChild(fab); document.body.appendChild(root); }

    cfg.roles.forEach(function (r) {
        var b = el('button', { type: 'button', role: 'radio', class: 'thean-sa__role', 'data-role': r.key }, r.label);
        b.addEventListener('click', function () { state.role = r.key; save(); paintRoles(); paintLog(); });
        roleBar.appendChild(b);
    });

    function paintRoles() {
        Array.prototype.forEach.call(roleBar.children, function (b) {
            var on = b.getAttribute('data-role') === state.role;
            b.setAttribute('aria-checked', on ? 'true' : 'false');
            b.classList.toggle('is-on', on);
        });
        roleDesc.textContent = role().description;
    }

    function chips(list, onPick) {
        var box = el('div', { class: 'thean-sa__chips' });
        list.forEach(function (q) {
            var c = el('button', { type: 'button', class: 'thean-sa__chip' }, q);
            c.addEventListener('click', function () { onPick(q); });
            box.appendChild(c);
        });
        return box;
    }

    // ---------- Ảnh ----------
    function flash(text) {
        var n = el('div', { class: 'thean-sa__msg thean-sa__msg--bot is-error' }, text);
        log.appendChild(n); log.scrollTop = log.scrollHeight;
        setTimeout(function () { if (n.parentNode) n.parentNode.removeChild(n); }, 4000);
    }
    function addImages(files) {
        Array.prototype.forEach.call(files || [], function (file) {
            if (!file || !/^image\/(jpeg|png|webp|gif)$/.test(file.type)) { if (file) flash('❌ Chỉ hỗ trợ ảnh JPG/PNG/WebP/GIF.'); return; }
            if (images.length >= MAX_IMAGES) { flash('Tối đa ' + MAX_IMAGES + ' ảnh mỗi câu hỏi.'); return; }
            if (file.size > MAX_BYTES) { flash('❌ Ảnh "' + (file.name || '') + '" vượt quá 5MB.'); return; }
            images.push({ file: file, url: URL.createObjectURL ? URL.createObjectURL(file) : '' });
        });
        paintThumbs();
    }
    function paintThumbs() {
        thumbs.textContent = '';
        thumbs.hidden = !images.length;
        images.forEach(function (img, i) {
            var fig = el('figure', { class: 'thean-sa__thumb' });
            var pic = el('img', { alt: 'Ảnh ' + (i + 1) });
            if (img.url) pic.src = img.url;
            var x = el('button', { type: 'button', 'aria-label': 'Bỏ ảnh ' + (i + 1) }, '×');
            x.addEventListener('click', function () {
                if (img.url && URL.revokeObjectURL) URL.revokeObjectURL(img.url);
                images.splice(i, 1); paintThumbs();
            });
            fig.appendChild(pic); fig.appendChild(x); thumbs.appendChild(fig);
        });
    }
    function clearImages() {
        images.forEach(function (img) { if (img.url && URL.revokeObjectURL) URL.revokeObjectURL(img.url); });
        images = []; paintThumbs();
    }
    attach.addEventListener('click', function () { fileInput.click(); });
    fileInput.addEventListener('change', function () { addImages(fileInput.files); fileInput.value = ''; });
    input.addEventListener('paste', function (e) {
        var items = (e.clipboardData && e.clipboardData.items) || [], files = [];
        for (var i = 0; i < items.length; i++) {
            if (items[i].type && items[i].type.indexOf('image/') === 0) files.push(items[i].getAsFile());
        }
        if (files.length) { e.preventDefault(); addImages(files); }
    });
    panel.addEventListener('dragover', function (e) { if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') >= 0) { e.preventDefault(); panel.classList.add('is-drop'); } });
    panel.addEventListener('dragleave', function (e) { if (e.target === panel) panel.classList.remove('is-drop'); });
    panel.addEventListener('drop', function (e) {
        if (!e.dataTransfer || !e.dataTransfer.files.length) return;
        e.preventDefault(); panel.classList.remove('is-drop'); addImages(e.dataTransfer.files);
    });

    // ---------- Báo sai ----------
    function reportBox(m, item) {
        if (m.reported) { item.appendChild(el('p', { class: 'thean-sa__ok' }, '✓ Đã báo quản lý — cảm ơn bạn.')); return; }
        var bar = el('div', { class: 'thean-sa__fb' });
        var btn = el('button', { type: 'button', class: 'thean-sa__fb-btn' }, '👎 Chưa đúng');
        bar.appendChild(btn); item.appendChild(bar);
        btn.addEventListener('click', function () {
            bar.textContent = '';
            var note = el('textarea', { rows: '2', maxlength: '1500', placeholder: 'Sai ở đâu / đúng ra phải làm thế nào? (không bắt buộc)', 'aria-label': 'Ghi chú báo sai' });
            var go = el('button', { type: 'button', class: 'thean-sa__fb-send' }, 'Gửi quản lý');
            var cancel = el('button', { type: 'button', class: 'thean-sa__fb-btn' }, 'Thôi');
            [note, go, cancel].forEach(function (n) { bar.appendChild(n); });
            note.focus();
            cancel.addEventListener('click', function () { paintLog(); });
            go.addEventListener('click', function () {
                go.disabled = true; go.textContent = 'Đang gửi…';
                post({ action: 'thean_staff_assistant_feedback', question: m.q || '', answer: m.text, source_ids: JSON.stringify((m.sources || []).map(function (s) { return s.id; })), role: m.role || state.role, page: cfg.page, note: note.value })
                    .then(function (res) {
                        if (res && res.success) { m.reported = true; save(); paintLog(); return; }
                        go.disabled = false; go.textContent = 'Gửi quản lý';
                        bar.appendChild(el('p', { class: 'thean-sa__warn' }, '❌ ' + ((res && res.data && res.data.message) || 'Không gửi được.')));
                    });
            });
        });
    }

    // ---------- 📚 Thư viện ----------
    function libraryList(title, items, onPick) {
        var box = el('div', { class: 'thean-sa__similar' });
        box.appendChild(el('p', { class: 'thean-sa__similar-title' }, title));
        items.forEach(function (it) {
            var d = el('details');
            var sum = el('summary', {}, it.question);
            d.appendChild(sum);
            renderAnswer(d, it.answer);
            d.addEventListener('toggle', function () { if (d.open && onPick) onPick(it); });
            box.appendChild(d);
        });
        return box;
    }
    function useLibrary(it) { post({ action: 'thean_staff_assistant_library', op: 'use', id: it.id }); }
    function saveBox(m, item) {
        if (!cfg.canSave || m.library || m.covered === false) return;
        if (m.saved) { item.appendChild(el('p', { class: 'thean-sa__ok' }, m.saved)); return; }
        var b = el('button', { type: 'button', class: 'thean-sa__fb-btn thean-sa__save' }, '💾 Lưu vào thư viện');
        b.title = cfg.manage ? 'Lưu câu này — lần sau hỏi giống sẽ trả ngay, không cần AI' : 'Gửi câu trả lời hay này vào thư viện (quản lý duyệt)';
        b.addEventListener('click', function () {
            b.disabled = true;
            post({ action: 'thean_staff_assistant_library', op: 'save', question: m.q || '', answer: m.text, role: m.role || state.role }).then(function (res) {
                if (res && res.success) { m.saved = '✓ ' + res.data.message; save(); paintLog(); return; }
                b.disabled = false;
                item.appendChild(el('p', { class: 'thean-sa__warn' }, '❌ ' + ((res && res.data && res.data.message) || 'Không lưu được.')));
            });
        });
        (item.querySelector('.thean-sa__fb') || item).appendChild(b);
    }
    var hintTimer = 0, hintSeq = 0;
    function searchHints() {
        clearTimeout(hintTimer);
        var q = input.value.trim();
        if (q.length < 6) { hints.hidden = true; hints.textContent = ''; return; }
        hintTimer = setTimeout(function () {
            var seq = ++hintSeq;
            post({ action: 'thean_staff_assistant_library', op: 'search', q: q, role: state.role }).then(function (res) {
                if (seq !== hintSeq || inboxOn) return;
                hints.textContent = '';
                var items = res && res.success ? res.data.items : [];
                hints.hidden = !items.length;
                if (items.length) hints.appendChild(libraryList('📚 Đã có câu trả lời — xem trước khi hỏi:', items, useLibrary));
            });
        }, 350);
    }
    input.addEventListener('input', searchHints);

    function paintMessage(m) {
        var item = el('div', { class: 'thean-sa__msg thean-sa__msg--' + m.who + (m.error ? ' is-error' : '') });
        if (m.who === 'user' || m.error) {
            item.textContent = m.text;
            if (m.images) item.appendChild(el('span', { class: 'thean-sa__imgtag' }, '📷 ' + m.images + ' ảnh'));
        } else {
            if (m.library) item.appendChild(el('p', { class: 'thean-sa__libtag' }, '📚 Từ thư viện câu trả lời — câu đã lưu: "' + m.library.question + '"'));
            renderAnswer(item, m.text);
            if (m.library && !m.retried) {
                var again = el('button', { type: 'button', class: 'thean-sa__fb-btn' }, '🤖 Không đúng ý? Vẫn hỏi AI');
                again.addEventListener('click', function () { m.retried = true; save(); ask(m.q, true); });
                item.appendChild(again);
            }
            if (m.covered === false) {
                item.appendChild(el('p', { class: 'thean-sa__warn' }, m.logged
                    ? '📨 Chưa có hướng dẫn cho việc này — đã ghi lại cho quản lý bổ sung. Cần gấp thì hỏi trực tiếp quản lý.'
                    : '⚠️ Chưa có hướng dẫn đầy đủ cho việc này — hỏi quản lý để được hướng dẫn.'));
            }
            if (m.sources && m.sources.length) {
                var src = el('details', { class: 'thean-sa__src' });
                src.appendChild(el('summary', {}, '📖 Nguồn (' + m.sources.length + ')'));
                var ul = el('ul');
                m.sources.forEach(function (s) {
                    var li = el('li');
                    if (s.url) li.appendChild(el('a', { href: s.url, target: '_blank', rel: 'noopener' }, s.title)); else li.textContent = s.title;
                    ul.appendChild(li);
                });
                src.appendChild(ul);
                item.appendChild(src);
            }
            if (m.note) item.appendChild(el('p', { class: 'thean-sa__warn' }, m.note));
            if (m.covered !== false) reportBox(m, item);
            saveBox(m, item);
            if (m.similar && m.similar.length) item.appendChild(libraryList('📚 Câu tương tự trong thư viện:', m.similar, useLibrary));
        }
        log.appendChild(item);
        return item;
    }

    function paintLog() {
        log.textContent = '';
        if (!state.messages.length) {
            log.appendChild(el('p', { class: 'thean-sa__hello' }, 'Chào bạn! Hỏi mình cách làm một việc trên website — gõ câu hỏi, dán ảnh màn hình (📷 / Ctrl+V), hoặc chọn câu gợi ý:'));
            log.appendChild(chips(role().starters || [], ask));
            return;
        }
        state.messages.forEach(paintMessage);
        var last = state.messages[state.messages.length - 1];
        if (last.who === 'bot' && last.follow_ups && last.follow_ups.length) log.appendChild(chips(last.follow_ups, ask));
        log.scrollTop = log.scrollHeight;
    }

    function history() {
        var turns = [], msgs = state.messages.filter(function (m) { return !m.error; });
        for (var i = 0; i < msgs.length - 1; i++) {
            if (msgs[i].who === 'user' && msgs[i + 1].who === 'bot') turns.push({ q: msgs[i].text, a: msgs[i + 1].text });
        }
        return turns.slice(-4);
    }

    var busy = false;
    function ask(question, skipLibrary) {
        question = String(question || '').trim();
        var files = images.map(function (i) { return i.file; });
        if (busy || (question.length < 3 && !files.length)) return;
        clearTimeout(hintTimer); hintSeq++; hints.hidden = true; hints.textContent = '';
        busy = true; send.disabled = true; attach.disabled = true; input.value = '';
        var hist = history();
        state.messages.push({ who: 'user', text: (skipLibrary ? '🤖 ' : '') + (question || '(ảnh màn hình)'), images: files.length }); save(); paintLog();
        clearImages();
        var wait = el('div', { class: 'thean-sa__msg thean-sa__msg--bot is-wait' }, files.length ? 'Đang đọc ảnh và tra hướng dẫn…' : 'Đang tra hướng dẫn…');
        log.appendChild(wait); log.scrollTop = log.scrollHeight;
        var askedRole = state.role;
        var params = { action: 'thean_staff_assistant_ask', question: question, role: askedRole, page: cfg.page, history: JSON.stringify(hist) };
        if (skipLibrary) params.skip_library = '1';
        post(params, files)
            .then(function (res) {
                var d = res && res.data || {};
                if (res && res.success) {
                    state.messages.push({ who: 'bot', q: question, role: askedRole, text: d.answer, sources: d.sources || [], follow_ups: d.follow_ups || [], covered: d.covered, logged: !!d.logged, note: d.admin_note || '', library: d.library || null, similar: d.similar || [] });
                } else {
                    state.messages.push({ who: 'bot', error: true, text: '❌ ' + (d.message || 'Không gửi được câu hỏi.') });
                }
            })
            .then(function () { busy = false; send.disabled = false; attach.disabled = false; save(); paintLog(); input.focus(); });
    }

    // ---------- 📥 Quản lý ----------
    var inboxOn = false, inboxStatus = 'open', libStatus = 'draft';
    function paintBadge(n, drafts) {
        if (!inboxBtn) return;
        if (n !== undefined && n !== null) cfg.manage.open = n;
        if (drafts !== undefined && drafts !== null) cfg.manage.drafts = drafts;
        n = cfg.manage.open || 0; drafts = cfg.manage.drafts || 0;
        inboxBtn.textContent = n ? '📥 ' + n : '📥';
        libBtn.textContent = drafts ? '📚 ' + drafts : '📚';
        fab.textContent = n + drafts ? '🧭 Hỏi cách dùng · 📥 ' + (n + drafts) : '🧭 Hỏi cách dùng';
        Array.prototype.forEach.call(document.querySelectorAll('[data-thean-sa-badge]'), function (b) { b.textContent = String(n + drafts); b.hidden = !(n + drafts); });
    }
    function setInbox(on, mode) {
        inboxOn = on ? (mode || 'inbox') : false;
        inbox.hidden = !on;
        [roleBar, roleDesc, log, thumbs, hints, form].forEach(function (n) { n.hidden = on || (n === thumbs && !images.length) || (n === hints && !hints.childNodes.length); });
        headTitle.textContent = !on ? '🧭 Trợ lý hướng dẫn' : (inboxOn === 'library' ? '📚 Thư viện câu trả lời' : '📥 Cần bổ sung hướng dẫn');
        if (on) (inboxOn === 'library' ? loadLibrary : loadInbox)();
    }
    function backBtn() {
        var back = el('button', { type: 'button', class: 'thean-sa__role' }, '← Quay lại chat');
        back.addEventListener('click', function () { setInbox(false); paintRoles(); paintLog(); });
        return back;
    }
    function loadLibrary() {
        inbox.textContent = '';
        var tabs = el('div', { class: 'thean-sa__roles' });
        [['draft', 'Chờ duyệt'], ['publish', 'Đã duyệt'], ['all', 'Tất cả']].forEach(function (t) {
            var b = el('button', { type: 'button', class: 'thean-sa__role' + (libStatus === t[0] ? ' is-on' : '') }, t[1]);
            b.addEventListener('click', function () { libStatus = t[0]; loadLibrary(); });
            tabs.appendChild(b);
        });
        var add = el('button', { type: 'button', class: 'thean-sa__role' }, '＋ Thêm câu');
        add.addEventListener('click', function () { list.insertBefore(libraryCard({ id: 0, question: '', answer: '', role: state.role, status: 'publish' }, true), list.firstChild); });
        tabs.appendChild(add);
        tabs.appendChild(backBtn());
        inbox.appendChild(tabs);
        var find = el('input', { type: 'search', class: 'thean-sa__lib-search', placeholder: 'Tìm trong thư viện…', 'aria-label': 'Tìm trong thư viện' });
        inbox.appendChild(find);
        var list = el('div', { class: 'thean-sa__inbox-list' }, 'Đang tải…');
        inbox.appendChild(list);
        var t = 0;
        function fetchList() {
            post({ action: 'thean_staff_assistant_library', op: 'list', status: libStatus, q: find.value.trim() }).then(function (res) {
                list.textContent = '';
                if (!res || !res.success) { list.appendChild(el('p', { class: 'thean-sa__warn' }, '❌ ' + ((res && res.data && res.data.message) || 'Không tải được.'))); return; }
                paintBadge(null, res.data.drafts);
                if (!res.data.items.length) { list.appendChild(el('p', { class: 'thean-sa__hello' }, libStatus === 'draft' ? '🎉 Không có câu chờ duyệt.' : 'Chưa có câu nào.')); return; }
                res.data.items.forEach(function (it) { list.appendChild(libraryCard(it, false)); });
            });
        }
        find.addEventListener('input', function () { clearTimeout(t); t = setTimeout(fetchList, 350); });
        fetchList();
    }
    function libraryCard(it, editing) {
        var card = el('article', { class: 'thean-sa__card thean-sa__card--lib' + (it.status === 'draft' ? ' is-draft' : '') });
        function view() {
            card.textContent = '';
            card.appendChild(el('p', { class: 'thean-sa__card-meta' }, (it.status === 'draft' ? '⏳ Chờ duyệt' : '✓ Đã duyệt') + ' · ' + (it.role_label || '') + ' · dùng ' + (it.uses || 0) + ' lần · ' + (it.updated_by || '') + ' ' + (it.updated_at || '')));
            card.appendChild(el('p', { class: 'thean-sa__card-q' }, it.question));
            var a = el('div', { class: 'thean-sa__card-a' }); renderAnswer(a, it.answer); card.appendChild(a);
            var bar = el('div', { class: 'thean-sa__fb' });
            if (it.status === 'draft') {
                var ok = el('button', { type: 'button', class: 'thean-sa__fb-send' }, '✓ Duyệt');
                ok.addEventListener('click', function () { submit({ status: 'publish' }); });
                bar.appendChild(ok);
            }
            var ed = el('button', { type: 'button', class: 'thean-sa__fb-btn' }, '✎ Sửa');
            ed.addEventListener('click', edit);
            var del = el('button', { type: 'button', class: 'thean-sa__fb-btn' }, '🗑 Xóa');
            del.addEventListener('click', function () {
                if (del.dataset.armed !== '1') { del.dataset.armed = '1'; del.textContent = 'Bấm lần nữa để xóa'; return; }
                post({ action: 'thean_staff_assistant_library', op: 'delete', id: it.id }).then(function (res) {
                    if (res && res.success) { paintBadge(null, res.data.drafts); card.parentNode && card.parentNode.removeChild(card); return; }
                    bar.appendChild(el('p', { class: 'thean-sa__warn' }, '❌ ' + ((res && res.data && res.data.message) || 'Không xóa được.')));
                });
            });
            bar.appendChild(ed); bar.appendChild(del);
            card.appendChild(bar);
        }
        var q, a, roleSel;
        function edit() {
            card.textContent = '';
            q = el('textarea', { rows: '2', maxlength: '1500', 'aria-label': 'Câu hỏi', placeholder: 'Câu hỏi' }); q.value = it.question;
            a = el('textarea', { rows: '6', maxlength: '6000', 'aria-label': 'Câu trả lời', placeholder: 'Câu trả lời (gạch đầu dòng / đánh số, **nhãn nút**)' }); a.value = it.answer;
            roleSel = el('select', { 'aria-label': 'Vai trò' });
            roleSel.appendChild(el('option', { value: '' }, 'Mọi vai trò'));
            cfg.roles.forEach(function (r) { var o = el('option', { value: r.key }, r.label); if (r.key === it.role) o.selected = true; roleSel.appendChild(o); });
            var bar = el('div', { class: 'thean-sa__fb' });
            var go = el('button', { type: 'button', class: 'thean-sa__fb-send' }, it.id ? 'Lưu & duyệt' : 'Thêm vào thư viện');
            go.addEventListener('click', function () { submit({ status: 'publish', question: q.value, answer: a.value, role: roleSel.value }); });
            var cancel = el('button', { type: 'button', class: 'thean-sa__fb-btn' }, 'Thôi');
            cancel.addEventListener('click', function () { if (it.id) view(); else card.parentNode && card.parentNode.removeChild(card); });
            [roleSel, q, a].forEach(function (n) { card.appendChild(n); });
            bar.appendChild(go); bar.appendChild(cancel); card.appendChild(bar);
            q.focus();
        }
        function submit(fields) {
            var params = { action: 'thean_staff_assistant_library', op: it.id ? 'update' : 'save', id: it.id, question: fields.question !== undefined ? fields.question : it.question, answer: fields.answer !== undefined ? fields.answer : it.answer, role: fields.role !== undefined ? fields.role : it.role, status: fields.status };
            post(params).then(function (res) {
                if (!res || !res.success) { card.appendChild(el('p', { class: 'thean-sa__warn' }, '❌ ' + ((res && res.data && res.data.message) || 'Không lưu được.'))); return; }
                loadLibrary();
            });
        }
        if (editing) edit(); else view();
        return card;
    }
    function loadInbox() {
        inbox.textContent = '';
        var tabs = el('div', { class: 'thean-sa__roles' });
        [['open', 'Đang mở'], ['done', 'Đã xử lý (30 ngày)']].forEach(function (t) {
            var b = el('button', { type: 'button', class: 'thean-sa__role' + (inboxStatus === t[0] ? ' is-on' : '') }, t[1]);
            b.addEventListener('click', function () { inboxStatus = t[0]; loadInbox(); });
            tabs.appendChild(b);
        });
        tabs.appendChild(backBtn());
        inbox.appendChild(tabs);
        var list = el('div', { class: 'thean-sa__inbox-list' }, 'Đang tải…');
        inbox.appendChild(list);
        post({ action: 'thean_staff_assistant_inbox', status: inboxStatus }).then(function (res) {
            list.textContent = '';
            if (!res || !res.success) { list.appendChild(el('p', { class: 'thean-sa__warn' }, '❌ ' + ((res && res.data && res.data.message) || 'Không tải được.'))); return; }
            paintBadge(res.data.open);
            if (!res.data.items.length) { list.appendChild(el('p', { class: 'thean-sa__hello' }, inboxStatus === 'open' ? '🎉 Không còn câu nào cần bổ sung.' : 'Chưa có mục nào.')); return; }
            res.data.items.forEach(function (it) { list.appendChild(inboxItem(it)); });
        });
    }
    function inboxItem(it) {
        var card = el('article', { class: 'thean-sa__card thean-sa__card--' + it.kind });
        card.appendChild(el('p', { class: 'thean-sa__card-meta' }, it.kind_label + ' · ' + it.role + ' · ' + it.page + ' · ' + it.user + ' · ' + it.last_at + (it.hits > 1 ? ' · hỏi ' + it.hits + ' lần' : '')));
        card.appendChild(el('p', { class: 'thean-sa__card-q' }, it.question));
        if (it.staff_note) card.appendChild(el('p', { class: 'thean-sa__card-note' }, '📝 ' + it.staff_note));
        if (it.answer) {
            var ans = el('details', { class: 'thean-sa__src' });
            ans.appendChild(el('summary', {}, 'Trợ lý đã trả lời'));
            renderAnswer(ans, it.answer);
            card.appendChild(ans);
        }
        if (it.notify_error) {
            var err = el('p', { class: 'thean-sa__warn' }, '⚠️ Chưa gửi được thông báo: ' + it.notify_error + ' ');
            var re = el('button', { type: 'button', class: 'thean-sa__fb-btn' }, '↻ Gửi lại');
            re.addEventListener('click', function () {
                re.disabled = true;
                post({ action: 'thean_staff_assistant_resolve', op: 'resend', id: it.id }).then(function (res) {
                    err.textContent = res && res.success ? '✓ Đã gửi lại.' : '❌ ' + ((res && res.data && res.data.message) || 'Gửi lỗi.');
                });
            });
            err.appendChild(re);
            card.appendChild(err);
        }
        if (it.resolved_at) {
            card.appendChild(el('p', { class: 'thean-sa__ok' }, '✓ ' + it.resolved_by + ' xử lý ' + it.resolved_at + (it.resolution ? ': ' + it.resolution : '')));
            return card;
        }
        var bar = el('div', { class: 'thean-sa__fb' });
        var libAns = el('textarea', { rows: '4', maxlength: '6000', placeholder: '📚 Câu trả lời đúng (không bắt buộc) — điền thì lưu vào thư viện, lần sau hỏi giống trả ngay', 'aria-label': 'Câu trả lời đúng cho thư viện' });
        var note = el('textarea', { rows: '2', maxlength: '1500', placeholder: 'Đã làm gì? (vd: đã bổ sung HDSD mục …, đã hướng dẫn trực tiếp)', 'aria-label': 'Ghi chú xử lý' });
        var done = el('button', { type: 'button', class: 'thean-sa__fb-send' }, '✓ Đã xử lý');
        bar.appendChild(libAns); bar.appendChild(note); bar.appendChild(done); card.appendChild(bar);
        done.addEventListener('click', function () {
            done.disabled = true;
            post({ action: 'thean_staff_assistant_resolve', op: 'resolve', id: it.id, resolution: note.value, library_answer: libAns.value }).then(function (res) {
                if (res && res.success) { paintBadge(res.data.open); card.parentNode && card.parentNode.removeChild(card); return; }
                done.disabled = false;
                bar.appendChild(el('p', { class: 'thean-sa__warn' }, '❌ ' + ((res && res.data && res.data.message) || 'Không lưu được.')));
            });
        });
        return card;
    }

    function setOpen(open) {
        if (mount) open = true; // khung trong tab luôn mở; không ghi để trang khác không tự bật nút nổi
        else { state.open = open; save(); }
        panel.hidden = !open;
        fab.setAttribute('aria-expanded', open ? 'true' : 'false');
        root.classList.toggle('is-open', open);
        if (!mount) document.documentElement.classList.toggle('thean-sa-lock', open && !!mq && mq.matches); // mobile: khóa cuộn trang nền
        if (open) { if (!inboxOn) { paintRoles(); paintLog(); if (!mount) input.focus(); } } else { fab.focus(); }
    }

    fab.addEventListener('click', function () { setOpen(panel.hidden); });
    close.addEventListener('click', function () { setOpen(false); });
    clear.addEventListener('click', function () { state.messages = []; save(); clearImages(); setInbox(false); paintRoles(); paintLog(); input.focus(); });
    if (inboxBtn) inboxBtn.addEventListener('click', function () { setInbox(inboxOn !== 'inbox', 'inbox'); if (!inboxOn) { paintRoles(); paintLog(); } });
    if (libBtn) libBtn.addEventListener('click', function () { setInbox(inboxOn !== 'library', 'library'); if (!inboxOn) { paintRoles(); paintLog(); } });
    form.addEventListener('submit', function (e) { e.preventDefault(); ask(input.value); });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(input.value); }
    });
    panel.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !mount) { e.stopPropagation(); setOpen(false); } });

    // ---------- Mobile: bám vùng nhìn thấy khi bàn phím bật / tắt ----------
    var mq = window.matchMedia ? window.matchMedia('(max-width:782px)') : null;
    var vv = window.visualViewport;
    function fit() {
        if (!mq || !mq.matches || !vv) { root.style.removeProperty('--sa-vh'); root.style.removeProperty('--sa-top'); return; }
        root.style.setProperty('--sa-vh', Math.round(vv.height) + 'px');
        root.style.setProperty('--sa-top', Math.round(vv.offsetTop) + 'px');
        if (root.classList.contains('is-typing')) log.scrollTop = log.scrollHeight; // tin mới nhất luôn ngay trên ô nhập
    }
    if (vv) { vv.addEventListener('resize', fit); vv.addEventListener('scroll', fit); }
    fit();
    var blurTimer = 0;
    input.addEventListener('focus', function () {
        clearTimeout(blurTimer);
        if (!mq || !mq.matches) return;
        root.classList.add('is-typing');
        fit();
    });
    input.addEventListener('blur', function () {
        // chờ một nhịp: bấm Gửi / 📷 làm ô nhập mất focus — không thu khung giữa chừng
        blurTimer = setTimeout(function () { if (document.activeElement !== input) { root.classList.remove('is-typing'); fit(); } }, 250);
    });

    if (cfg.manage) paintBadge();
    if (cfg.manage && cfg.manage.start) { setOpen(true); setInbox(true, 'inbox'); }
    else if (state.open || mount) setOpen(true); else paintRoles();
})();
