/* Canonical source: Theanmarket. Sync with tools/settings-workspace-sync.php. */
(function () {
    'use strict';
    if (window.erpSettingsWorkspace) return;
    window.erpSettingsWorkspace = true;
    function boot() {
        var current = document.querySelector('[data-erp-settings-workspace]');
        if (!current) return;
        var cache = new Map(), serial = 0, controller, activeUrl = location.href;
        var loadedScripts = new Set(Array.from(document.scripts).filter(function (script) { return script.src; }).map(function (script) { return script.src; }));
        var status = document.createElement('div');
        status.className = 'notice erp-settings-load-status';
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        status.hidden = true;
        current.before(status);
        function key(url) { var u = new URL(url); u.hash = ''; u.searchParams.sort(); return u.href; }
        function prepare(node, url) {
            node.querySelectorAll('form').forEach(function (form) {
                // A detached panel must submit to its own tab, even after navigation.
                if (!form.getAttribute('action')) form.setAttribute('action', url);
            });
        }
        prepare(current, activeUrl);
        cache.set(key(activeUrl), current);
        function notice(message, retry) {
            status.textContent = '';
            status.hidden = !message;
            if (!message) return;
            var p = document.createElement('p'); p.textContent = message; status.appendChild(p);
            if (retry) {
                var button = document.createElement('button');
                button.type = 'button'; button.className = 'button'; button.textContent = 'Thử lại';
                button.onclick = retry; status.appendChild(button);
            }
        }
        async function runScript(source) {
            if (source.src && loadedScripts.has(source.src)) return;
            var script = document.createElement('script');
            Array.from(source.attributes).forEach(function (attr) { script.setAttribute(attr.name, attr.value); });
            script.textContent = source.textContent;
            if (source.src) {
                await new Promise(function (resolve, reject) {
                    script.onload = function () { loadedScripts.add(source.src); resolve(); }; script.onerror = function () { script.remove(); reject(new Error('asset')); };
                    document.body.appendChild(script);
                });
            } else { document.body.appendChild(script); script.remove(); }
        }
        async function navigate(url, push) {
            var ticket = ++serial;
            if (controller) controller.abort();
            controller = new AbortController();
            notice('Đang tải cài đặt…'); current.setAttribute('aria-busy', 'true');
            try {
                var node = cache.get(key(url)), doc, scripts;
                if (!node) {
                    var response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', signal: controller.signal});
                    if (!response.ok) throw new Error('http');
                    doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                    node = doc.querySelector('[data-erp-settings-workspace]');
                    if (!node) throw new Error('session');
                    prepare(node, url);
                    scripts = Array.from(doc.querySelectorAll('script'));
                }
                if (ticket !== serial) return;
                current.removeAttribute('aria-busy');
                current.replaceWith(node); current = node;
                activeUrl = url;
                if (push) history.pushState({erpSettings: true}, '', url);
                if (doc) {
                    // Load tab-specific styles and WordPress script dependencies in document order.
                    doc.querySelectorAll('link[rel="stylesheet"]').forEach(function (link) {
                        if (!Array.from(document.querySelectorAll('link[rel="stylesheet"]')).some(function (old) { return old.href === link.href; })) document.head.appendChild(link.cloneNode(true));
                    });
                    for (var source of scripts) {
                        if (ticket !== serial) return;
                        if (source.src && /settings-(workspace|ui)\.js/.test(source.src)) continue;
                        if (!source.src && !node.contains(source) && !/-js-(extra|before|after)$/.test(source.id)) continue;
                        if (source.type && !/^(text|application)\/(javascript|ecmascript)$/.test(source.type)) continue;
                        await runScript(source);
                    }
                    cache.set(key(url), node);
                    document.dispatchEvent(new CustomEvent('erp:settings-loaded', {detail: {root: node}}));
                }
                notice('');
            } catch (error) {
                if (ticket !== serial || error.name === 'AbortError') return;
                notice('Không tải được cài đặt. Thử lại hoặc tải lại trang để kiểm tra phiên đăng nhập.', function () { navigate(url, push); });
                // Keep Back/Forward URL consistent with the panel that is actually visible.
                history.replaceState({erpSettings: true}, '', activeUrl);
            } finally {
                if (ticket === serial) current.removeAttribute('aria-busy');
            }
        }
        document.addEventListener('click', function (event) {
            var link = event.target.closest('a');
            if (!link || !current.contains(link) || !link.closest('.nav-tab-wrapper') || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target || link.hasAttribute('download')) return;
            var url = new URL(link.href, location.href);
            if (url.origin !== location.origin || url.pathname !== location.pathname || url.searchParams.get('page') !== 'theme-erp-settings') return;
            event.preventDefault();
            if (key(url.href) !== key(activeUrl)) navigate(url.href, true);
        });
        window.addEventListener('popstate', function () { navigate(location.href, false); });
        // Invalidate saved snapshots when a form leaves the current document.
        document.addEventListener('submit', function (event) { if (current.contains(event.target)) cache.clear(); });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, {once: true});
    else boot();
}());
