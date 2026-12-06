(() => {
    const form = document.getElementById('hdcartcleanup-form');
    if (!form) return;
    const counters = Array.from(form.querySelectorAll('[data-count]'));
    const remove = form.querySelector('button[value="delete"]');
    let timer;
    let request;

    function display(counts, fallback) {
        for (const counter of counters) {
            counter.textContent = counts[counter.dataset.count] ?? fallback;
        }
    }

    form.addEventListener('input', (event) => {
        if (!event.target.matches('input[type="number"]')) return;
        clearTimeout(timer);
        request?.abort();
        remove.disabled = true;
        display({}, '…');
        if (!form.checkValidity()) {
            display({}, '—');
            return;
        }
        const controller = new AbortController();
        request = controller;
        timer = setTimeout(async () => {
            try {
                const data = new FormData(form);
                data.set('hdcartcleanup_action', 'preview');
                const response = await fetch(window.location.href, {
                    method: 'POST', body: data, signal: controller.signal, cache: 'no-store'
                });
                if (!response.ok) throw new Error('preview');
                const counts = await response.json();
                if (controller.signal.aborted) return;
                display(counts, '—');
                remove.disabled = !counters.every((counter) => Number.isInteger(counts[counter.dataset.count]));
            } catch (_) {
                if (!controller.signal.aborted) display({}, 'Indisponible');
            }
        }, 400);
    });
});
