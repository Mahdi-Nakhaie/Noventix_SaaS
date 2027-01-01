/* Noventix B2B organization panel shell — Task 07-B.
   Independent of panel.js and admin.js. Only two behaviours live here:
   the mobile sidebar drawer and closing the native user menu on an outside
   click or Escape. Without this file the page still renders and reads; the
   stylesheet falls back to an inline sidebar on small screens. */
(function () {
  'use strict';

  var toggle = document.querySelector('[data-b2b-drawer-toggle]');
  var sidebar = document.getElementById('b2b-sidebar');
  var scrim = document.querySelector('[data-b2b-drawer-close]');
  var mobile = window.matchMedia('(max-width:767.98px)');

  function setDrawer(open) {
    if (!toggle || !sidebar) return;
    document.body.classList.toggle('b2b-nav-open', open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    toggle.setAttribute('aria-label', open ? 'بستن منو' : 'باز کردن منو');
    if (scrim) scrim.hidden = !open;
    if (open) {
      var first = sidebar.querySelector('a,button');
      if (first) first.focus();
    } else if (sidebar.contains(document.activeElement)) {
      toggle.focus();
    }
  }

  if (toggle && sidebar) {
    toggle.addEventListener('click', function () {
      setDrawer(!document.body.classList.contains('b2b-nav-open'));
    });
    if (scrim) scrim.addEventListener('click', function () { setDrawer(false); });
    sidebar.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && document.body.classList.contains('b2b-nav-open')) {
        event.preventDefault();
        setDrawer(false);
      }
    });
    var onBreakpoint = function () {
      if (!mobile.matches && document.body.classList.contains('b2b-nav-open')) setDrawer(false);
    };
    if (mobile.addEventListener) mobile.addEventListener('change', onBreakpoint);
    else if (mobile.addListener) mobile.addListener(onBreakpoint);
  }

  var menus = document.querySelectorAll('[data-b2b-usermenu]');
  Array.prototype.forEach.call(menus, function (menu) {
    document.addEventListener('click', function (event) {
      if (menu.open && !menu.contains(event.target)) menu.open = false;
    });
    menu.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape' || !menu.open) return;
      event.preventDefault();
      menu.open = false;
      var summary = menu.querySelector('summary');
      if (summary) summary.focus();
    });
  });
})();

/* Noventix B2B organization learning report — Task 07-E-3.
   Reads the existing read-only report endpoint for the organization that the
   server rendered into data-endpoint. No aggregation happens here: the six
   totals (including the average progress and completion rate) are printed
   exactly as the backend computed them, and only through text nodes. The
   learners array is never read or displayed. */
(function () {
  'use strict';

  var panel = document.querySelector('[data-b2b-learning]');
  if (!panel) return;
  var endpoint = panel.getAttribute('data-endpoint') || '';
  if (!/^\/api\/b2b\/organizations\/[1-9][0-9]{0,17}\/learning\/report$/.test(endpoint)) {
    renderError('report');
    return;
  }

  var numberFormat = null;
  try { numberFormat = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 }); } catch (error) { numberFormat = null; }

  function toNumber(value) {
    var number = typeof value === 'number' ? value : Number(value);
    return isFinite(number) ? number : 0;
  }
  function countText(value) {
    var rounded = Math.max(0, Math.round(toNumber(value)));
    return numberFormat ? numberFormat.format(rounded) : String(rounded);
  }
  function percentText(value) {
    var rounded = Math.round(Math.max(0, Math.min(100, toNumber(value))) * 100) / 100;
    return (numberFormat ? numberFormat.format(rounded) : String(rounded)) + '٪';
  }
  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }
  function progressBar(label, value) {
    var clamped = Math.max(0, Math.min(100, toNumber(value)));
    var track = el('div', 'nv-progress b2b-learning__progress');
    track.setAttribute('role', 'img');
    track.setAttribute('aria-label', label + ': ' + percentText(clamped));
    var bar = el('span', 'nv-progress__bar');
    bar.style.width = clamped + '%';
    track.appendChild(bar);
    return track;
  }
  function metricCard(label, valueText, note, bar) {
    var card = el('div', 'nv-metric');
    card.appendChild(el('span', 'nv-metric__label', label));
    card.appendChild(el('span', 'nv-metric__value', valueText));
    if (bar) card.appendChild(bar);
    if (note) card.appendChild(el('span', 'nv-metric__note', note));
    return card;
  }
  function clearPanel() {
    while (panel.firstChild) panel.removeChild(panel.firstChild);
    panel.setAttribute('aria-busy', 'false');
  }

  function renderLoading() {
    clearPanel();
    panel.setAttribute('aria-busy', 'true');
    var state = el('div', 'b2b-learning__state');
    state.setAttribute('role', 'status');
    var grid = el('div', 'nv-grid-auto b2b-metrics');
    grid.setAttribute('aria-hidden', 'true');
    for (var i = 0; i < 6; i++) {
      var skeleton = el('div', 'nv-metric b2b-learning__skeleton');
      skeleton.appendChild(el('span', 'nv-skeleton nv-skeleton--text b2b-learning__skeleton-line'));
      skeleton.appendChild(el('span', 'nv-skeleton nv-skeleton--title b2b-learning__skeleton-value'));
      grid.appendChild(skeleton);
    }
    state.appendChild(grid);
    state.appendChild(el('p', 'b2b-learning__state-text', 'در حال دریافت گزارش یادگیری سازمان…'));
    panel.appendChild(state);
  }

  function renderError(kind) {
    clearPanel();
    var box = el('div', 'b2b-learning__error');
    var alert = el('div', 'nv-alert nv-alert--' + (kind === 'report' ? 'danger' : 'warning'));
    alert.setAttribute('role', 'alert');
    var message = 'دریافت گزارش یادگیری سازمان ممکن نشد. لطفاً دوباره تلاش کنید.';
    if (kind === 'access') message = 'شما به گزارش یادگیری این سازمان دسترسی ندارید.';
    if (kind === 'auth') message = 'نشست شما معتبر نیست؛ دوباره وارد حساب شوید.';
    alert.appendChild(el('span', '', message));
    box.appendChild(alert);
    if (kind === 'report') {
      var retry = el('button', 'nv-btn nv-btn--secondary b2b-learning__retry', 'تلاش دوباره');
      retry.type = 'button';
      retry.addEventListener('click', load);
      box.appendChild(retry);
    }
    panel.appendChild(box);
  }

  function renderReport(totals) {
    clearPanel();
    var activities = toNumber(totals.activities);
    var average = toNumber(totals.average_progress_percent);
    var rate = toNumber(totals.completion_rate_percent);
    var grid = el('div', 'nv-grid-auto b2b-metrics');
    grid.appendChild(metricCard('تعداد کل فعالیت‌های آموزشی سازمان', countText(activities), 'فعالیت‌های ثبت‌شده با منشأ معتبر سازمانی'));
    grid.appendChild(metricCard('کارکنان دارای فعالیت آموزشی', countText(totals.learners), 'کارکنان با حداقل یک فعالیت آموزشی'));
    grid.appendChild(metricCard('فعالیت‌های تکمیل‌شده', countText(totals.completed_activities), 'فعالیت‌های آموزشی با وضعیت تکمیل'));
    grid.appendChild(metricCard('کارکنان دارای فعالیت تکمیل‌شده', countText(totals.completed_learners), 'کارکنان با حداقل یک فعالیت تکمیل‌شده'));
    grid.appendChild(metricCard('میانگین پیشرفت', percentText(average), null, progressBar('میانگین پیشرفت', average)));
    grid.appendChild(metricCard('نرخ تکمیل', percentText(rate), null, progressBar('نرخ تکمیل', rate)));
    panel.appendChild(grid);
    if (activities === 0) {
      var empty = el('div', 'nv-empty b2b-overview__empty');
      empty.appendChild(el('p', 'nv-empty__title', 'هنوز فعالیت آموزشی سازمانی ثبت نشده است'));
      empty.appendChild(el('p', 'nv-empty__body', 'پس از ثبت اولین فعالیت یادگیری با منشأ سازمان، شاخص‌های پیشرفت و تکمیل اینجا نمایش داده می‌شوند.'));
      panel.appendChild(empty);
    }
  }

  var requestId = 0;
  function load() {
    var current = ++requestId;
    renderLoading();
    if (typeof window.fetch !== 'function') {
      renderError('report');
      return;
    }
    window.fetch(endpoint, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) {
        if (current !== requestId) return null;
        if (response.status === 401) { renderError('auth'); return null; }
        if (response.status === 403) { renderError('access'); return null; }
        if (!response.ok) { renderError('report'); return null; }
        return response.json();
      })
      .then(function (payload) {
        if (!payload || current !== requestId) return;
        if (payload.ok !== true || !payload.data || !payload.data.totals) { renderError('report'); return; }
        renderReport(payload.data.totals);
      })
      .catch(function () {
        if (current === requestId) renderError('report');
      });
  }

  load();
})();

