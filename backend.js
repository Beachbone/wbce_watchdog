/**
 * WBCE Watchdog – backend.js (auto-included by WBCE for admin tools)
 *
 * @module   wbce_watchdog
 * @version  0.7.0
 * @author   Jürgen Auerbach
 * @license  GNU General Public License
 */

function wdEsc(s) {
    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function wdAddFeed() {
    var box = document.getElementById('wd-feeds');
    if (!box) { return; }
    var i = box.querySelectorAll('.wd-feed-row').length;
    while (box.querySelector('[name="feed_url[' + i + ']"]')) { i++; }
    var row = document.createElement('div');
    row.className = 'wd-feed-row';
    row.innerHTML =
        '<input type="checkbox" switch="bool" name="feed_enabled[' + i + ']" id="wd-feed-on-' + i + '" value="1" checked>' +
        '<label for="wd-feed-on-' + i + '"><span class="sr-only">' + wdEsc(window.wdFeedActive) + '</span></label>' +
        '<input type="text" name="feed_label[' + i + ']" value="" placeholder="' + wdEsc(window.wdFeedLabel) + '" aria-label="' + wdEsc(window.wdFeedLabel) + '" class="wd-feed-label">' +
        '<input type="text" inputmode="url" name="feed_url[' + i + ']" value="" placeholder="' + wdEsc(window.wdFeedUrl) + '" aria-label="' + wdEsc(window.wdFeedUrl) + '" class="wd-feed-url">' +
        '<button type="button" class="wd-icon-btn" onclick="wdRemoveRow(this)"><i class="fa fa-trash-o" aria-hidden="true"></i><span class="sr-only">' + wdEsc(window.wdFeedRemove) + '</span></button>';
    box.appendChild(row);
    row.querySelector('.wd-feed-url').focus();
}

function wdRemoveRow(btn) {
    var row = btn.closest('.wd-feed-row');
    if (!row) { return; }
    // Keep the focus inside the list: next row, else the previous one, else the add button.
    var next = row.nextElementSibling || row.previousElementSibling;
    var card = row.closest('.wd-acc');
    row.parentNode.removeChild(row);
    var target = next ? next.querySelector('.wd-feed-url') : (card ? card.querySelector('.cp-buttons-row button') : null);
    if (target) { target.focus(); }
}

function wdModeChanged(mode) {
    var sat = document.getElementById('wd-mode-satellite');
    var hub = document.getElementById('wd-mode-hub');
    if (sat) { sat.hidden = (mode !== 'satellite'); }
    if (hub) { hub.hidden = (mode !== 'hub'); }
}

function wdOpenGuide(url) {
    // Explicit size/feature string so browsers open a real window instead of
    // a tab (target="_blank" alone opens a tab in most modern browsers).
    var win = window.open(url, 'wd_guide', 'noopener,width=900,height=800,resizable=yes,scrollbars=yes');
    if (win) { win.focus(); }
    return false; // always stop the plain <a href> fallback from also firing
}

/*
 * Accordion (Einstellungen): without JS every section stays open. On load the
 * closed ones collapse; the head button toggles aria-expanded + hidden body.
 * The switch beside it is a separate control and never toggles the section.
 */
function wdAccSet(card, open) {
    var btn = card.querySelector('.wd-acc-toggle');
    var body = card.querySelector('.wd-acc-body');
    if (!btn || !body) { return; }
    card.classList.toggle('is-open', open);
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    body.hidden = !open;
}

function wdInit() {
    var cards = document.querySelectorAll('.wbce_watchdog-tool [data-wd-acc]');
    for (var i = 0; i < cards.length; i++) {
        wdAccSet(cards[i], cards[i].classList.contains('is-open'));
    }

    // Donation hint (hub only): shown until dismissed once in this browser.
    // A cosmetic per-browser preference, so localStorage is enough.
    var donate = document.getElementById('wd-donate-hint');
    if (donate) {
        var dismissed = false;
        try { dismissed = localStorage.getItem('wd_donate_dismissed') === '1'; } catch (e) {}
        donate.hidden = dismissed;
    }
}

document.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target.closest('.wd-acc-toggle, [data-wd-donate-close]') : null;
    if (!t) { return; }
    if (t.classList.contains('wd-acc-toggle')) {
        var card = t.closest('[data-wd-acc]');
        wdAccSet(card, t.getAttribute('aria-expanded') !== 'true');
        return;
    }
    var donate = document.getElementById('wd-donate-hint');
    if (donate) { donate.hidden = true; }
    try { localStorage.setItem('wd_donate_dismissed', '1'); } catch (err) {}
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', wdInit);
} else {
    wdInit();
}

