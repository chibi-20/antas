// Shared light JS enhancements: confirm dialogs, searchable person-picker dropdowns,
// live grade preview (class_record.php). Print pagination (card_slips.php) is pure CSS.

// A form's own data-confirm covers the common case (one submit button, one prompt). A form
// with more than one submit button (e.g. class_record.php's Save Scores vs. Save & Submit for
// Review) instead puts data-confirm on the specific button that should prompt — e.submitter
// tells us which button actually triggered this submit, so only that one asks. Listening on
// every form is harmless: the confirm only fires when a message is actually found.
// Dark mode toggle (button lives in the sidebar, includes/layout.php). The actual dark/light
// class is already applied before first paint by an inline script in <head> (reads the same
// localStorage key) — this only handles it changing afterward.
document.getElementById('theme-toggle')?.addEventListener('click', function () {
  var isDark = document.documentElement.classList.toggle('dark');
  try {
    localStorage.setItem('theme', isDark ? 'dark' : 'light');
  } catch (e) {}
});

// Mobile sidebar drawer (includes/layout.php). Below the lg breakpoint the sidebar sits off-screen
// and slides in from the ☰ button; a backdrop tap, the ✕ button, Escape or picking a link closes
// it. From lg up the CSS classes keep it permanently visible and none of this has any effect.
(function initSideDrawer() {
  var drawer = document.getElementById('side-drawer');
  var backdrop = document.getElementById('side-backdrop');
  var openBtn = document.getElementById('side-open');
  if (!drawer || !backdrop || !openBtn) return;
  function setOpen(open) {
    drawer.classList.toggle('-translate-x-full', !open);
    backdrop.classList.toggle('hidden', !open);
    openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    document.body.classList.toggle('overflow-hidden', open);
  }
  openBtn.addEventListener('click', function () { setOpen(true); });
  backdrop.addEventListener('click', function () { setOpen(false); });
  document.getElementById('side-close')?.addEventListener('click', function () { setOpen(false); });
  drawer.querySelectorAll('a').forEach(function (a) { a.addEventListener('click', function () { setOpen(false); }); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
  // Rotating a tablet past lg while the drawer is open shouldn't leave the page scroll-locked.
  window.matchMedia('(min-width: 1024px)').addEventListener('change', function (mq) { if (mq.matches) setOpen(false); });
})();

// Phones: the top-bar search box is hidden behind an icon; tapping it reveals and focuses it.
(function initMobileSearch() {
  var btn = document.getElementById('search-toggle');
  var wrap = document.getElementById('page-search-wrap');
  if (!btn || !wrap) return;
  btn.addEventListener('click', function () {
    var show = wrap.classList.contains('hidden');
    wrap.classList.toggle('hidden', !show);
    document.getElementById('mobile-brand')?.classList.toggle('hidden', show);
    if (show) wrap.querySelector('input')?.focus();
  });
})();

// Any table wider than the box it sits in gets wrapped in its own horizontal scroller, so on a
// phone the table scrolls sideways instead of being clipped (main is overflow-hidden) or
// stretching the page. Tables already inside a scrolling container are left alone, as are print
// layouts (.print-area / card slips), and the wrapper never scrolls in print (app.css).
(function initAutoScrollTables() {
  function scrollsX(el) {
    var o = getComputedStyle(el).overflowX;
    return o === 'auto' || o === 'scroll';
  }
  function wrapWide() {
    document.querySelectorAll('main table').forEach(function (table) {
      if (table.closest('.auto-scroll-x, .print-page, .print-page-2up, .print-area, .print-only, .slip, [data-no-autoscroll]')) return;
      for (var el = table.parentElement; el && el.tagName !== 'MAIN'; el = el.parentElement) {
        if (scrollsX(el)) return;
      }
      var parent = table.parentElement;
      if (table.scrollWidth <= parent.clientWidth + 1) return;
      var wrap = document.createElement('div');
      wrap.className = 'auto-scroll-x';
      parent.insertBefore(wrap, table);
      wrap.appendChild(table);
    });
  }
  wrapWide();
  var t;
  window.addEventListener('resize', function () { clearTimeout(t); t = setTimeout(wrapWide, 150); });
})();

// Notification bell dropdown (button + panel live in includes/layout.php's top bar, on every
// page). Toggles on click, closes on an outside click or Escape — no page-specific init call
// needed since app.js itself loads at the end of <body>, after these elements already exist.
// Opening it also clears the unread badge: the number is removed from the DOM immediately (so
// it visibly "goes away" the moment it's clicked, not after a reload) and, in the background,
// POSTs to mark_notifications_read.php so it stays cleared on the next page load too. Fired at
// most once per page view (markedRead flag) — reopening the same panel is a no-op server-side
// anyway (UPDATE ... WHERE read_at IS NULL), but there's no reason to repeat the request.
(function () {
  var bellBtn = document.getElementById('notif-bell-btn');
  var panel = document.getElementById('notif-panel');
  if (!bellBtn || !panel) return;
  var markedRead = false;

  function markRead() {
    if (markedRead) return;
    markedRead = true;
    var badge = document.getElementById('notif-badge');
    if (badge) badge.remove();
    var url = bellBtn.getAttribute('data-mark-read-url');
    var csrf = bellBtn.getAttribute('data-csrf');
    if (!url || !csrf) return;
    fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'csrf_token=' + encodeURIComponent(csrf),
      credentials: 'same-origin',
    }).catch(function () {});
  }

  bellBtn.addEventListener('click', function (e) {
    e.stopPropagation();
    var willShow = panel.classList.contains('hidden');
    panel.classList.toggle('hidden', !willShow);
    bellBtn.setAttribute('aria-expanded', willShow ? 'true' : 'false');
    if (willShow) markRead();
  });
  document.addEventListener('click', function (e) {
    if (!panel.classList.contains('hidden') && !panel.contains(e.target) && e.target !== bellBtn) {
      panel.classList.add('hidden');
      bellBtn.setAttribute('aria-expanded', 'false');
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !panel.classList.contains('hidden')) {
      panel.classList.add('hidden');
      bellBtn.setAttribute('aria-expanded', 'false');
    }
  });
})();