/* Noventix B2B employee learning dashboard — Task 07-F.
   Reads the self-scoped learning/me endpoint for the organization rendered
   into data-endpoint. No aggregation or personal B2C data happens here: the
   server already limited events to the signed-in employee's own validated
   membership, and every value is inserted through text nodes. */
(function () {
  'use strict';

  var panel = document.querySelector('[data-b2b-employee]');
  if (!panel) return;
  var endpoint = panel.getAttribute('data-endpoint') || '';
  if (!/^\/api\/b2b\/organizations\/[1-9][0-9]{0,17}\/learning\/me$/.test(endpoint)) {
    renderError('dashboard');
    return;
  }

  var numberFormat = null;
  try { numberFormat = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 }); } catch (error) { numberFormat = null; }

  function toNumber(value) {
    var number = typeof value === 'number' ? value : Number(value);
    return isFinite(number) ? number : 0;
  }
  function countText(value) {
    var rounded = Math.max(0, Math.round(toNumber(value)));
    return numberFormat ? numberFormat.format(rounded) : String(rounded);
  }
  function percentText(value) {
    var rounded = Math.round(Math.max(0, Math.min(100, toNumber(value))) * 100) / 100;
    return (numberFormat ? numberFormat.format(rounded) : String(rounded)) + '٪';
  }
  function dateText(raw) {
    var value = String(raw === null || raw === undefined ? '' : raw);
    if (!value) return '';
    var stamp = value.indexOf('T') === -1 ? value.replace(' ', 'T') : value;
    var date = new Date(stamp + (/[zZ]|[+-][0-9][0-9]:?[0-9][0-9]$/.test(stamp) ? '' : 'Z'));
    if (isNaN(date.getTime())) return value.slice(0, 10);
    try {
      return new Intl.DateTimeFormat('fa-IR-u-ca-persian', { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' }).format(date);
    } catch (error) {
      return value.slice(0, 10);
    }
  }
  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }
  function progressBar(label, value) {
    var clamped = Math.max(0, Math.min(100, toNumber(value)));
    var track = el('div', 'nv-progress b2b-employee__progress');
    track.setAttribute('role', 'img');
    track.setAttribute('aria-label', label + ': ' + percentText(clamped));
    var bar = el('span', 'nv-progress__bar');
    bar.style.width = clamped + '%';
    track.appendChild(bar);
    return track;
  }
  function metricCard(label, valueText, note, bar) {
    var card = el('div', 'nv-metric b2b-employee__metric');
    card.appendChild(el('span', 'nv-metric__label', label));
    card.appendChild(el('span', 'nv-metric__value', valueText));
    if (bar) card.appendChild(bar);
    if (note) card.appendChild(el('span', 'nv-metric__note', note));
    return card;
  }
  function clearPanel() {
    while (panel.firstChild) panel.removeChild(panel.firstChild);
    panel.setAttribute('aria-busy', 'false');
  }

  function renderLoading() {
    clearPanel();
    panel.setAttribute('aria-busy', 'true');
    var state = el('div', 'b2b-employee__state');
    state.setAttribute('role', 'status');
    state.appendChild(el('p', 'b2b-employee__state-text', 'در حال دریافت فعالیت‌های آموزشی شما…'));
    panel.appendChild(state);
  }

  function renderError(kind) {
    clearPanel();
    var box = el('div', 'b2b-employee__error');
    var alert = el('div', 'nv-alert nv-alert--' + (kind === 'dashboard' ? 'danger' : 'warning'));
    alert.setAttribute('role', 'alert');
    var message = 'دریافت فعالیت‌های آموزشی شما ممکن نشد. لطفاً دوباره تلاش کنید.';
    if (kind === 'access') message = 'شما به فعالیت‌های آموزشی این سازمان دسترسی ندارید.';
    if (kind === 'auth') message = 'نشست شما معتبر نیست؛ دوباره وارد حساب شوید.';
    alert.appendChild(el('span', '', message));
    box.appendChild(alert);
    if (kind === 'dashboard') {
      var retry = el('button', 'nv-btn nv-btn--secondary b2b-employee__retry', 'تلاش دوباره');
      retry.type = 'button';
      retry.addEventListener('click', load);
      box.appendChild(retry);
    }
    panel.appendChild(box);
  }

  function renderCourses(courses) {
    var card = el('div', 'b2b-employee__card');
    card.appendChild(el('h3', 'b2b-employee__card-title', 'پیشرفت دوره‌های سازمانی'));
    var list = el('ul', 'b2b-employee__courses');
    for (var i = 0; i < courses.length; i++) {
      var course = courses[i] || {};
      var item = el('li', 'b2b-employee__course');
      var head = el('div', 'b2b-employee__course-head');
      head.appendChild(el('span', 'b2b-employee__course-title', String(course.course_title || '')));
      var rate = toNumber(course.completion_rate_percent);
      head.appendChild(el('span', 'nv-badge b2b-employee__badge ' + (rate >= 100 ? 'nv-badge--success' : 'nv-badge--brand'), rate >= 100 ? 'تکمیل‌شده' : 'در حال یادگیری'));
      item.appendChild(head);
      var meta = el('p', 'b2b-employee__course-meta', 'تکمیل ' + countText(course.completed_activities) + ' از ' + countText(course.activities) + ' فعالیت');
      item.appendChild(meta);
      item.appendChild(progressBar('پیشرفت دوره ' + String(course.course_title || ''), course.average_progress_percent));
      item.appendChild(el('p', 'b2b-employee__course-rate', 'میانگین پیشرفت: ' + percentText(course.average_progress_percent)));
      list.appendChild(item);
    }
    card.appendChild(list);
    return card;
  }

  function renderTimeline(activities) {
    var card = el('div', 'b2b-employee__card');
    card.appendChild(el('h3', 'b2b-employee__card-title', 'فعالیت‌های اخیر'));
    var list = el('ol', 'b2b-employee__timeline');
    for (var i = 0; i < activities.length; i++) {
      var item = activities[i] || {};
      var row = el('li', 'b2b-employee__timeline-item');
      var dot = el('span', 'b2b-employee__timeline-dot ' + (item.completed ? 'b2b-employee__timeline-dot--done' : ''));
      dot.setAttribute('aria-hidden', 'true');
      row.appendChild(dot);
      var body = el('div', 'b2b-employee__timeline-body');
      var head = el('div', 'b2b-employee__timeline-head');
      head.appendChild(el('span', 'b2b-employee__timeline-title', String(item.lesson_title || '')));
      head.appendChild(el('span', 'nv-badge b2b-employee__badge ' + (item.completed ? 'nv-badge--success' : 'nv-badge--brand'), item.completed ? 'تکمیل‌شده' : 'در حال یادگیری'));
      body.appendChild(head);
      var course = String(item.course_title || '');
      if (course) body.appendChild(el('p', 'b2b-employee__timeline-course', course));
      var meta = el('p', 'b2b-employee__timeline-meta');
      meta.appendChild(el('span', '', 'پیشرفت ' + percentText(item.progress_percent)));
      var when = dateText(item.occurred_at);
      if (when) meta.appendChild(el('span', '', when));
      body.appendChild(meta);
      row.appendChild(body);
      list.appendChild(row);
    }
    card.appendChild(list);
    return card;
  }

  /* Task 07-G-3 — the employee's own active Professional Track and the real,
     active catalog resources the organization linked to it. `content` is
     optional so an older payload simply omits this section; every item is a
     server-resolved existing public route, and missing/archived track states
     show an honest empty state instead of invented content. */
  function renderContent(data) {
    var content = data && data.content;
    if (!content || typeof content !== 'object' || !Array.isArray(content.items)) return null;
    var state = String(content.state || '');
    var track = data.professional_track && typeof data.professional_track === 'object' ? data.professional_track : null;
    var card = el('div', 'b2b-employee__card b2b-employee__content');
    card.appendChild(el('h3', 'b2b-employee__card-title', 'محتوای یادگیری تخصص حرفه‌ای شما'));
    if (track && track.name) {
      var trackMeta = el('p', 'b2b-employee__content-track');
      trackMeta.appendChild(el('span', '', String(track.name)));
      if (track.status === 'archived') trackMeta.appendChild(el('span', 'nv-badge b2b-employee__badge nv-badge--warning', 'بایگانی‌شده'));
      card.appendChild(trackMeta);
    }
    if (state !== 'ready') {
      var empty = el('div', 'nv-empty b2b-employee__content-empty');
      if (state === 'track_archived') {
        empty.appendChild(el('p', 'nv-empty__title', 'تخصص حرفه‌ای شما بایگانی شده است'));
        empty.appendChild(el('p', 'nv-empty__body', 'برای نمایش محتوای آموزشی، مدیر سازمان باید تخصص حرفه‌ای فعالی برای شما تعیین کند.'));
      } else {
        empty.appendChild(el('p', 'nv-empty__title', 'هنوز تخصص حرفه‌ای برای شما تعیین نشده است'));
        empty.appendChild(el('p', 'nv-empty__body', 'پس از تعیین تخصص حرفه‌ای توسط مدیر سازمان، دوره‌ها و پروژه‌های مرتبط با آن در این بخش نمایش داده می‌شود.'));
      }
      card.appendChild(empty);
      return card;
    }
    var items = content.items;
    if (items.length === 0) {
      var none = el('div', 'nv-empty b2b-employee__content-empty');
      none.appendChild(el('p', 'nv-empty__title', 'هنوز محتوای آموزشی برای تخصص حرفه‌ای شما منتشر نشده است'));
      none.appendChild(el('p', 'nv-empty__body', 'دوره‌ها و پروژه‌های فعالی که سازمان به این تخصص حرفه‌ای متصل کند، اینجا نمایش داده می‌شود.'));
      card.appendChild(none);
      return card;
    }
    var list = el('ul', 'b2b-employee__content-list');
    for (var i = 0; i < items.length; i++) {
      var item = items[i] || {};
      var url = String(item.url || '');
      if (!/^\/(course\/[a-z0-9-]{2,120}|project\/[0-9]{1,9})$/.test(url)) continue;
      var row = el('li', 'b2b-employee__content-item');
      var head = el('div', 'b2b-employee__content-head');
      var link = el('a', 'b2b-employee__content-link', String(item.title || ''));
      link.href = url;
      head.appendChild(link);
      var type = String(item.resource_type || '');
      if (type === 'course' || type === 'project') {
        head.appendChild(el('span', 'nv-badge b2b-employee__badge nv-badge--brand', type === 'course' ? 'دوره' : 'پروژه'));
      }
      row.appendChild(head);
      var description = String(item.description || '');
      if (description) row.appendChild(el('p', 'b2b-employee__content-desc', description));
      list.appendChild(row);
    }
    if (list.childNodes.length === 0) return null;
    card.appendChild(list);
    return card;
  }

  /* Task 07-G-5 — professional development insights derived by the server
     from the employee's own track, the resolved catalog resources and real
     organization learning events. Optional so an older payload omits it.
     Nothing is derived or ranked in this view; every number is shown
     exactly as returned by the server and inserted through text nodes. */
  function renderDevelopment(data) {
    var dev = data && data.professional_development;
    if (!dev || typeof dev !== 'object' || typeof dev.summary !== 'object' || !Array.isArray(dev.resources)) return null;
    var state = String(dev.state || '');
    var card = el('div', 'b2b-employee__card b2b-employee__development');
    card.appendChild(el('h3', 'b2b-employee__card-title', 'پیشرفت توسعه حرفه‌ای در تخصص شما'));
    if (state === 'no_profile' || state === 'no_track') {
      var none = el('div', 'nv-empty b2b-employee__development-empty');
      none.appendChild(el('p', 'nv-empty__title', 'هنوز تخصص حرفه‌ای برای شما تعیین نشده است'));
      none.appendChild(el('p', 'nv-empty__body', 'پس از تعیین تخصص حرفه‌ای توسط مدیر سازمان، پیشرفت یادگیری مرتبط با آن اینجا نمایش داده می‌شود.'));
      card.appendChild(none);
      return card;
    }
    if (state === 'track_archived' || state === 'empty_catalog') {
      var empty = el('div', 'nv-empty b2b-employee__development-empty');
      if (state === 'track_archived') {
        empty.appendChild(el('p', 'nv-empty__title', 'تخصص حرفه‌ای شما بایگانی شده است'));
        empty.appendChild(el('p', 'nv-empty__body', 'پیشرفت مرتبط با تخصص برای تخصص‌های بایگانی‌شده محاسبه نمی‌شود.'));
      } else {
        empty.appendChild(el('p', 'nv-empty__title', 'هنوز منبع آموزشی فعالی به تخصص شما متصل نشده است'));
        empty.appendChild(el('p', 'nv-empty__body', 'پس از انتشار دوره یا پروژه در کاتالوگ سازمان و اتصال آن به تخصص شما، پیشرفت اینجا نمایش داده می‌شود.'));
      }
      card.appendChild(empty);
      return card;
    }
    if (state !== 'ready') return null;
    var summary = dev.summary || {};
    var grid = el('div', 'nv-grid-auto b2b-employee__metrics');
    grid.appendChild(metricCard('منابع مرتبط با تخصص', countText(summary.resources_total), null));
    grid.appendChild(metricCard('منابع تکمیل‌شده', countText(summary.completed_resources), 'بدون تکمیل: ' + countText(summary.gap_resources) + ' منبع'));
    grid.appendChild(metricCard('در حال یادگیری', countText(summary.in_progress_resources), null));
    grid.appendChild(metricCard('بدون پیشرفت ثبت‌شده', countText(summary.available_without_progress), null));
    card.appendChild(grid);
    if (summary.progress_percent !== null && summary.progress_percent !== undefined) {
      card.appendChild(progressBar('پیشرفت منابع تخصص', summary.progress_percent));
    }
    var list = el('ul', 'b2b-employee__content-list b2b-employee__development-list');
    for (var i = 0; i < dev.resources.length; i++) {
      var item = dev.resources[i] || {};
      var url = String(item.url || '');
      if (!/^\/(course\/[a-z0-9-]{2,120}|project\/[0-9]{1,9})$/.test(url)) continue;
      var row = el('li', 'b2b-employee__content-item b2b-employee__development-item');
      var head = el('div', 'b2b-employee__content-head');
      var link = el('a', 'b2b-employee__content-link', String(item.title || ''));
      link.href = url;
      head.appendChild(link);
      var status = String(item.status || '');
      if (status === 'completed') head.appendChild(el('span', 'nv-badge b2b-employee__badge nv-badge--success', 'تکمیل‌شده'));
      else if (status === 'in_progress') head.appendChild(el('span', 'nv-badge b2b-employee__badge nv-badge--brand', 'در حال یادگیری'));
      else head.appendChild(el('span', 'nv-badge b2b-employee__badge nv-badge--info', 'بدون پیشرفت ثبت‌شده'));
      row.appendChild(head);
      var meta = el('p', 'b2b-employee__content-desc');
      if (String(item.resource_type || '') === 'project') {
        meta.textContent = 'پروژه عمومی؛ پیشرفت سازمانی برای آن ثبت نمی‌شود.';
      } else {
        meta.textContent = 'فعالیت ثبت‌شده: ' + countText(item.activities) + ' | تکمیل‌شده: ' + countText(item.completed_activities) + ' | میانگین پیشرفت: ' + percentText(item.average_progress_percent);
      }
      row.appendChild(meta);
      list.appendChild(row);
    }
    if (list.childNodes.length > 0) card.appendChild(list);
    if (summary.history_available === true && Array.isArray(dev.recent_activities) && dev.recent_activities.length > 0) {
      var history = el('ol', 'b2b-employee__timeline b2b-employee__development-history');
      for (var j = 0; j < dev.recent_activities.length; j++) {
        var act = dev.recent_activities[j] || {};
        var hRow = el('li', 'b2b-employee__timeline-item');
        var body = el('div', 'b2b-employee__timeline-body');
        var hHead = el('div', 'b2b-employee__timeline-head');
        hHead.appendChild(el('span', 'b2b-employee__timeline-title', String(act.lesson_title || '')));
        hHead.appendChild(el('span', 'nv-badge b2b-employee__badge ' + (act.completed ? 'nv-badge--success' : 'nv-badge--brand'), act.completed ? 'تکمیل‌شده' : 'در حال یادگیری'));
        body.appendChild(hHead);
        var hMeta = el('p', 'b2b-employee__timeline-meta');
        var hCourse = String(act.course_title || '');
        if (hCourse) hMeta.appendChild(el('span', '', hCourse));
        hMeta.appendChild(el('span', '', 'پیشرفت ' + percentText(act.progress_percent)));
        var hWhen = dateText(act.occurred_at);
        if (hWhen) hMeta.appendChild(el('span', '', hWhen));
        body.appendChild(hMeta);
        hRow.appendChild(body);
        history.appendChild(hRow);
      }
      card.appendChild(el('p', 'b2b-employee__development-history-title', 'سابقه فعالیت مرتبط با تخصص شما'));
      card.appendChild(history);
    }
    return card;
  }

  /* Task 07-H — the employee's own Professional Track tools and automations.
     Both sections are optional so an older payload simply omits them; they
     are informational only (no execution, scheduling or trigger control) and
     every server value is inserted through text nodes. */
  var catalogCategoryLabels = {
    finance: 'مالی', hr: 'منابع انسانی', sales: 'فروش', marketing: 'بازاریابی',
    project_management: 'مدیریت پروژه', engineering: 'مهندسی', programming: 'برنامه‌نویسی', other: 'سایر'
  };
  var catalogToolTypeLabels = {
    software: 'نرم‌افزار', service: 'سرویس', template: 'قالب', integration: 'یکپارچه‌سازی', other: 'سایر'
  };
  function renderCatalog(data, key, config) {
    var catalog = data && data[key];
    if (!catalog || typeof catalog !== 'object' || !Array.isArray(catalog.items)) return null;
    var state = String(catalog.state || '');
    var card = el('div', 'b2b-employee__card b2b-employee__catalog');
    card.appendChild(el('h3', 'b2b-employee__card-title', config.title));
    card.appendChild(el('p', 'b2b-employee__catalog-note', config.note));
    if (state === 'no_profile' || state === 'no_track' || state === 'track_archived' || state === 'empty_catalog') {
      var empty = el('div', 'nv-empty b2b-employee__content-empty b2b-employee__catalog-empty');
      var title = '';
      var body = '';
      if (state === 'no_profile' || state === 'no_track') {
        title = 'هنوز تخصص حرفه‌ای برای شما تعیین نشده است';
        body = config.noTrackBody;
      } else if (state === 'track_archived') {
        title = 'تخصص حرفه‌ای شما بایگانی شده است';
        body = config.archivedBody;
      } else {
        title = config.emptyTitle;
        body = config.emptyBody;
      }
      empty.appendChild(el('p', 'nv-empty__title', title));
      empty.appendChild(el('p', 'nv-empty__body', body));
      card.appendChild(empty);
      return card;
    }
    if (state !== 'ready') return null;
    var items = catalog.items;
    if (items.length === 0) return null;
    var list = el('ul', 'b2b-employee__content-list b2b-employee__catalog-list');
    for (var i = 0; i < items.length; i++) {
      var item = items[i] || {};
      var row = el('li', 'b2b-employee__content-item b2b-employee__catalog-item');
      var head = el('div', 'b2b-employee__content-head b2b-employee__catalog-head');
      head.appendChild(el('span', 'b2b-employee__catalog-name', String(item.name || '')));
      var category = String(item.category || '');
      if (category) head.appendChild(el('span', 'nv-badge b2b-employee__badge nv-badge--info', catalogCategoryLabels[category] || category));
      row.appendChild(head);
      if (key === 'tools') {
        var toolType = String(item.tool_type || '');
        if (toolType) row.appendChild(el('p', 'b2b-employee__content-desc b2b-employee__catalog-meta', 'نوع ابزار: ' + (catalogToolTypeLabels[toolType] || toolType)));
      }
      var description = String(item.description || '');
      if (description) row.appendChild(el('p', 'b2b-employee__content-desc', description));
      list.appendChild(row);
    }
    if (list.childNodes.length === 0) return null;
    card.appendChild(list);
    return card;
  }
  function renderTools(data) {
    return renderCatalog(data, 'tools', {
      title: 'ابزارهای حرفه‌ای تخصص شما',
      note: 'این فهرست فقط اطلاعات توصیفی ابزارهای فعال متصل به تخصص حرفه‌ای شماست.',
      noTrackBody: 'پس از تعیین تخصص حرفه‌ای توسط مدیر سازمان، ابزارهای مرتبط با آن در این بخش نمایش داده می‌شود.',
      archivedBody: 'برای نمایش ابزارها، مدیر سازمان باید تخصص حرفه‌ای فعالی برای شما تعیین کند.',
      emptyTitle: 'هنوز ابزار حرفه‌ای فعالی به تخصص شما متصل نشده است',
      emptyBody: 'ابزارهای فعالی که سازمان به این تخصص حرفه‌ای متصل کند، اینجا نمایش داده می‌شود.'
    });
  }
  function renderAutomations(data) {
    return renderCatalog(data, 'automations', {
      title: 'خودکارسازی‌های حرفه‌ای تخصص شما',
      note: 'این فهرست فقط اطلاعات توصیفی خودکارسازی‌های فعال متصل به تخصص حرفه‌ای شماست و هیچ خودکارسازی را اجرا، زمان‌بندی یا فعال نمی‌کند.',
      noTrackBody: 'پس از تعیین تخصص حرفه‌ای توسط مدیر سازمان، خودکارسازی‌های مرتبط با آن در این بخش نمایش داده می‌شود.',
      archivedBody: 'برای نمایش خودکارسازی‌ها، مدیر سازمان باید تخصص حرفه‌ای فعالی برای شما تعیین کند.',
      emptyTitle: 'هنوز خودکارسازی حرفه‌ای فعالی به تخصص شما متصل نشده است',
      emptyBody: 'خودکارسازی‌های فعالی که سازمان به این تخصص حرفه‌ای متصل کند، اینجا نمایش داده می‌شود.'
    });
  }

  function renderDashboard(data) {
    clearPanel();
    var summary = data.summary || {};
    var activities = toNumber(summary.activities);
    var courses = Array.isArray(data.courses) ? data.courses : [];
    var timeline = Array.isArray(data.activities) ? data.activities : [];
    var content = renderContent(data);
    var development = renderDevelopment(data);
    var tools = renderTools(data);
    var automations = renderAutomations(data);
    if (activities === 0) {
      var empty = el('div', 'nv-empty b2b-employee__empty');
      empty.appendChild(el('p', 'nv-empty__title', 'هنوز فعالیت آموزشی سازمانی برای شما ثبت نشده است'));
      empty.appendChild(el('p', 'nv-empty__body', 'پس از ثبت اولین فعالیت یادگیری با منشأ این سازمان، پیشرفت دوره‌ها و تایم‌لاین فعالیت‌های شما اینجا نمایش داده می‌شود. فعالیت‌های شخصی خارج از سازمان در این بخش محاسبه نمی‌شوند.'));
      panel.appendChild(empty);
      if (content) panel.appendChild(content);
      if (development) panel.appendChild(development);
      if (tools) panel.appendChild(tools);
      if (automations) panel.appendChild(automations);
      return;
    }
    var grid = el('div', 'nv-grid-auto b2b-employee__metrics');
    grid.appendChild(metricCard('فعالیت‌های آموزشی سازمانی', countText(activities), 'فعالیت‌های ثبت‌شده با منشأ معتبر همین سازمان'));
    grid.appendChild(metricCard('فعالیت‌های تکمیل‌شده', countText(summary.completed_activities), 'در حال یادگیری: ' + countText(summary.in_progress_activities) + ' فعالیت'));
    grid.appendChild(metricCard('میانگین پیشرفت', percentText(summary.average_progress_percent), null, progressBar('میانگین پیشرفت', summary.average_progress_percent)));
    grid.appendChild(metricCard('نرخ تکمیل', percentText(summary.completion_rate_percent), null, progressBar('نرخ تکمیل', summary.completion_rate_percent)));
    panel.appendChild(grid);
    if (content) panel.appendChild(content);
    if (development) panel.appendChild(development);
    if (tools) panel.appendChild(tools);
    if (automations) panel.appendChild(automations);
    var layout = el('div', 'b2b-employee__layout');
    layout.appendChild(renderCourses(courses));
    layout.appendChild(renderTimeline(timeline));
    panel.appendChild(layout);
  }

  var requestId = 0;
  function load() {
    var current = ++requestId;
    renderLoading();
    if (typeof window.fetch !== 'function') {
      renderError('dashboard');
      return;
    }
    window.fetch(endpoint, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) {
        if (current !== requestId) return null;
        if (response.status === 401) { renderError('auth'); return null; }
        if (response.status === 403) { renderError('access'); return null; }
        if (!response.ok) { renderError('dashboard'); return null; }
        return response.json();
      })
      .then(function (payload) {
        if (!payload || current !== requestId) return;
        if (payload.ok !== true || !payload.data || !payload.data.summary || !Array.isArray(payload.data.activities) || !Array.isArray(payload.data.courses)) { renderError('dashboard'); return; }
        renderDashboard(payload.data);
      })
      .catch(function () {
        if (current === requestId) renderError('dashboard');
      });
  }

  load();
})();


