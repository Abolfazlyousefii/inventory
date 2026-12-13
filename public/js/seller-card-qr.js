window.sellerCardQr = url => {
    const qr = qrcode(0, 'M');
    qr.addData(url);
    qr.make();
    const size = qr.getModuleCount();

    return (canvas, targetSize) => {
        const scale = Math.max(1, Math.floor(targetSize / (size + 8)));
        canvas.width = canvas.height = (size + 8) * scale;
        const context = canvas.getContext('2d');
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.fillStyle = '#102522';
        for (let row = 0; row < size; row += 1) {
            for (let column = 0; column < size; column += 1) {
                if (qr.isDark(row, column)) {
                    context.fillRect((column + 4) * scale, (row + 4) * scale, scale, scale);
                }
            }
        }
    };
};