document.querySelectorAll('form').forEach(function (form) {
  form.addEventListener('submit', function (e) {
    var message = (e.submitter && e.submitter.getAttribute('data-confirm')) || form.getAttribute('data-confirm');
    if (message && !confirm(message)) {
      e.preventDefault();
    }
  });
});

/**
 * When a page is loaded with a #student-N hash (e.g. a grade cell on headteacher/
 * grade_summary.php linking into headteacher/review.php's full score breakdown), scrolls
 * that student's row into view and briefly highlights it. Harmless no-op on any page without
 * a matching element or hash, safe to call unconditionally.
 */
function initHashHighlight() {
  var hash = window.location.hash;
  if (!hash) return;
  var target = document.querySelector(hash);
  if (!target) return;
  target.scrollIntoView({ block: 'center' });
  target.classList.add('bg-amber-100');
  setTimeout(function () {
    target.classList.remove('bg-amber-100');
  }, 2000);
}

/**
 * Mirrors a wide table's horizontal scrollbar at the top of the container too, so it's
 * reachable without scrolling all the way down past every row first (adviser/consolidated.php,
 * headteacher/grade_summary.php). The top bar is an empty spacer sized to match the real
 * table's scrollWidth; scrolling either one moves the other in lockstep.
 */
function initTopScrollbar(topId, bottomId, spacerId) {
  var top = document.getElementById(topId);
  var bottom = document.getElementById(bottomId);
  var spacer = document.getElementById(spacerId);
  if (!top || !bottom || !spacer) return;

  function syncWidth() {
    spacer.style.width = bottom.scrollWidth + 'px';
  }
  syncWidth();
  window.addEventListener('resize', syncWidth);

  var syncing = false;
  top.addEventListener('scroll', function () {
    if (syncing) return;
    syncing = true;
    bottom.scrollLeft = top.scrollLeft;
    syncing = false;
  });
  bottom.addEventListener('scroll', function () {
    if (syncing) return;
    syncing = true;
    top.scrollLeft = bottom.scrollLeft;
    syncing = false;
  });
}

/**
 * The top-bar search input (#page-search, in includes/layout.php) filters whatever the
 * current page has tagged with class="searchable-item" — quick-link tiles, class cards,
 * review cards, etc. Matches against data-search if present, else the element's own text.
 * Pages that don't tag anything just get an inert-but-present search box, same as before.
 */
(function initPageSearch() {
  var input = document.getElementById('page-search');
  if (!input) return;
  input.addEventListener('input', function () {
    var q = input.value.trim().toLowerCase();
    document.querySelectorAll('.searchable-item').forEach(function (el) {
      var haystack = (el.dataset.search || el.textContent).toLowerCase();
      el.classList.toggle('hidden', q !== '' && haystack.indexOf(q) === -1);
    });
  });
})();