/* Task 07-G-1 — professional tracks and member professional profiles. */
(function () {
  var root = document.querySelector('[data-b2b-professional]');
  if (!root) return;
  var base = root.getAttribute('data-base') || '';
  var csrf = root.getAttribute('data-csrf') || '';

  function send(path, method, body) {
    var headers = { Accept: 'application/json', 'X-CSRF-Token': csrf };
    if (body) headers['Content-Type'] = 'application/json';
    return window.fetch(base + path, {
      method: method,
      credentials: 'same-origin',
      headers: headers,
      body: body ? JSON.stringify(body) : undefined
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (payload) {
        if (!response.ok || !payload || payload.ok !== true) {
          var message = payload && payload.error && payload.error.message
            ? payload.error.message
            : 'ذخیرهٔ تغییرات ممکن نشد؛ دوباره تلاش کنید.';
          throw new Error(message);
        }
        return payload.data;
      });
    });
  }

  var createForm = root.querySelector('[data-b2b-track-create]');
  if (createForm) {
    createForm.addEventListener('submit', function (event) {
      event.preventDefault();
      var button = createForm.querySelector('button[type="submit"]');
      if (button) button.disabled = true;
      var description = (createForm.elements.description.value || '').trim();
      send('/professional-tracks', 'POST', {
        name: (createForm.elements.name.value || '').trim(),
        track_key: (createForm.elements.track_key.value || '').trim(),
        description: description === '' ? null : description
      }).then(function () {
        window.location.reload();
      }).catch(function (error) {
        if (button) button.disabled = false;
        window.alert(error.message);
      });
    });
  }

  root.addEventListener('click', function (event) {
    var archive = event.target.closest('[data-b2b-track-archive]');
    if (archive) {
      archive.disabled = true;
      send('/professional-tracks/' + encodeURIComponent(archive.getAttribute('data-b2b-track-archive')), 'POST', { status: 'archived' })
        .then(function () { window.location.reload(); })
        .catch(function (error) { archive.disabled = false; window.alert(error.message); });
      return;
    }
    var save = event.target.closest('[data-b2b-profile-save]');
    if (!save) return;
    var member = save.closest('[data-b2b-member-profile]');
    if (!member) return;
    var endpoint = member.getAttribute('data-endpoint') || '';
    var status = member.querySelector('[data-b2b-profile-status]');
    var title = member.querySelector('[name="job_title"]');
    var track = member.querySelector('[name="professional_track_id"]');
    save.disabled = true;
    if (status) status.textContent = 'در حال ذخیره…';
    var trackValue = track && track.value !== '' ? parseInt(track.value, 10) : null;
    var titleValue = title ? title.value.trim() : '';
    window.fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({
        job_title: titleValue === '' ? null : titleValue,
        professional_track_id: trackValue
      })
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (payload) {
        if (!response.ok || !payload || payload.ok !== true) {
          throw new Error(payload && payload.error && payload.error.message
            ? payload.error.message
            : 'ذخیرهٔ پروفایل ممکن نشد؛ دوباره تلاش کنید.');
        }
        return payload.data;
      });
    }).then(function (data) {
      var profile = data || {};
      var savedTrack = profile.professional_track ? profile.professional_track.name : 'بدون تخصص';
      if (status) status.textContent = 'ذخیره شد · ' + savedTrack;
    }).catch(function (error) {
      if (status) status.textContent = error.message;
    }).then(function () {
      save.disabled = false;
    });
  });
})();


