(() => {
  const template = document.getElementById('rcProductPhotoTemplate');
  const stylesheet = document.getElementById('rcProductPhotoStyles');
  const root = document.documentElement;
  const minScale = 0.25;
  const maxScale = 8;
  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

  // The backends embed the workbench. Use the full host viewport when it shares our origin.
  async function viewerDocument() {
    if (window === window.top) return document;
    try {
      const host = window.top.document;
      if (host.location.origin !== location.origin || !host.body) return document;
      const existing = host.getElementById(stylesheet.id);
      if (existing) return existing.sheet ? host : document;
      const link = host.createElement('link');
      link.id = stylesheet.id;
      link.rel = 'stylesheet';
      link.href = stylesheet.href;
      const loaded = new Promise(resolve => {
        link.onload = () => resolve(true);
        link.onerror = () => resolve(false);
      });
      host.head.append(link);
      if (await loaded) return host;
      link.remove();
    } catch {
      // The module's own viewport is available inside an isolated host.
    }
    return document;
  }

  function present(host, trigger, src, name) {
    const dialog = host.importNode(template.content.firstElementChild, true);
    const stage = dialog.querySelector('.rc-photo-stage');
    const photo = stage.querySelector('img');
    const status = stage.querySelector('[role="status"]');
    const label = dialog.querySelector('h2');
    const scaleText = dialog.querySelector('[data-photo-scale]');
    const smaller = dialog.querySelector('[data-photo-step="-1"]');
    const larger = dialog.querySelector('[data-photo-step="1"]');
    const fit = dialog.querySelector('[data-photo-fit]');
    let scale = 1, panX = 0, panY = 0;
    let drag = null, pressedPhoto = false;

    function paint() {
      if (!photo.naturalWidth || !photo.naturalHeight || !stage.clientWidth || !stage.clientHeight) return;
      const width = stage.clientWidth, height = stage.clientHeight;
      const fitRatio = Math.min(width / photo.naturalWidth, height / photo.naturalHeight);
      const baseWidth = photo.naturalWidth * fitRatio, baseHeight = photo.naturalHeight * fitRatio;
      const overflowX = (baseWidth * scale - width) / 2, overflowY = (baseHeight * scale - height) / 2;
      const limitX = Math.max(0, overflowX), limitY = Math.max(0, overflowY);
      panX = clamp(panX, -limitX, limitX);
      panY = clamp(panY, -limitY, limitY);
      photo.style.width = baseWidth + 'px';
      photo.style.height = baseHeight + 'px';
      photo.style.transform = 'translate(' + (panX - overflowX) + 'px, ' + (panY - overflowY) + 'px) scale(' + scale + ')';
      stage.classList.toggle('can-pan', limitX > 0.5 || limitY > 0.5);
      scaleText.textContent = Math.round(scale * 100) + '%';
      smaller.disabled = scale <= minScale;
      larger.disabled = scale >= maxScale;
      fit.disabled = scale === 1;
      status.hidden = true;
      photo.hidden = false;
    }

    // Keep the point beneath the mouse stationary while zooming, within the image bounds.
    function zoomTo(value, offsetX = 0, offsetY = 0) {
      if (photo.hidden) return;
      const next = clamp(value, minScale, maxScale);
      panX = offsetX + (panX - offsetX) * next / scale;
      panY = offsetY + (panY - offsetY) * next / scale;
      scale = next;
      paint();
    }

    dialog.addEventListener('wheel', event => {
      event.preventDefault();
      if (!stage.contains(event.target) || !event.deltaY) return;
      const bounds = stage.getBoundingClientRect();
      const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? bounds.height : 1;
      const delta = clamp(event.deltaY * unit, -180, 180);
      zoomTo(scale * Math.exp(-delta * 0.0025),
        event.clientX - bounds.left - bounds.width / 2, event.clientY - bounds.top - bounds.height / 2);
    }, {passive: false});

    dialog.addEventListener('pointerdown', event => {
      pressedPhoto = event.target === photo;
      if (!pressedPhoto || !event.isPrimary || event.button !== 0 || !stage.classList.contains('can-pan')) return;
      event.preventDefault();
      photo.setPointerCapture(event.pointerId);
      drag = {id: event.pointerId, x: event.clientX, y: event.clientY};
      stage.classList.add('is-dragging');
    });
    photo.addEventListener('pointermove', event => {
      if (drag?.id !== event.pointerId) return;
      panX += event.clientX - drag.x;
      panY += event.clientY - drag.y;
      drag.x = event.clientX;
      drag.y = event.clientY;
      paint();
    });
    photo.addEventListener('lostpointercapture', event => {
      if (drag?.id === event.pointerId) {
        drag = null;
        stage.classList.remove('is-dragging');
      }
    });

    dialog.addEventListener('click', event => {
      const step = event.target.closest('[data-photo-step]');
      if (step) zoomTo(scale * Math.pow(1.25, Number(step.dataset.photoStep)));
      else if (event.target.closest('[data-photo-fit]')) zoomTo(1);
      else if (event.target.closest('[data-photo-close]') || (!pressedPhoto && (event.target === stage || event.target === dialog))) dialog.close();
      pressedPhoto = false;
    });
    photo.addEventListener('load', paint);
    photo.addEventListener('error', () => {
      photo.hidden = true;
      status.textContent = '图片加载失败，请关闭后重试。';
      status.hidden = false;
      smaller.disabled = larger.disabled = fit.disabled = true;
    });

    const resize = new ResizeObserver(paint);
    function detach() {
      resize.disconnect();
      dialog.remove();
      window.removeEventListener('pagehide', detach);
      if (trigger.isConnected) trigger.focus({preventScroll: true});
      root.classList.remove('rc-photo-previewing');
    }
    dialog.addEventListener('close', detach, {once: true});
    label.textContent = name;
    label.title = name;
    photo.alt = name;
    host.body.append(dialog);
    try {
      dialog.showModal();
    } catch (error) {
      dialog.remove();
      throw error;
    }
    window.addEventListener('pagehide', detach, {once: true});
    resize.observe(stage);
    photo.src = src;
  }

  app.addEventListener('click', async event => {
    const trigger = event.target.closest('.rc-photo-trigger');
    if (!trigger || root.classList.contains('rc-photo-previewing')) return;
    const thumb = trigger.querySelector('img');
    const path = productImage(thumb.getAttribute('src'));
    if (!path) return;
    root.classList.add('rc-photo-previewing');
    try {
      const host = await viewerDocument();
      if (!trigger.isConnected || document.hidden) {
        root.classList.remove('rc-photo-previewing');
        return;
      }
      present(host, trigger, new URL(path, document.baseURI).href, thumb.alt || '商品图片');
    } catch {
      root.classList.remove('rc-photo-previewing');
      showToast('图片预览暂时无法打开，请刷新后重试。');
    }
  });
})();
