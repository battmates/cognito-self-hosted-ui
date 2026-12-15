import qrcode from 'qrcode-generator';

const canvas = document.querySelector('[data-authenticator]');
if (canvas) {
    const qr = qrcode(0, 'M');
    qr.addData(canvas.dataset.authenticator);
    qr.make();
    const size = qr.getModuleCount();
    const scale = 6;
    canvas.width = canvas.height = (size + 8) * scale;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.fillStyle = '#000';
    for (let row = 0; row < size; row++) {
        for (let col = 0; col < size; col++) {
            if (qr.isDark(row, col)) ctx.fillRect((col + 4) * scale, (row + 4) * scale, scale, scale);
        }
    }
    canvas.hidden = false;
}
