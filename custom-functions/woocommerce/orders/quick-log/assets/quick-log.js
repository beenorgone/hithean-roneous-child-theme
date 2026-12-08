/* 📝 Ghi nhật ký — khung popup / tab (core/panel.php). Dữ liệu: window.QUICK_LOG (quick_log_panel_config()).
 * GIỐNG HỆT ở 3 repo — sửa ở ivarvietnam erp/modules/quick-log/assets/, chạy php tools/quick-log-sync.php. */
(function () {
    var cfg = window.QUICK_LOG || {};
    var root = document.querySelector('[data-quick-log]');
    if (!root || !cfg.ajaxUrl || !cfg.actions) return;

    function $(sel) { return root.querySelector(sel); }
    var el = {
        edit: $('[data-ql-edit]'), confirm: $('[data-ql-confirm]'), done: $('[data-ql-done]'),
        picked: $('[data-ql-picked]'), pickedType: $('[data-ql-picked-type]'), pickedLink: $('[data-ql-picked-link]'),
        pickedWhere: $('[data-ql-picked-where]'), search: $('[data-ql-search]'), filter: $('[data-ql-filter]'),
        q: $('[data-ql-q]'), results: $('[data-ql-results]'), report: $('[data-ql-report]'), ai: $('[data-ql-ai]'),
        aiWarn: $('[data-ql-ai-warn]'), text: $('[data-ql-text]'), thumbs: $('[data-ql-thumbs]'), file: $('[data-ql-file]'),
        msg: $('[data-ql-msg]'), preview: $('[data-ql-preview]'), where: $('[data-ql-where]'), entry: $('[data-ql-entry]'),
        imagesNote: $('[data-ql-images-note]'), confirmMsg: $('[data-ql-confirm-msg]'), back: $('[data-ql-back]'),
        commit: $('[data-ql-commit]'), doneMsg: $('[data-ql-done-msg]'), doneLink: $('[data-ql-done-link]'),
        again: $('[data-ql-again]'), close: $('[data-ql-close]'),
        notify: $('[data-ql-notify]'), notifyList: $('[data-ql-notify-list]'), notifyNote: $('[data-ql-notify-note]')
    };

    var state = { record: null, images: [], uploading: 0, uid: newUid(), searchSeq: 0 };

    function newUid() {
        var a = new Uint8Array(12);
        (window.crypto || window.msCrypto).getRandomValues(a);
        return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }

    function post(action, data, file) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', cfg.nonce);
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
        if (file) body.append('file', file);
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json().catch(function () { throw new Error('Máy chủ trả lỗi (HTTP ' + r.status + ').'); }); })
            .then(function (json) {
                if (!json || !json.success) throw new Error((json && json.data && json.data.message) || 'Không thực hiện được.');
                return json.data;
            });
    }

    function say(node, text, kind) {
        if (!node) return;
        node.textContent = text || '';
        node.classList.toggle('is-error', kind === 'error');
        node.classList.toggle('is-ok', kind === 'ok');
    }

    function show(step) {
        el.edit.hidden = step !== 'edit';
        el.confirm.hidden = step !== 'confirm';
        el.done.hidden = step !== 'done';
    }

    // ─── Bản ghi ──────────────────────────────────────────────────────────────
    function setRecord(rec) {
        state.record = rec;
        el.picked.hidden = !rec;
        el.search.hidden = !!rec;
        if (!rec) { if (el.notify) el.notify.hidden = true; el.q.focus(); return; }
        el.pickedType.textContent = rec.typeLabel;
        el.pickedLink.textContent = rec.code + ' — ' + rec.title;
        el.pickedLink.href = rec.url;
        el.pickedWhere.textContent = 'Ghi vào: ' + rec.where;
        renderNotify(rec.notify || {});
        el.results.hidden = true;
        el.text.focus();
    }

    // ─── 📣 Báo kênh (Ops Notify): kênh người này được gửi tay; tick sẵn kênh chỉ định của chủ đề ──────────────
    function renderNotify(n) {
        if (!el.notify) return;
        el.notifyList.innerHTML = '';
        var chans = n.channels || [], def = n['default'] || [];
        chans.forEach(function (c) {
            var lab = document.createElement('label');
            lab.className = 'quick-log__check';
            var cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.value = c.id;
            cb.checked = def.indexOf(c.id) >= 0;
            lab.append(cb, document.createTextNode(' ' + c.label));
            el.notifyList.appendChild(lab);
        });
        el.notify.hidden = !chans.length;
    }
    function pickedChannels() {
        if (!el.notifyList) return '';
        return Array.prototype.filter.call(el.notifyList.querySelectorAll('input'), function (cb) { return cb.checked; })
            .map(function (cb) { return cb.value; }).join(',');
    }

    function loadRecord(token) {
        say(el.msg, 'Đang mở bản ghi…');
        return post(cfg.actions.record, { record: token })
            .then(function (rec) { setRecord(rec); say(el.msg, ''); })
            .catch(function (err) { setRecord(null); say(el.msg, err.message, 'error'); });
    }

    var searchTimer = 0;
    function runSearch() {
        var q = el.q.value.trim();
        var seq = ++state.searchSeq;
        if (q.length < 2) { el.results.hidden = true; el.results.innerHTML = ''; return; }
        post(cfg.actions.search, { q: q, filter: el.filter.value, types: cfg.types || '' })
            .then(function (data) {
                if (seq !== state.searchSeq) return;
                el.results.innerHTML = '';
                (data.results || []).forEach(function (r) {
                    var li = document.createElement('li');
                    li.setAttribute('role', 'option');
                    li.tabIndex = 0;
                    li.dataset.token = r.token;
                    var code = document.createElement('strong');
                    code.textContent = r.code;
                    var title = document.createElement('span');
                    title.textContent = ' ' + r.title;
                    var type = document.createElement('small');
                    type.textContent = r.typeLabel;
                    li.append(code, title, type);
                    el.results.appendChild(li);
                });
                if (!el.results.children.length) {
                    var empty = document.createElement('li');
                    empty.className = 'is-empty';
                    empty.textContent = 'Không thấy bản ghi nào có chỗ ghi chú khớp "' + q + '".';
                    el.results.appendChild(empty);
                }
                el.results.hidden = false;
            })
            .catch(function (err) { if (seq === state.searchSeq) say(el.msg, err.message, 'error'); });
    }
    el.q.addEventListener('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(runSearch, 300); });
    el.filter.addEventListener('change', runSearch);

    function pickFrom(target) {
        var li = target.closest('li[data-token]');
        if (li) loadRecord(li.dataset.token);
    }
    el.results.addEventListener('click', function (e) { pickFrom(e.target); });
    el.results.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); pickFrom(e.target); } });
    el.q.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown' || e.key === 'Enter') {
            var first = el.results.querySelector('li[data-token]');
            if (first) { e.preventDefault(); if (e.key === 'Enter') pickFrom(first); else first.focus(); }
        }
    });
    root.querySelector('[data-ql-change]').addEventListener('click', function () { setRecord(null); });

    // ─── 📋 Báo cáo ngắn ──────────────────────────────────────────────────────
    el.report.addEventListener('change', function () {
        if (el.report.checked && el.text.value.trim() === '') {
            el.text.value = cfg.reportTemplate || '';
            el.text.focus();
            el.text.setSelectionRange((cfg.reportTemplate || '').indexOf(':') + 2, (cfg.reportTemplate || '').indexOf(':') + 2);
        } else if (!el.report.checked && el.text.value === cfg.reportTemplate) {
            el.text.value = '';
        }
    });

    // ─── Ảnh ──────────────────────────────────────────────────────────────────
    function renderThumbs() {
        if (!el.thumbs) return;
        el.thumbs.innerHTML = '';
        state.images.forEach(function (img, i) {
            var box = document.createElement('div');
            box.className = 'quick-log__thumb';
            var pic = document.createElement('img');
            pic.src = img.thumb;
            pic.alt = 'Ảnh ' + (i + 1);
            pic.className = 'skip-lazy';
            pic.setAttribute('data-skip-lazy', '1');
            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'quick-log__thumb-x';
            del.setAttribute('aria-label', 'Bỏ ảnh ' + (i + 1));
            del.textContent = '×';
            del.addEventListener('click', function () { state.images.splice(i, 1); renderThumbs(); });
            box.append(pic, del);
            el.thumbs.appendChild(box);
        });
    }

    function addFiles(files) {
        Array.prototype.forEach.call(files || [], function (file) {
            if (!/^image\//.test(file.type)) return;
            if (state.images.length + state.uploading >= (cfg.maxImages || 0)) {
                say(el.msg, 'Tối đa ' + cfg.maxImages + ' ảnh mỗi lần ghi.', 'error');
                return;
            }
            if (file.size > (cfg.maxImageMb || 8) * 1048576) {
                say(el.msg, 'Ảnh "' + file.name + '" vượt ' + cfg.maxImageMb + ' MB.', 'error');
                return;
            }
            state.uploading++;
            say(el.msg, 'Đang tải ảnh…');
            post(cfg.actions.upload, {}, file)
                .then(function (img) { state.images.push(img); renderThumbs(); say(el.msg, ''); })
                .catch(function (err) { say(el.msg, err.message, 'error'); })
                .then(function () { state.uploading--; });
        });
    }
    if (el.file) {
        el.file.addEventListener('change', function () { addFiles(el.file.files); el.file.value = ''; });
    }
    el.text.addEventListener('paste', function (e) {
        var items = (e.clipboardData && e.clipboardData.files) || [];
        if (items.length && el.file) { e.preventDefault(); addFiles(items); }
    });

    function imageIds() { return state.images.map(function (img) { return img.id; }).join(','); }

    // ─── ✨ AI ────────────────────────────────────────────────────────────────
    if (el.ai) {
        el.ai.addEventListener('click', function () {
            if (state.uploading) { say(el.msg, 'Chờ ảnh tải xong.', 'error'); return; }
            el.ai.disabled = true;
            say(el.msg, '✨ AI đang đọc…');
            post(cfg.actions.ai, { text: el.text.value, images: imageIds(), record: state.record ? state.record.token : '' })
                .then(function (data) {
                    var text = el.report.checked ? (data.report || data.note) : (data.note || data.report);
                    if (text) el.text.value = text;
                    el.aiWarn.hidden = !(data.warnings && data.warnings.length);
                    el.aiWarn.textContent = data.warnings && data.warnings.length ? '⚠ Kiểm lại: ' + data.warnings.join(' · ') : '';
                    say(el.msg, 'AI đã soạn nháp — sửa nếu cần rồi Xem trước.', 'ok');
                })
                .catch(function (err) { say(el.msg, err.message, 'error'); })
                .then(function () { el.ai.disabled = false; });
        });
    }

    // ─── Xem trước → ghi ──────────────────────────────────────────────────────
    function payload() {
        return {
            record: state.record ? state.record.token : '',
            text: el.text.value,
            report: el.report.checked ? '1' : '',
            images: imageIds(),
            channels: pickedChannels()
        };
    }

    el.preview.addEventListener('click', function () {
        if (!state.record) { say(el.msg, 'Chọn bản ghi trước.', 'error'); el.q.focus(); return; }
        if (state.uploading) { say(el.msg, 'Chờ ảnh tải xong.', 'error'); return; }
        el.preview.disabled = true;
        post(cfg.actions.preview, payload())
            .then(function (data) {
                el.where.textContent = data.where;
                el.entry.textContent = data.entry;
                el.imagesNote.hidden = !data.images;
                el.imagesNote.textContent = data.images ? data.images + ' ảnh đính kèm bằng link trong ghi chú.' : '';
                if (el.notifyNote) {
                    el.notifyNote.hidden = !(data.notify && data.notify.length);
                    el.notifyNote.textContent = data.notify && data.notify.length ? '📣 Báo kênh: ' + data.notify.join(', ') + ' (sau khi ghi xong)' : '';
                }
                say(el.confirmMsg, '');
                say(el.msg, '');
                show('confirm');
                el.commit.focus();
            })
            .catch(function (err) { say(el.msg, err.message, 'error'); })
            .then(function () { el.preview.disabled = false; });
    });

    el.back.addEventListener('click', function () { show('edit'); el.text.focus(); });

    el.commit.addEventListener('click', function () {
        el.commit.disabled = true;
        say(el.confirmMsg, 'Đang ghi…');
        var data = payload();
        data.uid = state.uid;
        post(cfg.actions.commit, data)
            .then(function (res) {
                say(el.doneMsg, '✅ ' + res.message + (res.duplicate ? ' (đã ghi ở lần bấm trước)' : '') + (res.notify_error ? ' ⚠️ ' + res.notify_error + ' — ghi chú vẫn đã lưu.' : ''), res.notify_error ? 'error' : 'ok');
                el.doneLink.href = res.record.url;
                show('done');
            })
            .catch(function (err) { say(el.confirmMsg, err.message, 'error'); })
            .then(function () { el.commit.disabled = false; });
    });

    el.again.addEventListener('click', function () {
        state.uid = newUid();
        state.images = [];
        renderThumbs();
        el.text.value = '';
        el.report.checked = false;
        el.aiWarn.hidden = true;
        show('edit');
        el.text.focus();
    });

    // "Đóng" chỉ có nghĩa trong popup iframe (cfg.closable); ở tab cố định trên trang thì ẩn, còn "Ghi tiếp".
    var inFrame = window.parent && window.parent !== window;
    el.close.hidden = !(cfg.closable && inFrame);
    el.close.addEventListener('click', function () {
        window.parent.postMessage({ type: 'quick-log:close' }, location.origin);
    });

    if (cfg.record) loadRecord(cfg.record); else setRecord(null);
})();
