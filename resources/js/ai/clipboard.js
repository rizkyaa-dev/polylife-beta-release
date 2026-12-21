export async function copyText(text) {
    if (navigator.clipboard?.writeText) return navigator.clipboard.writeText(text);

    const previous = document.activeElement;
    const field = document.createElement('textarea');
    field.value = text;
    field.style.position = 'fixed';
    field.style.opacity = '0';
    document.body.append(field);
    try {
        field.select();
        if (!document.execCommand('copy')) throw new Error('Salin gagal');
    } finally {
        field.remove();
        previous?.focus({ preventScroll: true });
    }
}
