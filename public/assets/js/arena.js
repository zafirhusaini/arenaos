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
    if (!window.Chart) return;
    document.querySelectorAll('canvas[data-series]').forEach(canvas => {
        const { labels, values, name } = JSON.parse(canvas.dataset.series);
        new Chart(canvas, {
            type: canvas.dataset.type || 'bar',
            data: { labels, datasets: [{ label: name, data: values, borderColor: '#244c36',
                backgroundColor: '#a7d84b', borderRadius: 5, tension: 0.25 }] },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
        });
    });
});