/**
 * admin/assignments.php's own dedicated teacher search (#assignment-teacher-search) — kept
 * fully separate from the shared #page-search/.searchable-item mechanism above so this page's
 * filtering can never be affected by (or accidentally affect) any other page's use of that
 * shared box. Same simple show/hide-by-substring logic, just scoped to its own elements.
 */
function initAssignmentTeacherSearch() {
  var input = document.getElementById('assignment-teacher-search');
  if (!input) return;
  input.addEventListener('input', function () {
    var q = input.value.trim().toLowerCase();
    document.querySelectorAll('.js-assignment-teacher-card').forEach(function (el) {
      var haystack = (el.dataset.search || el.textContent).toLowerCase();
      el.classList.toggle('hidden', q !== '' && haystack.indexOf(q) === -1);
    });
  });
}

/**
 * admin/assignments.php's "Or find who's teaching a section" table (#section-lookup-search) —
 * same isolated show/hide-by-substring approach as initAssignmentTeacherSearch() above, kept
 * as its own function/elements so the two searches on this page never interfere with each
 * other.
 */
function initSectionLookupSearch() {
  var input = document.getElementById('section-lookup-search');
  if (!input) return;
  input.addEventListener('input', function () {
    var q = input.value.trim().toLowerCase();
    document.querySelectorAll('.js-section-lookup-row').forEach(function (el) {
      var haystack = (el.dataset.search || el.textContent).toLowerCase();
      el.classList.toggle('hidden', q !== '' && haystack.indexOf(q) === -1);
    });
  });
}

/**
 * admin/users.php's user list search (#user-search) — same isolated show/hide-by-substring
 * approach as initAssignmentTeacherSearch()/initSectionLookupSearch() above, matching
 * against each row's full name and username so an admin can find a teacher by either one
 * (e.g. when they only remember the name, not the username they need for a password reset).
 */
function initUserSearch() {
  var input = document.getElementById('user-search');
  if (!input) return;
  input.addEventListener('input', function () {
    var q = input.value.trim().toLowerCase();
    document.querySelectorAll('.js-user-search-row').forEach(function (el) {
      var haystack = (el.dataset.search || el.textContent).toLowerCase();
      el.classList.toggle('hidden', q !== '' && haystack.indexOf(q) === -1);
    });
  });
}

/**
 * Progressively enhances <select class="js-searchable"> into a searchable combobox —
 * useful once a person-picker (teacher/adviser/head teacher) has enough entries that
 * scrolling a plain <select> gets tedious (e.g. a division-wide deployment). The real
 * <select> stays in the DOM (visually hidden) and still submits normally; if this script
 * fails to load, the native select still works, just without search.
 */
document.querySelectorAll('select.js-searchable').forEach(function (select) {
  var options = Array.prototype.map.call(select.options, function (opt) {
    return { value: opt.value, text: opt.textContent };
  });

  var wrapper = document.createElement('div');
  wrapper.className = 'relative';
  select.parentNode.insertBefore(wrapper, select);
  wrapper.appendChild(select);
  select.classList.add('hidden');

  var input = document.createElement('input');
  input.type = 'text';
  input.className = select.className.replace('js-searchable', '').replace('hidden', '').trim();
  input.placeholder = select.dataset.placeholder || 'Search…';
  input.autocomplete = 'off';
  wrapper.insertBefore(input, select);

  var list = document.createElement('div');
  list.className = 'absolute z-10 mt-1 w-full max-h-56 overflow-y-auto bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg hidden';
  wrapper.appendChild(list);

  function currentOption() {
    for (var i = 0; i < options.length; i++) {
      if (options[i].value === select.value) return options[i];
    }
    return null;
  }

  function setSelected(opt) {
    select.value = opt.value;
    input.value = opt.value === '' ? '' : opt.text;
    list.classList.add('hidden');
  }

  function renderList(filter) {
    list.innerHTML = '';
    var f = filter.trim().toLowerCase();
    var matches = options.filter(function (o) {
      return o.value !== '' && o.text.toLowerCase().indexOf(f) !== -1;
    });
    if (matches.length === 0) {
      var empty = document.createElement('div');
      empty.className = 'px-3 py-2 text-sm text-slate-400 dark:text-slate-500';
      empty.textContent = 'No matches';
      list.appendChild(empty);
    }
    matches.forEach(function (o) {
      var item = document.createElement('div');
      item.className = 'px-3 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-accent-50 dark:hover:bg-accent-900/30 cursor-pointer';
      item.textContent = o.text;
      item.addEventListener('mousedown', function (e) {
        e.preventDefault(); // fires before input's blur, so the click registers
        setSelected(o);
      });
      list.appendChild(item);
    });
    list.classList.remove('hidden');
  }

  var initial = currentOption();
  input.value = initial && initial.value !== '' ? initial.text : '';

  input.addEventListener('focus', function () {
    input.select();
    renderList('');
  });
  input.addEventListener('input', function () {
    renderList(input.value);
  });
  input.addEventListener('blur', function () {
    setTimeout(function () {
      list.classList.add('hidden');
      var sel = currentOption();
      input.value = sel && sel.value !== '' ? sel.text : '';
    }, 150);
  });
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      list.classList.add('hidden');
      input.blur();
    }
  });
});

