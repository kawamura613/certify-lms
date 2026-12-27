/**
 * TopBar の通知ベルクリックで開閉する通知ポップオーバー JS。
 *
 * Sanctum SPA Cookie 認証 + CSRF トークンで `/api/v1/notifications` を操作する。
 */

function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta && meta.getAttribute('content')) {
        return meta.getAttribute('content');
    }
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

async function ensureCsrfCookie() {
    if (!getCsrfToken()) {
        await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
    }
}

async function apiFetch(url, options = {}) {
    const method = (options.method || 'GET').toUpperCase();
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(options.headers || {}),
    };

    if (method !== 'GET' && method !== 'HEAD') {
        await ensureCsrfCookie();
        const token = getCsrfToken();
        if (token) {
            headers['X-CSRF-TOKEN'] = token;
            headers['X-XSRF-TOKEN'] = token;
        }
        headers['Content-Type'] = 'application/json';
    }

    const res = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers,
    });

    if (!res.ok) {
        throw new Error(`Request failed: ${res.status}`);
    }

    return res.json();
}

export function initNotificationPopover() {
    const root = document.querySelector('[data-notification-popover-root]');
    if (!root) return;

    const trigger = root.querySelector('[data-notification-popover-trigger]');
    const panel = root.querySelector('[data-notification-popover-panel]');
    const badge = root.querySelector('[data-notification-popover-badge]');
    const tabAll = root.querySelector('[data-notification-popover-tab="all"]');
    const tabUnread = root.querySelector('[data-notification-popover-tab="unread"]');
    const tabUnreadCount = root.querySelector('[data-notification-popover-unread-count]');
    const markAllBtn = root.querySelector('[data-notification-popover-mark-all]');
    const loadingEl = root.querySelector('[data-notification-popover-loading]');
    const emptyEl = root.querySelector('[data-notification-popover-empty]');
    const itemsEl = root.querySelector('[data-notification-popover-items]');
    const rowTemplate = root.querySelector('[data-notification-popover-row-template]');

    if (!trigger || !panel || !itemsEl || !rowTemplate) return;

    let isOpen = false;
    let activeTab = 'all';
    let cachedNotifications = [];

    function updateUnreadCounts(count) {
        const safeCount = Math.max(0, Number(count) || 0);
        if (badge) {
            badge.textContent = safeCount > 99 ? '99+' : String(safeCount);
            badge.classList.toggle('hidden', safeCount <= 0);
        }
        if (tabUnreadCount) {
            tabUnreadCount.textContent = String(safeCount);
        }
        trigger.setAttribute('aria-label', `通知 (${safeCount} 件未読)`);
    }

    function renderList() {
        const filtered =
            activeTab === 'unread'
                ? cachedNotifications.filter((n) => n.is_unread)
                : cachedNotifications;

        itemsEl.innerHTML = '';

        if (filtered.length === 0) {
            emptyEl?.classList.remove('hidden');
            return;
        }

        emptyEl?.classList.add('hidden');

        for (const item of filtered) {
            const clone = rowTemplate.content.cloneNode(true);
            const link = clone.querySelector('[data-notification-popover-row]');
            const dot = clone.querySelector('[data-notification-popover-row-dot]');
            const title = clone.querySelector('[data-notification-popover-row-title]');
            const message = clone.querySelector('[data-notification-popover-row-message]');
            const time = clone.querySelector('[data-notification-popover-row-time]');

            if (link) {
                link.href = item.url || '/notifications';
                link.setAttribute('aria-data-unread', item.is_unread ? 'true' : 'false');
                if (item.is_unread) {
                    link.classList.add('bg-primary-50/30');
                }
                link.addEventListener('click', async (e) => {
                    e.preventDefault();
                    const destination = item.url || '/notifications';
                    if (item.is_unread) {
                        try {
                            const data = await apiFetch(`/api/v1/notifications/${encodeURIComponent(item.id)}/read`, {
                                method: 'POST',
                            });
                            item.is_unread = false;
                            if (typeof data.unread_count === 'number') {
                                updateUnreadCounts(data.unread_count);
                            }
                            window.location.href = data.redirect_url || destination;
                            return;
                        } catch (_) {
                            // 通信失敗時も画面遷移は継続する
                        }
                    }
                    window.location.href = destination;
                });
            }

            if (dot) {
                dot.classList.toggle('invisible', !item.is_unread);
            }
            if (title) title.textContent = item.title;
            if (message) message.textContent = item.message;
            if (time) time.textContent = item.time;

            itemsEl.appendChild(clone);
        }
    }

    async function loadNotifications() {
        loadingEl?.classList.remove('hidden');
        emptyEl?.classList.add('hidden');
        itemsEl.innerHTML = '';

        try {
            const data = await apiFetch('/api/v1/notifications');
            cachedNotifications = Array.isArray(data.notifications) ? data.notifications : [];
            if (typeof data.unread_count === 'number') {
                updateUnreadCounts(data.unread_count);
            }
        } catch (_) {
            cachedNotifications = [];
        } finally {
            loadingEl?.classList.add('hidden');
            renderList();
        }
    }

    function openPanel() {
        isOpen = true;
        trigger.setAttribute('aria-expanded', 'true');
        panel.style.display = 'flex';
        panel.classList.remove('hidden');
        requestAnimationFrame(() => {
            panel.classList.remove('opacity-0', '-translate-y-1');
            panel.classList.add('opacity-100', 'translate-y-0');
        });
        loadNotifications();
    }

    function closePanel() {
        isOpen = false;
        trigger.setAttribute('aria-expanded', 'false');
        panel.classList.add('opacity-0', '-translate-y-1');
        panel.classList.remove('opacity-100', 'translate-y-0');
        setTimeout(() => {
            if (!isOpen) {
                panel.classList.add('hidden');
                panel.style.display = 'none';
            }
        }, 150);
    }

    function setTab(nextTab) {
        activeTab = nextTab;
        tabAll?.setAttribute('aria-selected', nextTab === 'all' ? 'true' : 'false');
        tabUnread?.setAttribute('aria-selected', nextTab === 'unread' ? 'true' : 'false');
        renderList();
    }

    trigger.addEventListener('click', (e) => {
        e.stopPropagation();
        if (isOpen) {
            closePanel();
        } else {
            openPanel();
        }
    });

    tabAll?.addEventListener('click', () => setTab('all'));
    tabUnread?.addEventListener('click', () => setTab('unread'));

    markAllBtn?.addEventListener('click', async () => {
        try {
            await apiFetch('/api/v1/notifications/read-all', { method: 'POST' });
            cachedNotifications = cachedNotifications.map((n) => ({ ...n, is_unread: false }));
            updateUnreadCounts(0);
            renderList();
        } catch (_) {
            // 失敗時は状態を維持
        }
    });

    document.addEventListener('click', (e) => {
        if (isOpen && !root.contains(e.target)) {
            closePanel();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (isOpen && e.key === 'Escape') {
            closePanel();
            trigger.focus();
        }
    });
}
