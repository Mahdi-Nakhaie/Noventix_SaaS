(function () {
  "use strict";

  // The clear-basket button opens the same confirmation card the community
  // uses for deleting a post: a native <dialog> dressed in community-delete.css
  // and animated by dialog-motion.js (the spring arrival on the element, the
  // drop-away on .is-closing when it leaves). This script only opens it and
  // routes cancel, backdrop and confirm through the dialog's own close(), so
  // the exit motion always plays. The form inside posts cart/clear with its
  // CSRF token; without the script the button does nothing and no data is lost.
  function dialog() {
    return document.querySelector("[data-cart-clear-dialog]");
  }

  function close(card) {
    if (!card || !card.open) return;
    card.close();
  }

  document.addEventListener("click", function (event) {
    var trigger = event.target.closest("[data-cart-clear-open]");
    if (trigger) {
      var card = dialog();
      if (card && typeof card.showModal === "function") {
        event.preventDefault();
        card.classList.remove("is-closing");
        card.removeAttribute("data-nx-closing");
        if (card.open) return;
        card.showModal();
        var cancel = card.querySelector("[data-cart-clear-cancel]");
        if (cancel) cancel.focus();
      }
      return;
    }

    var cancelButton = event.target.closest("[data-cart-clear-cancel]");
    if (cancelButton) {
      close(cancelButton.closest("dialog"));
      return;
    }

    // A click on the backdrop closes the card, the same as Escape.
    var backdrop = event.target.closest("[data-cart-clear-dialog]");
    if (backdrop && event.target === backdrop) close(backdrop);
  });
})();
