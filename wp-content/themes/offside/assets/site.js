(function () {
    'use strict';
    document.documentElement.classList.add('has-js');
    const toggle = document.querySelector('.menu-toggle');
    const navigation = document.getElementById('primary-navigation');
    function closeMenu() {
        if (!toggle || !navigation) return;
        toggle.setAttribute('aria-expanded', 'false');
        navigation.classList.remove('is-open');
    }
    if (toggle && navigation) {
        toggle.addEventListener('click', function () {
            const open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open));
            navigation.classList.toggle('is-open', open);
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
                closeMenu(); toggle.focus();
            }
        });
        window.matchMedia('(min-width: 681px)').addEventListener('change', closeMenu);
    }
    const rail = document.querySelector('[data-article-toc]');
    const list = document.querySelector('[data-toc-list]');
    const headings = Array.from(document.querySelectorAll('.investigation-content h2'));
    if (!rail || !list || headings.length < 2) return;
    headings.forEach(function (heading, index) {
        if (!heading.id) heading.id = 'offside-section-' + (index + 1);
        const item = document.createElement('li');
        const link = document.createElement('a');
        link.href = '#' + heading.id;
        link.textContent = heading.textContent;
        item.appendChild(link); list.appendChild(item);
    });
    rail.hidden = false;
    if (window.matchMedia('(max-width: 900px)').matches) rail.querySelector('details').open = false;
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                list.querySelectorAll('a').forEach(function (link) {
                    if (link.hash === '#' + entry.target.id) link.setAttribute('aria-current', 'location');
                    else link.removeAttribute('aria-current');
                });
            });
        }, {rootMargin: '-10% 0px -65% 0px'});
        headings.forEach(function (heading) { observer.observe(heading); });
    }
})();
