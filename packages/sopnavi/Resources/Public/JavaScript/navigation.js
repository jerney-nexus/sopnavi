(() => {
    'use strict';
    const header = document.querySelector('.site-header');
    if (header && window.ResizeObserver) {
        new ResizeObserver(() => {
            document.documentElement.style.setProperty('--header-height', `${header.getBoundingClientRect().height}px`);
        }).observe(header);
    }
    const navigation = document.querySelector('.topic-navigation');
    if (!navigation) return;
    navigation.classList.add('has-script');
    const disclosure = navigation.querySelector('.navigation-disclosure');
    const desktop = window.matchMedia('(min-width: 1000px)');
    const branches = [...navigation.querySelectorAll('.nav-branch')];
    const reset = () => {
        disclosure.open = desktop.matches;
        branches.forEach(branch => { branch.open = false; });
    };
    const position = branch => {
        branch.classList.remove('opens-left');
        const menu = branch.querySelector(':scope > .navigation-submenu');
        const parentMenu = branch.parentElement.closest('.navigation-submenu');
        if (parentMenu) {
            const parent = parentMenu.getBoundingClientRect();
            const trigger = branch.querySelector(':scope > summary').getBoundingClientRect();
            const bounds = menu.getBoundingClientRect();
            const left = parent.right + bounds.width > window.innerWidth - 16 ? parent.left - bounds.width : parent.right;
            menu.style.left = `${Math.max(16, Math.min(left, window.innerWidth - bounds.width - 16))}px`;
            menu.style.top = `${Math.max(16, Math.min(trigger.top, window.innerHeight - bounds.height - 16))}px`;
        } else {
            if (menu.getBoundingClientRect().right > window.innerWidth - 16) {
                branch.classList.add('opens-left');
            }
            menu.style.maxHeight = `${Math.max(100, window.innerHeight - menu.getBoundingClientRect().top - 16)}px`;
        }
    };
    branches.forEach(branch => {
        branch.addEventListener('pointerenter', event => {
            if (desktop.matches && event.pointerType === 'mouse') branch.open = true;
        });
        branch.addEventListener('pointerleave', event => {
            if (desktop.matches && event.pointerType === 'mouse' && !branch.contains(document.activeElement)) {
                branch.open = false;
            }
        });
        branch.addEventListener('toggle', () => {
            if (!branch.open) return;
            const siblings = branch.parentElement.parentElement.querySelectorAll(':scope > li > .nav-branch');
            siblings.forEach(sibling => { if (sibling !== branch) sibling.open = false; });
            if (desktop.matches) position(branch);
        });
        branch.querySelector(':scope > .navigation-submenu').addEventListener('scroll', () => {
            branch.querySelectorAll('.nav-branch').forEach(child => { child.open = false; });
        });
    });
    navigation.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const branch = event.target.closest('.nav-branch[open]') || (!desktop.matches && disclosure.open ? disclosure : null);
        if (branch) {
            event.preventDefault();
            branch.open = false;
            branch.querySelector(':scope > summary').focus();
        }
    });
    document.addEventListener('click', event => {
        if (navigation.contains(event.target)) return;
        branches.forEach(branch => { branch.open = false; });
        if (!desktop.matches) disclosure.open = false;
    });
    desktop.addEventListener('change', reset);
    window.addEventListener('resize', () => {
        if (desktop.matches) branches.filter(branch => branch.open).forEach(position);
    });
    window.addEventListener('scroll', () => {
        if (desktop.matches) branches.filter(branch => branch.open).forEach(position);
    }, { passive: true });
    reset();
})();
