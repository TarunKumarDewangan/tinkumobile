import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { toast } from 'react-toastify';
import { demoApi, rupee, today, errorText, useDemoMeta, CONDITION_FIELDS, CAT_ICON } from './demoLib';
import { DemoFrame, Suggest, Payments, CatChip } from './demoShared';

let keySeq = 1;
const WARRANTY = { mobile_new: '1 Year Brand Warranty', laptop_new: '1 Year Brand Warranty', mobile_old: '7 Days Checking', laptop_old: '7 Days Checking', accessory: '' };

export default function DemoSale() {
  const meta = useDemoMeta();
  const navigate = useNavigate();
  const [date, setDate] = useState(today());
  const [billType, setBillType] = useState('pakka');
  const [party, setParty] = useState({ name: '', phone: '', address: '' });
  const [scan, setScan] = useState('');
  const [cart, setCart] = useState([]);
  const [extra, setExtra] = useState('');
  const [cash, setCash] = useState('');
  const [cashOnReceipt, setCashOnReceipt] = useState(true);
  const [exchange, setExchange] = useState([]);
  const [payments, setPayments] = useState([{ mode: 'CASH', amount: '' }]);
  const [notes, setNotes] = useState('');
  const [saving, setSaving] = useState(false);
  const scanRef = useRef(null);
  const cats = useMemo(() => meta?.categories || {}, [meta]);

  const unitsInCart = cart.filter(c => c.unit).map(c => c.unit.id);

  const addProduct = (p, unit = null) => {
    if (p.source === 'real') { toast.warn(`${p.name} abhi demo stock me nahi hai — pehle Demo Purchase se lo (asli data se copy ban jayegi).`); return; }
    const serial = !!cats[p.category]?.serial;
    if (serial && unit && unitsInCart.includes(unit.id)) { toast.info(`${unit.serial} pehle se bill me hai`); return; }
    if (!serial) {
      const existing = cart.find(c => c.product.id === p.id);
      if (existing) {
        setCart(cs => cs.map(c => (c.key === existing.key ? { ...c, qty: c.qty + 1 } : c)));
        return;
      }
      if (p.stock < 1) { toast.warn(`${p.name}: stock khatam`); return; }
    } else if (!unit) {
      const free = (p.units || []).filter(u => !unitsInCart.includes(u.id));
      if (!free.length) { toast.warn(`${p.name}: stock me koi piece nahi`); return; }
      unit = free.length === 1 ? free[0] : null;
    }
    setCart(cs => [...cs, {
      key: keySeq++, product: p, unit, qty: 1, price: Number(p.selling_price) || '',
      warranty: WARRANTY[p.category] ?? '',
    }]);
  };

  const lookupRaw = async (q) => {
    const s = q.trim();
    if (!s) return;
    try {
      const r = await demoApi.get('/lookup', { q: s });
      if (r.sold) toast.error(r.message);
      else if (r.unit) addProduct(r.product, r.unit);
      else if (r.matches?.length === 1) addProduct(r.matches[0]);
      else if (r.matches?.length > 1) { toast.info('Kai product mile — list se chuno'); return; }
      else toast.warn(`"${s}" nahi mila`);
      setScan('');
    } catch (e) { toast.error(errorText(e)); }
    scanRef.current?.focus();
  };

  const scanFetcher = useCallback(q => demoApi.get('/lookup', { q }).then(r => (r.unit ? [{ ...r.product, __unit: r.unit }] : (r.matches || []))), []);
  const partyFetcher = useCallback(q => demoApi.get('/parties', { q, kind: 'CUSTOMER' }), []);

  const setItem = (key, patch) => setCart(cs => cs.map(c => (c.key === key ? { ...c, ...patch } : c)));

  const lines = useMemo(() => cart.map(c => {
    const qty = cats[c.product.category]?.serial ? 1 : Number(c.qty) || 0;
    const line = (Number(c.price) || 0) * qty;
    const rate = Number(c.product.gst_rate) || 0;
    const tax = rate > 0 ? line - line / (1 + rate / 100) : 0;
    const cost = (c.unit ? Number(c.unit.cost_ex_gst) : Number(c.product.last_cost)) * qty;
    return { qty, line, tax, cost, below: Number(c.product.min_price) > 0 && Number(c.price) < Number(c.product.min_price) };
  }), [cart, cats]);

  const itemsTotal = lines.reduce((s, l) => s + l.line, 0);
  const gstTotal = lines.reduce((s, l) => s + l.tax, 0);
  const extraN = Number(extra) || 0;
  const cashN = Number(cash) || 0;
  const raw = itemsTotal - extraN - cashN;
  const grand = Math.round(raw);
  const exchangeTotal = exchange.reduce((s, x) => s + (Number(x.value) || 0), 0);
  const payNow = grand - exchangeTotal;
  const paid = payments.reduce((s, p) => s + (Number(p.amount) || 0), 0);
  const balance = payNow - paid;
  const profit = lines.reduce((s, l) => s + (l.line - l.tax - l.cost), 0) - extraN - cashN;

  const problems = useMemo(() => {
    const out = [];
    if (!cart.length) out.push('Bill me kuch nahi hai — scan karo');
    cart.forEach((c, i) => {
      if (cats[c.product.category]?.serial && !c.unit) out.push(`Line ${i + 1}: ${cats[c.product.category].serial} chuno`);
      if (!(Number(c.price) > 0)) out.push(`Line ${i + 1}: price`);
      if (!cats[c.product.category]?.serial && Number(c.qty) > c.product.stock) out.push(`${c.product.name}: sirf ${c.product.stock} stock`);
    });
    exchange.forEach((x, i) => {
      if (!x.name.trim() || !x.serial.trim() || !(Number(x.value) > 0)) out.push(`Exchange ${i + 1}: naam, ${cats[x.category]?.serial || 'serial'} aur keemat bharo`);
    });
    if (balance > 0.5 && !party.name.trim() && !party.id) out.push('Baaki paisa hai — customer ka naam likho');
    return out;
  }, [cart, exchange, cats, balance, party]);

  const save = async () => {
    if (problems.length) { toast.warn(problems[0]); return; }
    setSaving(true);
    try {
      const r = await demoApi.post('/sales', {
        date, bill_type: billType, notes: notes || null,
        party: party.id ? { id: party.id } : (party.name.trim() ? party : null),
        items: cart.map(c => ({ product_id: c.product.id, unit_id: c.unit?.id, qty: Number(c.qty) || 1, price: Number(c.price), warranty: c.warranty || null })),
        extra_discount: extraN, cash_discount: cashN, cash_discount_on_receipt: cashOnReceipt,
        exchange: exchange.map(x => ({ category: x.category, name: x.name, brand: x.brand || null, serial: x.serial.trim(), value: Number(x.value), attributes: x.cond, selling_price: Number(x.selling_price) || 0 })),
        payments: payments.map(p => ({ mode: p.mode, amount: Number(p.amount) || 0 })),
      });
      toast.success(`Demo sale saved: ${r.sale.invoice_no}`);
      navigate(`/demo/sales/${r.sale.id}`);
    } catch (e) {
      toast.error(errorText(e));
    } finally {
      setSaving(false);
    }
  };

  useEffect(() => {
    const onKey = e => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); save(); }
      if (e.key === 'F2') { e.preventDefault(); scanRef.current?.focus(); }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  });

  if (!meta) return <DemoFrame title="Sale"><div className="dl-empty">Loading…</div></DemoFrame>;

  return (
    <DemoFrame
      title="Sale"
      sub="IMEI / serial / barcode scan karo, ya naam likho. F2 = scan box, Ctrl+S = save."
      actions={<Link className="dl-btn" to="/demo/sales">All sales →</Link>}
    >
      <div className="dl-split">
        <div>
          <div className="dl-card dl-scan">
            <Suggest
              inputRef={scanRef} autoFocus value={scan} onChange={setScan}
              placeholder="🔍  IMEI / Serial / barcode scan karo — ya naam likho (Enter)"
              fetcher={scanFetcher} onEnterRaw={lookupRaw}
              onPick={p => { addProduct(p, p.__unit || null); setScan(''); setTimeout(() => scanRef.current?.focus(), 0); }}
              render={p => (
                <>
                  <span>{CAT_ICON[p.category]}</span><b>{p.name}</b>
                  {p.__unit ? <span className="r">{p.__unit.serial}</span>
                    : p.source === 'real' ? <span className="r">asli product · demo stock 0</span>
                    : <span className="r">stock {p.stock} · {rupee(p.selling_price)}</span>}
                </>
              )}
            />
          </div>

          <div className="dl-card">
            <h2>Bill items</h2>
            {cart.length === 0 && <div className="dl-empty">Abhi khaali hai — upar scan karo.</div>}
            {cart.map((c, i) => {
              const cat = cats[c.product.category] || {};
              const l = lines[i];
              const free = (c.product.units || []).filter(u => u.id === c.unit?.id || !unitsInCart.includes(u.id));
              return (
                <div className="dl-line" key={c.key}>
                  <div className="dl-line-head">
                    <CatChip cat={c.product.category} meta={meta} />
                    <b>{c.product.name}</b>
                    {c.product.attributes && Object.values(c.product.attributes).filter(Boolean).length > 0 && (
                      <span className="dl-hint">{Object.values(c.product.attributes).filter(Boolean).join(' · ')}</span>
                    )}
                    <button type="button" className="dl-x" aria-label="Remove" onClick={() => setCart(cs => cs.filter(x => x.key !== c.key))}>×</button>
                  </div>
                  <div className="dl-grid">
                    {cat.serial ? (
                      <label className="dl-f" style={{ gridColumn: 'span 2' }}>{cat.serial}
                        <select value={c.unit?.id || ''} onChange={e => setItem(c.key, { unit: free.find(u => u.id === Number(e.target.value)) || null })}>
                          <option value="">— chuno ({free.length} stock me) —</option>
                          {free.map(u => (
                            <option key={u.id} value={u.id}>
                              {u.serial}{u.attributes?.grade ? ` · ${u.attributes.grade}` : ''}{u.attributes?.color ? ` · ${u.attributes.color}` : ''}
                            </option>
                          ))}
                        </select>
                      </label>
                    ) : (
                      <label className="dl-f">Qty <span className="dl-hint">(stock {c.product.stock})</span>
                        <input className="num" type="number" min="1" max={c.product.stock} value={c.qty} onChange={e => setItem(c.key, { qty: e.target.value })} onFocus={e => e.target.select()} />
                      </label>
                    )}
                    <label className="dl-f">Price (incl. GST)
                      <input className={`num ${l.below ? 'err' : ''}`} type="number" min="0" value={c.price} onChange={e => setItem(c.key, { price: e.target.value })} onFocus={e => e.target.select()} />
                    </label>
                    <label className="dl-f">Warranty
                      <input value={c.warranty} onChange={e => setItem(c.key, { warranty: e.target.value })} />
                    </label>
                  </div>
                  <div className="dl-line-foot">
                    {l.below && <span style={{ color: 'var(--dl-bad)' }}>Min price {rupee(c.product.min_price)} se kam!</span>}
                    {Number(c.product.mrp) > 0 && <span>MRP <b>{rupee(c.product.mrp)}</b></span>}
                    <span>GST {Number(c.product.gst_rate)}% <b>{rupee(l.tax, 2)}</b></span>
                    <span>Margin <b style={{ color: l.line - l.tax - l.cost < 0 ? 'var(--dl-bad)' : undefined }}>{rupee(l.line - l.tax - l.cost)}</b></span>
                    <span>Total <b>{rupee(l.line)}</b></span>
                  </div>
                </div>
              );
            })}
          </div>

          <div className="dl-card">
            <div className="dl-row" style={{ justifyContent: 'space-between' }}>
              <h2 style={{ margin: 0 }}>Exchange (purana phone / laptop liya)</h2>
              <div className="dl-row">
                {['mobile_old', 'laptop_old'].map(k => (
                  <button key={k} type="button" className="dl-btn" onClick={() => setExchange(xs => [...xs, { key: keySeq++, category: k, name: '', brand: '', serial: '', value: '', selling_price: '', cond: {} }])}>
                    + {cats[k]?.label}
                  </button>
                ))}
              </div>
            </div>
            {exchange.map((x, i) => (
              <div className="dl-line" key={x.key} style={{ marginTop: 10 }}>
                <div className="dl-line-head">
                  <CatChip cat={x.category} meta={meta} /><span className="dl-hint">2nd hand stock me chala jayega</span>
                  <button type="button" className="dl-x" aria-label="Remove" onClick={() => setExchange(xs => xs.filter(y => y.key !== x.key))}>×</button>
                </div>
                <div className="dl-grid">
                  <label className="dl-f" style={{ gridColumn: 'span 2' }}>Model
                    <input value={x.name} placeholder="e.g. Redmi Note 10" onChange={e => setExchange(xs => xs.map((y, j) => (j === i ? { ...y, name: e.target.value } : y)))} />
                  </label>
                  <label className="dl-f">{cats[x.category]?.serial}
                    <input value={x.serial} onChange={e => setExchange(xs => xs.map((y, j) => (j === i ? { ...y, serial: e.target.value } : y)))} />
                  </label>
                  <label className="dl-f">Keemat (kitne me liya)
                    <input className="num" type="number" min="0" value={x.value} onChange={e => setExchange(xs => xs.map((y, j) => (j === i ? { ...y, value: e.target.value } : y)))} />
                  </label>
                  <label className="dl-f">Bechne ka price
                    <input className="num" type="number" min="0" value={x.selling_price} onChange={e => setExchange(xs => xs.map((y, j) => (j === i ? { ...y, selling_price: e.target.value } : y)))} />
                  </label>
                  {CONDITION_FIELDS.slice(0, 3).map(f => (
                    <label className="dl-f" key={f.key}>{f.label}
                      {f.options ? (
                        <select value={x.cond[f.key] || ''} onChange={e => setExchange(xs => xs.map((y, j) => (j === i ? { ...y, cond: { ...y.cond, [f.key]: e.target.value } } : y)))}>
                          <option value="">—</option>{f.options.map(o => <option key={o}>{o}</option>)}
                        </select>
                      ) : (
                        <input value={x.cond[f.key] || ''} placeholder={f.placeholder || ''} onChange={e => setExchange(xs => xs.map((y, j) => (j === i ? { ...y, cond: { ...y.cond, [f.key]: e.target.value } } : y)))} />
                      )}
                    </label>
                  ))}
                </div>
              </div>
            ))}
          </div>
        </div>

        <aside className="dl-card dl-sticky" aria-label="Bill summary">
          <div className="dl-row" style={{ justifyContent: 'space-between' }}>
            <div className="dl-seg">
              <button type="button" className={billType === 'pakka' ? 'on' : ''} onClick={() => setBillType('pakka')}>Pakka</button>
              <button type="button" className={billType === 'kaccha' ? 'on' : ''} onClick={() => setBillType('kaccha')}>Kaccha</button>
            </div>
            <input type="date" value={date} onChange={e => setDate(e.target.value)} style={{ width: 150 }} aria-label="Date" />
          </div>

          <div style={{ marginTop: 10 }}>
            <label className="dl-f">Customer
              <Suggest value={party.name} placeholder="Naam (khaali = walk-in)"
                onChange={v => setParty(p => ({ ...p, name: v, id: undefined, real_id: undefined }))} fetcher={partyFetcher}
                onPick={p => setParty({ id: p.id || undefined, real_id: p.source === 'real' ? p.real_id : undefined, name: p.name, phone: p.phone || '', address: p.address || '' })}
                render={p => <>{p.source === 'real' && <span className="dl-chip muted">asli</span>}<b>{p.name}</b><span className="r">{p.phone || ''} {Number(p.balance) > 0 ? `· baaki ${rupee(p.balance)}` : ''}</span></>} />
            </label>
            {!party.id && (
              <div className="dl-row" style={{ marginTop: 6 }}>
                <input value={party.phone} placeholder="Phone" inputMode="tel" onChange={e => setParty(p => ({ ...p, phone: e.target.value }))} style={{ flex: 1 }} />
                <input value={party.address} placeholder="Address" onChange={e => setParty(p => ({ ...p, address: e.target.value }))} style={{ flex: 1 }} />
              </div>
            )}
          </div>

          <div className="dl-sum" style={{ marginTop: 12 }}>
            <div><span className="muted">Items ({cart.length})</span><span>{rupee(itemsTotal, 2)}</span></div>
            <div><span className="muted">incl. GST</span><span className="muted">{rupee(gstTotal, 2)}</span></div>
            <div className="dl-row" style={{ justifyContent: 'space-between', alignItems: 'center' }}>
              <span className="muted">Discount</span>
              <input className="num" type="number" min="0" style={{ width: 110 }} value={extra} placeholder="0" onChange={e => setExtra(e.target.value)} />
            </div>
            <div className="dl-row" style={{ justifyContent: 'space-between', alignItems: 'center' }}>
              <span className="muted">Cash discount</span>
              <input className="num" type="number" min="0" style={{ width: 110 }} value={cash} placeholder="0" onChange={e => setCash(e.target.value)} />
            </div>
            {cashN > 0 && (
              <label style={{ display: 'flex', gap: 6, alignItems: 'center', fontSize: '.78rem', cursor: 'pointer' }}>
                <input type="checkbox" style={{ width: 'auto' }} checked={cashOnReceipt} onChange={e => setCashOnReceipt(e.target.checked)} />
                Cash discount receipt pe dikhao
              </label>
            )}
            <div><span className="muted">Round off</span><span>{rupee(grand - raw, 2)}</span></div>
          </div>
          <div className="dl-total"><span>TOTAL</span><b>{rupee(grand)}</b></div>
          {cashN > 0 && !cashOnReceipt && <p className="dl-note">Receipt pe {rupee(grand + cashN)} chhapega (cash discount nahi dikhega)</p>}
          {exchangeTotal > 0 && (
            <div className="dl-sum">
              <div><span className="muted">Exchange</span><span className="neg">− {rupee(exchangeTotal)}</span></div>
              <div><b>Ab lena hai</b><b>{rupee(payNow)}</b></div>
            </div>
          )}

          <h2 style={{ marginTop: 12 }}>Payment</h2>
          <Payments value={payments} onChange={setPayments} modes={(meta.payment_modes || []).filter(m => m !== 'PAYABLE')} total={payNow} />
          <div className="dl-sum" style={{ marginTop: 8 }}>
            <div><b>{balance > 0.5 ? 'Baaki (udhaar)' : balance < -0.5 ? 'Wapas dena' : 'Pura mila'}</b><b style={{ color: balance > 0.5 ? 'var(--dl-bad)' : undefined }}>{rupee(Math.abs(balance))}</b></div>
            <div><span className="muted">Est. profit</span><span style={{ color: profit < 0 ? 'var(--dl-bad)' : 'var(--dl-good)', fontWeight: 700 }}>{rupee(profit)}</span></div>
          </div>
          <label className="dl-f" style={{ marginTop: 10 }}>Notes
            <input value={notes} onChange={e => setNotes(e.target.value)} placeholder="optional" />
          </label>

          {problems.length > 0 && <p className="dl-note" style={{ marginTop: 10 }}>⚠ {problems[0]}{problems.length > 1 ? ` (+${problems.length - 1})` : ''}</p>}
          <button type="button" className="dl-btn primary big" style={{ marginTop: 10 }} disabled={saving} onClick={save}>
            {saving ? 'Saving…' : 'Save & receipt  (Ctrl+S)'}
          </button>
        </aside>
      </div>
    </DemoFrame>
  );
}