/* Task 07-G-4-B — organization professional tools catalog management UI. */
(function () {
  var root = document.querySelector('[data-b2b-tools]');
  if (!root) return;
  var base = root.getAttribute('data-base') || '';
  var csrf = root.getAttribute('data-csrf') || '';
  var canManage = root.getAttribute('data-can-manage') === '1';
  var stateNode = root.querySelector('[data-b2b-tools-state]');
  var state = { tools: [], tracks: [], categories: {}, types: {} };
  try { state = JSON.parse(stateNode ? stateNode.textContent : '{}') || state; } catch (e) {}
  state.tools = state.tools || [];
  state.tracks = state.tracks || [];
  state.categories = state.categories || {};
  state.types = state.types || {};

  var rows = root.querySelector('[data-b2b-tools-rows]');
  var table = root.querySelector('[data-b2b-tools-table]');
  var empty = root.querySelector('[data-b2b-tools-empty]');
  var status = root.querySelector('[data-b2b-tools-status]');
  var search = root.querySelector('[data-b2b-tools-search]');
  var statusFilter = root.querySelector('[data-b2b-tools-status-filter]');
  var categoryFilter = root.querySelector('[data-b2b-tools-category-filter]');
  var formDialog = root.querySelector('[data-b2b-tool-dialog]');
  var form = root.querySelector('[data-b2b-tool-form]');
  var formStatus = root.querySelector('[data-b2b-tool-form-status]');
  var dialogTitle = root.querySelector('[data-b2b-tool-dialog-title]');
  var detailDialog = root.querySelector('[data-b2b-tool-detail-dialog]');
  var detailBody = root.querySelector('[data-b2b-tool-detail-body]');
  var detailToolId = null;

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function openDialog(dialog) {
    if (!dialog) return;
    if (typeof dialog.showModal === 'function') { if (!dialog.open) dialog.showModal(); }
    else dialog.setAttribute('open', '');
  }

  function closeDialog(dialog) {
    if (!dialog) return;
    if (typeof dialog.close === 'function') { if (dialog.open) dialog.close(); }
    else dialog.removeAttribute('open');
  }

  function notice(message) {
    if (status) status.textContent = message || '';
  }

  function errorMessage(response, payload) {
    if (payload && payload.error && payload.error.message) return payload.error.message;
    if (response.status === 401) return 'نشست شما منقضی شده است؛ دوباره وارد حساب شوید.';
    if (response.status === 403) return 'برای انجام این عملیات دسترسی لازم را ندارید.';
    if (response.status === 404) return 'ابزار موردنظر پیدا نشد؛ ممکن است حذف یا بسته شده باشد.';
    if (response.status === 409) return 'این عملیات با وضعیت فعلی سازمان یا ابزار سازگار نیست.';
    return 'عملیات انجام نشد؛ دوباره تلاش کنید.';
  }

  function send(path, method, body) {
    var headers = { Accept: 'application/json', 'X-CSRF-Token': csrf };
    if (body) headers['Content-Type'] = 'application/json';
    return window.fetch(base + path, {
      method: method,
      credentials: 'same-origin',
      headers: headers,
      body: body ? JSON.stringify(body) : undefined
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (payload) {
        if (!response.ok || !payload || payload.ok !== true) {
          throw new Error(errorMessage(response, payload));
        }
        return payload.data;
      });
    });
  }

  function findTool(id) {
    for (var i = 0; i < state.tools.length; i++) {
      if (Number(state.tools[i].id) === Number(id)) return state.tools[i];
    }
    return null;
  }

  function replaceTool(tool) {
    if (!tool) return;
    for (var i = 0; i < state.tools.length; i++) {
      if (Number(state.tools[i].id) === Number(tool.id)) { state.tools[i] = tool; return; }
    }
    state.tools.push(tool);
  }

  function tracksCell(tool) {
    var tracks = tool.tracks || [];
    if (!tracks.length) return el('span', 'b2b-tools__muted', 'متصل به تخصصی نیست');
    var text = tracks.map(function (t) {
      return t.name + (t.status === 'archived' ? ' (بایگانی‌شده)' : '');
    }).join('، ');
    return document.createTextNode(text);
  }

  function toolRow(tool) {
    var id = Number(tool.id);
    var active = tool.status === 'active';
    var tr = el('tr');
    tr.setAttribute('data-tool-id', String(id));
    var nameCell = el('th', 'b2b-tools__name');
    nameCell.setAttribute('scope', 'row');
    nameCell.appendChild(el('span', '', tool.name || ''));
    var description = (tool.description || '').trim();
    if (description !== '') nameCell.appendChild(el('small', 'b2b-tools__desc', description));
    tr.appendChild(nameCell);
    tr.appendChild(el('td', '', state.categories[tool.category] || tool.category || ''));
    var statusCell = el('td');
    statusCell.appendChild(el('span', 'nv-badge nv-badge--' + (active ? 'success' : 'info'), active ? 'فعال' : 'بایگانی‌شده'));
    tr.appendChild(statusCell);
    var tracks = el('td');
    tracks.appendChild(tracksCell(tool));
    tr.appendChild(tracks);
    var actions = el('td', 'b2b-tools__actions');
    var detail = el('button', 'nv-btn nv-btn--ghost nv-btn--sm', 'جزئیات');
    detail.type = 'button'; detail.setAttribute('data-tool-action', 'detail'); detail.setAttribute('data-tool-id', String(id));
    actions.appendChild(detail);
    if (canManage) {
      var edit = el('button', 'nv-btn nv-btn--secondary nv-btn--sm', 'ویرایش');
      edit.type = 'button'; edit.setAttribute('data-tool-action', 'edit'); edit.setAttribute('data-tool-id', String(id));
      actions.appendChild(edit);
      var toggle = el('button', 'nv-btn nv-btn--secondary nv-btn--sm', active ? 'بایگانی' : 'فعال‌سازی');
      toggle.type = 'button'; toggle.setAttribute('data-tool-action', active ? 'archive' : 'reactivate'); toggle.setAttribute('data-tool-id', String(id));
      actions.appendChild(toggle);
    }
    tr.appendChild(actions);
    return tr;
  }

  function renderRows() {
    if (!rows) return;
    var query = search ? search.value.trim().toLowerCase() : '';
    var wantedStatus = statusFilter ? statusFilter.value : '';
    var wantedCategory = categoryFilter ? categoryFilter.value : '';
    var visible = state.tools.filter(function (tool) {
      if (wantedStatus && tool.status !== wantedStatus) return false;
      if (wantedCategory && tool.category !== wantedCategory) return false;
      if (!query) return true;
      var haystack = ((tool.name || '') + ' ' + (tool.description || '')).toLowerCase();
      return haystack.indexOf(query) !== -1;
    });
    while (rows.firstChild) rows.removeChild(rows.firstChild);
    visible.forEach(function (tool) { rows.appendChild(toolRow(tool)); });
    if (table) table.removeAttribute('aria-busy');
    if (empty) {
      empty.hidden = visible.length !== 0;
      var body = empty.querySelector('.nv-empty__body');
      if (body) body.textContent = state.tools.length ? 'ابزاری با این فیلترها پیدا نشد.' : 'هنوز ابزار حرفه‌ای برای این سازمان ثبت نشده است.';
    }
  }

  [search, statusFilter, categoryFilter].forEach(function (control) {
    if (control) {
      control.addEventListener('input', renderRows);
      control.addEventListener('change', renderRows);
    }
  });

  function openCreate() {
    if (!form || !canManage) return;
    form.reset();
    form.elements.tool_id.value = '';
    if (dialogTitle) dialogTitle.textContent = 'افزودن ابزار حرفه‌ای';
    if (formStatus) formStatus.textContent = '';
    openDialog(formDialog);
    if (form.elements.name) form.elements.name.focus();
  }

  function openEdit(tool) {
    if (!form || !tool || !canManage) return;
    form.elements.tool_id.value = String(tool.id);
    form.elements.name.value = tool.name || '';
    form.elements.description.value = tool.description || '';
    form.elements.category.value = tool.category || 'other';
    form.elements.tool_type.value = tool.tool_type || 'software';
    if (dialogTitle) dialogTitle.textContent = 'ویرایش ابزار حرفه‌ای';
    if (formStatus) formStatus.textContent = '';
    openDialog(formDialog);
    if (form.elements.name) form.elements.name.focus();
  }

  if (form) {
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var submit = form.querySelector('button[type="submit"]');
      var id = form.elements.tool_id.value;
      var name = (form.elements.name.value || '').trim();
      var description = (form.elements.description.value || '').trim();
      if (name.length < 2) {
        if (formStatus) formStatus.textContent = 'نام ابزار باید حداقل دو نویسه باشد.';
        return;
      }
      var body = {
        name: name,
        description: description === '' ? null : description,
        category: form.elements.category.value,
        tool_type: form.elements.tool_type.value
      };
      if (submit) { submit.disabled = true; submit.setAttribute('aria-busy', 'true'); }
      if (formStatus) formStatus.textContent = 'در حال ذخیره…';
      var request = id ? send('/tools/' + encodeURIComponent(id), 'POST', body) : send('/tools', 'POST', body);
      request.then(function (tool) {
        replaceTool(tool);
        renderRows();
        closeDialog(formDialog);
        notice('اطلاعات ابزار ذخیره شد.');
      }).catch(function (error) {
        if (formStatus) formStatus.textContent = error.message;
      }).then(function () {
        if (submit) { submit.disabled = false; submit.removeAttribute('aria-busy'); }
      });
    });
  }

  function detailRow(label, value) {
    var row = el('div', 'b2b-tools__detail-row');
    row.appendChild(el('dt', '', label));
    var dd = el('dd');
    if (value instanceof Node) dd.appendChild(value); else dd.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
    row.appendChild(dd);
    return row;
  }

  function renderDetail(tool) {
    if (!detailBody || !tool) return;
    while (detailBody.firstChild) detailBody.removeChild(detailBody.firstChild);
    detailBody.appendChild(el('h4', 'b2b-tools__detail-name', tool.name || ''));
    var list = el('dl', 'b2b-tools__detail-list');
    list.appendChild(detailRow('توضیحات', tool.description || '—'));
    list.appendChild(detailRow('دسته‌بندی', state.categories[tool.category] || tool.category || '—'));
    list.appendChild(detailRow('نوع ابزار', state.types[tool.tool_type] || tool.tool_type || '—'));
    var statusBadge = el('span', 'nv-badge nv-badge--' + (tool.status === 'active' ? 'success' : 'info'), tool.status === 'active' ? 'فعال' : 'بایگانی‌شده');
    list.appendChild(detailRow('وضعیت', statusBadge));
    detailBody.appendChild(list);

    detailBody.appendChild(el('h4', 'b2b-tools__detail-subtitle', 'تخصص‌های حرفه‌ای متصل'));
    var linked = tool.tracks || [];
    if (!linked.length) {
      detailBody.appendChild(el('p', 'b2b-tools__muted', 'این ابزار هنوز به تخصص حرفه‌ای متصل نشده است.'));
    } else {
      var ul = el('ul', 'b2b-tools__links');
      linked.forEach(function (track) {
        var li = el('li', 'b2b-tools__link');
        li.appendChild(el('span', '', track.name + (track.status === 'archived' ? ' (بایگانی‌شده)' : '')));
        if (track.status === 'archived') li.appendChild(el('span', 'nv-badge nv-badge--info', 'بایگانی‌شده'));
        if (canManage) {
          var unlink = el('button', 'nv-btn nv-btn--secondary nv-btn--sm', 'حذف اتصال');
          unlink.type = 'button';
          unlink.setAttribute('data-b2b-tool-unlink', String(track.id));
          li.appendChild(unlink);
        }
        ul.appendChild(li);
      });
      detailBody.appendChild(ul);
    }

    if (canManage) {
      if (tool.status !== 'active') {
        detailBody.appendChild(el('p', 'b2b-tools__hint', 'ابزار بایگانی‌شده را نمی‌توان به تخصص حرفه‌ای متصل کرد؛ ابتدا آن را فعال کنید.'));
      } else {
        var linkedIds = linked.map(function (t) { return Number(t.id); });
        var available = state.tracks.filter(function (t) { return t.status === 'active' && linkedIds.indexOf(Number(t.id)) === -1; });
        if (!available.length) {
          detailBody.appendChild(el('p', 'b2b-tools__hint', 'تخصص حرفه‌ای فعال دیگری برای اتصال وجود ندارد.'));
        } else {
          var linkForm = el('div', 'b2b-tools__link-form');
          var select = el('select', 'nv-input');
          select.setAttribute('aria-label', 'انتخاب تخصص حرفه‌ای برای اتصال');
          available.forEach(function (track) {
            var option = el('option', '', track.name);
            option.value = String(track.id);
            select.appendChild(option);
          });
          var linkButton = el('button', 'nv-btn nv-btn--primary nv-btn--sm', 'اتصال به تخصص');
          linkButton.type = 'button';
          linkButton.setAttribute('data-b2b-tool-link', '1');
          linkForm.appendChild(select);
          linkForm.appendChild(linkButton);
          detailBody.appendChild(linkForm);
        }
      }
    }
  }

  function refreshDetail(id) {
    detailToolId = id;
    var cached = findTool(id);
    if (cached) renderDetail(cached);
    return send('/tools/' + encodeURIComponent(id), 'GET').then(function (tool) {
      replaceTool(tool);
      if (Number(detailToolId) === Number(tool.id)) renderDetail(tool);
      renderRows();
      return tool;
    }).catch(function (error) {
      notice(error.message);
      if (detailBody) {
        while (detailBody.firstChild) detailBody.removeChild(detailBody.firstChild);
        detailBody.appendChild(el('p', 'b2b-tools__hint', error.message));
      }
      return null;
    });
  }

  function openDetail(id) {
    detailToolId = id;
    openDialog(detailDialog);
    if (detailBody) {
      while (detailBody.firstChild) detailBody.removeChild(detailBody.firstChild);
      detailBody.appendChild(el('p', 'b2b-tools__muted', 'در حال بارگذاری…'));
    }
    refreshDetail(id);
  }

  function toggleTool(tool, action, button) {
    if (!tool || !canManage) return;
    var nextStatus = action === 'archive' ? 'archived' : 'active';
    if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); }
    send('/tools/' + encodeURIComponent(tool.id), 'POST', { status: nextStatus }).then(function (updated) {
      replaceTool(updated);
      renderRows();
      notice(nextStatus === 'archived' ? 'ابزار بایگانی شد.' : 'ابزار دوباره فعال شد.');
    }).catch(function (error) {
      notice(error.message);
    }).then(function () {
      if (button && button.isConnected) { button.disabled = false; button.removeAttribute('aria-busy'); }
    });
  }

  root.addEventListener('click', function (event) {
    var closer = event.target.closest('[data-b2b-dialog-close]');
    if (closer) {
      closeDialog(closer.closest('dialog'));
      return;
    }
    var create = event.target.closest('[data-b2b-tool-create]');
    if (create) { openCreate(); return; }
    var action = event.target.closest('[data-tool-action]');
    if (action) {
      var id = Number(action.getAttribute('data-tool-id'));
      var tool = findTool(id);
      var kind = action.getAttribute('data-tool-action');
      if (kind === 'detail') { openDetail(id); return; }
      if (kind === 'edit') { openEdit(tool); return; }
      if (kind === 'archive' || kind === 'reactivate') { toggleTool(tool, kind, action); return; }
    }
    var unlink = event.target.closest('[data-b2b-tool-unlink]');
    if (unlink && detailToolId) {
      var trackId = unlink.getAttribute('data-b2b-tool-unlink');
      unlink.disabled = true;
      send('/tools/' + encodeURIComponent(detailToolId) + '/tracks/' + encodeURIComponent(trackId) + '/remove', 'POST', {})
        .then(function (updated) {
          replaceTool(updated);
          renderDetail(updated);
          renderRows();
          notice('اتصال تخصص حرفه‌ای حذف شد.');
        }).catch(function (error) {
          unlink.disabled = false;
          notice(error.message);
        });
      return;
    }
    var link = event.target.closest('[data-b2b-tool-link]');
    if (link && detailToolId) {
      var holder = link.closest('.b2b-tools__link-form');
      var picker = holder ? holder.querySelector('select') : null;
      if (!picker || !picker.value) return;
      link.disabled = true;
      send('/tools/' + encodeURIComponent(detailToolId) + '/tracks/' + encodeURIComponent(picker.value), 'POST', {})
        .then(function (updated) {
          replaceTool(updated);
          renderDetail(updated);
          renderRows();
          notice('ابزار به تخصص حرفه‌ای متصل شد.');
        }).catch(function (error) {
          link.disabled = false;
          notice(error.message);
        });
    }
  });

  renderRows();
})();


