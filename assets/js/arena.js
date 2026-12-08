document.addEventListener('DOMContentLoaded', () => {
    window.lucide?.createIcons();
    document.querySelectorAll('form[method="post"]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.getAttribute('aria-busy') === 'true' ||
                (form.dataset.confirm && !window.confirm(form.dataset.confirm))) {
                event.preventDefault();
                return;
            }
            form.setAttribute('aria-busy', 'true');
        });
    });
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('form[aria-busy]').forEach(form => form.removeAttribute('aria-busy'));
    });
    document.querySelectorAll('[data-print]').forEach(button => {
        button.addEventListener('click', () => window.print());
    });
    document.querySelectorAll('form select[name="period"]').forEach(period => {
        period.form.querySelectorAll('input[type="date"]').forEach(input => {
            input.addEventListener('change', () => { period.value = 'custom'; });
        });
    });
    document.querySelectorAll('[data-court-list]').forEach(courts => {
        const sport = courts.form.elements.sport;
        const feedback = courts.parentElement.querySelector('[data-court-feedback]');
        let request;
        const refresh = async () => {
            request?.abort();
            request = new AbortController();
            courts.replaceChildren(new Option('Any eligible facility', ''));
            feedback.textContent = 'Loading facilities…';
            try {
                const query = new URLSearchParams({sport: sport.value});
                const response = await fetch(courts.dataset.courtList + '?' + query, {signal: request.signal});
                if (!response.ok) throw new Error();
                const result = await response.json();
                for (const facility of result.data) {
                    courts.add(new Option(facility.facility_name, facility.facility_id, false,
                        String(facility.facility_id) === courts.dataset.selected));
                }
                feedback.textContent = result.data.length ? '' : 'No active facilities for this sport.';
            } catch (error) {
                if (error.name !== 'AbortError') feedback.textContent = 'Court preferences unavailable. You can still search.';
            }
        };
        sport.addEventListener('change', refresh);
        refresh();
    });
    const alerts = document.querySelector('[data-notifications]');
    if (alerts) {
        const refresh = async () => {
            try {
                const response = await fetch(alerts.dataset.notifications, {credentials: 'same-origin'});
                const result = await response.json();
                if (result.ok) {
                    alerts.querySelector('[data-unread]').textContent = result.data.unread || '';
                    alerts.setAttribute('aria-label', result.data.unread + ' unread notifications');
                }
            } catch {
                // The notification centre remains available through the link.
            }
        };
        refresh();
        window.addEventListener('focus', refresh);
    }
    if (!window.Chart) return;
    document.querySelectorAll('canvas[data-series]').forEach(canvas => {
        const { labels, values, name } = JSON.parse(canvas.dataset.series);
        new Chart(canvas, {
            type: canvas.dataset.type || 'bar',
            data: { labels, datasets: [{ label: name, data: values, borderColor: '#244c36',
                backgroundColor: canvas.dataset.type === 'doughnut'
                    ? ['#244c36', '#a7d84b', '#578d89', '#e4b54e', '#bd7166', '#839682', '#6984a8']
                    : '#83b846', borderRadius: 5, tension: 0.25 }] },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: canvas.dataset.type === 'doughnut', position: 'bottom' },
                tooltip: { callbacks: { label: item => name.includes('RM')
                    ? 'RM ' + Number(item.raw).toFixed(2) : item.label + ' · ' + item.formattedValue } } } }
        });
    });
});

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('img[data-fallback]').forEach(img => {
        const fallback = () => { if (img.getAttribute('src') !== img.dataset.fallback) img.src = img.dataset.fallback; };
        img.addEventListener('error', fallback);
        if (img.complete && !img.naturalWidth) fallback();
    });
    const hero = document.querySelector('[data-carousel]');
    if (hero) {
        const slides = [...hero.querySelectorAll('.slide')], dots = [...hero.querySelectorAll('.dot')];
        const play = hero.querySelector('[data-play]'), motion = matchMedia('(prefers-reduced-motion: reduce)');
        let index = 0, timer, playing = !motion.matches;
        const show = value => {
            index = value;
            slides.forEach((slide,i) => slide.classList.toggle('current', i === index));
            dots.forEach((dot,i) => dot.setAttribute('aria-pressed', String(i === index)));
        };
        const update = () => {
            clearInterval(timer);
            if (playing && !document.hidden) timer = setInterval(() => show((index + 1) % slides.length), 3000);
            play.textContent = playing ? 'Pause' : 'Play';
        };
        dots.forEach((dot,i) => dot.addEventListener('click', () => { show(i); update(); }));
        play.addEventListener('click', () => { playing = !playing; update(); });
        motion.addEventListener('change', () => { playing = !motion.matches; update(); });
        document.addEventListener('visibilitychange',update); update();
    }
    document.querySelectorAll('[data-dialog]').forEach(button => button.addEventListener('click', () => document.getElementById(button.dataset.dialog).showModal()));
    document.querySelectorAll('dialog[data-open]').forEach(dialog => dialog.showModal());
    document.querySelectorAll('select[name="period"]').forEach(select => {
        const toggle = () => select.form.querySelectorAll('input[type=date]').forEach(input => {input.closest('label').hidden = select.value !== 'custom';});
        select.addEventListener('change',toggle); toggle();
    });
});