/**
 * Live Initial/Transmuted grade preview while a teacher types scores, before saving.
 * Mirrors includes/gradeCalc.php's formula client-side for UX only — PHP recomputes and
 * persists the real values on save, so this preview never has to be authoritative.
 */
function initGradePreview(config) {
  var weights = config.weights;
  var transmutation = config.transmutation;
  var items = config.items;
  var students = config.students;

  function lookupTransmuted(initial) {
    if (initial === null) return null;
    // DepEd Order No. 15 s. 2026's transmutation table uses precise 2-decimal boundaries
    // (e.g. 70.00-71.17 -> 75) — look up the raw value directly, don't round to an integer
    // first, or values near a boundary land in the wrong row (mirrors gradeCalc.php).
    var clamped = Math.max(0, Math.min(100, initial));
    for (var i = 0; i < transmutation.length; i++) {
      var row = transmutation[i];
      if (clamped >= row.min && clamped <= row.max) return row.transmuted;
    }
    return null;
  }

  function scoreInput(itemId, studentId) {
    return document.querySelector('input[name="scores[' + itemId + '][' + studentId + ']"]');
  }

  // DepEd Order No. 15 s. 2026's breakdown of the Examinations component — mirrors
  // EX_WEIGHTS in includes/gradeCalc.php. Applied by position (exIndex, from the item's
  // sort_order), since EX is locked to exactly Summative Test 1 / Summative Test 2 / Term
  // Exam with no reordering.
  var EX_WEIGHTS = [0.30, 0.30, 0.40];
  // Set only for a domain-based (Values Education) term: {WW: {cognitive: 0.5, ...}, PT: {...}}
  // — mirrors DOMAIN_LAYOUT / compute_domain_term_grade() in includes/gradeCalc.php.
  var domainShares = config.domainShares || null;

  // Unrounded initial grade -> the table row whose minimum it reaches (mirrors
  // compute_transmuted_grade_exact(); the 6-decimal round only strips floating-point noise).
  function lookupTransmutedExact(initial) {
    if (initial === null) return null;
    var v = Math.max(0, Math.min(100, Math.round(initial * 1e6) / 1e6));
    var best = null;
    transmutation.forEach(function (row) {
      if (row.min <= v && (best === null || row.min > best.min)) best = row;
    });
    return best ? best.transmuted : null;
  }

  function recalcDomainStudent(studentId) {
    var sums = {};
    items.forEach(function (item) {
      if (item.type === 'EX' || !item.domain) return;
      var input = scoreInput(item.id, studentId);
      if (!input || input.value === '' || isNaN(parseFloat(input.value))) return;
      var key = item.type + '-' + item.domain;
      sums[key] = sums[key] || { raw: 0, highest: 0 };
      sums[key].raw += parseFloat(input.value);
      sums[key].highest += item.highest;
    });

    var pct = {};
    ['WW', 'PT'].forEach(function (type) {
      var weighted = 0, shareEntered = 0;
      Object.keys(domainShares[type]).forEach(function (domain) {
        var s = sums[type + '-' + domain];
        var p = (s && s.highest > 0) ? s.raw / s.highest * 100 : null;
        var cell = document.querySelector('[data-preview-domain="' + studentId + '-' + type + '-' + domain + '"]');
        if (cell) cell.textContent = p !== null ? p.toFixed(2) : '—';
        if (p === null) return;
        weighted += p * domainShares[type][domain];
        shareEntered += domainShares[type][domain];
      });
      pct[type] = shareEntered > 0 ? weighted / shareEntered : null;
    });

    var exWeighted = 0, exEntered = 0;
    items.forEach(function (item) {
      if (item.type !== 'EX' || item.exIndex === null || item.highest <= 0) return;
      var input = scoreInput(item.id, studentId);
      var val = input && input.value !== '' ? parseFloat(input.value) : NaN;
      if (isNaN(val)) return;
      exWeighted += val / item.highest * 100 * EX_WEIGHTS[item.exIndex];
      exEntered += EX_WEIGHTS[item.exIndex];
    });
    pct.EX = exEntered > 0 ? exWeighted / exEntered : null;

    var initial = null;
    if (pct.WW !== null && pct.PT !== null && pct.EX !== null) {
      initial = (pct.WW * weights.ww + pct.PT * weights.pt + pct.EX * weights.ex) / 100;
    }
    return { initial: initial === null ? null : Math.round(initial * 100) / 100, transmuted: lookupTransmutedExact(initial) };
  }

  function recalcStudent(studentId) {
    if (domainShares) {
      var domainResult = recalcDomainStudent(studentId);
      showResult(studentId, domainResult.initial, domainResult.transmuted);
      return;
    }
    // Mirrors gradeCalc.php's recompute_term_grade(): a component contributes a running
    // percentage from whichever of its items are filled so far, not just once every item is
    // — so a grade (and any failing grade with it) shows up early instead of hiding behind a
    // blank until the whole term is entered. WW/PT are a plain sum of points; EX is instead a
    // weighted average of its 3 items' own percentages (see EX_WEIGHTS), falling back to the
    // plain-sum method if there aren't exactly 3 EX items (shouldn't normally happen).
    var totals = { WW: { raw: 0, highest: 0, filled: 0 }, PT: { raw: 0, highest: 0, filled: 0 } };
    var exItems = [];

    items.forEach(function (item) {
      var input = scoreInput(item.id, studentId);
      if (!input) return;
      if (item.type === 'EX') {
        exItems.push(item);
        return;
      }
      var c = totals[item.type];
      if (input.value !== '' && !isNaN(parseFloat(input.value))) {
        c.raw += parseFloat(input.value);
        c.highest += item.highest;
        c.filled++;
      }
    });

    var pct = {};
    ['WW', 'PT'].forEach(function (type) {
      var c = totals[type];
      pct[type] = (c.filled > 0 && c.highest > 0) ? (c.raw / c.highest * 100) : null;
    });

    if (exItems.length === 3) {
      var weightedSum = 0, weightEntered = 0;
      exItems.forEach(function (item) {
        var input = scoreInput(item.id, studentId);
        var val = input.value !== '' ? parseFloat(input.value) : NaN;
        if (isNaN(val) || item.highest <= 0 || item.exIndex === null) return;
        var itemPct = val / item.highest * 100;
        weightedSum += itemPct * EX_WEIGHTS[item.exIndex];
        weightEntered += EX_WEIGHTS[item.exIndex];
      });
      pct.EX = weightEntered > 0 ? (weightedSum / weightEntered) : null;
    } else {
      var exRaw = 0, exHighest = 0, exFilled = 0;
      exItems.forEach(function (item) {
        var input = scoreInput(item.id, studentId);
        if (input.value !== '' && !isNaN(parseFloat(input.value))) {
          exRaw += parseFloat(input.value);
          exHighest += item.highest;
          exFilled++;
        }
      });
      pct.EX = (exFilled > 0 && exHighest > 0) ? (exRaw / exHighest * 100) : null;
    }

    var initial = null;
    if (pct.WW !== null && pct.PT !== null && pct.EX !== null) {
      initial = Math.round((pct.WW * weights.ww + pct.PT * weights.pt + pct.EX * weights.ex) / 100 * 100) / 100;
    }
    showResult(studentId, initial, lookupTransmuted(initial));
  }

  function showResult(studentId, initial, transmuted) {
    var initEl = document.querySelector('[data-preview-initial="' + studentId + '"]');
    var transEl = document.querySelector('[data-preview-transmuted="' + studentId + '"]');
    if (initEl) initEl.textContent = initial !== null ? initial.toFixed(2) : '—';
    if (transEl) {
      transEl.textContent = transmuted !== null ? transmuted.toFixed(2) : '—';
      // Mirrors includes/helpers.php's grade_display_class() — flag a failing grade (below
      // 75, the DepEd passing mark) the moment it appears, not just after saving.
      var failing = transmuted !== null && transmuted < 75;
      transEl.classList.toggle('text-rose-600', failing);
      transEl.classList.toggle('dark:text-rose-400', failing);
      transEl.classList.toggle('text-accent-700', !failing);
      transEl.classList.toggle('dark:text-accent-400', !failing);
    }
  }

  students.forEach(function (studentId) {
    items.forEach(function (item) {
      var input = scoreInput(item.id, studentId);
      if (input) {
        input.addEventListener('input', function () { recalcStudent(studentId); });
      }
    });
  });

  // The "Highest score" header field (item_highest[id]) is editable inline in the same grid,
  // but score cells only got their max= attribute once, at page load — editing this field
  // never used to update it. That let a teacher raise a highest score, enter a score that's
  // valid under the NEW value, and have the browser's own stale max= silently block the
  // whole Save Scores submission (both the new highest AND the new scores lost, no error
  // shown beyond the browser's native "value must be less than or equal to N" tooltip). Keep
  // max= (and this preview's own copy of item.highest) in sync live as the teacher types.
  items.forEach(function (item) {
    var highestInput = document.querySelector('input[name="item_highest[' + item.id + ']"]');
    if (!highestInput) return;
    highestInput.addEventListener('input', function () {
      var val = parseFloat(highestInput.value);
      if (isNaN(val) || val <= 0) return;
      item.highest = val;
      document.querySelectorAll('.js-grade-cell[data-item-id="' + item.id + '"]').forEach(function (cell) {
        cell.max = val;
      });
      students.forEach(function (studentId) { recalcStudent(studentId); });
    });
  });
}

