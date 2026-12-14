(() => {
  const appScript = document.currentScript;
  const barcodeLookupEndpoint = (() => {
    try {
      const scriptUrl = appScript && appScript.src ? appScript.src : new URL('/assets/app.js', window.location.href).href;
      return new URL('../api/admin/barcode-lookup', scriptUrl).href;
    } catch (_) {
      return '/api/admin/barcode-lookup';
    }
  })();
  let installPrompt = null;
  const installButton = document.getElementById('install-app');
  const standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  const mobile = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);
  if (installButton && mobile && !standalone) installButton.hidden = false;
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault(); installPrompt = event;
    if (installButton && !standalone) installButton.hidden = false;
  });
  if (installButton) installButton.addEventListener('click', async () => {
    if (installPrompt) {
      installPrompt.prompt(); await installPrompt.userChoice; installPrompt = null; installButton.hidden = true;
    } else {
      alert('برای نصب در اندروید، منوی مرورگر را باز کنید و «افزودن به صفحهٔ اصلی» یا «نصب برنامه» را بزنید. در آیفون، از دکمهٔ اشتراک‌گذاری مرورگر گزینهٔ «افزودن به صفحهٔ اصلی» را انتخاب کنید. نصب فقط با اینترنت امن (HTTPS) ممکن است.');
    }
  });
  if ('serviceWorker' in navigator) window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
  document.querySelectorAll('form[data-confirm]').forEach(form => form.addEventListener('submit', e => {
    if (!confirm(form.getAttribute('data-confirm') || 'آیا مطمئن هستید؟')) e.preventDefault();
  }));
  const posSearch = document.querySelector('[data-pos-search]');
  if (posSearch) posSearch.addEventListener('input', () => {
    const q = posSearch.value.trim().toLowerCase();
    document.querySelectorAll('[data-pos-name]').forEach(row => { row.hidden = q && !row.getAttribute('data-pos-name').toLowerCase().includes(q); });
  });

  // Product barcode lookup: scan when the browser supports BarcodeDetector, or enter a code manually.
  const barcodeInput = document.getElementById('product-barcode');
  const barcodeStatus = document.getElementById('barcode-status');
  const barcodeModal = document.getElementById('barcode-scan-modal');
  const barcodeVideo = document.getElementById('barcode-video');
  const scanStatus = document.getElementById('barcode-scan-status');
  const referenceBox = document.getElementById('barcode-reference');
  const referenceImage = document.getElementById('barcode-reference-image');
  let cameraStream = null;
  let detector = null;
  let scanFrame = 0;

  const setBarcodeStatus = (message) => { if (barcodeStatus) barcodeStatus.textContent = message; };
  const stopBarcodeCamera = () => {
    if (scanFrame) cancelAnimationFrame(scanFrame);
    scanFrame = 0;
    if (cameraStream) cameraStream.getTracks().forEach(track => track.stop());
    cameraStream = null;
    if (barcodeVideo) barcodeVideo.srcObject = null;
    if (barcodeModal) barcodeModal.hidden = true;
  };

  async function lookupProduct(code) {
    const value = (code || (barcodeInput && barcodeInput.value) || '').trim();
    if (!/^[0-9]{6,20}$/.test(value)) {
      setBarcodeStatus('بارکد را اسکن کنید یا عدد معتبر را وارد کنید.');
      return;
    }
    if (barcodeInput) barcodeInput.value = value;
    setBarcodeStatus('در حال جست‌وجوی اطلاعات کالا…');
    if (referenceBox) referenceBox.hidden = true;
    try {
      const url = new URL(barcodeLookupEndpoint);
      url.searchParams.set('code', value);
      const response = await fetch(url.href, {
        credentials: 'same-origin',
        headers: {Accept: 'application/json'},
        cache: 'no-store'
      });
      const result = await response.json().catch(() => null);
      if (!response.ok) throw new Error(result && result.message ? result.message : 'سرور فروشگاه پاسخ نداد.');
      const product = result && result.product;
      if (!result || !(result.status === 1 || result.status === 'success') || !product) {
        setBarcodeStatus('برای این بارکد اطلاعاتی پیدا نشد؛ نام کالا را دستی وارد کنید.');
        return;
      }
      const nameInput = document.querySelector('input[name="name"]');
      const brandInput = document.querySelector('input[name="brand"]');
      const descriptionInput = document.querySelector('textarea[name="description"]');
      const name = product.product_name_fa || product.product_name || product.product_name_en || '';
      if (nameInput && !nameInput.value.trim() && name) nameInput.value = name;
      if (brandInput && !brandInput.value.trim() && product.brands) brandInput.value = product.brands.split(',')[0].trim();
      if (descriptionInput && product.quantity && !descriptionInput.value.trim()) descriptionInput.value = 'اندازهٔ بسته: ' + product.quantity;
      const imageUrl = product.image_front_url || '';
      if (referenceImage && referenceBox && imageUrl) {
        try {
          const parsed = new URL(imageUrl);
          if (parsed.protocol === 'https:' && parsed.hostname.endsWith('openfoodfacts.org')) {
            referenceImage.src = parsed.href;
            referenceBox.hidden = false;
          }
        } catch (_) {}
      }
      setBarcodeStatus('اطلاعات موجود پیشنهاد شد؛ نام را بررسی کنید و قیمت و موجودی را خودتان وارد کنید.');
    } catch (error) {
      const message = error && error.message === 'Failed to fetch'
        ? 'ارتباط با سرور فروشگاه برقرار نشد؛ اینترنت گوشی را بررسی کنید.'
        : (error && error.message ? error.message : 'جست‌وجو انجام نشد؛ بارکد و اینترنت را بررسی کنید.');
      setBarcodeStatus(message);
    }
  }

  document.querySelectorAll('[data-barcode-lookup]').forEach(button => button.addEventListener('click', () => lookupProduct()));
  document.querySelectorAll('[data-barcode-scan]').forEach(button => button.addEventListener('click', async () => {
    if (!barcodeModal || !barcodeVideo) return;
    if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      setBarcodeStatus('برای اسکن با دوربین، صفحه باید با HTTPS باز شود و مرورگر اجازهٔ دوربین داشته باشد.');
      return;
    }
    if (!('BarcodeDetector' in window)) {
      setBarcodeStatus('این مرورگر اسکن مستقیم را پشتیبانی نمی‌کند؛ بارکد را دستی وارد و «تکمیل» را بزنید.');
      return;
    }
    try {
      const supported = await window.BarcodeDetector.getSupportedFormats();
      const formats = ['ean_13','ean_8','upc_a','upc_e','code_128','itf'].filter(format => supported.includes(format));
      detector = new window.BarcodeDetector({formats});
      cameraStream = await navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: 'environment'}}, audio: false});
      barcodeVideo.srcObject = cameraStream;
      barcodeModal.hidden = false;
      await barcodeVideo.play();
      if (scanStatus) scanStatus.textContent = 'بارکد را در کادر دوربین نگه دارید.';
      const detect = async () => {
        if (!cameraStream) return;
        try {
          const codes = await detector.detect(barcodeVideo);
          if (codes.length && codes[0].rawValue) {
            const value = codes[0].rawValue;
            stopBarcodeCamera();
            if (barcodeInput) barcodeInput.value = value;
            lookupProduct(value);
            return;
          }
        } catch (_) {}
        scanFrame = requestAnimationFrame(detect);
      };
      detect();
    } catch (_) {
      stopBarcodeCamera();
      setBarcodeStatus('دوربین در دسترس نیست یا اجازه داده نشد. بارکد را دستی وارد کنید.');
    }
  }));
  document.querySelectorAll('[data-barcode-close]').forEach(button => button.addEventListener('click', stopBarcodeCamera));
  if (barcodeModal) barcodeModal.addEventListener('click', event => { if (event.target === barcodeModal) stopBarcodeCamera(); });
  window.addEventListener('pagehide', stopBarcodeCamera);
})();
