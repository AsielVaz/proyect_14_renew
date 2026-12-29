(() => {
    'use strict';

    const root = document.documentElement;
    const key = 's14-navigation';
    const readPosition = () => {
        try {
            return localStorage.getItem(key) === 'horizontal' ? 'horizontal' : 'vertical';
        } catch {
            return root.dataset.navigation || 'vertical';
        }
    };
    root.dataset.navigation = readPosition();

    document.addEventListener('DOMContentLoaded', () => {
        const sidebar = document.getElementById('s14-sidebar');
        if (!sidebar) return;

        const toggle = sidebar.querySelector('.nav-position-toggle');
        const mobile = sidebar.querySelector('.mobile-menu-toggle');
        const account = sidebar.querySelector('.nav-account-toggle');
        const strip = sidebar.querySelector('.nav-strip');
        const nav = strip.querySelector('.main-nav');
        const prev = strip.querySelector('.nav-prev');
        const next = strip.querySelector('.nav-next');
        const sections = Array.from(nav.querySelectorAll('.catalog-menu'));
        const isHorizontal = () => root.dataset.navigation === 'horizontal';
        const compact = matchMedia('(max-width: 850px)');
        const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
        // PHP abre la sección actual. En horizontal se resalta sin desplegarla.
        let expanded = sections.filter(section => section.open);
        expanded.forEach(section => section.classList.add('is-current'));
        sidebar.querySelectorAll('a.active').forEach(link => link.setAttribute('aria-current', 'page'));

        const setMobileMenu = (open) => {
            sidebar.classList.toggle('is-open', open);
            mobile.setAttribute('aria-expanded', String(open));
            mobile.setAttribute('aria-label', open ? 'Cerrar menú principal' : 'Abrir menú principal');
            document.body.classList.toggle('has-mobile-menu', open);
        };
        mobile.addEventListener('click', () => setMobileMenu(!sidebar.classList.contains('is-open')));
        compact.addEventListener('change', () => setMobileMenu(false));

        const closePanels = (except = null) => {
            if (except !== account && account.getAttribute('aria-expanded') === 'true') {
                account.setAttribute('aria-expanded', 'false');
            }
            for (const section of sections) {
                if (section !== except && section.open) section.open = false;
            }
        };
        account.addEventListener('click', () => {
            const open = account.getAttribute('aria-expanded') !== 'true';
            closePanels();
            account.setAttribute('aria-expanded', String(open));
        });

        const alignPanel = (section) => {
            const left = section.getBoundingClientRect().left;
            section.style.setProperty('--nav-left', left + 'px');
        };
        sections.forEach(section => {
            section.addEventListener('toggle', () => {
                if (isHorizontal() && section.open) {
                    closePanels(section);
                    alignPanel(section);
                }
            });
        });
        const dismissOutside = (event) => {
            const target = event.target;
            if (!isHorizontal()) {
                if (sidebar.classList.contains('is-open') && !sidebar.contains(target)) setMobileMenu(false);
                return;
            }
            const insideAccount = target.closest('#nav-account, .nav-account-toggle');
            closePanels(insideAccount ? account : target.closest('.catalog-menu'));
        };
        document.addEventListener('click', dismissOutside);
        document.addEventListener('focusin', dismissOutside);
        sidebar.addEventListener('click', event => {
            if (!event.target.closest('a')) return;
            setMobileMenu(false);
            if (isHorizontal()) closePanels();
        });
        document.addEventListener('keydown', event => {
            if (event.key !== 'Escape') return;
            if (sidebar.classList.contains('is-open')) {
                setMobileMenu(false);
                mobile.focus();
            } else if (isHorizontal()) {
                const current = account.getAttribute('aria-expanded') === 'true'
                    ? account : nav.querySelector('details[open] summary');
                closePanels();
                current?.focus();
            }
        });

        const updateScroll = () => {
            if (!isHorizontal()) return;
            prev.disabled = nav.scrollLeft <= 1;
            next.disabled = nav.scrollLeft + nav.clientWidth >= nav.scrollWidth - 1;
            const open = nav.querySelector('details[open]');
            if (open) alignPanel(open);
        };
        const fitNavigation = () => {
            if (!isHorizontal() || !strip.clientWidth) return;
            strip.classList.toggle('can-scroll', nav.scrollWidth > strip.clientWidth);
            const current = nav.querySelector(':scope > .active, .is-current');
            if (current) {
                const bounds = nav.getBoundingClientRect();
                const item = current.getBoundingClientRect();
                if (item.left < bounds.left || item.right > bounds.right) {
                    nav.scrollLeft += item.left - bounds.left - 4;
                }
            }
            updateScroll();
        };
        nav.addEventListener('scroll', updateScroll, {passive: true});
        for (const button of [prev, next]) {
            button.addEventListener('click', () => {
                nav.scrollBy({
                    left: (button === prev ? -1 : 1) * nav.clientWidth * 0.8,
                    behavior: reducedMotion.matches ? 'instant' : 'smooth',
                });
            });
        }
        // También cambia el ancho disponible al cargar las fuentes o mover la barra.
        if ('ResizeObserver' in window) {
            const sizing = new ResizeObserver(fitNavigation);
            sizing.observe(strip);
            sizing.observe(nav.lastElementChild);
        } else {
            window.addEventListener('resize', fitNavigation, {passive: true});
        }

        const applyPosition = (position) => {
            setMobileMenu(false);
            if (position === 'horizontal') {
                expanded = sections.filter(section => section.open && section.dataset.motionTarget !== 'closed');
                closePanels();
            } else {
                account.setAttribute('aria-expanded', 'false');
                sections.forEach(section => { section.open = expanded.includes(section); });
            }
            root.dataset.navigation = position;
            toggle.title = isHorizontal() ? 'Cambiar a menú vertical' : 'Cambiar a menú horizontal';
            toggle.setAttribute('aria-label', toggle.title);
            toggle.hidden = false;
            fitNavigation();
        };
        applyPosition(root.dataset.navigation);
        toggle.addEventListener('click', () => {
            applyPosition(isHorizontal() ? 'vertical' : 'horizontal');
            try {
                localStorage.setItem(key, root.dataset.navigation);
            } catch {
                // El cambio sigue disponible en esta página.
            }
        });
        const restore = () => {
            const position = readPosition();
            if (position !== root.dataset.navigation) applyPosition(position);
        };
        window.addEventListener('storage', event => {
            if (event.key === key || event.key === null) restore();
        });
        window.addEventListener('pageshow', event => {
            if (event.persisted) restore();
        });
    });
})();
