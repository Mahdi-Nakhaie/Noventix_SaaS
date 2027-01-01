/* Noventix Business pricing calculator (/business/pricing) — Task 04.
 *
 * Asks /api/pricing/quote for the price of the selected Pro configuration.
 * That endpoint wraps src/b2b_pricing.php, so this file computes and formats
 * no price rule of its own: it sends the four selection fields and prints the
 * figures the server returns. The default breakdown is rendered server-side,
 * so the page reads without this script. When the selection is invalid or the
 * request fails, the old figures are replaced with "—" and an alert explains
 * why, so an unconfirmed amount is never shown as the final price.
 */
(function () {
  "use strict";

  var form = document.querySelector("[data-bz-calc-form]");
  if (!form || typeof window.fetch !== "function") return;

  var summary = form.querySelector("[data-bz-calc-summary]");
  var alertBox = form.querySelector("[data-bz-calc-alert]");
  var outputs = {};
  Array.prototype.forEach.call(form.querySelectorAll("[data-bz-calc-out]"), function (el) {
    outputs[el.getAttribute("data-bz-calc-out")] = el;
  });
  var errors = {};
  Array.prototype.forEach.call(form.querySelectorAll("[data-bz-calc-error]"), function (el) {
    errors[el.getAttribute("data-bz-calc-error")] = el;
  });

  var VALUE_KEYS = ["base", "extra_employees", "extra_managers", "storage", "subtotal", "discount", "payable", "monthly_equivalent"];
  var DETAIL_KEYS = ["extra_employees_detail", "extra_managers_detail", "storage_detail", "subtotal_detail", "discount_detail"];

  var FA_DIGITS = "۰۱۲۳۴۵۶۷۸۹";
  function fa(value) {
    return String(value).replace(/[0-9]/g, function (digit) { return FA_DIGITS.charAt(Number(digit)); });
  }
  function toman(amount) {
    var digits = String(Math.abs(amount)).replace(/\B(?=(\d{3})+(?!\d))/g, "٬");
    return fa(digits) + " تومان";
  }
  function set(key, text) {
    if (outputs[key]) outputs[key].textContent = text;
  }

  function busy(state) {
    if (summary) summary.setAttribute("aria-busy", state ? "true" : "false");
  }

  function clearErrors() {
    Object.keys(errors).forEach(function (field) {
      errors[field].hidden = true;
      errors[field].textContent = "";
    });
    Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid="true"]'), function (el) {
      el.removeAttribute("aria-invalid");
    });
  }

  function clearAlert() {
    if (!alertBox) return;
    alertBox.hidden = true;
    alertBox.textContent = "";
  }

  function showAlert(message) {
    if (!alertBox) return;
    alertBox.textContent = message;
    alertBox.hidden = false;
  }

  function fieldMessage(field) {
    if (field === "employees" || field === "managers") {
      var input = form.querySelector('input[name="' + field + '"]');
      var noun = field === "employees" ? "کارکنان" : "مدیران";
      var unit = field === "employees" ? "نفر" : "مدیر";
      if (!input || (input.value || "").trim() === "") return "تعداد " + noun + " را وارد کنید.";
      return "تعداد " + noun + " باید بین " + fa(input.min) + " تا " + fa(input.max) + " " + unit + " باشد.";
    }
    if (field === "storage_gb") return "یکی از بسته‌های فضای ذخیره‌سازی موجود را انتخاب کنید.";
    if (field === "billing_period") return "یکی از دوره‌های پرداخت موجود را انتخاب کنید.";
    return "مقدار واردشده معتبر نیست.";
  }

  function showFieldErrors(fields) {
    clearErrors();
    var known = false;
    Object.keys(fields).forEach(function (field) {
      if (!errors[field]) return;
      known = true;
      errors[field].textContent = fieldMessage(field);
      errors[field].hidden = false;
      Array.prototype.forEach.call(form.querySelectorAll('[name="' + field + '"]'), function (el) {
        el.setAttribute("aria-invalid", "true");
      });
    });
    return known;
  }

  function unconfirm() {
    VALUE_KEYS.forEach(function (key) { set(key, "—"); });
    DETAIL_KEYS.forEach(function (key) { set(key, ""); });
    if (summary) summary.setAttribute("data-state", "unconfirmed");
  }

  function applyQuote(quote) {
    var breakdown = quote.monthly_breakdown || {};
    var base = breakdown.base || {};
    var extraEmployees = breakdown.extra_employees || {};
    var extraManagers = breakdown.extra_managers || {};
    var storage = breakdown.storage || {};
    var checkedPeriod = form.querySelector('input[name="billing_period"]:checked');

    set("base", toman(Number(base.amount_toman) || 0));
    set("extra_employees", Number(extraEmployees.amount_toman) > 0 ? toman(Number(extraEmployees.amount_toman)) : "ندارد");
    set("extra_employees_detail", Number(extraEmployees.quantity) > 0
      ? fa(extraEmployees.quantity) + " نفر × " + toman(Number(extraEmployees.unit_toman))
      : "بدون کارمند اضافه");
    set("extra_managers", Number(extraManagers.amount_toman) > 0 ? toman(Number(extraManagers.amount_toman)) : "ندارد");
    set("extra_managers_detail", Number(extraManagers.quantity) > 0
      ? fa(extraManagers.quantity) + " مدیر × " + toman(Number(extraManagers.unit_toman))
      : "بدون مدیر اضافه");
    set("storage", Number(storage.amount_toman) > 0 ? toman(Number(storage.amount_toman)) : "شامل پلن");
    set("storage_detail", fa(Number(storage.storage_gb)) + " گیگابایت · " + (Number(storage.amount_toman) === 0 ? "شامل ظرفیت پایه" : "افزودنی ماهانه"));
    set("subtotal", toman(Number(quote.subtotal_toman) || 0));
    set("subtotal_detail", "برای " + fa(Number(quote.months)) + " ماه");
    set("discount", Number(quote.discount_toman) > 0 ? "− " + toman(Number(quote.discount_toman)) : "ندارد");
    set("discount_detail", Number(quote.discount_percent) > 0 ? fa(Number(quote.discount_percent)) + "٪ تخفیف" : "بدون تخفیف");
    set("period_label", checkedPeriod ? (checkedPeriod.getAttribute("data-bz-calc-period-label") || "") : "");
    set("payable", toman(Number(quote.payable_toman) || 0));
    set("monthly_equivalent", toman(Number(quote.monthly_equivalent_toman) || 0));

    if (summary) summary.removeAttribute("data-state");
    clearErrors();
    clearAlert();
    busy(false);
  }

  function queryString() {
    var pairs = [];
    Array.prototype.forEach.call(form.querySelectorAll("[data-bz-calc-input]"), function (el) {
      if (el.type === "radio" && !el.checked) return;
      var value = el.type === "radio" ? el.value : (el.value || "").trim();
      pairs.push(encodeURIComponent(el.name) + "=" + encodeURIComponent(value));
    });
    return pairs.join("&");
  }

  var timer = null;
  var controller = null;
  var sequence = 0;

  function request() {
    timer = null;
    if (controller && typeof controller.abort === "function") controller.abort();
    controller = typeof window.AbortController === "function" ? new window.AbortController() : null;
    var mine = ++sequence;
    var action = form.getAttribute("action") || "/api/pricing/quote";
    var url = action + (action.indexOf("?") === -1 ? "?" : "&") + queryString();
    var options = { headers: { Accept: "application/json" }, credentials: "same-origin" };
    if (controller) options.signal = controller.signal;
    busy(true);

    fetch(url, options)
      .then(function (response) {
        return response.json().then(
          function (payload) { return { status: response.status, payload: payload }; },
          function () { return { status: response.status, payload: null }; }
        );
      })
      .then(function (result) {
        if (mine !== sequence) return;
        var payload = result.payload;
        if (payload && payload.ok === true && payload.quote) {
          applyQuote(payload.quote);
          return;
        }
        var fields = payload && payload.error && payload.error.fields && typeof payload.error.fields === "object" ? payload.error.fields : {};
        var hadFields = showFieldErrors(fields);
        unconfirm();
        if (hadFields && result.status === 422) {
          showAlert("برای این ترکیب قیمتی محاسبه نشد؛ ورودی‌های مشخص‌شده را اصلاح کنید.");
        } else {
          showAlert("محاسبهٔ قیمت ممکن نشد؛ مبلغ نمایش‌داده‌شده تأیید نشده است.");
        }
        busy(false);
      })
      .catch(function (error) {
        if (error && error.name === "AbortError") return;
        if (mine !== sequence) return;
        clearErrors();
        unconfirm();
        showAlert("ارتباط با سرور برقرار نشد؛ مبلغ نمایش‌داده‌شده تأیید نشده است. دوباره تلاش کنید.");
        busy(false);
      });
  }

  function schedule() {
    if (timer !== null) clearTimeout(timer);
    timer = setTimeout(request, 140);
  }

  form.addEventListener("input", schedule);
  form.addEventListener("change", schedule);
  form.addEventListener("submit", function (event) { event.preventDefault(); });
})();
