(function () {
  if (typeof window === 'undefined' || typeof document === 'undefined') {
    return;
  }

  var PALETTE = [
    [37, 99, 235],
    [6, 182, 212],
    [16, 185, 129],
    [234, 179, 8],
    [249, 115, 22],
    [239, 68, 68]
  ];
  var STAMPS = [];
  var activeStates = new Set();
  var scheduled = false;
  var delegatedClickAttached = false;

  function clamp(value, minimum, maximum) {
    return Math.max(minimum, Math.min(maximum, value));
  }

  function paletteColor(intensity) {
    var value = clamp(Number(intensity) || 0, 0, 1);
    var scaled = value * (PALETTE.length - 1);
    var index = Math.min(PALETTE.length - 2, Math.floor(scaled));
    var ratio = scaled - index;
    var low = PALETTE[index];
    var high = PALETTE[index + 1];
    return [
      Math.round(low[0] + (high[0] - low[0]) * ratio),
      Math.round(low[1] + (high[1] - low[1]) * ratio),
      Math.round(low[2] + (high[2] - low[2]) * ratio)
    ];
  }

  function rgba(color, alpha) {
    return 'rgba(' + color[0] + ',' + color[1] + ',' + color[2] + ',' + alpha + ')';
  }

  function stamp(level) {
    var normalized = clamp(level, 0, 7);
    if (STAMPS[normalized]) {
      return STAMPS[normalized];
    }
    var size = 64;
    var canvas = document.createElement('canvas');
    canvas.width = size;
    canvas.height = size;
    var context = canvas.getContext && canvas.getContext('2d');
    if (!context || typeof context.createRadialGradient !== 'function') {
      STAMPS[normalized] = null;
      return null;
    }
    var color = paletteColor(normalized / 7);
    var gradient = context.createRadialGradient(size / 2, size / 2, 0, size / 2, size / 2, size / 2);
    gradient.addColorStop(0, rgba(color, 0.95));
    gradient.addColorStop(0.45, rgba(color, 0.55));
    gradient.addColorStop(0.75, rgba(color, 0.2));
    gradient.addColorStop(1, rgba(color, 0));
    context.fillStyle = gradient;
    context.fillRect(0, 0, size, size);
    STAMPS[normalized] = canvas;
    return canvas;
  }

  function projectPoint(point, scale, scrollLeft, scrollTop) {
    return {
      x: point.centerX * scale - scrollLeft,
      y: point.centerY * scale - scrollTop
    };
  }

  function projectScrollBand(band, imageHeight, scale, scrollTop) {
    if (!band || band.suppressed || band.reachPercent === null || band.reachPercent === undefined || !Number.isFinite(Number(band.reachPercent))) {
      return null;
    }
    var startBp = Number(band.startBp);
    var endBp = Number(band.endBp);
    var heightImage = Number(imageHeight);
    var scaledHeight = Number(scale);
    var offset = Number(scrollTop) || 0;
    if (!Number.isFinite(startBp) || !Number.isFinite(endBp) || !Number.isFinite(heightImage) || !Number.isFinite(scaledHeight) || heightImage <= 0 || scaledHeight <= 0) {
      return null;
    }
    var start = clamp(startBp, 0, 10000);
    var end = clamp(endBp, start, 10000);
    var intensity = clamp(Number(band.reachPercent) / 100, 0, 1);
    return {
      y: (start / 10000) * heightImage * scaledHeight - offset,
      height: ((end - start) / 10000) * heightImage * scaledHeight,
      intensity: intensity
    };
  }

  function scrollBandAlpha(intensity, opacity) {
    var value = clamp(Number(intensity) || 0, 0, 1);
    var base = clamp(Number(opacity), 0, 1);
    if (!Number.isFinite(base)) {
      base = 0;
    }
    return clamp((0.18 + value * 0.55) * base, 0, 0.85);
  }

  function parsePayload(root) {
    var raw = root.getAttribute('data-heatmap-payload');
    if (!raw) {
      return null;
    }
    try {
      var payload = JSON.parse(raw);
      if (!payload || typeof payload !== 'object' || !Array.isArray(payload.bins) || !Array.isArray(payload.elements)) {
        return null;
      }
      if (!Number.isFinite(Number(payload.image_width)) || !Number.isFinite(Number(payload.image_height))) {
        return null;
      }
      if (payload.bands !== undefined && !Array.isArray(payload.bands)) {
        return null;
      }
      if (!Array.isArray(payload.bands)) {
        payload.bands = [];
      }
      return payload;
    } catch (error) {
      return null;
    }
  }

  function disposeState(state) {
    if (state.resizeObserver) {
      state.resizeObserver.disconnect();
    }
    if (state.scrollListener && state.scroll) {
      state.scroll.removeEventListener('scroll', state.scrollListener);
    }
    if (state.windowListener) {
      window.removeEventListener('resize', state.windowListener);
    }
    activeStates.delete(state);
  }

  function createState(root) {
    var canvas = root.querySelector('[data-signals-heatmap-canvas]');
    var scroll = root.querySelector('[data-signals-heatmap-scroll]');
    var sheet = root.querySelector('[data-signals-heatmap-sheet]');
    if (!canvas || typeof canvas.getContext !== 'function' || !scroll || !sheet) {
      return null;
    }
    var state = {
      root: root,
      canvas: canvas,
      context: canvas.getContext('2d'),
      scroll: scroll,
      sheet: sheet,
      payload: null,
      opacity: 1,
      selectedKey: null,
      frame: null,
      resizeObserver: null,
      scrollListener: null,
      windowListener: null
    };
    if (!state.context) {
      return null;
    }
    state.scrollListener = function () { scheduleDraw(state); };
    state.windowListener = function () { scheduleDraw(state); };
    scroll.addEventListener('scroll', state.scrollListener, { passive: true });
    window.addEventListener('resize', state.windowListener);
    if (typeof ResizeObserver === 'function') {
      state.resizeObserver = new ResizeObserver(function () { scheduleDraw(state); });
      state.resizeObserver.observe(root);
      state.resizeObserver.observe(scroll);
      state.resizeObserver.observe(sheet);
    }
    return state;
  }

  function updateState(root) {
    var existing = null;
    activeStates.forEach(function (candidate) {
      if (candidate.root === root) existing = candidate;
    });
    if (!existing) {
      existing = createState(root);
      if (!existing) return;
      activeStates.add(existing);
    }
    var payload = parsePayload(root);
    var opacity = clamp(Number(root.getAttribute('data-heatmap-opacity')) || 0, 0, 100) / 100;
    if (!payload) return;
    existing.payload = payload;
    existing.opacity = opacity;
    scheduleDraw(existing);
  }

  function drawState(state) {
    if (!state.root.isConnected) {
      disposeState(state);
      return;
    }
    var payload = state.payload;
    var canvas = state.canvas;
    var context = state.context;
    var stageWidth = Math.max(1, Math.round(state.root.clientWidth || state.scroll.clientWidth || 320));
    var stageHeight = Math.max(1, Math.round(state.root.clientHeight || state.scroll.clientHeight || 240));
    var ratio = Math.min(2, window.devicePixelRatio || 1);
    canvas.width = Math.max(1, Math.round(stageWidth * ratio));
    canvas.height = Math.max(1, Math.round(stageHeight * ratio));
    canvas.style.width = stageWidth + 'px';
    canvas.style.height = stageHeight + 'px';
    context.setTransform(ratio, 0, 0, ratio, 0, 0);
    context.clearRect(0, 0, stageWidth, stageHeight);
    if (!payload || !state.sheet) return;
    var sheetWidth = Math.max(1, state.sheet.scrollWidth || state.sheet.getBoundingClientRect().width || stageWidth);
    var scale = sheetWidth / Math.max(1, payload.image_width);
    var scrollLeft = state.scroll.scrollLeft || 0;
    var scrollTop = state.scroll.scrollTop || 0;
    var kind = payload.type || 'click';

    if (kind === 'element') {
      drawElementOutlines(context, payload, scale, scrollLeft, scrollTop, state.selectedKey, stageWidth, stageHeight, state.opacity);
      return;
    }

    if (kind === 'scroll') {
      drawScrollBands(context, payload, scale, scrollLeft, scrollTop, stageWidth, stageHeight, state.opacity);
      return;
    }

    var valueKey = kind === 'rage' ? 'rage' : kind === 'dead' ? 'dead' : 'clicks';
    var maximum = 0;
    payload.bins.forEach(function (bin) {
      var value = kind === 'click' ? Number(bin.clicks) || 0 : Number(bin[valueKey]);
      if (value !== null && value !== undefined) {
        maximum = Math.max(maximum, Number(value) || 0);
      }
    });
    if (maximum <= 0) maximum = 1;
    context.globalAlpha = state.opacity;

    payload.bins.forEach(function (bin) {
      var value = kind === 'click' ? Number(bin.clicks) || 0 : Number(bin[valueKey]);
      if (value === null || value === undefined || !Number.isFinite(Number(value)) || Number(value) <= 0) return;
      var projected = projectPoint(bin, scale, scrollLeft, scrollTop);
      var diameter = Math.max(10, (Number(bin.size) || payload.bin_size || 16) * scale * 1.8);
      if (projected.x + diameter < 0 || projected.x - diameter > stageWidth || projected.y + diameter < 0 || projected.y - diameter > stageHeight) {
        return;
      }
      var intensity = clamp(Number(value) / maximum, 0, 1);
      var level = Math.round(intensity * 7);
      var image = stamp(level);
      if (!image) {
        var color = paletteColor(intensity);
        context.fillStyle = rgba(color, 0.6);
        context.beginPath();
        context.arc(projected.x, projected.y, diameter / 2, 0, Math.PI * 2);
        context.fill();
        return;
      }
      context.drawImage(image, projected.x - diameter / 2, projected.y - diameter / 2, diameter, diameter);
    });
    context.globalAlpha = 1;

    if (state.selectedKey) {
      drawSelectedElement(context, payload, scale, scrollLeft, scrollTop, state.selectedKey, stageWidth, stageHeight);
    }
  }

  function drawScrollBands(context, payload, scale, scrollLeft, scrollTop, stageWidth, stageHeight, opacity) {
    var bands = Array.isArray(payload.bands) ? payload.bands : [];
    var sheetWidth = Math.max(1, Number(payload.image_width) * scale);
    var x = -scrollLeft;
    bands.forEach(function (band) {
      var projected = projectScrollBand(band, payload.image_height, scale, scrollTop);
      if (!projected || projected.height <= 0) return;
      if (projected.y + projected.height < 0 || projected.y > stageHeight) return;
      if (x + sheetWidth < 0 || x > stageWidth) return;
      var visibleY = Math.max(0, projected.y);
      var visibleHeight = Math.min(stageHeight, projected.y + projected.height) - visibleY;
      if (visibleHeight <= 0) return;
      var color = paletteColor(projected.intensity);
      context.fillStyle = rgba(color, scrollBandAlpha(projected.intensity, opacity));
      context.fillRect(x, visibleY, sheetWidth, visibleHeight);
    });
  }

  function drawElementOutlines(context, payload, scale, scrollLeft, scrollTop, selectedKey, stageWidth, stageHeight, opacity) {
    var maximum = 1;
    payload.elements.forEach(function (element) {
      maximum = Math.max(maximum, Number(element.clicks) || 0);
    });
    context.globalAlpha = clamp(Number(opacity) || 0, 0, 1);
    payload.elements.forEach(function (element) {
      var x = Number(element.x) * scale - scrollLeft;
      var y = Number(element.y) * scale - scrollTop;
      var width = Number(element.width) * scale;
      var height = Number(element.height) * scale;
      if (x + width < 0 || y + height < 0 || x > stageWidth || y > stageHeight) return;
      var intensity = clamp((Number(element.clicks) || 0) / maximum, 0, 1);
      var color = paletteColor(intensity);
      context.fillStyle = rgba(color, 0.16);
      context.strokeStyle = rgba(color, element.key === selectedKey ? 1 : 0.7);
      context.lineWidth = element.key === selectedKey ? 3 : 1;
      context.fillRect(x, y, width, height);
      context.strokeRect(x, y, width, height);
    });
    context.globalAlpha = 1;
  }

  function drawSelectedElement(context, payload, scale, scrollLeft, scrollTop, selectedKey, stageWidth, stageHeight) {
    var element = payload.elements.find(function (candidate) { return candidate.key === selectedKey; });
    if (!element) return;
    var x = Number(element.x) * scale - scrollLeft;
    var y = Number(element.y) * scale - scrollTop;
    var width = Number(element.width) * scale;
    var height = Number(element.height) * scale;
    if (x + width < 0 || y + height < 0 || x > stageWidth || y > stageHeight) return;
    context.save();
    context.strokeStyle = '#1d4ed8';
    context.lineWidth = 3;
    context.setLineDash([6, 4]);
    context.strokeRect(x, y, width, height);
    context.restore();
  }

  function scheduleDraw(state) {
    if (state.frame !== null) return;
    var raf = window.requestAnimationFrame ? window.requestAnimationFrame.bind(window) : function (callback) { return window.setTimeout(callback, 16); };
    state.frame = raf(function () {
      state.frame = null;
      drawState(state);
    });
  }

  function sync() {
    activeStates.forEach(function (state) {
      if (!state.root.isConnected) {
        disposeState(state);
      }
    });
    var roots = document.querySelectorAll('[data-signals-heatmap-view]');
    for (var i = 0; i < roots.length; i++) {
      updateState(roots[i]);
    }
    var selectedKey = null;
    activeStates.forEach(function (state) {
      if (state.selectedKey !== null && state.selectedKey !== undefined) {
        selectedKey = state.selectedKey;
      }
    });
    applySelectedRow(selectedKey);
  }

  function scheduleSync() {
    if (scheduled) return;
    scheduled = true;
    var raf = window.requestAnimationFrame ? window.requestAnimationFrame.bind(window) : function (callback) { return window.setTimeout(callback, 16); };
    raf(function () {
      scheduled = false;
      sync();
    });
  }

  function applySelectedRow(key) {
    document.querySelectorAll('[data-signals-heatmap-element-row]').forEach(function (row) {
      var selected = key !== null && row.getAttribute('data-signals-heatmap-element-row') === key;
      row.classList.toggle('is-selected', selected);
      var button = row.querySelector('[data-signals-heatmap-element]');
      if (button) {
        button.setAttribute('aria-pressed', selected ? 'true' : 'false');
      }
    });
  }

  function selectElement(key) {
    var normalizedKey = key === null || key === undefined ? null : String(key);
    var changed = false;
    activeStates.forEach(function (state) {
      state.selectedKey = normalizedKey;
      changed = true;
      var element = normalizedKey !== null && state.payload && state.payload.elements ? state.payload.elements.find(function (candidate) { return candidate.key === normalizedKey; }) : null;
      if (element) {
        var sheetWidth = Math.max(1, state.sheet.scrollWidth || state.sheet.getBoundingClientRect().width || state.root.clientWidth || 1);
        var scale = sheetWidth / Math.max(1, state.payload.image_width);
        var top = Number(element.y) * scale - state.scroll.clientHeight / 2 + (Number(element.height) * scale) / 2;
        if (typeof state.scroll.scrollTo === 'function') {
          try { state.scroll.scrollTo({ top: Math.max(0, top), left: 0, behavior: 'smooth' }); } catch (error) { state.scroll.scrollTop = Math.max(0, top); }
        } else {
          state.scroll.scrollTop = Math.max(0, top);
        }
      }
      scheduleDraw(state);
    });
    applySelectedRow(normalizedKey);
    return changed;
  }

  function handleDocumentClick(event) {
    var target = event.target && event.target.closest ? event.target.closest('[data-signals-heatmap-element]') : null;
    if (!target) return;
    var key = target.getAttribute('data-signals-heatmap-element');
    if (key) selectElement(key);
  }

  if (!delegatedClickAttached) {
    delegatedClickAttached = true;
    document.addEventListener('click', handleDocumentClick);
  }

  if (typeof MutationObserver === 'function') {
    var observer = new MutationObserver(function () { scheduleSync(); });
    var startObserving = function () {
      if (document.documentElement) {
        observer.observe(document.documentElement, {
          childList: true,
          subtree: true,
          attributes: true,
          attributeFilter: ['data-heatmap-payload', 'data-heatmap-opacity']
        });
      }
      sync();
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', startObserving, { once: true });
    } else {
      startObserving();
    }
  } else if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', sync, { once: true });
  } else {
    sync();
  }

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') selectElement(null);
  });

  document.addEventListener('livewire:navigated', scheduleSync);
  window.addEventListener('resize', scheduleSync);

  window.SignalsHeatmaps = Object.freeze({
    sync: scheduleSync,
    selectElement: selectElement,
    paletteColor: paletteColor,
    projectPoint: projectPoint,
    projectScrollBand: projectScrollBand,
    scrollBandAlpha: scrollBandAlpha
  });
})();
