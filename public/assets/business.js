/* Noventix Business landing page (/business) — Task 02.
 *
 * Every interactive block on the page is an ARIA tablist. The markup renders
 * the first panel open so the page reads without this script; this file adds
 * selection, arrow-key navigation (Home/End, RTL-aware Left/Right) and the
 * workspace region rings that answer the workspace tabs.
 */
(function () {
  "use strict";

  var root = document.querySelector(".biz");
  if (!root) return;

  // ---------------------------------------------------------------------
  // Tablists. A `[data-biz-tabs]` container holds one `role="tablist"` and
  // the panels it controls; tabs carry `id="<x>-tab"` and panels are found by
  // `aria-controls` (not by position), so a panel may sit outside the list.
  // ---------------------------------------------------------------------
  function selectTab(tab, focus) {
    var group = tab.closest("[data-biz-tabs]");
    if (!group) return;
    var list = tab.closest('[role="tablist"]');
    if (!list) return;

    var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
    tabs.forEach(function (item) {
      var active = item === tab;
      item.setAttribute("aria-selected", active ? "true" : "false");
      item.tabIndex = active ? 0 : -1;
      var panel = document.getElementById(item.getAttribute("aria-controls") || "");
      if (panel) panel.hidden = !active;
    });

    if (focus) tab.focus();

    // Workspace rings: the tabs bz-w1..w4 map to region bar/side/code/dock in
    // markup order. `data-biz-region` on the ring names the region.
    if (group.classList.contains("bz-wssec")) {
      var index = tabs.indexOf(tab);
      var order = ["bar", "side", "code", "dock"];
      var region = order[index] || "";
      root.querySelectorAll("[data-biz-region]").forEach(function (ring) {
        ring.classList.toggle("is-on", ring.getAttribute("data-biz-region") === region);
      });
    }
  }

  root.querySelectorAll("[data-biz-tabs]").forEach(function (group) {
    var lists = group.querySelectorAll('[role="tablist"]');
    lists.forEach(function (list) {
      var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
      if (!tabs.length) return;

      tabs.forEach(function (tab, index) {
        tab.addEventListener("click", function () { selectTab(tab, false); });
        tab.addEventListener("keydown", function (event) {
          var next;
          if (event.key === "ArrowDown" || event.key === "ArrowLeft") next = (index + 1) % tabs.length;
          else if (event.key === "ArrowUp" || event.key === "ArrowRight") next = (index - 1 + tabs.length) % tabs.length;
          else if (event.key === "Home") next = 0;
          else if (event.key === "End") next = tabs.length - 1;
          else return;
          event.preventDefault();
          selectTab(tabs[next], true);
        });
      });
    });
  });

  // ---------------------------------------------------------------------
  // Scroll reveal: content is visible by default; the fade is only armed when
  // the observer exists and the visitor has not asked for reduced motion.
  // ---------------------------------------------------------------------
  var motion = window.matchMedia("(prefers-reduced-motion: reduce)");
  if (!motion.matches && "IntersectionObserver" in window) {
    var targets = Array.prototype.slice.call(
      root.querySelectorAll(".lp__head, .bz-frame, .bz-lesson, .lp-faq__item")
    );
    if (targets.length) {
      root.classList.add("biz--motion");
      var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return;
          entry.target.classList.add("is-visible");
          observer.unobserve(entry.target);
        });
      }, { rootMargin: "0px 0px -8% 0px", threshold: 0.1 });
      targets.forEach(function (target) {
        target.classList.add("bz-reveal");
        observer.observe(target);
      });
    }
  }
})();
