(function () {
  "use strict";

  // Every popup in the site leaves the same way it arrives: the stylesheet
  // (dialog-motion.css) plays the arrival on its own, and this script buys the
  // departure. A dialog stays open for one short beat with .is-closing on it,
  // then closes for real — same 180ms spring the delete-post dialog uses.
  //
  // close(), Escape (cancel) and the submit of a method="dialog" form are the
  // three ways a native <dialog> leaves, so all three are routed through one
  // animated close. With prefers-reduced-motion, or without a real
  // <dialog> implementation, everything closes at once as before.
  var proto = window.HTMLDialogElement && window.HTMLDialogElement.prototype;
  if (!proto || typeof proto.close !== "function" || proto.__nxMotion) return;
  proto.__nxMotion = true;

  var nativeClose = proto.close;
  var nativeShowModal = proto.showModal;
  var reduceQuery = window.matchMedia ? window.matchMedia("(prefers-reduced-motion: reduce)") : null;
  var OUT_MS = 180;

  function reduced() {
    return !!(reduceQuery && reduceQuery.matches);
  }

  function closeNative(dialog) {
    nativeClose.call(dialog);
  }

  function clearClosing(dialog) {
    dialog.removeAttribute("data-nx-closing");
    dialog.classList.remove("is-closing");
  }

  // close() plays the exit first and closes for real after the motion. While
  // the exit is running, another close() is ignored instead of restarting it.
  proto.close = function (returnValue) {
    var dialog = this;
    if (dialog.getAttribute("data-nx-closing") === "1") return;
    if (!dialog.open) {
      if (returnValue === undefined) nativeClose.call(dialog);
      else nativeClose.call(dialog, returnValue);
      return;
    }
    // returnValue is set straight away, like the native close() does, so a
    // reader can inspect it before the close event arrives.
    if (returnValue !== undefined) dialog.returnValue = String(returnValue);
    if (reduced()) {
      clearClosing(dialog);
      closeNative(dialog);
      return;
    }
    dialog.setAttribute("data-nx-closing", "1");
    dialog.classList.add("is-closing");
    window.setTimeout(function () {
      if (dialog.getAttribute("data-nx-closing") !== "1") return;
      clearClosing(dialog);
      if (dialog.open) closeNative(dialog);
    }, OUT_MS);
  };

  // Reopening while the exit is still playing cancels the exit and keeps the
  // dialog, rather than throwing "already open".
  proto.showModal = function () {
    if (this.getAttribute("data-nx-closing") === "1") {
      clearClosing(this);
      if (this.open) return;
    }
    return nativeShowModal.apply(this, arguments);
  };

  // Escape: let the browser raise cancel, but hold the close long enough for
  // the exit motion to play.
  document.addEventListener("cancel", function (event) {
    var dialog = event.target;
    if (!dialog || dialog.tagName !== "DIALOG" || reduced()) return;
    event.preventDefault();
    dialog.close();
  }, true);

  // A submit of <form method="dialog"> normally closes the dialog itself; send
  // it through the same animated close and keep the submitter's value as the
  // dialog's returnValue.
  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form || form.tagName !== "FORM" || reduced()) return;
    if ((form.getAttribute("method") || "").toLowerCase() !== "dialog") return;
    var dialog = form.closest ? form.closest("dialog") : null;
    if (!dialog || !dialog.open) return;
    event.preventDefault();
    var submitter = event.submitter || null;
    var value = submitter && submitter.value !== undefined ? submitter.value : undefined;
    dialog.close(value);
  }, true);

  // If a dialog leaves by any other road, clear the exit state so the next
  // opening starts from a clean arrival.
  document.addEventListener("close", function (event) {
    var dialog = event.target;
    if (dialog && dialog.tagName === "DIALOG") clearClosing(dialog);
  }, true);
})();