/*
 * Busy state for slow actions (check run, test message, self test, hub poll):
 * a submit button carrying data-wd-busy shows a spinner and the given text
 * while the request runs, and further clicks are ignored. The button is not
 * set to disabled, so it keeps its contrast and stays readable.
 */
document.addEventListener('submit', function (e) {
    var form = e.target;
    var btn = form.querySelector ? form.querySelector('button[data-wd-busy]') : null;
    if (!btn) { return; }
    if (form.getAttribute('data-wd-sending') === '1') {
        e.preventDefault();
        return;
    }
    // A confirm() in onsubmit may have cancelled the submission already.
    if (e.defaultPrevented) { return; }
    var text = btn.getAttribute('data-wd-busy');
    form.setAttribute('data-wd-sending', '1');
    btn.setAttribute('data-wd-label', btn.innerHTML);
    while (btn.firstChild) { btn.removeChild(btn.firstChild); }
    var ico = document.createElement('i');
    ico.className = 'fa fa-spinner fa-spin';
    ico.setAttribute('aria-hidden', 'true');
    btn.appendChild(ico);
    btn.appendChild(document.createTextNode(' ' + text));
    btn.classList.add('is-busy');
    btn.setAttribute('aria-disabled', 'true');
    btn.setAttribute('aria-busy', 'true');
    // Live region next to the button (inside a button it is often not read out);
    // filled after insertion so screen readers announce the change.
    var live = document.createElement('span');
    live.className = 'sr-only';
    live.setAttribute('role', 'status');
    form.appendChild(live);
    setTimeout(function () { live.textContent = text; }, 50);
});

// Coming back via the browser's back button (bfcache) restores the buttons.
window.addEventListener('pageshow', function () {
    var forms = document.querySelectorAll('form[data-wd-sending]');
    for (var i = 0; i < forms.length; i++) {
        var btn = forms[i].querySelector('button[data-wd-busy]');
        var live = forms[i].querySelector('.sr-only[role="status"]');
        if (live) { live.parentNode.removeChild(live); }
        forms[i].removeAttribute('data-wd-sending');
        if (btn && btn.hasAttribute('data-wd-label')) {
            btn.innerHTML = btn.getAttribute('data-wd-label');
            btn.removeAttribute('data-wd-label');
            btn.classList.remove('is-busy');
            btn.removeAttribute('aria-disabled');
            btn.removeAttribute('aria-busy');
        }
    }
});


function wdTogglePw(el) {
    var inp = el.closest('.wd-input-wrap').querySelector('input');
    var ico = el.querySelector('i');
    var show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    ico.className = 'fa ' + (show ? 'fa-eye-slash' : 'fa-eye');
    el.setAttribute('aria-pressed', show ? 'true' : 'false');
}

/* ---------------------------------------------------------------------
 * 0.7.0: history strip – tooltip on hover, arrow keys when focused
 * (the text goes to a polite live region for screen readers).
 * ------------------------------------------------------------------- */
