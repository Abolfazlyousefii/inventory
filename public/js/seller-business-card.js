(() => {
    document.getElementById('lead-due-date')?.addEventListener('input', event => {
        if (/^\p{Nd}{4}\/\p{Nd}{2}\/\p{Nd}{2}$/u.test(event.target.value)) {
            window.jalaliDatepicker?.hide();
        }
    });

    const panel = document.querySelector('[data-seller-card-url]');
    if (!panel) return;

    const url = panel.dataset.sellerCardUrl;
    const feedback = panel.querySelector('[data-share-feedback]');
    const shareUrl = panel.querySelector('[data-share-url]');
    const dialog = panel.querySelector('dialog');
    const drawQr = window.sellerCardQr(url);
    drawQr(panel.querySelector('[data-card-qr]'), 240);
    drawQr(dialog.querySelector('canvas'), 640);

    panel.querySelector('[data-expand-qr]').addEventListener('click', () => dialog.showModal());
    panel.querySelector('[data-close-qr]').addEventListener('click', () => dialog.close());
    panel.querySelector('[data-copy-link]').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(url);
            feedback.textContent = 'لینک کارت کپی شد.';
        } catch {
            shareUrl.focus();
            shareUrl.select();
            feedback.textContent = 'لینک انتخاب شد. آن را کپی کن.';
        }
    });
    panel.querySelector('[data-download-qr]').addEventListener('click', () => {
        const canvas = document.createElement('canvas');
        drawQr(canvas, 1000);
        const download = document.createElement('a');
        download.href = canvas.toDataURL('image/png');
        download.download = 'ariya-seller-qr.png';
        download.click();
    });
})();
