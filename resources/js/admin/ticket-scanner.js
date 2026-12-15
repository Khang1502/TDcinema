import { Html5Qrcode, Html5QrcodeSupportedFormats } from 'html5-qrcode';

document.querySelectorAll('[data-ticket-scanner], [data-food-scanner]').forEach(root => {
    const form = root.querySelector('[data-ticket-lookup-form]');
    const input = root.querySelector('[data-ticket-lookup-code]');
    const startButton = root.querySelector('[data-ticket-camera-start]');
    const stopButton = root.querySelector('[data-ticket-camera-stop]');
    const viewfinder = root.querySelector('[data-ticket-camera-viewfinder]');
    const status = root.querySelector('[data-ticket-camera-status]');
    const cameraFrame = root.querySelector('[data-ticket-camera-frame]');
    let scanner = null;
    let active = false;
    let starting = false;
    let submitting = false;

    const announce = (message, error = false) => {
        status.textContent = message;
        status.classList.toggle('is-error', error);
    };

    const stop = async () => {
        if (active && scanner) {
            active = false;
            try { await scanner.stop(); } catch { /* The browser may have already closed the camera. */ }
            try { scanner.clear(); } catch { /* The viewfinder may have been removed on navigation. */ }
        }
        starting = false;
        startButton.hidden = false;
        startButton.disabled = false;
        stopButton.hidden = true;
        viewfinder.hidden = true;
    };

    startButton.hidden = false;
    startButton.addEventListener('click', async () => {
        if (active || starting || submitting) return;
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
            announce('Camera cần trang HTTPS hoặc localhost. Hãy nhập mã hoặc dùng máy quét cầm tay.', true);
            return;
        }
        starting = true;
        startButton.disabled = true;
        announce('Đang mở camera…');
        try {
            const cameras = await Html5Qrcode.getCameras();
            if (cameras.length === 0) throw new Error('no-camera');
            const preferred = cameras.find(camera => /back|rear|environment|sau/i.test(camera.label)) ?? cameras[0];
            scanner = new Html5Qrcode(cameraFrame.id, {
                formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE], verbose: false,
            });
            viewfinder.hidden = false;
            await scanner.start(preferred.id, { fps: 10, qrbox: 240 }, async decodedText => {
                const code = decodedText.trim();
                if (!code || code.length > 128) {
                    announce('Mã QR trống hoặc quá dài. Hãy thử lại hoặc nhập mã thủ công.', true);
                    return;
                }
                if (submitting) return;
                submitting = true;
                input.value = code;
                announce('Đã đọc mã. Đang mở chi tiết…');
                await stop();
                form.requestSubmit();
            });
            active = true;
            starting = false;
            if (document.hidden) {
                await stop();
                announce('Camera đã dừng khi bạn rời trang. Nhấn quét lại để tiếp tục.');
                return;
            }
            startButton.hidden = true;
            stopButton.hidden = false;
            announce('Đưa mã QR vào khung hình. Hãy kiểm tra chi tiết trước khi xác nhận.');
        } catch {
            await stop();
            announce('Không mở được camera. Hãy cấp quyền camera hoặc nhập mã bằng ô phía trên.', true);
        }
    });

    stopButton.addEventListener('click', async () => {
        await stop();
        startButton.hidden = false;
        announce('Đã dừng camera. Bạn có thể nhập mã thủ công.');
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden && active) void stop();
    });
    window.addEventListener('pagehide', () => {
        if (active) void stop();
    });
});
