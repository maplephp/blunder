document.addEventListener('DOMContentLoaded', () => {
    const main = document.getElementById('main');
    const navigation = document.getElementById('nav');
    const button = document.getElementById('smart-nav-btn');
    const links = navigation.querySelectorAll('a[data-trace-link]');
    const blocks = document.querySelectorAll('.code-block');

    button.addEventListener('click', () => {
        button.setAttribute('aria-expanded', String(main.classList.toggle('active')));
    });

    navigation.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[data-trace-link]') : null;
        if (link === null) {
            return;
        }

        event.preventDefault();
        const frameId = link.getAttribute('href').slice(1);
        for (const candidate of links) {
            candidate.classList.toggle('active', candidate === link);
            if (candidate === link) {
                candidate.setAttribute('aria-current', 'true');
            } else {
                candidate.removeAttribute('aria-current');
            }
        }
        for (const block of blocks) {
            block.classList.toggle('show', block.id === frameId);
        }

        main.classList.remove('active');
        button.setAttribute('aria-expanded', 'false');
    });
});
