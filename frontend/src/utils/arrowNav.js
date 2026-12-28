/**
 * Arrow-key navigation between fields on the sales / purchase / 2nd hand
 * screens (and any pop-up opened on them).
 *
 *  ↑ / ↓   go to the field above / below (by position on screen, so in an
 *          item table ↓ lands on the same column of the next row)
 *  ← / →   go to the previous / next field — inside a text box only once
 *          the cursor is already at the start / end of the text
 *
 * Left alone, so nothing that already uses arrows breaks:
 *  - anything another handler already handled (react-select menus etc.)
 *  - ↑/↓ in boxes with a suggestion list (<input list=...>)
 *  - ←/→ in date boxes (they move between day / month / year)
 *  - textarea ↑/↓ unless the cursor is on its first / last line
 *  - menus and list boxes (.dropdown-menu, role=listbox / menu)
 *  - Alt / Ctrl / Shift / Meta combinations
 */

const FIELD_SELECTOR = [
  'input:not([type=hidden])',
  'select',
  'textarea',
  'button',
  'a[href]',
  '[tabindex]:not([tabindex="-1"])',
].join(',');

const TEXT_TYPES = new Set(['text', 'search', 'tel', 'url', 'email', 'password', 'number', '']);

function isUsable(el) {
  if (el.disabled || el.readOnly) return false;
  if (el.getAttribute('tabindex') === '-1') return false;
  if (el.closest('[aria-hidden="true"], .dropdown-menu, [role="listbox"], [role="menu"]')) return false;
  if (el.type === 'file') return false;
  if (!el.getClientRects().length) return false;
  const st = getComputedStyle(el);
  if (st.visibility === 'hidden' || st.display === 'none') return false;
  // react-select keeps a 1px hidden input around for form submit
  const r = el.getBoundingClientRect();
  return r.width > 2 && r.height > 2;
}

/** Where arrow keys may move: the top pop-up if one is open, else the page. */
function currentScope() {
  const modals = document.querySelectorAll('.modal.show');
  if (modals.length) return modals[modals.length - 1];
  return document.querySelector('.page-body');
}

function caretInfo(el) {
  try {
    const { selectionStart: s, selectionEnd: e, value } = el;
    if (s == null) return null;
    return { s, e, len: value.length, value };
  } catch {
    return null; // number / email boxes don't expose the caret
  }
}

/** May this key leave the field, or does the field need it itself? */
function fieldLetsGo(el, key) {
  const tag = el.tagName;
  const vertical = key === 'ArrowUp' || key === 'ArrowDown';

  if (tag === 'TEXTAREA') {
    const c = caretInfo(el);
    if (!c || c.s !== c.e) return false;
    if (key === 'ArrowLeft') return c.s === 0;
    if (key === 'ArrowRight') return c.s === c.len;
    if (key === 'ArrowUp') return !c.value.slice(0, c.s).includes('\n');
    return !c.value.slice(c.s).includes('\n');
  }

  if (tag === 'INPUT') {
    const type = (el.getAttribute('type') || '').toLowerCase();
    if (vertical) return !el.hasAttribute('list'); // suggestion list uses ↑/↓
    if (type === 'date' || type === 'datetime-local' || type === 'time' || type === 'month') return false;
    if (TEXT_TYPES.has(type)) {
      const c = caretInfo(el);
      if (!c) return true; // number box: no caret to protect, jump straight away
      if (c.s === 0 && c.e === c.len) return true; // whole value selected (just arrived) — keep going
      if (c.s !== c.e) return false; // part selected — arrow just collapses it
      return key === 'ArrowLeft' ? c.s === 0 : c.s === c.len;
    }
    return true; // checkbox, radio, range, colour…
  }

  return true; // select, button, link
}

function fields(scope) {
  return Array.from(scope.querySelectorAll(FIELD_SELECTOR)).filter(isUsable);
}

/** Nearest field straight above / below — sideways distance costs double. */
function verticalNeighbour(from, list, down) {
  const a = from.getBoundingClientRect();
  // Stay inside the same section box (.card) while it has a field that way —
  // on two-column screens ↓ shouldn't hop across into the other column.
  const card = from.closest('.card');
  let best = null;
  let bestScore = Infinity;
  for (const el of list) {
    if (el === from || from.contains(el) || el.contains(from)) continue;
    const b = el.getBoundingClientRect();
    const dy = down ? b.top - a.top : a.top - b.top;
    if (dy <= 8) continue; // same row or wrong way
    const gap = Math.max(0, b.left - a.right, a.left - b.right);
    const centreShift = Math.abs((b.left + b.right) / 2 - (a.left + a.right) / 2);
    const otherSection = card && !card.contains(el) ? 2000 : 0;
    const score = dy + gap * 2 + centreShift * 0.05 + otherSection;
    if (score < bestScore) { bestScore = score; best = el; }
  }
  return best;
}

function moveTo(el) {
  el.focus({ preventScroll: true });
  el.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  // typing straight away replaces the old value, like a billing screen
  if (el.tagName === 'INPUT' && TEXT_TYPES.has((el.getAttribute('type') || '').toLowerCase())) {
    try { el.select(); } catch { /* some types can't be selected */ }
  }
}

/** Start listening. `isActive()` decides per key press (e.g. by route). Returns an uninstall function. */
export function installArrowNav(isActive) {
  const onKeyDown = (e) => {
    if (!['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(e.key)) return;
    if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.isComposing) return;
    if (!isActive()) return;

    const from = e.target;
    if (!(from instanceof HTMLElement) || !from.matches(FIELD_SELECTOR)) return;
    if (from.closest('.dropdown-menu, [role="listbox"], [role="menu"]')) return;
    const scope = currentScope();
    if (!scope || !scope.contains(from)) return;
    if (!fieldLetsGo(from, e.key)) return;

    const list = fields(scope);
    let target = null;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      target = verticalNeighbour(from, list, e.key === 'ArrowDown');
    } else {
      const i = list.indexOf(from);
      if (i !== -1) target = list[e.key === 'ArrowRight' ? i + 1 : i - 1] || null;
    }
    if (!target) {
      // nothing that way — still don't let a closed <select> or a number box
      // silently change its value
      const t = (from.getAttribute('type') || '').toLowerCase();
      if (from.tagName === 'SELECT' || (from.tagName === 'INPUT' && t === 'number' && (e.key === 'ArrowUp' || e.key === 'ArrowDown'))) e.preventDefault();
      return;
    }

    e.preventDefault(); // stops a closed <select> / number box changing its value
    moveTo(target);
  };

  document.addEventListener('keydown', onKeyDown);
  return () => document.removeEventListener('keydown', onKeyDown);
}

/** Screens where arrow navigation is on. */
export function arrowNavRoute(pathname) {
  return /^\/(sales|purchases|old-mobiles)(\/|$)/.test(pathname);
}