/**
 * Lets a teacher copy a block of cells straight from Excel and paste it into the score
 * grid (class_record.php) — it fills across students (rows) and items (columns) starting
 * from whichever cell was focused when pasting, exactly like pasting into a spreadsheet.
 * Each .js-grade-cell carries data-row/data-col so the target cell for each pasted value
 * can be found directly, without needing to walk the DOM.
 */
function initPasteGrid() {
  document.querySelectorAll('.js-grade-cell').forEach(function (input) {
    input.addEventListener('paste', function (e) {
      var clipboard = e.clipboardData || window.clipboardData;
      var text = clipboard ? clipboard.getData('text') : '';
      if (!text) return;

      // Excel copies a multi-cell selection as tab/newline-delimited text; a lone value has
      // neither, so let the browser's normal single-cell paste handle that case untouched.
      if (text.indexOf('\t') === -1 && text.indexOf('\n') === -1) return;
      e.preventDefault();

      var rows = text.replace(/\r/g, '').split('\n');
      if (rows.length && rows[rows.length - 1] === '') rows.pop(); // trailing newline from Excel

      var startRow = parseInt(input.dataset.row, 10);
      var startCol = parseInt(input.dataset.col, 10);

      rows.forEach(function (rowText, rOffset) {
        rowText.split('\t').forEach(function (rawValue, cOffset) {
          var target = document.querySelector('.js-grade-cell[data-row="' + (startRow + rOffset) + '"][data-col="' + (startCol + cOffset) + '"]');
          if (!target || target.disabled) return;
          target.value = rawValue.trim();
          target.dispatchEvent(new Event('input', { bubbles: true }));
          // Brief highlight (#3) so a big Excel paste visibly confirms which cells just
          // landed, before the page ever reloads — CSS animation defined in app.css.
          target.classList.remove('js-just-pasted');
          void target.offsetWidth; // restart the animation if the same cell is pasted into twice in a row
          target.classList.add('js-just-pasted');
          target.addEventListener('animationend', function () {
            target.classList.remove('js-just-pasted');
          }, { once: true });
        });
      });
    });
  });
}