(function () {
    var tip = null, active = null;

    function bars(strip) { return strip.querySelectorAll('.wd-bk, span[data-tip]'); }

    function show(strip, bar, announce) {
        if (!bar || !bar.getAttribute('data-tip')) { return; }
        if (active) { active.classList.remove('is-active'); }
        active = bar;
        bar.classList.add('is-active');
        if (!tip) { tip = document.createElement('div'); tip.className = 'wd-tip'; }
        if (tip.parentNode !== strip) { strip.appendChild(tip); }
        tip.textContent = bar.getAttribute('data-tip');
        var left = bar.offsetLeft + bar.offsetWidth / 2 - tip.offsetWidth / 2;
        tip.style.left = Math.max(0, Math.min(left, strip.clientWidth - tip.offsetWidth)) + 'px';
        if (announce) {
            var live = document.querySelector('[data-wd-strip-live]');
            if (live) { live.textContent = tip.textContent; }
        }
    }

    function hide() {
        if (active) { active.classList.remove('is-active'); active = null; }
        if (tip && tip.parentNode) { tip.parentNode.removeChild(tip); }
    }

    function stripOf(el) { return el && el.closest ? el.closest('[data-wd-strip], .wd-rt') : null; }

    document.addEventListener('mouseover', function (e) {
        var strip = stripOf(e.target);
        if (!strip) { return; }
        var bar = e.target.closest('.wd-bk, span[data-tip]');
        if (bar && bar !== active) { show(strip, bar, false); }
    });
    document.addEventListener('mouseout', function (e) {
        var strip = stripOf(e.target);
        if (strip && !strip.contains(e.relatedTarget) && document.activeElement !== strip) { hide(); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { hide(); return; }
        var strip = document.activeElement;
        if (!strip || !strip.hasAttribute || !strip.hasAttribute('data-wd-strip')) { return; }
        var list = bars(strip), i = Array.prototype.indexOf.call(list, active);
        if (e.key === 'ArrowLeft')  { i = i < 0 ? list.length - 1 : Math.max(0, i - 1); }
        else if (e.key === 'ArrowRight') { i = i < 0 ? list.length - 1 : Math.min(list.length - 1, i + 1); }
        else if (e.key === 'Home') { i = 0; }
        else if (e.key === 'End')  { i = list.length - 1; }
        else { return; }
        e.preventDefault();
        show(strip, list[i], true);
    });
    document.addEventListener('focusin', function (e) {
        if (e.target.hasAttribute && e.target.hasAttribute('data-wd-strip')) {
            var list = bars(e.target);
            show(e.target, list[list.length - 1], true);
        }
    });
    document.addEventListener('focusout', function (e) {
        if (e.target.hasAttribute && e.target.hasAttribute('data-wd-strip')) { hide(); }
    });
})();

/*
 * Core files tab: "select all" for the accept form. The box only appears
 * with JavaScript; without it every row is ticked on its own.
 */
function wdIntInit() {
    var all = document.querySelectorAll('.wbce_watchdog-tool .wd-int-all');
    for (var i = 0; i < all.length; i++) {
        (function (head) {
            var form = head.closest('form');
            var boxes = form.querySelectorAll('input[name="paths[]"]');
            var sync = function () {
                var n = 0;
                for (var j = 0; j < boxes.length; j++) { n += boxes[j].checked ? 1 : 0; }
                head.checked = n > 0 && n === boxes.length;
                head.indeterminate = n > 0 && n < boxes.length;
            };
            head.hidden = false;
            head.addEventListener('change', function () {
                for (var j = 0; j < boxes.length; j++) { boxes[j].checked = head.checked; }
                sync();
            });
            for (var j = 0; j < boxes.length; j++) { boxes[j].addEventListener('change', sync); }
            sync();
        })(all[i]);
    }
    // Bulk quarantine skips the form check (the reason is only needed for
    // accepting), so its own confirmation box is checked here; the server
    // checks it again.
    var bq = document.querySelectorAll('.wbce_watchdog-tool .wd-int-bq-btn');
    for (var k = 0; k < bq.length; k++) {
        bq[k].addEventListener('click', function (e) {
            var box = this.form ? this.form.querySelector('.wd-int-bq-confirm') : null;
            if (box && !box.checked) {
                e.preventDefault();
                box.required = true;
                box.reportValidity();
                box.required = false;
                box.focus();
            }
        });
    }
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', wdIntInit);
} else {
    wdIntInit();
}
