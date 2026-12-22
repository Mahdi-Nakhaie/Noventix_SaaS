(() => {
  "use strict";

  // Account settings behaviour: the edit-account modal, the change-password
  // modal and the profile-image editor. Everything is delegated from the
  // document because the member panel swaps .panel-content in place (SPA) and
  // the dialogs are replaced with it; the script itself stays loaded.
  //
  // The image editor is a square canvas viewed through a circular mask. The
  // member drags to pan, zooms with the slider or +/- buttons, rotates in 90
  // degree steps, and sees the final 512px crop live in the small preview.
  // "ذخیرهٔ تصویر" posts the crop straight to profile/image as a WebP data URL
  // (the server re-encodes it to its one 512px WebP format); "حذف تصویر" posts
  // to profile/image/remove and restores the default avatar.

  if (window.__nvAccountSettings) return;
  window.__nvAccountSettings = true;

  var MAX_BYTES = 26214400; // 25 MB — the client downscales before sending
  var MIN_SIDE = 64;
  var MAX_PIXELS = 40000000;
  var WORK_MAX = 2048; // the editor never keeps a source larger than this
  var OUTPUT = 512;
  var PREVIEW = 96;
  var ZOOM_MIN = 1;
  var ZOOM_MAX = 3;
  var ZOOM_STEP = 10;
  var EXPORT_QUALITY = 0.9;

  var TEXT = {
    type: "این فایل تصویر نیست؛ یک تصویر JPG، PNG یا WebP انتخاب کنید.",
    size: "حجم تصویر باید حداکثر ۲۵ مگابایت باشد.",
    small: "ابعاد تصویر باید حداقل ۶۴×۶۴ پیکسل باشد.",
    large: "ابعاد تصویر بیش از حد مجاز است؛ تصویری با ابعاد کوچک‌تر انتخاب کنید.",
    invalid: "فایل انتخاب‌شده یک تصویر معتبر نیست.",
    name: "نام و نام خانوادگی را وارد کنید؛ هر کدام باید بین ۲ تا ۵۰ نویسه باشد.",
    bio: "معرفی کوتاه حداکثر ۶۰۰ نویسه می‌تواند باشد.",
    dirty: "تغییرات ذخیره‌نشده دارید. بدون ذخیره ببندید؟",
    saving: "در حال ذخیرهٔ تغییرات…",
    email: "ایمیل معتبر وارد کنید.",
    exportFail: "آماده‌سازی تصویر ممکن نشد؛ دوباره تلاش کنید.",
    deletePassword: "رمز عبور فعلی را وارد کنید.",
    deletePhrase: "برای تأیید، عبارت «حذف حساب» را دقیقاً وارد کنید.",
    confirmation: "حذف حساب",
    passwordCurrent: "رمز عبور فعلی را وارد کنید.",
    passwordLength: "رمز عبور جدید باید بین ۸ تا ۷۲ نویسه باشد.",
    passwordMatch: "تکرار رمز عبور جدید مطابقت ندارد.",
    passwordSame: "رمز عبور جدید باید با رمز فعلی متفاوت باشد.",
    passwordSaving: "در حال تغییر رمز عبور…"
  };

  var editBaseline = new WeakMap(); // form -> {values}
  var editorStates = new WeakMap(); // image dialog -> state
  var drag = null;

  function byId(selector, root) { return (root || document).querySelector(selector); }

  function editDialog() { return byId("dialog[data-account-edit]"); }
  function imageDialog() { return byId("[data-account-image-dialog]"); }
  function passwordDialog() { return byId("[data-account-password-dialog]"); }
  function imageRemoveConfirm() { return byId("[data-account-image-remove-confirm]"); }
  function deleteConfirm() { return byId("[data-account-delete-confirm]"); }
  function deleteDialog() { return byId("[data-account-delete-dialog]"); }

  function field(form, name) { return form ? form.querySelector('[name="' + name + '"]') : null; }

  function message(el, text, tone) {
    if (!el) return;
    el.textContent = text || "";
    el.hidden = !text;
    if (text && tone) el.setAttribute("data-tone", tone);
    else el.removeAttribute("data-tone");
  }

  function textBytes(value) {
    if (typeof TextEncoder === "function") return new TextEncoder().encode(value).length;
    return unescape(encodeURIComponent(value)).length;
  }

  function markBusy(form, busy) {
    if (!form) return;
    if (busy) {
      form.setAttribute("data-submitting", "1");
      form.setAttribute("aria-busy", "true");
    } else {
      form.removeAttribute("data-submitting");
      form.removeAttribute("aria-busy");
    }
  }

  function isBusy(form) {
    return !!form && form.getAttribute("data-submitting") === "1";
  }

  /* ------------------------------------------------------------------ *
   * Edit-account modal
   * ------------------------------------------------------------------ */

  function captureBaseline(form) {
    var values = {};
    ["first_name", "last_name", "email", "bio"].forEach(function (name) {
      var el = field(form, name);
      values[name] = el ? el.value : "";
    });
    editBaseline.set(form, values);
  }

  function isDirty(form) {
    var base = editBaseline.get(form);
    if (!base) return false;
    return Object.keys(base).some(function (name) {
      var el = field(form, name);
      return (el ? el.value : "") !== base[name];
    });
  }

  function restoreBaseline(form) {
    var base = editBaseline.get(form);
    if (!base) return;
    Object.keys(base).forEach(function (name) {
      var el = field(form, name);
      if (el) el.value = base[name];
    });
  }

  function openEdit(dlg) {
    var form = dlg.querySelector("[data-account-form]");
    if (form) {
      captureBaseline(form);
      form.querySelectorAll("[aria-invalid]").forEach(function (el) { el.removeAttribute("aria-invalid"); });
      message(form.querySelector("[data-account-message]"), "");
      markBusy(form, false);
      var submit = form.querySelector("[data-account-submit]");
      if (submit) submit.disabled = false;
    }
    dlg.showModal();
  }

  function requestEditClose(dlg, force) {
    var form = dlg.querySelector("[data-account-form]");
    if (isBusy(form)) return;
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

    // The email is optional: empty is fine, a filled value must look like an
    // address; the server validates it again.
    var email = field(form, "email");
    if (email) {
      var emailValue = email.value.trim();
      var emailLen = Array.from(emailValue).length;
      var emailOk = emailValue === "" || (emailLen <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailValue));
      if (emailOk) email.removeAttribute("aria-invalid");
      else {
        email.setAttribute("aria-invalid", "true");
        message(box, TEXT.email, "error");
        email.focus();
        return false;
      }
    }
    return true;
  }

  /* ------------------------------------------------------------------ *
   * Change-password modal
   * ------------------------------------------------------------------ */

  function openPassword(dlg) {
    var form = dlg.querySelector("[data-account-password-form]");
    if (form) {
      if (typeof form.reset === "function") form.reset();
      form.querySelectorAll("[aria-invalid]").forEach(function (el) { el.removeAttribute("aria-invalid"); });
      message(form.querySelector("[data-account-password-message]"), "");
      markBusy(form, false);
      var submit = form.querySelector("[data-account-password-submit]");
      if (submit) submit.disabled = false;
      var first = field(form, "current_password");
      dlg.showModal();
      if (first) first.focus();
      return;
    }
    dlg.showModal();
  }

  // Mirrors account_change_password(): the current password is required, the
  // new one is 8–72 bytes (PHP's strlen) and must repeat and differ.
  function validatePassword(form) {
    var box = form.querySelector("[data-account-password-message]");
    var current = field(form, "current_password");
    var next = field(form, "new_password");
    var confirm = field(form, "new_password_confirmation");
    [current, next, confirm].forEach(function (el) { if (el) el.removeAttribute("aria-invalid"); });

    var bad = null;
    var text = "";
    if (!current || current.value === "") {
      bad = current; text = TEXT.passwordCurrent;
    } else if (!next || textBytes(next.value) < 8 || textBytes(next.value) > 72) {
      bad = next; text = TEXT.passwordLength;
    } else if (!confirm || confirm.value !== next.value) {
      bad = confirm; text = TEXT.passwordMatch;
    } else if (next.value === current.value) {
      bad = next; text = TEXT.passwordSame;
    }
    if (bad) {
      bad.setAttribute("aria-invalid", "true");
      message(box, text, "error");
      bad.focus();
      return false;
    }
    return true;
  }

  /* ------------------------------------------------------------------ *
   * Profile-image editor
   * ------------------------------------------------------------------ */

  function stateFor(dlg) {
    var state = editorStates.get(dlg);
    if (!state) {
      state = { img: null, rotation: 0, zoom: ZOOM_MIN, panX: 0, panY: 0, loading: 0 };
      editorStates.set(dlg, state);
    }
    return state;
  }

  function dims(img) {
    if (!img) return { w: 0, h: 0 };
    return { w: img.naturalWidth || img.width || 0, h: img.naturalHeight || img.height || 0 };
  }

  function stageSize(crop) {
    var rect = crop.getBoundingClientRect();
    return Math.max(1, Math.round(rect.width || rect.height || 320));
  }

  // Axis-aligned size of the picture after the current rotation, in CSS px.
  function rotatedSize(state, size) {
    var d = dims(state.img);
    var rw = state.rotation % 180 === 0 ? d.w : d.h;
    var rh = state.rotation % 180 === 0 ? d.h : d.w;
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

  // Paints the current pan, zoom and rotation into a square canvas of `side`
  // pixels. The stage and the preview use the same drawing so they never
  // disagree about what will be saved.
  function drawScene(ctx, state, side) {
    var d = dims(state.img);
    if (!d.w || !d.h) return;
    var base = side / Math.max(1, Math.min(
      state.rotation % 180 === 0 ? d.w : d.h,
      state.rotation % 180 === 0 ? d.h : d.w
    ));
    var scale = base * state.zoom;
    ctx.save();
    ctx.translate(side / 2, side / 2);
    ctx.rotate(state.rotation * Math.PI / 180);
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = "high";
    ctx.drawImage(
      state.img,
      -d.w * scale / 2,
      -d.h * scale / 2,
      d.w * scale,
      d.h * scale
    );
    ctx.restore();
  }

  // The live 96px preview beside the stage: scaled down from the same view.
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
      ctx.translate(state.panX * factor, state.panY * factor);
      drawScene(ctx, state, PREVIEW);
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
      ctx.save();
      ctx.translate(state.panX, state.panY);
      drawScene(ctx, state, size);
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
    if (save) save.disabled = !state.img || isBusy(save.form || dlg.querySelector("[data-account-image-form]"));
  }

  function setZoom(dlg, zoom) {
    var state = stateFor(dlg);
    if (!state.img) return;
    state.zoom = Math.max(ZOOM_MIN, Math.min(ZOOM_MAX, Math.round(zoom * 100) / 100));
    syncControls(dlg);
    render(dlg);
  }

  function releaseSource(state) {
    if (state.img && typeof state.img.close === "function") {
      try { state.img.close(); } catch (error) { /* already gone */ }
    }
  }

  function resetEditor(dlg, clearImage) {
    var state = stateFor(dlg);
    if (clearImage) {
      releaseSource(state);
      state.img = null;
      state.rotation = 0;
      state.zoom = ZOOM_MIN;
      state.panX = 0;
      state.panY = 0;
      state.loading++;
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

  function useImage(dlg, img) {
    var state = stateFor(dlg);
    if (state.img && state.img !== img) releaseSource(state);
    state.img = img;
    state.rotation = 0;
    state.zoom = ZOOM_MIN;
    state.panX = 0;
    state.panY = 0;
    var stage = dlg.querySelector("[data-account-image-stage]");
    if (stage) stage.hidden = false;
    var zoomInput = dlg.querySelector("[data-account-image-zoom]");
    if (zoomInput) zoomInput.value = "100";
    message(dlg.querySelector("[data-account-image-message]"), "");
    var form = dlg.querySelector("[data-account-image-form]");
    var hidden = form ? form.querySelector("[data-account-image-cropped]") : null;
    if (hidden) hidden.value = "";
    syncControls(dlg);
    render(dlg);
  }

  function imageMessage(dlg, text, tone) {
    message(dlg.querySelector("[data-account-image-message]"), text, tone);
  }

  function acceptImage(dlg, source) {
    var d = dims(source);
    if (d.w < MIN_SIDE || d.h < MIN_SIDE) { imageMessage(dlg, TEXT.small, "error"); return false; }
    if (!d.w || !d.h || d.w * d.h > MAX_PIXELS) { imageMessage(dlg, TEXT.large, "error"); return false; }
    return true;
  }

  // A very large source (e.g. a 48 MP phone photo) is downscaled once to a
  // working copy no bigger than WORK_MAX so the crop canvas stays light; the
  // crop itself is always exported at OUTPUT (512px).
  function prepareSource(source) {
    var d = dims(source);
    var longest = Math.max(d.w, d.h);
    if (!longest || longest <= WORK_MAX) return source;
    var scale = WORK_MAX / longest;
    var canvas = document.createElement("canvas");
    canvas.width = Math.max(1, Math.round(d.w * scale));
    canvas.height = Math.max(1, Math.round(d.h * scale));
    var ctx = canvas.getContext("2d");
    if (!ctx) return source;
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = "high";
    ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
    return canvas;
  }

  function loadFile(dlg, file) {
    var box = dlg.querySelector("[data-account-image-message]");
    if (!file) return;
    if (file.size > MAX_BYTES) { message(box, TEXT.size, "error"); return; }
    // The picker offers image/*, but some devices report an empty or generic
    // type; the decode itself is the format check, and the server validates
    // the bytes again.
    if (file.type && !/^image\//i.test(file.type)) { message(box, TEXT.type, "error"); return; }
    message(box, "");
    var token = ++stateFor(dlg).loading;

    function use(source) {
      if (token !== stateFor(dlg).loading) {
        if (source && typeof source.close === "function") { try { source.close(); } catch (error) { /* ignore */ } }
        return;
      }
      if (!acceptImage(dlg, source)) {
        if (source && typeof source.close === "function") { try { source.close(); } catch (error) { /* ignore */ } }
        return;
      }
      var prepared = prepareSource(source);
      if (prepared !== source && source && typeof source.close === "function") {
        try { source.close(); } catch (error) { /* ignore */ }
      }
      useImage(dlg, prepared);
    }

    function viaImage() {
      var url = "";
      try { url = URL.createObjectURL(file); } catch (error) { url = ""; }
      if (!url) { if (token === stateFor(dlg).loading) message(box, TEXT.invalid, "error"); return; }
      var img = new Image();
      img.onload = function () {
        if (token !== stateFor(dlg).loading) { URL.revokeObjectURL(url); return; }
        if (!acceptImage(dlg, img)) { URL.revokeObjectURL(url); return; }
        useImage(dlg, prepareSource(img));
        URL.revokeObjectURL(url);
      };
      img.onerror = function () {
        URL.revokeObjectURL(url);
        if (token === stateFor(dlg).loading) message(box, TEXT.invalid, "error");
      };
      img.src = url;
    }

    if (typeof createImageBitmap === "function") {
      createImageBitmap(file).then(use, viaImage);
    } else {
      viaImage();
    }
  }

  // Loads an already-hosted picture (the member's current avatar) so the
  // editor opens on it and can be re-cropped without picking the file again.
  function loadUrl(dlg, url) {
    if (!url) return;
    var token = ++stateFor(dlg).loading;
    var img = new Image();
    img.onload = function () {
      if (token !== stateFor(dlg).loading) return;
      if (!acceptImage(dlg, img)) return;
      useImage(dlg, prepareSource(img));
    };
    img.src = url;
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
    ctx.translate(state.panX * factor, state.panY * factor);
    drawScene(ctx, state, OUTPUT);
    try { return canvas.toDataURL(type, EXPORT_QUALITY); } catch (error) { return ""; }
  }

  function openEditor(dlg) {
    resetEditor(dlg, true);
    imageMessage(dlg, "");
    var form = dlg.querySelector("[data-account-image-form]");
    if (form) {
      markBusy(form, false);
      var submit = form.querySelector("[data-account-image-save]");
      if (submit) submit.disabled = true;
    }
    var remove = dlg.querySelector("[data-account-image-remove]");
    if (remove) remove.disabled = !dlg.hasAttribute("data-account-has-image");
    var removeForm = dlg.querySelector("[data-account-image-remove-form]");
    if (removeForm) markBusy(removeForm, false);
    dlg.showModal();
    var current = dlg.getAttribute("data-account-current-image") || "";
    if (current) loadUrl(dlg, current);
  }

  /* ------------------------------------------------------------------ *
   * Delete-account form
   * ------------------------------------------------------------------ */

  function openDelete(dlg) {
    var form = dlg.querySelector("[data-account-delete-form]");
    if (form) {
      if (typeof form.reset === "function") form.reset();
      form.querySelectorAll("[aria-invalid]").forEach(function (el) { el.removeAttribute("aria-invalid"); });
      message(form.querySelector("[data-account-delete-message]"), "");
      markBusy(form, false);
      var submit = form.querySelector("[data-account-delete-submit]");
      if (submit) submit.disabled = false;
    }
    dlg.showModal();
    var password = form ? field(form, "password") : null;
    if (password) password.focus();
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

    var passwordOpen = target.closest("[data-account-password-open]");
    if (passwordOpen) {
      var pw = passwordDialog();
      if (pw && typeof pw.showModal === "function") { event.preventDefault(); openPassword(pw); }
      return;
    }

    var passwordClose = target.closest("[data-account-password-close]");
    if (passwordClose) {
      var pwHost = passwordClose.closest("[data-account-password-dialog]");
      if (pwHost) { event.preventDefault(); pwHost.close(); }
      return;
    }

    var imageOpen = target.closest("[data-account-image-open]");
    if (imageOpen) {
      var imageHost = imageDialog();
      if (imageHost && typeof imageHost.showModal === "function") { event.preventDefault(); openEditor(imageHost); }
      return;
    }

    var imageClose = target.closest("[data-account-image-close]");
    if (imageClose) {
      var closeHost = imageClose.closest("[data-account-image-dialog]");
      if (closeHost) { event.preventDefault(); closeHost.close(); }
      return;
    }

    // "Remove picture" asks first in the shared warning card; only its red
    // button submits the hidden remove form.
    var removeOpen = target.closest("[data-account-image-remove]");
    if (removeOpen) {
      var removeHost = removeOpen.closest("[data-account-image-dialog]");
      var removeCard = imageRemoveConfirm();
      if (removeHost && removeHost.hasAttribute("data-account-has-image") && removeCard && typeof removeCard.showModal === "function") {
        event.preventDefault();
        removeCard.showModal();
        var removeCancelBtn = removeCard.querySelector("[data-account-image-remove-cancel]");
        if (removeCancelBtn) removeCancelBtn.focus();
      }
      return;
    }

    var removeCancel = target.closest("[data-account-image-remove-cancel]");
    if (removeCancel) {
      var removeCardHost = removeCancel.closest("dialog");
      if (removeCardHost) removeCardHost.close();
      return;
    }

    // Delete account: the trigger opens the warning card first; "continue"
    // then opens the password + confirmation-phrase form.
    var deleteOpen = target.closest("[data-account-delete-open]");
    if (deleteOpen) {
      var deleteCard = deleteConfirm();
      if (deleteCard && typeof deleteCard.showModal === "function") {
        event.preventDefault();
        deleteCard.showModal();
        var deleteCancelBtn = deleteCard.querySelector("[data-account-delete-cancel]");
        if (deleteCancelBtn) deleteCancelBtn.focus();
      }
      return;
    }

    var deleteCancel = target.closest("[data-account-delete-cancel]");
    if (deleteCancel) {
      var deleteCardHost = deleteCancel.closest("dialog");
      if (deleteCardHost) deleteCardHost.close();
      return;
    }

    var deleteProceed = target.closest("[data-account-delete-proceed]");
    if (deleteProceed) {
      var deleteCardHost2 = deleteProceed.closest("dialog");
      var deleteFormDlg = deleteDialog();
      if (deleteCardHost2) deleteCardHost2.close();
      if (deleteFormDlg && typeof deleteFormDlg.showModal === "function") openDelete(deleteFormDlg);
      return;
    }

    var deleteClose = target.closest("[data-account-delete-close]");
    if (deleteClose) {
      var deleteFormHost = deleteClose.closest("[data-account-delete-dialog]");
      if (deleteFormHost) {
        var deleteForm = deleteFormHost.querySelector("[data-account-delete-form]");
        if (!isBusy(deleteForm)) { event.preventDefault(); deleteFormHost.close(); }
      }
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
      if (!s.img) return;
      s.rotation = 0;
      s.zoom = ZOOM_MIN;
      s.panX = 0;
      s.panY = 0;
      var zoomInput = ed.querySelector("[data-account-image-zoom]");
      if (zoomInput) zoomInput.value = "100";
      render(ed);
      return;
    }
  });

  // Backdrop clicks close a dialog the same way its close button does. A click
  // whose target is the <dialog> itself landed on the backdrop.
  document.addEventListener("click", function (event) {
    var el = event.target;
    if (!el || el.tagName !== "DIALOG" || !el.open) return;
    if (el.matches("dialog[data-account-edit]")) requestEditClose(el);
    else if (el.matches("[data-account-password-dialog]")) {
      var pwForm = el.querySelector("[data-account-password-form]");
      if (!isBusy(pwForm)) el.close();
    } else if (el.matches("[data-account-image-dialog]")) {
      var imgForm = el.querySelector("[data-account-image-form]");
      if (!isBusy(imgForm)) el.close();
    } else if (el.matches("[data-account-confirm]")) {
      el.close();
    } else if (el.matches("[data-account-delete-dialog]")) {
      var deleteForm = el.querySelector("[data-account-delete-form]");
      if (!isBusy(deleteForm)) el.close();
    }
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
    if (!input || !input.matches) return;
    if (input.matches("[data-account-image-zoom]")) {
      var dlg = input.closest("[data-account-image-dialog]");
      if (dlg) setZoom(dlg, Number(input.value) / 100);
      return;
    }
    if (input.getAttribute("aria-invalid") === "true") input.removeAttribute("aria-invalid");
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
    if (!form || !form.matches) return;

    // --- Edit-account form ---------------------------------------------
    if (form.matches("[data-account-form]")) {
      if (isBusy(form)) { event.preventDefault(); return; }
      if (!validateEdit(form)) { event.preventDefault(); return; }
      markBusy(form, true);
      var editSubmit = form.querySelector("[data-account-submit]");
      if (editSubmit) editSubmit.disabled = true;
      message(form.querySelector("[data-account-message]"), TEXT.saving, "info");
      return;
    }

    // --- Change-password form ------------------------------------------
    if (form.matches("[data-account-password-form]")) {
      if (isBusy(form)) { event.preventDefault(); return; }
      if (!validatePassword(form)) { event.preventDefault(); return; }
      markBusy(form, true);
      var pwSubmit = form.querySelector("[data-account-password-submit]");
      if (pwSubmit) pwSubmit.disabled = true;
      message(form.querySelector("[data-account-password-message]"), TEXT.passwordSaving, "info");
      return;
    }

    // --- Profile-image form --------------------------------------------
    if (form.matches("[data-account-image-form]")) {
      if (isBusy(form)) { event.preventDefault(); return; }
      var dlg = form.closest("[data-account-image-dialog]");
      var data = exportCrop(dlg);
      if (!data || data.length > 4000000) {
        event.preventDefault();
        imageMessage(dlg, TEXT.exportFail, "error");
        return;
      }
      var hidden = form.querySelector("[data-account-image-cropped]");
      if (hidden) hidden.value = data;
      markBusy(form, true);
      var save = form.querySelector("[data-account-image-save]");
      if (save) save.disabled = true;
      return;
    }

    // --- Remove-picture form -------------------------------------------
    if (form.matches("[data-account-image-remove-form]")) {
      if (isBusy(form)) { event.preventDefault(); return; }
      markBusy(form, true);
      var host = form.closest("[data-account-image-dialog]") || byId("[data-account-image-dialog]");
      var remove = host ? host.querySelector("[data-account-image-remove]") : null;
      if (remove) remove.disabled = true;
      var removeCard = imageRemoveConfirm();
      var removeConfirmBtn = removeCard ? removeCard.querySelector("[data-account-image-remove-confirm]") : null;
      if (removeConfirmBtn) removeConfirmBtn.disabled = true;
      return;
    }

    // --- Delete-account form -------------------------------------------
    if (form.matches("[data-account-delete-form]")) {
      if (isBusy(form)) { event.preventDefault(); return; }
      var deleteBox = form.querySelector("[data-account-delete-message]");
      var password = field(form, "password");
      var phrase = field(form, "confirmation");
      [password, phrase].forEach(function (el) { if (el) el.removeAttribute("aria-invalid"); });
      if (!password || password.value === "") {
        event.preventDefault();
        if (password) { password.setAttribute("aria-invalid", "true"); password.focus(); }
        message(deleteBox, TEXT.deletePassword, "error");
        return;
      }
      if (!phrase || phrase.value !== TEXT.confirmation) {
        event.preventDefault();
        if (phrase) { phrase.setAttribute("aria-invalid", "true"); phrase.focus(); }
        message(deleteBox, TEXT.deletePhrase, "error");
        return;
      }
      markBusy(form, true);
      var deleteSubmit = form.querySelector("[data-account-delete-submit]");
      if (deleteSubmit) deleteSubmit.disabled = true;
      return;
    }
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
      if (!isBusy(dlg.querySelector("[data-account-image-form]"))) dlg.close();
    } else if (dlg.matches("[data-account-password-dialog]")) {
      if (isBusy(dlg.querySelector("[data-account-password-form]"))) {
        event.preventDefault();
        event.stopImmediatePropagation();
      }
    } else if (dlg.matches("[data-account-delete-dialog]")) {
      if (isBusy(dlg.querySelector("[data-account-delete-form]"))) {
        event.preventDefault();
        event.stopImmediatePropagation();
      }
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
    if (form && !isBusy(form) && isDirty(form)) {
      event.preventDefault();
      event.returnValue = "";
    }
  });
})();