/* Task 07-G-4-D — organization professional automations catalog management UI. */
(function () {
  var root = document.querySelector('[data-b2b-automations]');
  if (!root) return;
  var base = root.getAttribute('data-base') || '';
  var csrf = root.getAttribute('data-csrf') || '';
  var canManage = root.getAttribute('data-can-manage') === '1';
  var stateNode = root.querySelector('[data-b2b-automations-state]');
  var state = { automations: [], tracks: [], categories: {} };
  try { state = JSON.parse(stateNode ? stateNode.textContent : '{}') || state; } catch (e) {}
  state.automations = state.automations || [];
  state.tracks = state.tracks || [];
  state.categories = state.categories || {};

  var rows = root.querySelector('[data-b2b-automations-rows]');
  var table = root.querySelector('[data-b2b-automations-table]');
  var empty = root.querySelector('[data-b2b-automations-empty]');
  var status = root.querySelector('[data-b2b-automations-status]');
  var search = root.querySelector('[data-b2b-automations-search]');
  var statusFilter = root.querySelector('[data-b2b-automations-status-filter]');
  var categoryFilter = root.querySelector('[data-b2b-automations-category-filter]');
  var formDialog = root.querySelector('[data-b2b-automation-dialog]');
  var form = root.querySelector('[data-b2b-automation-form]');
  var formStatus = root.querySelector('[data-b2b-automation-form-status]');
  var dialogTitle = root.querySelector('[data-b2b-automation-dialog-title]');
  var detailDialog = root.querySelector('[data-b2b-automation-detail-dialog]');
  var detailBody = root.querySelector('[data-b2b-automation-detail-body]');
  var detailAutomationId = null;

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function openDialog(dialog) {
    if (!dialog) return;
    if (typeof dialog.showModal === 'function') { if (!dialog.open) dialog.showModal(); }
    else dialog.setAttribute('open', '');
  }

  function closeDialog(dialog) {
    if (!dialog) return;
    if (typeof dialog.close === 'function') { if (dialog.open) dialog.close(); }
    else dialog.removeAttribute('open');
  }

  function notice(message) {
    if (status) status.textContent = message || '';
  }

  function errorMessage(response, payload) {
    if (payload && payload.error && payload.error.message) return payload.error.message;
    if (response.status === 401) return 'نشست شما منقضی شده است؛ دوباره وارد حساب شوید.';
    if (response.status === 403) return 'برای انجام این عملیات دسترسی لازم را ندارید.';
    if (response.status === 404) return 'خودکارسازی موردنظر پیدا نشد؛ ممکن است حذف یا بسته شده باشد.';
    if (response.status === 409) return 'این عملیات با وضعیت فعلی سازمان یا خودکارسازی سازگار نیست.';
    return 'عملیات انجام نشد؛ دوباره تلاش کنید.';
  }

  function send(path, method, body) {
    var headers = { Accept: 'application/json', 'X-CSRF-Token': csrf };
    if (body) headers['Content-Type'] = 'application/json';
    return window.fetch(base + path, {
      method: method,
      credentials: 'same-origin',
      headers: headers,
      body: body ? JSON.stringify(body) : undefined
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (payload) {
        if (!response.ok || !payload || payload.ok !== true) {
          throw new Error(errorMessage(response, payload));
        }
        return payload.data;
      });
    });
  }

  function findAutomation(id) {
    for (var i = 0; i < state.automations.length; i++) {
      if (Number(state.automations[i].id) === Number(id)) return state.automations[i];
    }
    return null;
  }

  function replaceAutomation(automation) {
    if (!automation) return;
    for (var i = 0; i < state.automations.length; i++) {
      if (Number(state.automations[i].id) === Number(automation.id)) { state.automations[i] = automation; return; }
    }
    state.automations.push(automation);
  }

  function tracksCell(automation) {
    var tracks = automation.tracks || [];
    if (!tracks.length) return el('span', 'b2b-automations__muted', 'متصل به تخصصی نیست');
    var text = tracks.map(function (t) {
      return t.name + (t.status === 'archived' ? ' (بایگانی‌شده)' : '');
    }).join('، ');
    return document.createTextNode(text);
  }

  function automationRow(automation) {
    var id = Number(automation.id);
    var active = automation.status === 'active';
    var tr = el('tr');
    tr.setAttribute('data-automation-id', String(id));
    var nameCell = el('th', 'b2b-automations__name');
    nameCell.setAttribute('scope', 'row');
    nameCell.appendChild(el('span', '', automation.name || ''));
    var description = (automation.description || '').trim();
    if (description !== '') nameCell.appendChild(el('small', 'b2b-automations__desc', description));
    tr.appendChild(nameCell);
    tr.appendChild(el('td', '', state.categories[automation.category] || automation.category || ''));
    var statusCell = el('td');
    statusCell.appendChild(el('span', 'nv-badge nv-badge--' + (active ? 'success' : 'info'), active ? 'فعال' : 'بایگانی‌شده'));
    tr.appendChild(statusCell);
    var tracks = el('td');
    tracks.appendChild(tracksCell(automation));
    tr.appendChild(tracks);
    var actions = el('td', 'b2b-automations__actions');
    var detail = el('button', 'nv-btn nv-btn--ghost nv-btn--sm', 'جزئیات');
    detail.type = 'button'; detail.setAttribute('data-automation-action', 'detail'); detail.setAttribute('data-automation-id', String(id));
    actions.appendChild(detail);
    if (canManage) {
      var edit = el('button', 'nv-btn nv-btn--secondary nv-btn--sm', 'ویرایش');
      edit.type = 'button'; edit.setAttribute('data-automation-action', 'edit'); edit.setAttribute('data-automation-id', String(id));
      actions.appendChild(edit);
      var toggle = el('button', 'nv-btn nv-btn--secondary nv-btn--sm', active ? 'بایگانی' : 'فعال‌سازی');
      toggle.type = 'button'; toggle.setAttribute('data-automation-action', active ? 'archive' : 'reactivate'); toggle.setAttribute('data-automation-id', String(id));
      actions.appendChild(toggle);
    }
    tr.appendChild(actions);
    return tr;
  }
  function renderRows() {
    if (!rows) return;
    var query = search ? search.value.trim().toLowerCase() : '';
    var wantedStatus = statusFilter ? statusFilter.value : '';
    var wantedCategory = categoryFilter ? categoryFilter.value : '';
    var visible = state.automations.filter(function (automation) {
      if (wantedStatus && automation.status !== wantedStatus) return false;
      if (wantedCategory && automation.category !== wantedCategory) return false;
      if (!query) return true;
      var haystack = ((automation.name || '') + ' ' + (automation.description || '')).toLowerCase();
      return haystack.indexOf(query) !== -1;
    });
    while (rows.firstChild) rows.removeChild(rows.firstChild);
    visible.forEach(function (automation) { rows.appendChild(automationRow(automation)); });
    if (table) table.removeAttribute('aria-busy');
    if (empty) {
      empty.hidden = visible.length !== 0;
      var body = empty.querySelector('.nv-empty__body');
      if (body) body.textContent = state.automations.length ? 'خودکارسازی‌ای با این فیلترها پیدا نشد.' : 'هنوز خودکارسازی حرفه‌ای برای این سازمان ثبت نشده است.';
    }
  }

  [search, statusFilter, categoryFilter].forEach(function (control) {
    if (control) {
      control.addEventListener('input', renderRows);
      control.addEventListener('change', renderRows);
    }
  });

  function openCreate() {
    if (!form || !canManage) return;
    form.reset();
    form.elements.automation_id.value = '';
    if (dialogTitle) dialogTitle.textContent = 'افزودن خودکارسازی حرفه‌ای';
    if (formStatus) formStatus.textContent = '';
    openDialog(formDialog);
    if (form.elements.name) form.elements.name.focus();
  }

  function openEdit(automation) {
    if (!form || !automation || !canManage) return;
    form.elements.automation_id.value = String(automation.id);
    form.elements.name.value = automation.name || '';
    form.elements.description.value = automation.description || '';
    form.elements.category.value = automation.category || 'other';
    if (dialogTitle) dialogTitle.textContent = 'ویرایش خودکارسازی حرفه‌ای';
    if (formStatus) formStatus.textContent = '';
    openDialog(formDialog);
    if (form.elements.name) form.elements.name.focus();
  }

  if (form) {
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var submit = form.querySelector('button[type="submit"]');
      var id = form.elements.automation_id.value;
      var name = (form.elements.name.value || '').trim();
      var description = (form.elements.description.value || '').trim();
      if (name.length < 2) {
        if (formStatus) formStatus.textContent = 'نام خودکارسازی باید حداقل دو نویسه باشد.';
        return;
      }
      var body = {
        name: name,
        description: description === '' ? null : description,
        category: form.elements.category.value
      };
      if (submit) { submit.disabled = true; submit.setAttribute('aria-busy', 'true'); }
      if (formStatus) formStatus.textContent = 'در حال ذخیره…';
      var request = id ? send('/automations/' + encodeURIComponent(id), 'POST', body) : send('/automations', 'POST', body);
      request.then(function (automation) {
        replaceAutomation(automation);
        renderRows();
        closeDialog(formDialog);
        notice('اطلاعات خودکارسازی ذخیره شد.');
      }).catch(function (error) {
        if (formStatus) formStatus.textContent = error.message;
      }).then(function () {
        if (submit) { submit.disabled = false; submit.removeAttribute('aria-busy'); }
      });
    });
  }
  function detailRow(label, value) {
    var row = el('div', 'b2b-automations__detail-row');
    row.appendChild(el('dt', '', label));
    var dd = el('dd');
    if (value instanceof Node) dd.appendChild(value); else dd.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
    row.appendChild(dd);
    return row;
  }

  function renderDetail(automation) {
    if (!detailBody || !automation) return;
    while (detailBody.firstChild) detailBody.removeChild(detailBody.firstChild);
    detailBody.appendChild(el('h4', 'b2b-automations__detail-name', automation.name || ''));
    var list = el('dl', 'b2b-automations__detail-list');
    list.appendChild(detailRow('توضیحات', automation.description || '—'));
    list.appendChild(detailRow('دسته‌بندی', state.categories[automation.category] || automation.category || '—'));
    var statusBadge = el('span', 'nv-badge nv-badge--' + (automation.status === 'active' ? 'success' : 'info'), automation.status === 'active' ? 'فعال' : 'بایگانی‌شده');
    list.appendChild(detailRow('وضعیت', statusBadge));
    detailBody.appendChild(list);

    detailBody.appendChild(el('h4', 'b2b-automations__detail-subtitle', 'تخصص‌های حرفه‌ای متصل'));
    var linked = automation.tracks || [];
    if (!linked.length) {
      detailBody.appendChild(el('p', 'b2b-automations__muted', 'این خودکارسازی هنوز به تخصص حرفه‌ای متصل نشده است.'));
    } else {
      var ul = el('ul', 'b2b-automations__links');
      linked.forEach(function (track) {
        var li = el('li', 'b2b-automations__link');
        li.appendChild(el('span', '', track.name + (track.status === 'archived' ? ' (بایگانی‌شده)' : '')));
        if (track.status === 'archived') li.appendChild(el('span', 'nv-badge nv-badge--info', 'بایگانی‌شده'));
        if (canManage) {
          var unlink = el('button', 'nv-btn nv-btn--secondary nv-btn--sm', 'حذف اتصال');
          unlink.type = 'button';
          unlink.setAttribute('data-b2b-automation-unlink', String(track.id));
          li.appendChild(unlink);
        }
        ul.appendChild(li);
      });
      detailBody.appendChild(ul);
    }

    if (canManage) {
      if (automation.status !== 'active') {
        detailBody.appendChild(el('p', 'b2b-automations__hint', 'خودکارسازی بایگانی‌شده را نمی‌توان به تخصص حرفه‌ای متصل کرد؛ ابتدا آن را فعال کنید.'));
      } else {
        var linkedIds = linked.map(function (t) { return Number(t.id); });
        var available = state.tracks.filter(function (t) { return t.status === 'active' && linkedIds.indexOf(Number(t.id)) === -1; });
        if (!available.length) {
          detailBody.appendChild(el('p', 'b2b-automations__hint', 'تخصص حرفه‌ای فعال دیگری برای اتصال وجود ندارد.'));
        } else {
          var linkForm = el('div', 'b2b-automations__link-form');
          var select = el('select', 'nv-input');
          select.setAttribute('aria-label', 'انتخاب تخصص حرفه‌ای برای اتصال');
          available.forEach(function (track) {
            var option = el('option', '', track.name);
            option.value = String(track.id);
            select.appendChild(option);
          });
          var linkButton = el('button', 'nv-btn nv-btn--primary nv-btn--sm', 'اتصال به تخصص');
          linkButton.type = 'button';
          linkButton.setAttribute('data-b2b-automation-link', '1');
          linkForm.appendChild(select);
          linkForm.appendChild(linkButton);
          detailBody.appendChild(linkForm);
        }
      }
    }
  }

  function refreshDetail(id) {
    detailAutomationId = id;
    var cached = findAutomation(id);
    if (cached) renderDetail(cached);
    return send('/automations/' + encodeURIComponent(id), 'GET').then(function (automation) {
      replaceAutomation(automation);
      if (Number(detailAutomationId) === Number(automation.id)) renderDetail(automation);
      renderRows();
      return automation;
    }).catch(function (error) {
      notice(error.message);
      if (detailBody) {
        while (detailBody.firstChild) detailBody.removeChild(detailBody.firstChild);
        detailBody.appendChild(el('p', 'b2b-automations__hint', error.message));
      }
      return null;
    });
  }

  function openDetail(id) {
    detailAutomationId = id;
    openDialog(detailDialog);
    if (detailBody) {
      while (detailBody.firstChild) detailBody.removeChild(detailBody.firstChild);
      detailBody.appendChild(el('p', 'b2b-automations__muted', 'در حال بارگذاری…'));
    }
    refreshDetail(id);
  }

  function toggleAutomation(automation, action, button) {
    if (!automation || !canManage) return;
    var nextStatus = action === 'archive' ? 'archived' : 'active';
    if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); }
    send('/automations/' + encodeURIComponent(automation.id), 'POST', { status: nextStatus }).then(function (updated) {
      replaceAutomation(updated);
      renderRows();
      notice(nextStatus === 'archived' ? 'خودکارسازی بایگانی شد.' : 'خودکارسازی دوباره فعال شد.');
    }).catch(function (error) {
      notice(error.message);
    }).then(function () {
      if (button && button.isConnected) { button.disabled = false; button.removeAttribute('aria-busy'); }
    });
  }

  root.addEventListener('click', function (event) {
    var closer = event.target.closest('[data-b2b-dialog-close]');
    if (closer) {
      closeDialog(closer.closest('dialog'));
      return;
    }
    var create = event.target.closest('[data-b2b-automation-create]');
    if (create) { openCreate(); return; }
    var action = event.target.closest('[data-automation-action]');
    if (action) {
      var id = Number(action.getAttribute('data-automation-id'));
      var automation = findAutomation(id);
      var kind = action.getAttribute('data-automation-action');
      if (kind === 'detail') { openDetail(id); return; }
      if (kind === 'edit') { openEdit(automation); return; }
      if (kind === 'archive' || kind === 'reactivate') { toggleAutomation(automation, kind, action); return; }
    }
    var unlink = event.target.closest('[data-b2b-automation-unlink]');
    if (unlink && detailAutomationId) {
      var trackId = unlink.getAttribute('data-b2b-automation-unlink');
      unlink.disabled = true;
      send('/automations/' + encodeURIComponent(detailAutomationId) + '/tracks/' + encodeURIComponent(trackId) + '/remove', 'POST', {})
        .then(function (updated) {
          replaceAutomation(updated);
          renderDetail(updated);
          renderRows();
          notice('اتصال تخصص حرفه‌ای حذف شد.');
        }).catch(function (error) {
          unlink.disabled = false;
          notice(error.message);
        });
      return;
    }
    var link = event.target.closest('[data-b2b-automation-link]');
    if (link && detailAutomationId) {
      var holder = link.closest('.b2b-automations__link-form');
      var picker = holder ? holder.querySelector('select') : null;
      if (!picker || !picker.value) return;
      link.disabled = true;
      send('/automations/' + encodeURIComponent(detailAutomationId) + '/tracks/' + encodeURIComponent(picker.value), 'POST', {})
        .then(function (updated) {
          replaceAutomation(updated);
          renderDetail(updated);
          renderRows();
          notice('خودکارسازی به تخصص حرفه‌ای متصل شد.');
        }).catch(function (error) {
          link.disabled = false;
          notice(error.message);
        });
    }
  });

  renderRows();
})();
