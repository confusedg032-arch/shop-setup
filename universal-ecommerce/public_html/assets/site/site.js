/* Storefront behaviour. Everything here is an enhancement: the pages render,
   link and submit without it. No icon, font or data is fetched at runtime. */
(function () {
  'use strict';
  document.documentElement.classList.add('js');

  var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---------- Hero: one track, dots built from the slides ---------- */
  document.querySelectorAll('[data-slides]').forEach(function (track) {
    var slides = Array.prototype.slice.call(track.children);
    var root = track.closest('.hero-main');
    if (!root || slides.length === 0) return;
    var dotsWrap = root.querySelector('[data-hero-dots]');
    var pauseBtn = root.querySelector('[data-hero-pause]');
    var trust = root.querySelector('.hero-trust');
    // Reduced motion stops autoplay at the source, so a pause control would promise something the
    // slider never does.
    if (reduceMotion && pauseBtn) {
      pauseBtn.remove();
      pauseBtn = null;
    }
    var index = 0;
    var timer = null;
    var userPaused = false;
    var hovered = false;
    var dots = [];

    function render() {
      track.style.transform = 'translateX(-' + (index * 100) + '%)';
      dots.forEach(function (dot, i) {
        if (i === index) dot.setAttribute('aria-current', 'true');
        else dot.removeAttribute('aria-current');
      });
      // Off-screen slides keep their links out of the tab order and the accessibility tree.
      slides.forEach(function (slide, i) {
        if (i === index) {
          slide.removeAttribute('inert');
          slide.removeAttribute('aria-hidden');
        } else {
          slide.setAttribute('inert', '');
          slide.setAttribute('aria-hidden', 'true');
        }
      });
      // One promise row, carried to whichever slide is on show.
      if (trust) {
        var copy = slides[index].querySelector('.hero-copy');
        if (copy && trust.parentNode !== copy) copy.appendChild(trust);
      }
    }

    function go(next) {
      index = (next + slides.length) % slides.length;
      render();
    }

    function stop() {
      if (timer) { window.clearInterval(timer); timer = null; }
    }

    function start() {
      stop();
      if (reduceMotion || userPaused || hovered || slides.length < 2) return;
      timer = window.setInterval(function () { go(index + 1); }, 6000);
    }

    if (dotsWrap) {
      slides.forEach(function (slide, i) {
        var dot = document.createElement('button');
        dot.type = 'button';
        dot.className = 'hero-dot';
        var heading = slide.querySelector('h1, h2');
        dot.setAttribute('aria-label', heading ? heading.textContent.trim() : String(i + 1));
        dot.addEventListener('click', function () { go(i); start(); });
        dotsWrap.appendChild(dot);
        dots.push(dot);
      });
    }

    var prev = root.querySelector('[data-hero-prev]');
    var next = root.querySelector('[data-hero-next]');
    if (prev) prev.addEventListener('click', function () { go(index - 1); start(); });
    if (next) next.addEventListener('click', function () { go(index + 1); start(); });

    if (pauseBtn) {
      pauseBtn.addEventListener('click', function () {
        userPaused = !userPaused;
        pauseBtn.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
        pauseBtn.setAttribute('aria-label', userPaused
          ? (pauseBtn.dataset.playLabel || 'Play')
          : (pauseBtn.dataset.pauseLabel || 'Pause'));
        var use = pauseBtn.querySelector('use');
        if (use) use.setAttribute('href', userPaused ? '#i-play' : '#i-pause');
        if (userPaused) stop(); else start();
      });
    }

    root.addEventListener('mouseenter', function () { hovered = true; stop(); });
    root.addEventListener('mouseleave', function () { hovered = false; start(); });
    root.addEventListener('focusin', function () { stop(); });
    root.addEventListener('focusout', function (event) {
      if (!root.contains(event.relatedTarget)) start();
    });
    root.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowLeft') { event.preventDefault(); go(index - 1); start(); }
      if (event.key === 'ArrowRight') { event.preventDefault(); go(index + 1); start(); }
    });

    if (slides.length < 2) {
      root.classList.add('is-single');
    }
    render();
    start();
  });

  /* ---------- Product tabs: click, arrows, Home and End ---------- */
  document.querySelectorAll('[role="tablist"]').forEach(function (list) {
    var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
    if (tabs.length === 0) return;
    function select(tab, focus) {
      tabs.forEach(function (item) {
        var panel = document.getElementById(item.getAttribute('aria-controls'));
        var on = item === tab;
        item.setAttribute('aria-selected', on ? 'true' : 'false');
        item.tabIndex = on ? 0 : -1;
        if (panel) panel.hidden = !on;
      });
      if (focus) tab.focus();
    }
    tabs.forEach(function (tab, i) {
      tab.addEventListener('click', function () { select(tab, false); });
      tab.addEventListener('keydown', function (event) {
        var target = null;
        if (event.key === 'ArrowRight') target = tabs[(i + 1) % tabs.length];
        if (event.key === 'ArrowLeft') target = tabs[(i - 1 + tabs.length) % tabs.length];
        if (event.key === 'Home') target = tabs[0];
        if (event.key === 'End') target = tabs[tabs.length - 1];
        if (target) { event.preventDefault(); select(target, true); }
      });
    });
  });

  /* ---------- Gallery: a thumb swaps the picture on the stage ---------- */
  document.querySelectorAll('.pdp-thumbs').forEach(function (row) {
    var stage = document.getElementById('pdp-main');
    if (!stage) return;
    row.querySelectorAll('.thumb').forEach(function (thumb) {
      thumb.addEventListener('click', function () {
        var src = thumb.getAttribute('data-plate-src');
        if (!src) return;
        stage.src = src;
        stage.alt = thumb.getAttribute('data-alt') || '';
        row.querySelectorAll('.thumb').forEach(function (other) {
          var on = other === thumb;
          other.classList.toggle('is-active', on);
          if (on) other.setAttribute('aria-current', 'true');
          else other.removeAttribute('aria-current');
        });
      });
    });
  });

  /* ---------- Quantity steppers ---------- */
  document.querySelectorAll('.qty').forEach(function (wrap) {
    var input = wrap.querySelector('input[type="number"]');
    if (!input) return;
    wrap.querySelectorAll('[data-step]').forEach(function (button) {
      button.addEventListener('click', function () {
        var step = parseInt(button.getAttribute('data-step'), 10) || 0;
        var min = parseInt(input.min, 10);
        var max = parseInt(input.max, 10);
        if (isNaN(min)) min = 1;
        if (isNaN(max)) max = 99;
        var value = (parseInt(input.value, 10) || min) + step;
        input.value = Math.min(max, Math.max(min, value));
        input.dispatchEvent(new Event('change', { bubbles: true }));
      });
    });
  });

  /* ---------- Search: the icon opens the field (icon-expand axis) ---------- */
  if (document.documentElement.getAttribute('data-search') === 'icon-expand') {
    document.querySelectorAll('.search').forEach(function (form) {
      form.addEventListener('click', function (event) {
        var submit = event.target.closest('.search-submit');
        if (!submit || form.classList.contains('is-open')) return;
        event.preventDefault();
        form.classList.add('is-open');
        var input = form.querySelector('input[type="search"]');
        if (input) input.focus();
      });
      /* A keyboard Enter on the icon activates the button directly, so the
         click handler above is not guaranteed to run. Catch the submit too:
         a closed field opens and takes focus instead of sending an empty query. */
      form.addEventListener('submit', function (event) {
        if (form.classList.contains('is-open')) return;
        event.preventDefault();
        form.classList.add('is-open');
        var input = form.querySelector('input[type="search"]');
        if (input) input.focus();
      });
      form.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
          form.classList.remove('is-open');
          var submit = form.querySelector('.search-submit');
          if (submit) submit.focus();
        }
      });
    });
  }

  /* ---------- Admin: draft preview, colour sync, contrast, devices ---------- */
  var form = document.querySelector('[data-look-form]');
  if (!form) return;

  var meta = document.querySelector('meta[name="csrf-token"]');
  var csrf = meta ? meta.getAttribute('content') : '';
  var stage = document.querySelector('[data-device-stage]');
  var wrap = stage ? stage.querySelector('.preview-frame-wrap') : null;
  var frames = Array.prototype.slice.call(document.querySelectorAll('iframe[data-preview]'));
  var contrastRows = Array.prototype.slice.call(document.querySelectorAll('[data-contrast-row]'));
  var contrastWarn = document.querySelector('[data-contrast-warn]');
  var contrastMessage = document.querySelector('[data-contrast-message]');
  var contrastList = document.querySelector('[data-contrast-list]');
  var dirty = false;
  var pushTimer = null;

  function collect() {
    var axes = {};
    var colors = {};
    form.querySelectorAll('input[type="radio"][name^="axes["]').forEach(function (radio) {
      if (!radio.checked) return;
      var match = radio.name.match(/^axes\[(.+)\]$/);
      if (match) axes[match[1]] = radio.value;
    });
    form.querySelectorAll('input[name^="colors["]').forEach(function (input) {
      var match = input.name.match(/^colors\[(.+)\]$/);
      var value = (input.value || '').trim().toLowerCase();
      if (match && /^#[0-9a-f]{6}$/.test(value)) colors[match[1]] = value;
    });
    return { axes: axes, colors: colors };
  }

  function paintContrast(pairs) {
    var passLabel = contrastList ? contrastList.dataset.pass : 'Pass';
    var failLabel = contrastList ? contrastList.dataset.fail : 'Fail';
    var failing = 0;
    pairs.forEach(function (pair, i) {
      var row = contrastRows[i];
      if (!row) return;
      row.classList.toggle('is-fail', !pair.pass);
      var ratio = row.querySelector('[data-contrast-ratio]');
      if (ratio) ratio.textContent = (pair.ratio === null ? '—' : Number(pair.ratio).toFixed(2)) + ':1';
      var state = row.querySelector('[data-contrast-state]');
      if (state) state.textContent = pair.pass ? passLabel : failLabel;
      var chip = row.querySelector('[data-contrast-chip]');
      if (chip) {
        chip.style.setProperty('--fg', pair.fg);
        chip.style.setProperty('--bg', pair.bg);
      }
      if (!pair.pass) failing += 1;
    });
    if (contrastWarn) contrastWarn.hidden = failing === 0;
    if (contrastMessage && failing === 0) contrastMessage.textContent = '';
  }

  function reloadFrames() {
    frames.forEach(function (frame) {
      var src = frame.getAttribute('src');
      if (!src) return;
      try { frame.contentWindow.location.replace(src); } catch (error) { frame.src = src; }
    });
  }

  function pushDraft() {
    if (!csrf) return;
    var look = collect();
    window.fetch('/admin/appearance/draft', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(look),
      credentials: 'same-origin'
    }).then(function (response) {
      return response.ok ? response.json() : null;
    }).then(function (data) {
      if (!data || !data.ok) return;
      if (data.contrast) paintContrast(data.contrast);
      reloadFrames();
    }).catch(function () { /* the saved look still stands */ });
  }

  function scheduleDraft() {
    dirty = true;
    if (pushTimer) window.clearTimeout(pushTimer);
    pushTimer = window.setTimeout(pushDraft, 350);
  }

  form.addEventListener('input', scheduleDraft);
  form.addEventListener('change', scheduleDraft);
  form.addEventListener('submit', function () { dirty = false; });
  form.addEventListener('input', function (event) {
    var radio = event.target.closest('input[type="radio"][name^="axes["]');
    if (radio) {
      var axis = radio.name.match(/^axes\[(.+)\]$/);
      if (axis) {
        var field = form.querySelector('[data-axis="' + axis[1] + '"] [data-axis-value]');
        if (field) field.textContent = radio.dataset.label || radio.value;
      }
    }
  });

  window.addEventListener('beforeunload', function (event) {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });

  /* Colour picker and hex field are one value in two controls. */
  form.querySelectorAll('.color-picker').forEach(function (picker) {
    var token = picker.getAttribute('data-hex-for');
    var hex = form.querySelector('input[name="colors[' + token + ']"]');
    if (!hex) return;
    picker.addEventListener('input', function () {
      hex.value = picker.value;
      hex.dispatchEvent(new Event('change', { bubbles: true }));
    });
    hex.addEventListener('input', function () {
      var value = hex.value.trim();
      if (/^#[0-9a-f]{6}$/i.test(value)) picker.value = value;
    });
  });

  /* Device and page toggles for the preview. */
  document.querySelectorAll('[data-device]').forEach(function (button) {
    button.addEventListener('click', function () {
      document.querySelectorAll('[data-device]').forEach(function (other) {
        var on = other === button;
        other.classList.toggle('is-active', on);
        other.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      if (wrap) wrap.setAttribute('data-device', button.getAttribute('data-device'));
    });
  });
  document.querySelectorAll('[data-page]').forEach(function (button) {
    button.addEventListener('click', function () {
      var page = button.getAttribute('data-page');
      document.querySelectorAll('[data-page]').forEach(function (other) {
        var on = other === button;
        other.classList.toggle('is-active', on);
        other.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      if (wrap) {
        wrap.classList.toggle('is-home', page === 'home');
        wrap.classList.toggle('is-product', page === 'product');
      }
    });
  });

  /* Copy the recipe. */
  document.querySelectorAll('[data-copy-target]').forEach(function (button) {
    button.addEventListener('click', function () {
      var field = document.getElementById(button.getAttribute('data-copy-target'));
      if (!field) return;
      var text = field.value;
      var done = function () {
        button.textContent = button.dataset.copied || button.textContent;
        window.setTimeout(function () { button.textContent = button.dataset.label || 'Export JSON'; }, 1600);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function () {});
      } else {
        field.removeAttribute('readonly');
        field.select();
        try { document.execCommand('copy'); done(); } catch (error) {}
        field.setAttribute('readonly', 'readonly');
      }
    });
  });

  /* ---------- Saved products: a heart per card, kept in this browser ----------
     shortcut: the list lives in localStorage, move it to the account when a
     saved list has to follow a customer between devices. */
  var wishKey = 'shop:wishlist';
  function readSaved() {
    try {
      var list = JSON.parse(window.localStorage.getItem(wishKey) || '[]');
      return Array.isArray(list) ? list : [];
    } catch (error) {
      return [];
    }
  }
  function writeSaved(list) {
    try { window.localStorage.setItem(wishKey, JSON.stringify(list)); } catch (error) {}
  }
  document.querySelectorAll('[data-wish]').forEach(function (button) {
    var id = button.getAttribute('data-wish');
    function paint(on) {
      button.setAttribute('aria-pressed', on ? 'true' : 'false');
      button.setAttribute('aria-label', (on ? button.dataset.savedLabel : button.dataset.saveLabel) || '');
    }
    paint(readSaved().indexOf(id) !== -1);
    button.addEventListener('click', function () {
      var list = readSaved();
      var at = list.indexOf(id);
      if (at === -1) list.push(id); else list.splice(at, 1);
      writeSaved(list);
      paint(at === -1);
      button.classList.add('is-bumped');
      window.setTimeout(function () { button.classList.remove('is-bumped'); }, 320);
    });
  });

  /* Forms: mark the submit busy so a slow order cannot be placed twice.
     The label comes from data-busy, when the template gives one. */
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || form.tagName !== 'FORM') return;
    form.setAttribute('aria-busy', 'true');
    var button = form.querySelector('button[type="submit"], input[type="submit"]');
    if (!button || button.disabled) return;
    if (button.dataset.busy) button.textContent = button.dataset.busy;
    window.setTimeout(function () { button.disabled = true; }, 0);
  });
})();