/**
 * Arrow-key navigation between score cells (class_record.php), Excel/Sheets-style — Tab
 * already moves left-to-right, but there was no way to move up/down without reaching for the
 * mouse. Reuses the same data-row/data-col lookup initPasteGrid() already relies on.
 *
 * Up/Down always jump — there's no competing native behavior worth preserving on a single
 * -line number field. Left/Right only jump once the cursor is already at the very start/end
 * of the field, so mid-edit cursor movement (fixing one digit of a 2-digit score) still works
 * normally; selectionStart/End aren't readable on type="number" in every browser, so that
 * check fails open (treated as "at the edge") wherever it isn't supported, rather than
 * trapping the cursor in a cell it can't detect the position in.
 */
function initGridArrowNav() {
  function cellAt(row, col) {
    return document.querySelector('.js-grade-cell[data-row="' + row + '"][data-col="' + col + '"]');
  }

  // type="number" doesn't support selection APIs — some browsers throw on access, others
  // (Chrome) just return null for selectionStart/End without throwing at all. Either way,
  // treat "position unknown" as "at the edge" so the jump is never silently blocked.
  function caretAtStart(input) {
    try {
      var s = input.selectionStart, e = input.selectionEnd;
      if (s === null || e === null) return true;
      return s === 0 && e === 0;
    } catch (err) {
      return true;
    }
  }

  function caretAtEnd(input) {
    try {
      var s = input.selectionStart, e = input.selectionEnd;
      if (s === null || e === null) return true;
      return s === input.value.length && e === input.value.length;
    } catch (err) {
      return true;
    }
  }

  document.querySelectorAll('.js-grade-cell').forEach(function (input) {
    input.addEventListener('keydown', function (e) {
      var row = parseInt(input.dataset.row, 10);
      var col = parseInt(input.dataset.col, 10);
      var target = null;

      if (e.key === 'ArrowUp') {
        target = cellAt(row - 1, col);
      } else if (e.key === 'ArrowDown') {
        target = cellAt(row + 1, col);
      } else if (e.key === 'ArrowLeft') {
        if (!caretAtStart(input)) return;
        target = cellAt(row, col - 1);
      } else if (e.key === 'ArrowRight') {
        if (!caretAtEnd(input)) return;
        target = cellAt(row, col + 1);
      } else {
        return;
      }

      if (target && !target.disabled) {
        e.preventDefault();
        target.focus();
        target.select();
      }
    });
  });
}

