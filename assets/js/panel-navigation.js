(function () {
    if (window.qrrsPanelNavigationLoaded) return;
    window.qrrsPanelNavigationLoaded = true;

    var busy = false;
    var queuedRefresh = null;

    function getRoot() {
        return document.querySelector('[data-qrrs-partial-root]');
    }

    function getPanel(root) {
        var selector = root && root.getAttribute('data-qrrs-panel-selector');
        return selector ? root.querySelector(selector) : null;
    }

    function runPanelScripts(panel) {
        panel.querySelectorAll('script').forEach(function (oldScript) {
            var type = (oldScript.getAttribute('type') || '').trim().toLowerCase();
            if (type && type !== 'text/javascript' && type !== 'application/javascript' && type !== 'module') return;
            if (oldScript.src && Array.prototype.some.call(document.scripts, function (script) { return script.src === oldScript.src; })) return;

            var script = document.createElement('script');
            Array.prototype.forEach.call(oldScript.attributes, function (attribute) {
                script.setAttribute(attribute.name, attribute.value);
            });
            if (oldScript.src) script.async = false;
            script.textContent = oldScript.textContent;
            oldScript.parentNode.replaceChild(script, oldScript);
        });
    }

    function syncShell(root, nextRoot, doc) {
        var navSelector = root.getAttribute('data-qrrs-nav-sync');
        if (navSelector) {
            var nav = root.querySelector(navSelector);
            var nextNav = nextRoot.querySelector(navSelector);
            if (nav && nextNav) nav.innerHTML = nextNav.innerHTML;
        }

        var headerSelector = root.getAttribute('data-qrrs-header-sync');
        if (headerSelector) {
            var header = root.querySelector(headerSelector);
            var nextHeader = nextRoot.querySelector(headerSelector);
            if (header && nextHeader) header.innerHTML = nextHeader.innerHTML;
        }

        var selectId = root.getAttribute('data-qrrs-select-sync');
        if (selectId) {
            var select = document.getElementById(selectId);
            var nextSelect = doc.getElementById(selectId);
            if (select && nextSelect) select.value = nextSelect.value;
        }
    }

    function navigate(url, addHistory, options) {
        if (busy) return;
        options = options || {};
        var root = getRoot();
        var panel = getPanel(root);
        if (!root || !panel) { window.location.assign(url.href); return; }

        var panelScrollTop = panel.scrollTop;
        var windowScrollTop = window.scrollY;
        busy = true;
        if (!options.silent) {
            panel.setAttribute('aria-busy', 'true');
            panel.style.opacity = '.58';
            panel.style.pointerEvents = 'none';
        }

        fetch(url.href, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function (response) {
                if (!response.ok || new URL(response.url).pathname !== window.location.pathname) {
                    throw new Error('Could not load dashboard section');
                }
                return response.text();
            })
            .then(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var nextRoot = doc.querySelector('[data-qrrs-partial-root]');
                var nextPanel = getPanel(nextRoot);
                var livePanel = getPanel(getRoot());
                if (!nextPanel || !livePanel) throw new Error('Dashboard section was missing');

                livePanel.innerHTML = nextPanel.innerHTML;
                syncShell(root, nextRoot, doc);
                if (doc.title) document.title = doc.title;
                if (addHistory) window.history.pushState({ qrrsPanel: true }, '', url.href);
                livePanel.scrollTop = options.preserveScroll ? panelScrollTop : 0;
                if (options.preserveScroll) window.scrollTo(0, windowScrollTop);
                runPanelScripts(livePanel);

                var changeEvent = new CustomEvent('qrrs:panel-navigation', {
                    detail: { url: url.href, tab: url.searchParams.get('tab') || '' }
                });
                document.dispatchEvent(changeEvent);

                if (window.matchMedia('(max-width: 1023px)').matches) {
                    root.classList.remove('dx-open');
                    var backdrop = document.querySelector('.dx-backdrop');
                    if (backdrop) backdrop.classList.remove('show');
                }
                var dropdown = root.querySelector('#user-dropdown');
                if (dropdown) dropdown.style.display = 'none';
            })
            .catch(function () {
                if (!options.silent) window.location.assign(url.href);
            })
            .finally(function () {
                busy = false;
                var livePanel = getPanel(getRoot());
                if (livePanel) {
                    if (!options.silent) {
                        livePanel.removeAttribute('aria-busy');
                        livePanel.style.opacity = '';
                        livePanel.style.pointerEvents = '';
                    }
                }
                if (queuedRefresh) {
                    var nextOptions = queuedRefresh;
                    queuedRefresh = null;
                    window.setTimeout(function () {
                        navigate(new URL(window.location.href), false, nextOptions);
                    }, 0);
                }
            });
    }

    document.addEventListener('click', function (event) {
        if (!event.target.closest) return;
        var root = getRoot();
        var link = event.target.closest('[data-qrrs-partial-root] a[href]');
        if (!root || !link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (link.target && link.target !== '_self' || link.hasAttribute('download')) return;

        var url;
        try { url = new URL(link.href, window.location.href); } catch (error) { return; }
        if (url.origin !== window.location.origin || url.pathname !== window.location.pathname) return;
        if (!url.searchParams.has('tab') && !url.searchParams.has('set_res')) return;
        if (url.searchParams.get('action') === 'delete') return;

        event.preventDefault();
        navigate(url, true);
    });

    document.addEventListener('change', function (event) {
        if (event.target.id !== 'qrrs-restaurant-switch' || !event.target.value) return;
        var base = event.target.getAttribute('data-nav-base') || '?tab=reports&set_res=';
        navigate(new URL(base + encodeURIComponent(event.target.value), window.location.href), true);
    });

    window.addEventListener('popstate', function () {
        if (getRoot()) navigate(new URL(window.location.href), false);
    });

    window.qrrsRefreshPartialPanel = function (options) {
        if (!getRoot()) return;
        options = options || { preserveScroll: true, silent: true };
        if (busy) {
            queuedRefresh = options;
            return;
        }
        navigate(new URL(window.location.href), false, options);
    };
})();
