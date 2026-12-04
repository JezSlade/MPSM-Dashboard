(function () {
    'use strict';

    const root = document.documentElement;
    const body = document.body;
    const themeButton = document.getElementById('mpsm-shell-theme-toggle');
    const logoutButton = document.getElementById('mpsm-shell-logout');
    const dealerStorageKey = 'mpsm.dealer.changed';
    window.refreshDealerPages = () => {
        try {
            localStorage.setItem(dealerStorageKey, String(Date.now()));
        } catch (_error) {}
    };
    window.addEventListener('storage', event => {
        if (event.key === dealerStorageKey) window.location.reload();
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) window.location.reload();
    });

    function applyTheme(theme) {
        const normalized = theme === 'dark' ? 'dark' : 'light';
        root.dataset.theme = normalized;
        root.dataset.tonerTheme = normalized;
        body.dataset.theme = normalized;

        const icon = themeButton?.querySelector('i');
        if (icon) {
            icon.className = normalized === 'dark' ? 'fas fa-sun' : 'fas fa-moon';
        }
        if (themeButton) {
            const nextTheme = normalized === 'dark' ? 'light' : 'dark';
            themeButton.title = `Use ${nextTheme} theme`;
            themeButton.setAttribute('aria-label', `Use ${nextTheme} theme`);
        }
    }

    async function saveTheme(theme) {
        const response = await fetch('api/save-preferences.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ theme })
        });
        const data = await response.json();
        if (!response.ok || data.success === false) {
            throw new Error(data.error || `HTTP ${response.status}`);
        }
    }

    const initialTheme = body.dataset.theme || root.dataset.theme || 'light';
    applyTheme(initialTheme);

    themeButton?.addEventListener('click', async () => {
        const previousTheme = body.dataset.theme === 'dark' ? 'dark' : 'light';
        const nextTheme = previousTheme === 'dark' ? 'light' : 'dark';
        applyTheme(nextTheme);
        try {
            await saveTheme(nextTheme);
        } catch (error) {
            applyTheme(previousTheme);
            console.error('Failed to save theme preference:', error);
        }
    });

    logoutButton?.addEventListener('click', async () => {
        logoutButton.disabled = true;
        try {
            await fetch('api/logout.php', {
                method: 'POST',
                credentials: 'same-origin'
            });
        } finally {
            window.location.href = 'login.html';
        }
    });
}());

/*
CHANGELOG
2026-12-02 Codex
- Added one account-backed theme toggle and logout controller for the shared page shell.
- Refreshed open and restored dashboard pages after dealership context changes.
*/
