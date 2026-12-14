(() => {
    const file = document.getElementById('account-photo-file');
    const preview = document.getElementById('account-photo-preview');
    const filename = document.getElementById('account-photo-filename');
    let previewUrl;

    file?.addEventListener('change', () => {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        const selected = file.files[0];
        filename.hidden = !selected;
        filename.textContent = selected?.name ?? '';
        previewUrl = selected?.type.startsWith('image/') ? URL.createObjectURL(selected) : null;
        preview.hidden = !previewUrl;
        if (previewUrl) preview.src = previewUrl;
        else preview.removeAttribute('src');
    });

    document.getElementById('account-birth-date')?.addEventListener('input', event => {
        if (/^\p{Nd}{4}\/\p{Nd}{2}\/\p{Nd}{2}$/u.test(event.target.value)) window.jalaliDatepicker?.hide();
    });
})();