/**
 * Opens/closes the Mix student-picker modals on teacher/claim.php and admin/assignments.php.
 * One event-delegated DOMContentLoaded listener (no per-instance handlers) — a page can have
 * several pre-rendered modals (one per term-mode panel), each toggled purely via its own
 * hidden/flex class, no AJAX. Closes on the Cancel button or a click directly on the dark
 * backdrop (not on clicks inside the panel itself, which would otherwise close it while
 * someone's mid-click on a checkbox near the edge).
 */
function initMixPicker() {
  document.addEventListener('click', function (e) {
    var opener = e.target.closest('[data-mix-modal-target]');
    if (opener) {
      var modal = document.getElementById(opener.getAttribute('data-mix-modal-target'));
      if (modal) {
        modal.classList.remove('hidden');
      }
      return;
    }
    var closer = e.target.closest('[data-mix-modal-close]');
    if (closer) {
      var modalToClose = closer.closest('[data-mix-modal]');
      if (modalToClose) {
        modalToClose.classList.add('hidden');
      }
      return;
    }
    if (e.target.hasAttribute('data-mix-modal')) {
      // Direct click on the backdrop itself (event target === the modal root, not a descendant).
      e.target.classList.add('hidden');
    }
  });
}

/**
 * teacher/claim.php's "Whole School Year vs. By Term" toggle — only shown for a section where
 * nothing has been claimed yet (claim_availability()'s 'fresh' mode), since that's the only
 * state where both are still genuinely open choices. Each toggle group is one container
 * carrying data-claim-mode-toggle="<prefix>"; its two buttons carry
 * data-claim-mode-btn="<prefix>-year"/"<prefix>-term", and the two sibling panels carry the
 * matching data-claim-mode-panel attribute.
 */
function initClaimModeToggle() {
  document.querySelectorAll('[data-claim-mode-toggle]').forEach(function (toggle) {
    var prefix = toggle.getAttribute('data-claim-mode-toggle');
    var buttons = toggle.querySelectorAll('[data-claim-mode-btn]');
    var panels = document.querySelectorAll('[data-claim-mode-panel^="' + prefix + '-"]');

    function activate(target) {
      panels.forEach(function (panel) {
        panel.classList.toggle('hidden', panel.getAttribute('data-claim-mode-panel') !== target);
      });
      buttons.forEach(function (btn) {
        var active = btn.getAttribute('data-claim-mode-btn') === target;
        btn.classList.toggle('bg-accent-600', active);
        btn.classList.toggle('text-white', active);
        btn.classList.toggle('bg-white', !active);
        btn.classList.toggle('dark:bg-slate-800', !active);
        btn.classList.toggle('border', !active);
        btn.classList.toggle('border-slate-200', !active);
        btn.classList.toggle('dark:border-slate-700', !active);
        btn.classList.toggle('text-slate-600', !active);
        btn.classList.toggle('dark:text-slate-300', !active);
      });
    }

    buttons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        activate(btn.getAttribute('data-claim-mode-btn'));
      });
    });
  });
}

