(() => {
  "use strict";

  // Account settings behaviour: the edit-account modal and its sibling
  // profile-image editor. Everything is delegated from the document because
  // the member panel swaps .panel-content in place (SPA) and the dialogs are
  // replaced with it; the script itself stays loaded.
  //
  // The editor is a square canvas viewed through a circular mask. The member
  // drags to pan, zooms with the slider or +/- buttons, rotates in 90 degree
  // steps, and sees the final 512px crop live in the small preview. Nothing is
  // uploaded until the edit modal's own "ذخیرهٔ تغییرات" is pressed: the
  // editor hands the cropped picture back as a data URL in the hidden
  // cropped_image field (or sets remove_image for the default avatar).

  if (window.__nvAccountSettings) return;
  window.__nvAccountSettings = true;

  var MAX_BYTES = 2097152;
  var MIN_SIDE = 64;
  var MAX_SIDE = 4096;
  var MAX_PIXELS = 12000000;
  var OUTPUT = 512;
  var PREVIEW = 96;
  var ZOOM_MIN = 1;
  var ZOOM_MAX = 3;
  var ZOOM_STEP = 10;
  var TYPES = ["image/jpeg", "image/png", "image/webp"];

  var TEXT = {
    type: "فرمت تصویر باید JPG، PNG یا WebP باشد.",
    size: "حجم تصویر باید حداکثر ۲ مگابایت باشد.",
    small: "ابعاد تصویر باید حداقل ۶۴×۶۴ پیکسل باشد.",
    large: "ابعاد تصویر بیش از حد مجاز است؛ تصویری با عرض و ارتفاع حداکثر ۴۰۹۶ پیکسل انتخاب کنید.",
    invalid: "فایل انتخاب‌شده یک تصویر معتبر نیست.",
    name: "نام و نام خانوادگی را وارد کنید؛ هر کدام باید بین ۲ تا ۵۰ نویسه باشد.",
    bio: "معرفی کوتاه حداکثر ۶۰۰ نویسه می‌تواند باشد.",
    dirty: "تغییرات ذخیره‌نشده دارید. بدون ذخیره ببندید؟",
    saving: "در حال ذخیرهٔ تغییرات…",
    exportFail: "آماده‌سازی تصویر ممکن نشد؛ دوباره تلاش کنید."
  };

  var editBaseline = new WeakMap(); // form -> {fields, preview}
  var editorStates = new WeakMap(); // image dialog -> state
  var drag = null;

  function byId(selector, root) { return (root || document).querySelector(selector); }

  function editDialog() { return byId("dialog[data-account-edit]"); }
  function imageDialog() { return byId("[data-account-image-dialog]"); }

  function field(form, name) { return form ? form.querySelector('[name="' + name + '"]') : null; }

  function message(el, text, tone) {
    if (!el) return;
    el.textContent = text || "";
    el.hidden = !text;
    if (text && tone) el.setAttribute("data-tone", tone);
    else el.removeAttribute("data-tone");
  }

  /* ------------------------------------------------------------------ *
   * Edit-account modal
   * ------------------------------------------------------------------ */

  function captureBaseline(form) {
    var values = {};
    ["first_name", "last_name", "bio", "cropped_image", "remove_image"].forEach(function (name) {
      var el = field(form, name);
      values[name] = el ? el.value : "";
    });
    var preview = form.querySelector("[data-account-avatar-preview]");
    editBaseline.set(form, { values: values, preview: preview ? preview.innerHTML : "" });
  }

  function isDirty(form) {
    var base = editBaseline.get(form);
    if (!base) return false;
    return Object.keys(base.values).some(function (name) {
      var el = field(form, name);
      return (el ? el.value : "") !== base.values[name];
    });
  }

  function restoreBaseline(form) {
    var base = editBaseline.get(form);
    if (!base) return;
    Object.keys(base.values).forEach(function (name) {
      var el = field(form, name);
      if (el) el.value = base.values[name];
    });
    var preview = form.querySelector("[data-account-avatar-preview]");
    if (preview) preview.innerHTML = base.preview;
  }

  function openEdit(dlg) {
    var form = dlg.querySelector("[data-account-form]");
    if (form) {
      captureBaseline(form);
      form.querySelectorAll("[aria-invalid]").forEach(function (el) { el.removeAttribute("aria-invalid"); });
      message(form.querySelector("[data-account-message]"), "");
    }
    dlg.showModal();
  }

  function requestEditClose(dlg, force) {
    var form = dlg.querySelector("[data-account-form]");
    if (!force && form && isDirty(form) && !window.confirm(TEXT.dirty)) return;
    if (form) restoreBaseline(form);
    dlg.close();
  }

  // Mirrors the server rules in account_valid_name_part() and the bio length,
  // so an obvious mistake is shown in the modal before a round trip. The
  // server still validates every field on its own.
  function validateEdit(form) {
    var box = form.querySelector("[data-account-message]");
    var bad = null;

    ["first_name", "last_name"].forEach(function (name) {
      var el = field(form, name);
      if (!el) return;
      el.value = el.value.replace(/\s+/g, " ").trim();
      var len = Array.from(el.value).length;
      var ok = len >= 2 && len <= 50 && !/[\u0000-\u001f\u007f]/.test(el.value);
      if (ok) el.removeAttribute("aria-invalid");
      else { el.setAttribute("aria-invalid", "true"); if (!bad) bad = el; }
    });
    if (bad) {
      message(box, TEXT.name, "error");
      bad.focus();
      return false;
    }

    var bio = field(form, "bio");
    if (bio && Array.from(bio.value).length > 600) {
      bio.setAttribute("aria-invalid", "true");
      message(box, TEXT.bio, "error");
      bio.focus();
      return false;
    }
    if (bio) bio.removeAttribute("aria-invalid");
    return true;
  }

  /* ------------------------------------------------------------------ *
   * Avatar preview inside the edit modal
   * ------------------------------------------------------------------ */

  function setEditPreview(form, url) {
    var host = form.querySelector("[data-account-avatar-preview]");
    if (!host) return;
    var span = document.createElement("span");
    span.className = "profile-avatar as-avatar";
    if (url) {
      span.classList.add("has-image");
      var img = document.createElement("img");
      img.src = url;
      img.alt = "";
      img.decoding = "async";
      span.appendChild(img);
    } else {
      var first = (field(form, "first_name") ? field(form, "first_name").value : "").trim();
      var last = (field(form, "last_name") ? field(form, "last_name").value : "").trim();
      var full = (first + " " + last).trim() || "کاربر Noventix";
      span.setAttribute("aria-hidden", "true");
      span.textContent = Array.from(full)[0] || "ن";
    }
    host.replaceChildren(span);
  }

  /* ------------------------------------------------------------------ *
   * Profile-image editor
   * ------------------------------------------------------------------ */

  function stateFor(dlg) {
    var state = editorStates.get(dlg);
    if (!state) {
      state = { img: null, url: "", rotation: 0, zoom: ZOOM_MIN, panX: 0, panY: 0, loading: 0 };
      editorStates.set(dlg, state);
    }
    return state;
  }

  function stageSize(crop) {
    var rect = crop.getBoundingClientRect();
    return Math.max(1, Math.round(rect.width || rect.height || 320));
  }

  // Axis-aligned size of the picture after the current rotation, in CSS px.
  function rotatedSize(state, size) {
    var w = state.img ? state.img.naturalWidth : 0;
    var h = state.img ? state.img.naturalHeight : 0;
    var rw = state.rotation % 180 === 0 ? w : h;
    var rh = state.rotation % 180 === 0 ? h : w;
    var base = size / Math.max(1, Math.min(rw, rh));
    return { w: rw * base * state.zoom, h: rh * base * state.zoom, base: base };
  }

  function clampPan(state, size) {
    if (!state.img) return;
    var box = rotatedSize(state, size);
    var maxX = Math.max(0, (box.w - size) / 2);
    var maxY = Math.max(0, (box.h - size) / 2);
    state.panX = Math.max(-maxX, Math.min(maxX, state.panX));
    state.panY = Math.max(-maxY, Math.min(maxY, state.panY));
  }

  // The live 96px preview beside the stage: the same pan, zoom and rotation as
  // the stage, scaled down, so the round result can be judged before saving.
  function drawPreview(dlg, state, size) {
    var preview = dlg.querySelector("[data-account-image-preview]");
    if (!preview) return;
    var ctx = preview.getContext("2d");
    if (!ctx) return;
    if (preview.width !== PREVIEW) { preview.width = PREVIEW; preview.height = PREVIEW; }
    var factor = PREVIEW / size;
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, PREVIEW, PREVIEW);
    if (state.img) {
      var base = PREVIEW / Math.max(1, Math.min(
        state.rotation % 180 === 0 ? state.img.naturalWidth : state.img.naturalHeight,
        state.rotation % 180 === 0 ? state.img.naturalHeight : state.img.naturalWidth
      ));
      var scale = base * state.zoom;
      ctx.translate(PREVIEW / 2 + state.panX * factor, PREVIEW / 2 + state.panY * factor);
      ctx.rotate(state.rotation * Math.PI / 180);
      ctx.imageSmoothingEnabled = true;
      ctx.imageSmoothingQuality = "high";
      ctx.drawImage(
        state.img,
        -state.img.naturalWidth * scale / 2,
        -state.img.naturalHeight * scale / 2,
        state.img.naturalWidth * scale,
        state.img.naturalHeight * scale
      );
    }
    ctx.restore();
  }

  function render(dlg) {
    var state = stateFor(dlg);
    var crop = dlg.querySelector("[data-account-image-crop]");
    var canvas = dlg.querySelector("[data-account-image-view]");
    if (!crop || !canvas) return;
    var size = stageSize(crop);
    clampPan(state, size);
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    var px = Math.round(size * dpr);
    if (canvas.width !== px || canvas.height !== px) { canvas.width = px; canvas.height = px; }
    var ctx = canvas.getContext("2d");
    if (!ctx) return;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, size, size);
    if (state.img) {
      var base = size / Math.max(1, Math.min(
        state.rotation % 180 === 0 ? state.img.naturalWidth : state.img.naturalHeight,
        state.rotation % 180 === 0 ? state.img.naturalHeight : state.img.naturalWidth
      ));
      var scale = base * state.zoom;
      ctx.save();
      ctx.translate(size / 2 + state.panX, size / 2 + state.panY);
      ctx.rotate(state.rotation * Math.PI / 180);
      ctx.imageSmoothingEnabled = true;
      ctx.imageSmoothingQuality = "high";
      ctx.drawImage(
        state.img,
        -state.img.naturalWidth * scale / 2,
        -state.img.naturalHeight * scale / 2,
        state.img.naturalWidth * scale,
        state.img.naturalHeight * scale
      );
      ctx.restore();
    }
    drawPreview(dlg, state, size);
  }

  function syncControls(dlg) {
    var state = stateFor(dlg);
    var zoomInput = dlg.querySelector("[data-account-image-zoom]");
    if (zoomInput && Math.abs(Number(zoomInput.value) / 100 - state.zoom) > 0.001) {
      zoomInput.value = String(Math.round(state.zoom * 100));
    }
    var save = dlg.querySelector("[data-account-image-save]");
    if (save) save.disabled = !state.img;
  }

  function setZoom(dlg, zoom) {
    var state = stateFor(dlg);
    state.zoom = Math.max(ZOOM_MIN, Math.min(ZOOM_MAX, Math.round(zoom * 100) / 100));
    syncControls(dlg);
    render(dlg);
  }

  function revokeSource(state) {
    if (state.url) {
      try { URL.revokeObjectURL(state.url); } catch (error) { /* already gone */ }
      state.url = "";
    }
  }

  function resetEditor(dlg, clearImage) {
    var state = stateFor(dlg);
    if (clearImage) {
      revokeSource(state);
      state.img = null;
      state.rotation = 0;
      state.zoom = ZOOM_MIN;
      state.panX = 0;
      state.panY = 0;
    }
    var zoomInput = dlg.querySelector("[data-account-image-zoom]");
    if (zoomInput) zoomInput.value = "100";
    var stage = dlg.querySelector("[data-account-image-stage]");
    if (stage) stage.hidden = !state.img;
    var input = dlg.querySelector("[data-account-image-input]");
    if (input) input.value = "";
    syncControls(dlg);
    if (state.img) render(dlg);
  }

  function useImage(dlg, img, url) {
    var state = stateFor(dlg);
    revokeSource(state);
    state.img = img;
    state.url = url || "";
    state.rotation = 0;
    state.zoom = ZOOM_MIN;
    state.panX = 0;
    state.panY = 0;
    var stage = dlg.querySelector("[data-account-image-stage]");
    if (stage) stage.hidden = false;
    var zoomInput = dlg.querySelector("[data-account-image-zoom]");
    if (zoomInput) zoomInput.value = "100";
    message(dlg.querySelector("[data-account-image-message]"), "");
    syncControls(dlg);
    render(dlg);
  }

  function acceptImage(dlg, img) {
    var w = img.naturalWidth || img.width;
    var h = img.naturalHeight || img.height;
    if (w < MIN_SIDE || h < MIN_SIDE) { message(dlg.querySelector("[data-account-image-message]"), TEXT.small, "error"); return false; }
    if (w > MAX_SIDE || h > MAX_SIDE || w * h > MAX_PIXELS) { message(dlg.querySelector("[data-account-image-message]"), TEXT.large, "error"); return false; }
    return true;
  }

  function loadFile(dlg, file) {
    var box = dlg.querySelector("[data-account-image-message]");
    if (!file) return;
    if (TYPES.indexOf(file.type) === -1) { message(box, TEXT.type, "error"); return; }
    if (file.size > MAX_BYTES) { message(box, TEXT.size, "error"); return; }
    message(box, "");
    var url = "";
    try { url = URL.createObjectURL(file); } catch (error) { url = ""; }
    var token = ++stateFor(dlg).loading;
    var img = new Image();
    img.onload = function () {
      if (token !== stateFor(dlg).loading) { if (url) URL.revokeObjectURL(url); return; }
      if (!acceptImage(dlg, img)) { if (url) URL.revokeObjectURL(url); return; }
      useImage(dlg, img, url);
    };
    img.onerror = function () {
      if (url) URL.revokeObjectURL(url);
      if (token === stateFor(dlg).loading) message(box, TEXT.invalid, "error");
    };
    if (!url) { message(box, TEXT.invalid, "error"); return; }
    img.src = url;
  }

  function loadDataUrl(dlg, dataUrl) {
    var token = ++stateFor(dlg).loading;
    var img = new Image();
    img.onload = function () {
      if (token !== stateFor(dlg).loading) return;
      if (!acceptImage(dlg, img)) return;
      useImage(dlg, img, "");
    };
    img.onerror = function () {};
    img.src = dataUrl;
  }

  function exportType() {
    var probe = document.createElement("canvas");
    probe.width = 1; probe.height = 1;
    try {
      if (probe.toDataURL("image/webp").indexOf("data:image/webp") === 0) return "image/webp";
    } catch (error) { /* fall through */ }
    return "image/jpeg";
  }

  function exportCrop(dlg) {
    var state = stateFor(dlg);
    var crop = dlg.querySelector("[data-account-image-crop]");
    if (!state.img || !crop) return "";
    var size = stageSize(crop);
    clampPan(state, size);
    var canvas = document.createElement("canvas");
    canvas.width = OUTPUT; canvas.height = OUTPUT;
    var ctx = canvas.getContext("2d");
    if (!ctx) return "";
    var type = exportType();
    var factor = OUTPUT / size;
    // WebP keeps transparency; JPEG has none, so only that fallback gets a
    // flat backdrop instead of black.
    if (type === "image/jpeg") {
      ctx.fillStyle = "#ffffff";
      ctx.fillRect(0, 0, OUTPUT, OUTPUT);
    }
    var base = OUTPUT / Math.max(1, Math.min(
      state.rotation % 180 === 0 ? state.img.naturalWidth : state.img.naturalHeight,
      state.rotation % 180 === 0 ? state.img.naturalHeight : state.img.naturalWidth
    ));
    var scale = base * state.zoom;
    ctx.translate(OUTPUT / 2 + state.panX * factor, OUTPUT / 2 + state.panY * factor);
    ctx.rotate(state.rotation * Math.PI / 180);
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = "high";
    ctx.drawImage(
      state.img,
      -state.img.naturalWidth * scale / 2,
      -state.img.naturalHeight * scale / 2,
      state.img.naturalWidth * scale,
      state.img.naturalHeight * scale
    );
    try { return canvas.toDataURL(type, 0.9); } catch (error) { return ""; }
  }

  function openEditor(form) {
    var dlg = imageDialog();
    if (!dlg || !form) return;
    resetEditor(dlg, true);
    message(dlg.querySelector("[data-account-image-message]"), "");
    var remove = dlg.querySelector("[data-account-image-remove]");
    if (remove) remove.disabled = !form.querySelector("[data-account-avatar-preview] img");
    var pending = field(form, "cropped_image");
    dlg.showModal();
    if (pending && pending.value) loadDataUrl(dlg, pending.value);
  }

  function applyEditorToForm(dlg, mode) {
    var host = editDialog();
    var form = host ? host.querySelector("[data-account-form]") : null;
    if (!form) return;
    var cropped = field(form, "cropped_image");
    var remove = field(form, "remove_image");
    if (mode === "remove") {
      if (cropped) cropped.value = "";
      if (remove) remove.value = "1";
      setEditPreview(form, "");
      dlg.close();
      return;
    }
    var data = exportCrop(dlg);
    if (!data) { message(dlg.querySelector("[data-account-image-message]"), TEXT.exportFail, "error"); return; }
    if (cropped) cropped.value = data;
    if (remove) remove.value = "";
    setEditPreview(form, data);
    dlg.close();
  }

  /* ------------------------------------------------------------------ *
   * Events (all delegated so an SPA swap needs no rebinding)
   * ------------------------------------------------------------------ */

  document.addEventListener("click", function (event) {
    var target = event.target && event.target.closest ? event.target : null;
    if (!target) return;

    var open = target.closest("[data-account-edit-open]");
    if (open) {
      var dlg = editDialog();
      if (dlg && typeof dlg.showModal === "function") { event.preventDefault(); openEdit(dlg); }
      return;
    }

    var editClose = target.closest("[data-account-close]");
    if (editClose) {
      var host = editClose.closest("dialog[data-account-edit]");
      if (host) { event.preventDefault(); requestEditClose(host); }
      return;
    }

    var imageOpen = target.closest("[data-account-image-open]");
    if (imageOpen) {
      var form = imageOpen.closest("[data-account-form]");
      if (form) { event.preventDefault(); openEditor(form); }
      return;
    }

    var imageClose = target.closest("[data-account-image-close]");
    if (imageClose) {
      var imageHost = imageClose.closest("[data-account-image-dialog]");
      if (imageHost) { event.preventDefault(); imageHost.close(); }
      return;
    }

    var ed = target.closest("[data-account-image-dialog]");
    if (!ed) return;

    if (target.closest("[data-account-image-zoom-in]")) { setZoom(ed, stateFor(ed).zoom + ZOOM_STEP / 100); return; }
    if (target.closest("[data-account-image-zoom-out]")) { setZoom(ed, stateFor(ed).zoom - ZOOM_STEP / 100); return; }

    if (target.closest("[data-account-image-rotate]")) {
      var state = stateFor(ed);
      if (!state.img) return;
      state.rotation = (state.rotation + 90) % 360;
      render(ed);
      return;
    }

    if (target.closest("[data-account-image-reset]")) {
      var s = stateFor(ed);
      s.rotation = 0;
      s.zoom = ZOOM_MIN;
      s.panX = 0;
      s.panY = 0;
      var zoomInput = ed.querySelector("[data-account-image-zoom]");
      if (zoomInput) zoomInput.value = "100";
      render(ed);
      return;
    }

    if (target.closest("[data-account-image-save]")) { applyEditorToForm(ed, "save"); return; }
    if (target.closest("[data-account-image-remove]")) { applyEditorToForm(ed, "remove"); return; }
  });

  // Backdrop clicks close a dialog the same way its close button does. A click
  // whose target is the <dialog> itself landed on the backdrop.
  document.addEventListener("click", function (event) {
    var el = event.target;
    if (!el || el.tagName !== "DIALOG" || !el.open) return;
    if (el.matches("dialog[data-account-edit]")) requestEditClose(el);
    else if (el.matches("[data-account-image-dialog]")) el.close();
  });

  document.addEventListener("change", function (event) {
    var input = event.target;
    if (!input || !input.matches || !input.matches("[data-account-image-input]")) return;
    var dlg = input.closest("[data-account-image-dialog]");
    if (!dlg) return;
    var file = input.files && input.files[0];
    if (file) loadFile(dlg, file);
    // Allow picking the same file again after an error or a reset.
    input.value = "";
  });

  document.addEventListener("input", function (event) {
    var input = event.target;
    if (!input || !input.matches || !input.matches("[data-account-image-zoom]")) return;
    var dlg = input.closest("[data-account-image-dialog]");
    if (!dlg) return;
    setZoom(dlg, Number(input.value) / 100);
  });

  document.addEventListener("pointerdown", function (event) {
    var crop = event.target && event.target.closest ? event.target.closest("[data-account-image-crop]") : null;
    if (!crop || (event.button !== undefined && event.button !== 0)) return;
    var dlg = crop.closest("[data-account-image-dialog]");
    if (!dlg || !stateFor(dlg).img) return;
    event.preventDefault();
    crop.classList.add("is-dragging");
    try { crop.setPointerCapture(event.pointerId); } catch (error) { /* older browsers */ }
    drag = { id: event.pointerId, crop: crop, dlg: dlg, x: event.clientX, y: event.clientY };
    crop.focus({ preventScroll: true });
  });

  document.addEventListener("pointermove", function (event) {
    if (!drag || event.pointerId !== drag.id) return;
    var state = stateFor(drag.dlg);
    state.panX += event.clientX - drag.x;
    state.panY += event.clientY - drag.y;
    drag.x = event.clientX;
    drag.y = event.clientY;
    render(drag.dlg);
  });

  function endDrag(event) {
    if (!drag || (event && event.pointerId !== undefined && event.pointerId !== drag.id)) return;
    if (drag.crop) drag.crop.classList.remove("is-dragging");
    drag = null;
  }

  document.addEventListener("pointerup", endDrag);
  document.addEventListener("pointercancel", endDrag);

  document.addEventListener("keydown", function (event) {
    var crop = event.target && event.target.matches && event.target.matches("[data-account-image-crop]") ? event.target : null;
    if (!crop) return;
    var dlg = crop.closest("[data-account-image-dialog]");
    if (!dlg) return;
    var state = stateFor(dlg);
    if (!state.img) return;
    var step = event.shiftKey ? 24 : 8;
    var handled = true;
    if (event.key === "ArrowLeft") state.panX -= step;
    else if (event.key === "ArrowRight") state.panX += step;
    else if (event.key === "ArrowUp") state.panY -= step;
    else if (event.key === "ArrowDown") state.panY += step;
    else if (event.key === "+" || event.key === "=") setZoom(dlg, state.zoom + ZOOM_STEP / 100);
    else if (event.key === "-") setZoom(dlg, state.zoom - ZOOM_STEP / 100);
    else handled = false;
    if (handled) { event.preventDefault(); render(dlg); }
  });

  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form || !form.matches || !form.matches("[data-account-form]")) return;
    if (form.getAttribute("data-submitting") === "1") { event.preventDefault(); return; }
    if (!validateEdit(form)) { event.preventDefault(); return; }
    form.setAttribute("data-submitting", "1");
    form.setAttribute("aria-busy", "true");
    var submit = form.querySelector("[data-account-submit]");
    if (submit) submit.disabled = true;
    message(form.querySelector("[data-account-message]"), TEXT.saving, "info");
  });

  // Escape. dialog-motion.js listens on document in the capture phase and
  // closes right away, so the unsaved-changes guard is registered one level
  // higher (window, capture) where it runs before that handler and can stop it.
  window.addEventListener("cancel", function (event) {
    var dlg = event.target;
    if (!dlg || dlg.tagName !== "DIALOG" || !dlg.open) return;
    if (dlg.matches("dialog[data-account-edit]")) {
      event.preventDefault();
      event.stopImmediatePropagation();
      requestEditClose(dlg);
    } else if (dlg.matches("[data-account-image-dialog]")) {
      event.preventDefault();
      event.stopImmediatePropagation();
      dlg.close();
    }
  }, true);

  window.addEventListener("resize", function () {
    var dlg = imageDialog();
    if (dlg && dlg.open && stateFor(dlg).img) render(dlg);
  });

  // Leaving the page with unsaved modal edits asks first (the dialog itself is
  // closed, but the form state only exists in this document).
  window.addEventListener("beforeunload", function (event) {
    var dlg = editDialog();
    if (!dlg || !dlg.open) return;
    var form = dlg.querySelector("[data-account-form]");
    if (form && form.getAttribute("data-submitting") !== "1" && isDirty(form)) {
      event.preventDefault();
      event.returnValue = "";
    }
  });
})();
