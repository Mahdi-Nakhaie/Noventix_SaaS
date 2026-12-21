(function () {
  "use strict";

  // One dialog for every delete control in the community: the feed card, the
  // post page and the member's panel list. The trigger carries the post id,
  // the return path and where the removed card lives; the dialog's form posts
  // to the same endpoint the no-script confirmation page uses. With fetch the
  // post leaves in place; without it the form posts and redirects.
  var reduceMotion = window.matchMedia ? window.matchMedia("(prefers-reduced-motion: reduce)") : { matches: false };
  var toastTimer = null;

  function dialog() {
    return document.querySelector("[data-cp-delete-dialog]");
  }

  function fa(n) {
    return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; });
  }

  function say(text, isError) {
    var toast = document.querySelector("[data-cp-delete-toast]");
    if (!toast) {
      toast = document.createElement("div");
      toast.className = "cp-del-toast";
      toast.setAttribute("data-cp-delete-toast", "");
      toast.setAttribute("role", "status");
      toast.setAttribute("aria-live", "polite");
      document.body.appendChild(toast);
    }
    toast.textContent = text;
    toast.classList.toggle("is-error", !!isError);
    toast.hidden = false;
    toast.classList.remove("is-leaving");
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(function () {
      toast.classList.add("is-leaving");
      window.setTimeout(function () {
        toast.hidden = true;
        toast.classList.remove("is-leaving");
      }, reduceMotion.matches ? 0 : 220);
    }, 3600);
  }

  function fill(card, trigger) {
    var form = card.querySelector("form[data-cp-delete-form]") || card.querySelector("form");
    if (!form) return false;
    var id = trigger.getAttribute("data-post-id") || "";
    if (!id) return false;
    var idField = form.querySelector("input[name=post_id]");
    if (idField) idField.value = id;
    var ret = trigger.getAttribute("data-return-to");
    if (ret) {
      var retField = form.querySelector("input[name=return_to]");
      if (retField) retField.value = ret;
    }
    var err = form.querySelector("[data-cp-delete-error]");
    if (err) err.textContent = "";
    card.setAttribute("data-delete-scope", trigger.getAttribute("data-delete-scope") || "");
    card.removeAttribute("data-delete-submitting");
    card.classList.remove("is-closing");
    return true;
  }

  function close(card) {
    if (!card || !card.open) return;
    if (reduceMotion.matches || card.getAttribute("data-delete-submitting") === "1") {
      card.close();
      return;
    }
    card.classList.add("is-closing");
    window.setTimeout(function () {
      card.classList.remove("is-closing");
      if (card.open) card.close();
    }, 180);
  }

  document.addEventListener("click", function (event) {
    var trigger = event.target.closest("[data-cp-delete-open]");
    if (trigger) {
      var card = dialog();
      if (card && typeof card.showModal === "function" && fill(card, trigger)) {
        event.preventDefault();
        event.stopPropagation();
        card.showModal();
        var cancel = card.querySelector("[data-cp-delete-cancel]");
        if (cancel) cancel.focus();
      }
      return;
    }
    var cancelButton = event.target.closest("[data-cp-delete-cancel]");
    if (cancelButton) {
      close(cancelButton.closest("dialog"));
      return;
    }
    // A click on the backdrop closes the card, the same as Escape.
    var backdrop = event.target.closest("[data-cp-delete-dialog]");
    if (backdrop && event.target === backdrop) close(backdrop);
  });

  document.addEventListener("submit", function (event) {
    var form = event.target.closest ? event.target.closest("form[data-cp-delete-form]") : null;
    if (!form) return;
    var card = form.closest("dialog");
    if (!card) return;
    if (card.getAttribute("data-delete-submitting") === "1") {
      event.preventDefault();
      return;
    }
    if (!window.fetch || !window.FormData) return;
    event.preventDefault();
    card.setAttribute("data-delete-submitting", "1");
    var submit = form.querySelector("[data-cp-delete-confirm]");
    var label = submit ? submit.textContent : "";
    if (submit) {
      submit.disabled = true;
      submit.textContent = "در حال حذف…";
    }
    var errorSlot = form.querySelector("[data-cp-delete-error]");
    if (errorSlot) errorSlot.textContent = "";
    var scope = card.getAttribute("data-delete-scope") || "";
    var postId = (form.querySelector("input[name=post_id]") || {}).value || "";
    var returnTo = (form.querySelector("input[name=return_to]") || {}).value || "community/feed";

    fetch(form.action, {
      method: "POST",
      credentials: "same-origin",
      headers: { "X-Requested-With": "community-delete" },
      body: new FormData(form)
    })
      .then(function (response) {
        return response.json().catch(function () { return { ok: false, error: "پاسخ سرور خوانده نشد." }; })
          .then(function (json) {
            if (!response.ok || !json.ok) throw new Error(json.error || "حذف پست انجام نشد.");
            return json;
          });
      })
      .then(function () {
        card.removeAttribute("data-delete-submitting");
        if (submit) {
          submit.disabled = false;
          submit.textContent = label;
        }
        card.classList.add("is-closing");
        window.setTimeout(function () {
          if (card.open) card.close();
          card.classList.remove("is-closing");
          if (scope === "post") {
            window.location.assign("/" + returnTo.replace(/^\/+/, ""));
            return;
          }
          var nodes = [];
          if (postId) {
            document.querySelectorAll('[data-post-row="' + postId + '"]').forEach(function (node) {
              nodes.push(node);
            });
            document.querySelectorAll("[data-cf-post]").forEach(function (node) {
              if (node.querySelector('[data-cp-delete-open][data-post-id="' + postId + '"]')) nodes.push(node);
            });
          }
          if (!nodes.length && scope === "card") {
            var trigger = document.querySelector('[data-cp-delete-open][data-post-id="' + postId + '"]');
            var article = trigger ? trigger.closest(".cf-post") : null;
            if (article) nodes.push(article);
          }
          nodes.forEach(function (node) {
            node.classList.add("is-removing");
            window.setTimeout(function () {
              if (node.parentNode) node.parentNode.removeChild(node);
            }, reduceMotion.matches ? 0 : 260);
          });
          // Keep the panel count honest when a row leaves the list.
          var count = document.querySelector(".pn-community__count");
          if (count && nodes.length) {
            var digits = count.textContent.replace(/[۰-۹]/g, function (d) {
              return String("۰۱۲۳۴۵۶۷۸۹".indexOf(d));
            });
            var n = parseInt(digits, 10);
            if (!isNaN(n) && n > 0) count.textContent = fa(n - 1) + " پست";
          }
          say("پست از انجمن حذف شد.");
        }, reduceMotion.matches ? 0 : 200);
      })
      .catch(function (error) {
        card.removeAttribute("data-delete-submitting");
        if (submit) {
          submit.disabled = false;
          submit.textContent = label;
        }
        if (errorSlot) errorSlot.textContent = error.message || "حذف پست انجام نشد.";
      });
  });

  // Escape closes the card through the native dialog; clear the closing state
  // so the next open animates from the start.
  document.addEventListener("close", function (event) {
    var card = event.target;
    if (card && card.hasAttribute && card.hasAttribute("data-cp-delete-dialog")) card.classList.remove("is-closing");
  }, true);
})();
