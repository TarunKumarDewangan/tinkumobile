import { useEffect, useRef, useState } from 'react';
import { NavLink } from 'react-router-dom';
import { CAT_ICON } from './demoLib';
import './demo.css';

export function CatChip({ cat, meta }) {
  const c = meta?.categories?.[cat];
  if (!c) return null;
  return (
    <span className={`dl-chip cat-${c.group} ${c.second_hand ? 'old' : ''}`}>
      {CAT_ICON[cat]} {c.label}
    </span>
  );
}

export function DemoFrame({ title, sub, children, actions }) {
  const links = [
    ['/demo', 'Lab', true], ['/demo/purchase', '+ Purchase'], ['/demo/sale', '+ Sale'], ['/demo/stock', 'Stock'],
    ['/demo/purchases', 'Purchases'], ['/demo/sales', 'Sales'], ['/demo/books', 'Daybook & Reports'],
  ];
  return (
    <div className="dl">
      <div className="dl-banner"><b>DEMO</b> Ye demo hai — asli stock, ledger, daybook ya report pe koi asar nahi.</div>
      <nav className="dl-nav" aria-label="Demo Lab">
        {links.map(([to, label, end]) => <NavLink key={to} to={to} end={end}>{label}</NavLink>)}
      </nav>
      {(title || actions) && (
        <div className="dl-row" style={{ justifyContent: 'space-between', alignItems: 'flex-start', marginBottom: 12 }}>
          <div>
            {title && <h1>{title}</h1>}
            {sub && <p className="dl-sub">{sub}</p>}
          </div>
          {actions && <div className="dl-row">{actions}</div>}
        </div>
      )}
      {children}
    </div>
  );
}

/** Text box with a suggestion list (keyboard: ↑ ↓ Enter, Esc). */
export function Suggest({ value, onChange, onPick, fetcher, render, placeholder, inputRef, autoFocus, onEnterRaw, className }) {
  const [list, setList] = useState([]);
  const [open, setOpen] = useState(false);
  const [hi, setHi] = useState(0);
  // callers may pass a new function each render; only the text and open state drive a fetch
  const fetchRef = useRef(fetcher);
  useEffect(() => { fetchRef.current = fetcher; });

  useEffect(() => {
    if (!open || !value) return undefined;
    let live = true;
    const t = setTimeout(() => {
      fetchRef.current(value).then(r => { if (live) { setList(r || []); setHi(0); } }).catch(() => {});
    }, 180);
    return () => { live = false; clearTimeout(t); };
  }, [value, open]);

  const pick = (item) => { onPick(item); setOpen(false); setList([]); };

  return (
    <div className="dl-suggest">
      <input
        ref={inputRef} autoFocus={autoFocus} value={value} placeholder={placeholder} className={className}
        onChange={e => { onChange(e.target.value); setOpen(true); }}
        onFocus={() => setOpen(true)}
        onBlur={() => setTimeout(() => setOpen(false), 150)}
        onKeyDown={e => {
          if (e.key === 'ArrowDown') { e.preventDefault(); setHi(h => Math.min(h + 1, list.length - 1)); }
          else if (e.key === 'ArrowUp') { e.preventDefault(); setHi(h => Math.max(h - 1, 0)); }
          else if (e.key === 'Escape') setOpen(false);
          else if (e.key === 'Enter') {
            if (open && list[hi]) { e.preventDefault(); pick(list[hi]); }
            else if (onEnterRaw) { e.preventDefault(); onEnterRaw(value); }
          }
        }}
      />
      {open && value && list.length > 0 && (
        <ul role="listbox">
          {list.map((item, i) => (
            <li key={i} className={i === hi ? 'on' : ''} onMouseDown={e => { e.preventDefault(); pick(item); }}>{render(item)}</li>
          ))}
        </ul>
      )}
    </div>
  );
}

/** Split payment rows: mode + amount. */
export function Payments({ value, onChange, modes, total, allowPayable }) {
  const list = modes.filter(m => allowPayable || m !== 'PAYABLE');
  const set = (i, k, v) => onChange(value.map((p, j) => (j === i ? { ...p, [k]: v } : p)));
  const paid = value.reduce((s, p) => s + (p.mode === 'PAYABLE' ? 0 : Number(p.amount) || 0), 0);
  return (
    <div>
      {value.map((p, i) => (
        <div className="dl-pay" key={i}>
          <select value={p.mode} onChange={e => set(i, 'mode', e.target.value)} aria-label="Payment mode">
            {list.map(m => <option key={m} value={m}>{m === 'PAYABLE' ? 'Baad me (udhaar)' : m}</option>)}
          </select>
          <input className="num" type="number" min="0" value={p.mode === 'PAYABLE' ? '' : p.amount} disabled={p.mode === 'PAYABLE'}
            placeholder="0" aria-label="Amount" onChange={e => set(i, 'amount', e.target.value)} onFocus={e => e.target.select()} />
          <button type="button" className="dl-x" title="Remove" onClick={() => onChange(value.filter((_, j) => j !== i))} disabled={value.length === 1}>×</button>
        </div>
      ))}
      <div className="dl-row" style={{ justifyContent: 'space-between', marginTop: 6 }}>
        <button type="button" className="dl-link" onClick={() => onChange([...value, { mode: 'UPI', amount: '' }])}>+ Split payment</button>
        {total > 0 && Math.round(total - paid) > 0 && (
          <button type="button" className="dl-link" onClick={() => {
            const rest = Math.max(0, Math.round(total - paid));
            const idx = value.findIndex(p => p.mode !== 'PAYABLE' && !(Number(p.amount) > 0));
            if (idx >= 0) set(idx, 'amount', rest); else onChange([...value, { mode: 'CASH', amount: rest }]);
          }}>Fill balance</button>
        )}
      </div>
    </div>
  );
}
