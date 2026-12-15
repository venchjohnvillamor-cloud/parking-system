<?php if (($useAppShell ?? false) && ($loggedInUser['role'] ?? '') === 'customer'): ?>
    </div>
    <nav class="customer-tabbar" aria-label="Customer tabs">
        <?php foreach ($customerTabItems as $tab): ?>
            <?php
            $isActiveTab = $activeCustomerTabKey === $tab['key'];
            $tabAriaLabel = $tab['label'];
            if ($tab['key'] === 'reservations' && $customerNavigationBadges['upcoming_reservations'] > 0) {
                $tabAriaLabel .= ', ' . $customerNavigationBadges['upcoming_reservations'] . ' upcoming';
            }
            ?>
            <a href="<?= h((string) $tab['href']) ?>" class="<?= $isActiveTab ? 'is-active' : '' ?>"
                aria-label="<?= h($tabAriaLabel) ?>" data-customer-nav-key="<?= h($tab['key']) ?>"
                <?= $isActiveTab ? 'aria-current="page"' : '' ?>>
                <i class="bi bi-<?= h((string) $tab['icon']) ?>" aria-hidden="true"></i>
                <span><?= h((string) $tab['label']) ?></span>
                <?php if ($tab['key'] === 'reservations' && $customerNavigationBadges['upcoming_reservations'] > 0): ?>
                    <span class="customer-tab-badge" aria-hidden="true"><?= (int) $customerNavigationBadges['upcoming_reservations'] ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
    </div>
    </div>
    <script>
    (() => {
        const sidebar = document.getElementById('customer-sidebar');
        const menuToggle = document.querySelector('[data-customer-menu-toggle]');
        const drawerClose = document.querySelector('[data-customer-sidebar-close]');
        const backdrop = document.querySelector('[data-customer-drawer-backdrop]');
        const collapseToggle = document.querySelector('[data-customer-sidebar-collapse]');
        const mainColumn = document.querySelector('.customer-main-column');
        const tabbar = document.querySelector('.customer-tabbar');
        if (!sidebar || !menuToggle || !backdrop || !collapseToggle) {
            return;
        }

        const storageKey = 'parkwise-customer-sidebar';
        const mobileQuery = window.matchMedia('(max-width: 991.98px)');
        const focusableSelector = 'a[href], button:not([disabled])';
        const updateCollapseLabel = () => {
            const expanded = !document.documentElement.classList.contains('customer-sidebar-collapsed');
            collapseToggle.setAttribute('aria-expanded', String(expanded));
            collapseToggle.setAttribute('aria-label', expanded ? 'Collapse sidebar' : 'Expand sidebar');
            collapseToggle.title = expanded ? 'Collapse sidebar' : 'Expand sidebar';
        };
        const setDrawerClosedState = () => {
            sidebar.removeAttribute('role');
            sidebar.removeAttribute('aria-modal');
            if (mobileQuery.matches) {
                sidebar.setAttribute('inert', '');
                sidebar.setAttribute('aria-hidden', 'true');
            } else {
                sidebar.removeAttribute('inert');
                sidebar.removeAttribute('aria-hidden');
            }
        };
        const closeDrawer = (restoreFocus = true) => {
            sidebar.classList.remove('is-open');
            backdrop.hidden = true;
            menuToggle.setAttribute('aria-expanded', 'false');
            menuToggle.setAttribute('aria-label', 'Open customer navigation');
            document.body.classList.remove('customer-drawer-open');
            setDrawerClosedState();
            if (mainColumn) {
                mainColumn.removeAttribute('inert');
            }
            if (tabbar) {
                tabbar.removeAttribute('inert');
            }
            if (restoreFocus) {
                menuToggle.focus();
            }
        };
        const openDrawer = () => {
            sidebar.removeAttribute('inert');
            sidebar.setAttribute('aria-hidden', 'false');
            sidebar.setAttribute('role', 'dialog');
            sidebar.setAttribute('aria-modal', 'true');
            sidebar.classList.add('is-open');
            backdrop.hidden = false;
            menuToggle.setAttribute('aria-expanded', 'true');
            menuToggle.setAttribute('aria-label', 'Close customer navigation');
            document.body.classList.add('customer-drawer-open');
            if (mainColumn) {
                mainColumn.setAttribute('inert', '');
            }
            if (tabbar) {
                tabbar.setAttribute('inert', '');
            }
            const firstFocusable = sidebar.querySelector(focusableSelector);
            if (firstFocusable) {
                firstFocusable.focus();
            }
        };
        const syncViewportMode = () => {
            if (mobileQuery.matches) {
                if (!sidebar.classList.contains('is-open')) {
                    setDrawerClosedState();
                }
                return;
            }
            if (sidebar.classList.contains('is-open')) {
                closeDrawer(false);
            }
            setDrawerClosedState();
        };
        const focusableItems = () => Array.from(sidebar.querySelectorAll(focusableSelector))
            .filter((element) => element.getClientRects().length > 0);

        menuToggle.addEventListener('click', () => {
            if (sidebar.classList.contains('is-open')) {
                closeDrawer();
            } else {
                openDrawer();
            }
        });
        if (drawerClose) {
            drawerClose.addEventListener('click', () => closeDrawer());
        }
        backdrop.addEventListener('click', () => closeDrawer());
        sidebar.addEventListener('click', (event) => {
            if (event.target.closest('a') && mobileQuery.matches) {
                closeDrawer();
            }
        });
        collapseToggle.addEventListener('click', () => {
            const collapsed = document.documentElement.classList.toggle('customer-sidebar-collapsed');
            try {
                window.localStorage.setItem(storageKey, collapsed ? 'collapsed' : 'expanded');
            } catch (error) {
            }
            updateCollapseLabel();
        });
        document.addEventListener('keydown', (event) => {
            if (!mobileQuery.matches || !sidebar.classList.contains('is-open')) {
                return;
            }
            if (event.key === 'Escape') {
                closeDrawer();
                return;
            }
            if (event.key !== 'Tab') {
                return;
            }
            const items = focusableItems();
            if (items.length === 0) {
                event.preventDefault();
                return;
            }
            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && (document.activeElement === first || !sidebar.contains(document.activeElement))) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !sidebar.contains(document.activeElement))) {
                event.preventDefault();
                first.focus();
            }
        });
        if (typeof mobileQuery.addEventListener === 'function') {
            mobileQuery.addEventListener('change', syncViewportMode);
        } else {
            mobileQuery.addListener(syncViewportMode);
        }

        const activeAnchorKeys = {
            'reservations.php#reservation-form': 'reserve',
            'reservations.php#my-reservations': 'reservations',
            'customer.php#current-session-heading': 'current-parking',
            'customer.php#parking-history-heading': 'history',
        };
        const syncAnchorNavigation = () => {
            const route = window.location.pathname.split('/').pop();
            const key = activeAnchorKeys[route + window.location.hash];
            if (!key) {
                return;
            }
            sidebar.querySelectorAll('[data-customer-nav-key]').forEach((item) => {
                const active = item.getAttribute('data-customer-nav-key') === key;
                item.classList.toggle('is-active', active);
                if (active) {
                    item.setAttribute('aria-current', 'page');
                } else {
                    item.removeAttribute('aria-current');
                }
            });
            const tabKey = ['current-parking', 'history'].includes(key) ? 'home' : key;
            document.querySelectorAll('.customer-tabbar [data-customer-nav-key]').forEach((item) => {
                const active = item.getAttribute('data-customer-nav-key') === tabKey;
                item.classList.toggle('is-active', active);
                if (active) {
                    item.setAttribute('aria-current', 'page');
                } else {
                    item.removeAttribute('aria-current');
                }
            });
        };

        updateCollapseLabel();
        syncViewportMode();
        syncAnchorNavigation();
        window.addEventListener('hashchange', syncAnchorNavigation);
    })();
    </script>
<?php elseif ($useAppShell ?? false): ?>
        </div>
    </div>
    </div>
    <script src="<?= h(app_url('assets/js/admin-layout.js')) ?>" defer></script>
<?php elseif (!($isAuthPage ?? false)): ?>
    <footer class="site-footer">
        <span>ParkEase parking</span>
        <span>Parking, thoughtfully managed.</span>
    </footer>
<?php endif; ?>
<script src="<?= h(app_url('assets/js/password-toggle.js')) ?>" defer></script>
</body>
</html>
