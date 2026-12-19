(function () {
  "use strict";

  // Progressive enhancement for the redesigned skill profile (/member/{id}).
  // Every piece of content is in the markup already: without this script the
  // code window shows finished code and every card stays visible. The script
  // only adds the typing effect, the copy button and the scroll-in reveals.
  var page = document.querySelector(".sp-page");
  if (!page) return;

  var motion = window.matchMedia("(prefers-reduced-motion: reduce)");
  var code = page.querySelector("[data-sp-type]");
  var block = code ? code.closest(".sp-code") : null;

  // The highlighted lines are separate blocks, so textContent of the whole
  // pre would glue them together. Join the lines with real newlines instead.
  function codeText() {
    if (!code) return "";
    var lines = code.querySelectorAll(".sp-code__line");
    var out = [];
    lines.forEach(function (line) { out.push(line.textContent || ""); });
    return out.join("\n");
  }

  // ---------------------------------------------------------------------
  // Copy button: same behaviour as the home page's code window, with the
  // silent textarea fallback when the Clipboard API is unavailable.
  // ---------------------------------------------------------------------
  var copy = page.querySelector("[data-sp-copy]");
  if (copy) {
    copy.addEventListener("click", function () {
      var text = codeText();
      if (!text) return;
      var original = copy.textContent;
      var done = function () {
        copy.textContent = "کپی شد";
        copy.classList.add("is-copied");
        window.setTimeout(function () {
          copy.textContent = original;
          copy.classList.remove("is-copied");
        }, 1600);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function () {});
        return;
      }
      var area = document.createElement("textarea");
      area.value = text;
      area.setAttribute("readonly", "");
      area.style.position = "fixed";
      area.style.opacity = "0";
      document.body.appendChild(area);
      area.select();
      try { document.execCommand("copy"); done(); } catch (error) {}
      document.body.removeChild(area);
    });
  }

  // ---------------------------------------------------------------------
  // Typing: once, when the code window scrolls into view. Lines keep their
  // highlighted markup and are clipped to the characters typed so far, with
  // the caret riding along at the edge, so syntax colours never flicker.
  // ---------------------------------------------------------------------
  function typeCode() {
    if (!code || motion.matches) return;
    var lines = code.querySelectorAll(".sp-code__line");
    if (!lines.length) return;

    var lengths = [];
    lines.forEach(function (line) {
      lengths.push((line.textContent || "").length);
      line.style.clipPath = "inset(-6px 100% -6px -6px)";
    });
    if (block) block.classList.add("is-typing");

    var caret = document.createElement("span");
    caret.className = "sp-code__caret";
    caret.setAttribute("aria-hidden", "true");
    lines[0].appendChild(caret);

    var lineIndex = 0;
    var charIndex = 0;
    var speed = 14; // ms per character
    var current = lines[0];

    function paint() {
      // 1ch in a monospace body is one character; inset() clips from the left.
      current.style.clipPath = "inset(-6px " + (100 - charIndex / Math.max(lengths[lineIndex], 1) * 100) + "% -6px -6px)";
    }

    function step() {
      if (lineIndex >= lines.length) {
        caret.remove();
        if (block) block.classList.remove("is-typing");
        return;
      }
      var target = lengths[lineIndex];
      if (target === 0) {
        // Empty line: drop the clip and move on quickly.
        current.style.clipPath = "none";
        lineIndex += 1;
        if (lines[lineIndex]) { current = lines[lineIndex]; current.appendChild(caret); }
        window.setTimeout(step, 120);
        return;
      }
      charIndex += 1;
      paint();
      if (charIndex >= target) {
        current.style.clipPath = "none";
        lineIndex += 1;
        charIndex = 0;
        if (lines[lineIndex]) {
          current = lines[lineIndex];
          current.appendChild(caret);
        }
        window.setTimeout(step, 140);
        return;
      }
      window.setTimeout(step, speed);
    }

    window.setTimeout(function () { charIndex = 0; step(); }, 380);
  }

  if (block && !motion.matches && "IntersectionObserver" in window) {
    var codeObserver = new IntersectionObserver(function (entries) {
      if (!entries[0].isIntersecting) return;
      codeObserver.disconnect();
      // Hide the first line only now that the block is in view; the rest stay
      // visible, so the editor is never blank while the page loads.
      var firstLine = block.querySelector(".sp-code__line");
      if (firstLine) firstLine.style.clipPath = "inset(-6px 100% -6px -6px)";
      typeCode();
    }, { threshold: 0.35 });
    codeObserver.observe(block);
  }

  // ---------------------------------------------------------------------
  // Reveal: cards rise in once as they enter the viewport. The hidden start
  // state is scoped to .sp-motion, added here only when the observer exists
  // and motion is welcome, so no-JS and reduced-motion visitors see it all.
  // ---------------------------------------------------------------------
  if (!motion.matches && "IntersectionObserver" in window) {
    var items = page.querySelectorAll("[data-sp-reveal]");
    if (items.length) {
      page.classList.add("sp-motion");
      var revealObserver = new IntersectionObserver(function (entries, observer) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return;
          entry.target.classList.add("is-in");
          observer.unobserve(entry.target);
        });
      }, { threshold: 0.12, rootMargin: "0px 0px -40px 0px" });
      items.forEach(function (item, index) {
        item.style.setProperty("--sp-i", String(index % 4));
        revealObserver.observe(item);
      });
    }
  }
})();
