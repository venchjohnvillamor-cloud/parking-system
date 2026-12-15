'use strict';

const adminSidebar = document.getElementById('admin-sidebar');
const adminMenuToggle = document.querySelector('.admin-menu-toggle');
const adminSidebarBackdrop = document.querySelector('.admin-sidebar-backdrop');
const adminMenuToggleLabel = document.getElementById('admin-menu-toggle-label');

if (adminSidebar && adminMenuToggle && adminSidebarBackdrop) {
    const closeAdminMenu = () => {
        adminSidebar.classList.remove('is-open');
        adminSidebarBackdrop.hidden = true;
        adminMenuToggle.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('admin-menu-open');
        if (adminMenuToggleLabel) {
            adminMenuToggleLabel.textContent = 'Open navigation menu';
        }
        adminMenuToggle.focus();
    };

    adminMenuToggle.addEventListener('click', () => {
        const isOpen = adminSidebar.classList.toggle('is-open');
        adminSidebarBackdrop.hidden = !isOpen;
        adminMenuToggle.setAttribute('aria-expanded', String(isOpen));
        document.body.classList.toggle('admin-menu-open', isOpen);
        if (adminMenuToggleLabel) {
            adminMenuToggleLabel.textContent = isOpen ? 'Close navigation menu' : 'Open navigation menu';
        }
    });

    adminSidebarBackdrop.addEventListener('click', closeAdminMenu);
    adminSidebar.addEventListener('click', (event) => {
        if (event.target.closest('a')) {
            closeAdminMenu();
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && adminSidebar.classList.contains('is-open')) {
            closeAdminMenu();
        }
    });
}