/**
 * teacher/class_record.php's "Reasons for failing grades" block — shows the free-text
 * textarea only when a student's reason `<select>` is set to "Other", matching whichever
 * value was already saved on page load (server-rendered via the `hidden` class, not this
 * function — this only handles it changing afterward).
 */
/**
 * class_record.php's Excel-paste tip banner (#4) — starts hidden in the HTML (so a returning
 * teacher who already dismissed it never sees even a brief flash of it) and this decides
 * whether to actually show it, based on the same localStorage flag the dismiss button sets.
 * One shared flag for every class record, not per-assignment — the tip's the same everywhere.
 */
function initDismissibleTip() {
  var banner = document.getElementById('paste-tip-banner');
  if (!banner) return;
  var dismissKey = 'classRecordTipDismissed';
  try {
    if (!localStorage.getItem(dismissKey)) {
      banner.classList.remove('hidden');
    }
  } catch (e) {
    banner.classList.remove('hidden'); // localStorage unavailable — default to showing it
  }
  var dismissBtn = document.getElementById('paste-tip-dismiss');
  if (dismissBtn) {
    dismissBtn.addEventListener('click', function () {
      banner.classList.add('hidden');
      try {
        localStorage.setItem(dismissKey, '1');
      } catch (e) {}
    });
  }
}

/**
 * Shows/hides a field (e.g. the Major picker on admin/students.php and admin/assignments.php)
 * based on whether the currently-selected option of a paired <select> is a Special Program
 * section — each relevant <option> carries data-special="1"/"0", and the <select> itself
 * carries data-special-target="<id of the field wrapper to show/hide>". Runs once on load
 * (so an edit form pre-selecting a special section starts with the field visible) and again
 * on every change.
 */
function initSpecialSectionToggle() {
  document.querySelectorAll('[data-special-target]').forEach(function (select) {
    var target = document.getElementById(select.getAttribute('data-special-target'));
    if (!target) return;
    function sync() {
      var opt = select.options[select.selectedIndex];
      target.hidden = !opt || opt.getAttribute('data-special') !== '1';
    }
    select.addEventListener('change', sync);
    sync();
  });
}

/**
 * admin/assignments.php: picking a Major forces "Applies To" back to All Students and locks
 * it, since a major-scoped assignment and a sex-split (M/F/MIX) one are mutually exclusive
 * (see db/migrations/0019's chk_sst_major_sex_scope). $majorSelect carries
 * data-major-select="#idOfSexScopeSelect" pointing at the select to lock. A disabled select
 * simply isn't submitted, so the server naturally sees no sex_scope and falls back to its own
 * 'ALL' default — no hidden fallback input needed.
 */
function initMajorSexScopeLock() {
  document.querySelectorAll('[data-major-select]').forEach(function (majorSelect) {
    var sexScopeSelect = document.querySelector(majorSelect.getAttribute('data-major-select'));
    if (!sexScopeSelect) return;
    function sync() {
      var hasMajor = majorSelect.value !== '';
      if (hasMajor) sexScopeSelect.value = 'ALL';
      sexScopeSelect.disabled = hasMajor;
    }
    majorSelect.addEventListener('change', sync);
    sync();
  });
}

function initFailReasonToggle() {
  document.querySelectorAll('.js-fail-reason-select').forEach(function (select) {
    var studentId = select.getAttribute('data-student-id');
    var textarea = document.querySelector('.js-fail-reason-other[data-other-for="' + studentId + '"]');
    if (!textarea) return;
    select.addEventListener('change', function () {
      textarea.classList.toggle('hidden', select.value !== 'other');
    });
  });
}

/** adviser/remarks.php's per-student "Other, specify" textarea (plus its character-limit hint,
 * hence toggling a wrapper div rather than the textarea alone) — same shape as
 * initFailReasonToggle() above, kept as its own function since the two pickers are unrelated
 * features. */
function initRemarkToggle() {
  document.querySelectorAll('.js-remark-select').forEach(function (select) {
    var studentId = select.getAttribute('data-student-id');
    var wrap = document.querySelector('.js-remark-other-wrap[data-other-for="' + studentId + '"]');
    if (!wrap) return;
    select.addEventListener('change', function () {
      wrap.classList.toggle('hidden', select.value !== 'other');
    });
  });
}
