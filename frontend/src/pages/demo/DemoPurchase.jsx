import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { toast } from 'react-toastify';
import { demoApi, rupee, today, errorText, useDemoMeta, PRODUCT_FIELDS, CONDITION_FIELDS, CAT_ICON } from './demoLib';
import { DemoFrame, Suggest, Payments, CatChip } from './demoShared';

let keySeq = 1;
const newLine = (category, meta) => {
  const c = meta?.categories?.[category] || {};
  return {
    key: keySeq++, category, product_id: null, real_product_id: null, name: '', brand: '', type: '', barcode: '', attrs: {}, cond: {},
    qty: 1, rate: '', rate_mode: 'ex', td: '', cd: '', gst_rate: c.gst ?? 18,
    selling_price: '', mrp: '', low_stock_at: '', serials: c.serial ? [''] : [],
  };
};

const lineMath = (l, secondHand) => {
  const gst = secondHand ? 0 : Number(l.gst_rate) || 0;
  let list = Number(l.rate) || 0;
  if (l.rate_mode === 'incl' && gst > 0) list = list / (1 + gst / 100);
  const rate = list * (1 - (Number(l.td) || 0) / 100) * (1 - (Number(l.cd) || 0) / 100);
  const qty = Number(l.qty) || 0;
  const ex = Math.round(rate * qty * 100) / 100;
  const tax = Math.round(ex * gst) / 100;
  return { list: Math.round(list * 100) / 100, rate, gst, ex, tax, total: ex + tax, costIncl: rate * (1 + gst / 100) };
};

export default function DemoPurchase() {
  const meta = useDemoMeta();
  const [mode, setMode] = useState('bill');
  const [party, setParty] = useState({ name: '', phone: '', gstin: '', id_proof: '' });
  const [billNo, setBillNo] = useState('');
  const [date, setDate] = useState(today());
  const [lines, setLines] = useState([]);
  const [billDiscount, setBillDiscount] = useState('');
  const [payments, setPayments] = useState([{ mode: 'CASH', amount: '' }]);
  const [notes, setNotes] = useState('');
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(null);
  const serialRefs = useRef({});

  const secondHand = mode === 'second_hand';
  const cats = useMemo(() => meta?.categories || {}, [meta]);
  const tiles = Object.entries(cats).filter(([, c]) => (secondHand ? c.second_hand : true));

  // switching to 2nd hand drops lines that can't be bought second hand
  useEffect(() => {
    if (secondHand) setLines(ls => ls.filter(l => cats[l.category]?.second_hand));
  }, [secondHand]); // eslint-disable-line react-hooks/exhaustive-deps

  const setLine = (key, patch) => setLines(ls => ls.map(l => (l.key === key ? { ...l, ...patch } : l)));
  const setQty = (l, q) => {
    const qty = Math.max(1, Math.min(500, parseInt(q, 10) || 1));
    const patch = { qty };
    if (cats[l.category]?.serial) {
      patch.serials = Array.from({ length: qty }, (_, i) => l.serials[i] || '');
    }
    setLine(l.key, patch);
  };

  const math = useMemo(() => lines.map(l => lineMath(l, secondHand)), [lines, secondHand]);
  const exTotal = math.reduce((s, m) => s + m.ex, 0);
  const gstTotal = math.reduce((s, m) => s + m.tax, 0);
  const disc = Number(billDiscount) || 0;
  const raw = exTotal + gstTotal - disc;
  const grand = Math.round(raw);
  const paid = payments.reduce((s, p) => s + (p.mode === 'PAYABLE' ? 0 : Number(p.amount) || 0), 0);
  const pieces = lines.reduce((s, l) => s + (Number(l.qty) || 0), 0);

  const partyFetcher = useCallback(q => demoApi.get('/parties', { q }), []);
  const productFetcher = useCallback(category => q => demoApi.get('/products', { q, category, limit: 10 }), []);

  const pickProduct = (l, p) => setLine(l.key, {
    product_id: p.id || null, real_product_id: p.source === 'real' ? p.real_id : null, name: p.name, brand: p.brand || '', type: p.type || '', barcode: p.barcode || '',
    attrs: p.attributes || {}, gst_rate: Number(p.gst_rate),
    rate: Number(p.last_cost) > 0 ? Number(p.last_cost) : l.rate, rate_mode: 'ex',
    selling_price: Number(p.selling_price) || '', mrp: Number(p.mrp) || '',
    ...(p.source === 'real' ? { gst_rate: secondHand ? 0 : Number(p.gst_rate) } : {}),
  });

  const problems = useMemo(() => {
    const out = [];
    if (!party.name.trim() && !party.id) out.push(secondHand ? 'Seller ka naam likho' : 'Supplier chuno');
    if (!lines.length) out.push('Kam se kam ek item jodo');
    lines.forEach((l, i) => {
      if (!l.name.trim()) out.push(`Line ${i + 1}: product ka naam`);
      if (!(Number(l.rate) > 0)) out.push(`Line ${i + 1}: rate`);
      if (cats[l.category]?.serial && l.serials.some(s => !s.trim())) out.push(`Line ${i + 1}: ${cats[l.category].serial} bharo`);
    });
    const all = lines.flatMap(l => l.serials.map(s => s.trim()).filter(Boolean));
    const dup = all.find((s, i) => all.indexOf(s) !== i);
    if (dup) out.push(`${dup} do baar likha hai`);
    return out;
  }, [party, lines, cats, secondHand]);

  const reset = () => {
    setLines([]); setParty({ name: '', phone: '', gstin: '', id_proof: '' }); setBillNo(''); setBillDiscount('');
    setPayments([{ mode: 'CASH', amount: '' }]); setNotes('');
  };

  const save = async () => {
    if (problems.length) { toast.warn(problems[0]); return; }
    setSaving(true);
    try {
      const body = {
        mode, date, bill_no: billNo || null, notes: notes || null, bill_discount: disc,
        party: party.id ? { id: party.id, phone: party.phone, gstin: party.gstin, id_proof: party.id_proof } : party,
        payments: payments.map(p => ({ mode: p.mode, amount: Number(p.amount) || 0 })),
        items: lines.map((l, i) => ({
          product_id: l.product_id || undefined,
          real_product_id: l.real_product_id || undefined,
          product: l.product_id ? undefined : {
            category: l.category, name: l.name, brand: l.brand || null, type: l.type || null, barcode: l.barcode || null,
            attributes: l.attrs, gst_rate: Number(l.gst_rate), low_stock_at: Number(l.low_stock_at) || 0,
          },
          qty: Number(l.qty), list_rate: math[i].list, trade_disc_pct: Number(l.td) || 0, cash_disc_pct: Number(l.cd) || 0,
          gst_rate: Number(l.gst_rate), selling_price: Number(l.selling_price) || 0, mrp: Number(l.mrp) || 0,
          serials: l.serials.map(s => s.trim()),
          unit_attributes: l.serials.length ? l.serials.map(() => ({ ...l.attrs, ...l.cond })) : [],
        })),
      };
      const r = await demoApi.post('/purchases', body);
      setSaved(r.purchase);
      toast.success(`Demo purchase saved: ${r.purchase.voucher_no}`);
      reset();
    } catch (e) {
      toast.error(errorText(e));
    } finally {
      setSaving(false);
    }
  };

  useEffect(() => {
    const onKey = e => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); save(); } };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  });

  if (!meta) return <DemoFrame title="Purchase"><div className="dl-empty">Loading…</div></DemoFrame>;

  return (
    <DemoFrame
      title={secondHand ? '2nd hand purchase' : 'Purchase (supplier bill)'}
      sub={secondHand ? 'Kisi insaan se purana phone / laptop kharido.' : 'Supplier ke bill se naya mobile, laptop ya accessory kharido.'}
      actions={<Link className="dl-btn" to="/demo/purchases">All purchases →</Link>}
    >
      {saved && (
        <div className="dl-card" style={{ borderColor: '#86efac', background: '#f0fdf4', marginBottom: 12 }}>
          ✅ Saved <b>{saved.voucher_no}</b> · {rupee(saved.grand_total)} —{' '}
          <Link to={`/demo/purchases/${saved.id}`}>dekho</Link>{' '}·{' '}
          <button type="button" className="dl-link" onClick={() => setSaved(null)}>band karo</button>
        </div>
      )}

      <div className="dl-split">
        <div>
          <div className="dl-card">
            <div className="dl-row" style={{ justifyContent: 'space-between' }}>
              <div className="dl-seg" role="tablist" aria-label="Purchase type">
                <button type="button" className={!secondHand ? 'on' : ''} onClick={() => setMode('bill')}>🏢 Supplier bill</button>
                <button type="button" className={secondHand ? 'on' : ''} onClick={() => setMode('second_hand')}>👤 2nd hand (insaan se)</button>
              </div>
              <label className="dl-f" style={{ width: 160 }}>Date
                <input type="date" value={date} onChange={e => setDate(e.target.value)} />
              </label>
            </div>

            <div className="dl-grid" style={{ marginTop: 12 }}>
              <label className="dl-f" style={{ gridColumn: 'span 2' }}>{secondHand ? 'Seller ka naam' : 'Supplier'}
                <Suggest
                  value={party.name} placeholder={secondHand ? 'e.g. Rahul Verma' : 'Supplier ka naam likho…'}
                  onChange={v => setParty(p => ({ ...p, name: v, id: undefined, real_id: undefined }))}
                  fetcher={partyFetcher}
                  onPick={p => setParty({ id: p.id || undefined, real_id: p.source === 'real' ? p.real_id : undefined, name: p.name, phone: p.phone || '', gstin: p.gstin || '', id_proof: p.id_proof || '' })}
                  render={p => <>{p.source === 'real' && <span className="dl-chip muted">asli</span>}<b>{p.name}</b> <span className="r">{p.phone || ''} {Number(p.balance) ? `· bal ${rupee(Math.abs(p.balance))} ${p.balance > 0 ? 'Dr' : 'Cr'}` : ''}</span></>}
                />
              </label>
              <label className="dl-f">Phone
                <input value={party.phone} inputMode="tel" onChange={e => setParty(p => ({ ...p, phone: e.target.value }))} />
              </label>
              {secondHand ? (
                <label className="dl-f">ID proof
                  <input value={party.id_proof} placeholder="Aadhaar / DL no." onChange={e => setParty(p => ({ ...p, id_proof: e.target.value }))} />
                </label>
              ) : (
                <>
                  <label className="dl-f">GSTIN
                    <input value={party.gstin} onChange={e => setParty(p => ({ ...p, gstin: e.target.value.toUpperCase() }))} />
                  </label>
                  <label className="dl-f">Bill no.
                    <input value={billNo} onChange={e => setBillNo(e.target.value)} />
                  </label>
                </>
              )}
            </div>
          </div>

          <div className="dl-card">
            <h2>Kya kharida? — type chuno</h2>
            <div className="dl-tiles">
              {tiles.map(([k, c]) => (
                <button key={k} type="button" className="dl-tile" onClick={() => setLines(ls => [...ls, newLine(k, meta)])}>
                  <span className="ico">{CAT_ICON[k]}</span>
                  <span>{c.label}<small>{c.serial ? `${c.serial} ke saath` : 'qty me'}{c.second_hand ? ' · GST nahi' : ''}</small></span>
                </button>
              ))}
            </div>
          </div>

          {lines.length === 0 && <div className="dl-card dl-empty">Upar se product type chuno — line yahan aa jayegi.</div>}

          {lines.map((l, idx) => {
            const c = cats[l.category] || {};
            const m = math[idx];
            const fields = PRODUCT_FIELDS[c.group] || [];
            return (
              <div className="dl-line" key={l.key}>
                <div className="dl-line-head">
                  <span className="dl-chip muted">{idx + 1}</span>
                  <CatChip cat={l.category} meta={meta} />
                  {l.product_id ? <span className="dl-chip good">Demo product</span>
                    : l.real_product_id ? <span className="dl-chip good" title="Asli product ki copy demo me banegi — asli data nahi badlega">Asli product se (copy)</span>
                    : (l.name && <span className="dl-chip muted">Naya product banega</span>)}
                  <button type="button" className="dl-x" aria-label="Remove line" onClick={() => setLines(ls => ls.filter(x => x.key !== l.key))}>×</button>
                </div>

                <div className="dl-grid">
                  <label className="dl-f" style={{ gridColumn: 'span 2' }}>Product
                    <Suggest
                      value={l.name} autoFocus placeholder={c.group === 'laptop' ? 'e.g. HP 15s FQ5111TU' : c.group === 'mobile' ? 'e.g. Vivo Y28 5G' : 'e.g. boAt Rockerz 255'}
                      onChange={v => setLine(l.key, { name: v, product_id: null, real_product_id: null })}
                      fetcher={productFetcher(l.category)} onPick={p => pickProduct(l, p)}
                      render={p => <>{p.source === 'real' && <span className="dl-chip muted">asli</span>}<b>{p.name}</b><span className="r">{[p.attributes?.ram, p.attributes?.storage, p.attributes?.color].filter(Boolean).join(' / ')} {p.source === 'real' ? `· buy ${rupee(p.last_cost)}` : `· stock ${p.stock} · last ${rupee(p.last_cost)}`}</span></>}
                    />
                  </label>
                  <label className="dl-f">Brand
                    <input value={l.brand} onChange={e => setLine(l.key, { brand: e.target.value })} disabled={!!(l.product_id || l.real_product_id)} />
                  </label>
                  {c.group === 'accessory' && (
                    <>
                      <label className="dl-f">Type
                        <select value={l.type} onChange={e => setLine(l.key, { type: e.target.value })} disabled={!!(l.product_id || l.real_product_id)}>
                          <option value="">— chuno —</option>
                          {(meta.accessory_types || []).map(t => <option key={t}>{t}</option>)}
                        </select>
                      </label>
                      <label className="dl-f">Barcode
                        <input value={l.barcode} placeholder="scan karo" onChange={e => setLine(l.key, { barcode: e.target.value })} disabled={!!(l.product_id || l.real_product_id)} />
                      </label>
                    </>
                  )}
                  {fields.map(f => (
                    <label className="dl-f" key={f.key}>{f.label}
                      {f.options ? (
                        <select value={l.attrs[f.key] || ''} onChange={e => setLine(l.key, { attrs: { ...l.attrs, [f.key]: e.target.value } })}>
                          <option value="">—</option>
                          {f.options.map(o => <option key={o}>{o}</option>)}
                        </select>
                      ) : (
                        <input value={l.attrs[f.key] || ''} placeholder={f.placeholder || ''}
                          onChange={e => setLine(l.key, { attrs: { ...l.attrs, [f.key]: e.target.value } })} />
                      )}
                    </label>
                  ))}
                </div>

                <div className="dl-grid" style={{ marginTop: 10 }}>
                  <label className="dl-f">Qty
                    <input className="num" type="number" min="1" value={l.qty} onChange={e => setQty(l, e.target.value)} onFocus={e => e.target.select()} />
                  </label>
                  <label className="dl-f">Rate {secondHand ? '' : (
                    <select value={l.rate_mode} onChange={e => setLine(l.key, { rate_mode: e.target.value })}
                      style={{ padding: '0 4px', fontSize: '.68rem', width: 'auto', display: 'inline', marginLeft: 4, border: 0, background: 'transparent', fontWeight: 700 }}>
                      <option value="ex">ex-GST</option><option value="incl">incl. GST</option>
                    </select>
                  )}
                    <input className="num" type="number" min="0" value={l.rate} onChange={e => setLine(l.key, { rate: e.target.value })} onFocus={e => e.target.select()} />
                  </label>
                  {!secondHand && (
                    <>
                      <label className="dl-f">Trade disc %
                        <input className="num" type="number" min="0" value={l.td} placeholder="0" onChange={e => setLine(l.key, { td: e.target.value })} />
                      </label>
                      <label className="dl-f">Cash disc %
                        <input className="num" type="number" min="0" value={l.cd} placeholder="0" onChange={e => setLine(l.key, { cd: e.target.value })} />
                      </label>
                      <label className="dl-f">GST %
                        <select value={l.gst_rate} onChange={e => setLine(l.key, { gst_rate: e.target.value })}>
                          {[0, 5, 12, 18, 28].map(g => <option key={g} value={g}>{g}%</option>)}
                        </select>
                      </label>
                    </>
                  )}
                  <label className="dl-f">Selling price
                    <input className="num" type="number" min="0" value={l.selling_price} onChange={e => setLine(l.key, { selling_price: e.target.value })} />
                  </label>
                  {!secondHand && (
                    <label className="dl-f">MRP
                      <input className="num" type="number" min="0" value={l.mrp} onChange={e => setLine(l.key, { mrp: e.target.value })} />
                    </label>
                  )}
                  {c.group === 'accessory' && !l.product_id && (
                    <label className="dl-f">Alert jab stock ≤
                      <input className="num" type="number" min="0" value={l.low_stock_at} placeholder="0" onChange={e => setLine(l.key, { low_stock_at: e.target.value })} />
                    </label>
                  )}
                </div>

                {c.second_hand && (
                  <div className="dl-grid" style={{ marginTop: 10 }}>
                    {CONDITION_FIELDS.map(f => (
                      <label className="dl-f" key={f.key}>{f.label}
                        {f.options ? (
                          <select value={l.cond[f.key] || ''} onChange={e => setLine(l.key, { cond: { ...l.cond, [f.key]: e.target.value } })}>
                            <option value="">—</option>
                            {f.options.map(o => <option key={o}>{o}</option>)}
                          </select>
                        ) : (
                          <input value={l.cond[f.key] || ''} placeholder={f.placeholder || ''} onChange={e => setLine(l.key, { cond: { ...l.cond, [f.key]: e.target.value } })} />
                        )}
                      </label>
                    ))}
                  </div>
                )}

                {c.serial && (
                  <div className="dl-serials">
                    {l.serials.map((s, i) => (
                      <label className="dl-f" key={i}>{c.serial} {l.serials.length > 1 ? i + 1 : ''}
                        <input value={s} placeholder="scan / type, Enter = agla"
                          ref={el => { serialRefs.current[`${l.key}-${i}`] = el; }}
                          onChange={e => setLine(l.key, { serials: l.serials.map((x, j) => (j === i ? e.target.value : x)) })}
                          onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); serialRefs.current[`${l.key}-${i + 1}`]?.focus(); } }} />
                      </label>
                    ))}
                  </div>
                )}

                <div className="dl-line-foot">
                  {m.gst > 0 && <span>Rate after disc <b>{rupee(m.rate, 2)}</b></span>}
                  {m.gst > 0 && <span>Cost / pc incl. GST <b>{rupee(m.costIncl, 2)}</b></span>}
                  {Number(l.selling_price) > 0 && m.rate > 0 && (
                    <span>Margin / pc <b>{rupee(Number(l.selling_price) / (1 + m.gst / 100) - m.rate, 0)}</b></span>
                  )}
                  <span>Line total <b>{rupee(m.total, 2)}</b></span>
                </div>
              </div>
            );
          })}

          <div className="dl-card">
            <label className="dl-f">Notes
              <input value={notes} onChange={e => setNotes(e.target.value)} placeholder="optional" />
            </label>
          </div>
        </div>

        <aside className="dl-card dl-sticky" aria-label="Bill summary">
          <h2>Bill summary</h2>
          <div className="dl-sum">
            <div><span className="muted">Lines / pieces</span><span>{lines.length} / {pieces}</span></div>
            <div><span className="muted">Amount (ex-GST)</span><span>{rupee(exTotal, 2)}</span></div>
            {!secondHand && <div><span className="muted">GST</span><span>{rupee(gstTotal, 2)}</span></div>}
            <div className="dl-row" style={{ justifyContent: 'space-between', alignItems: 'center' }}>
              <span className="muted">Bill discount</span>
              <input className="num" type="number" min="0" style={{ width: 110 }} value={billDiscount} placeholder="0" onChange={e => setBillDiscount(e.target.value)} />
            </div>
            <div><span className="muted">Round off</span><span>{rupee(grand - raw, 2)}</span></div>
          </div>
          <div className="dl-total"><span>TOTAL</span><b>{rupee(grand)}</b></div>

          <h2 style={{ marginTop: 10 }}>Payment</h2>
          <Payments value={payments} onChange={setPayments} modes={meta.payment_modes || []} total={grand} allowPayable />
          <div className="dl-sum" style={{ marginTop: 8 }}>
            <div><span className="muted">Diya</span><span>{rupee(paid)}</span></div>
            <div><b>{grand - paid > 0 ? 'Dena baaki (payable)' : grand - paid < 0 ? 'Zyada diya' : 'Pura chuka'}</b><b>{rupee(Math.abs(grand - paid))}</b></div>
          </div>

          {problems.length > 0 && <p className="dl-note" style={{ marginTop: 10 }}>⚠ {problems[0]}{problems.length > 1 ? ` (+${problems.length - 1})` : ''}</p>}
          <button type="button" className="dl-btn primary big" style={{ marginTop: 10 }} disabled={saving} onClick={save}>
            {saving ? 'Saving…' : 'Save purchase  (Ctrl+S)'}
          </button>
          <p className="dl-hint" style={{ marginTop: 8 }}>Ledger me: {party.name || 'party'} ke khaate me {rupee(grand)} Cr{paid > 0 ? `, aur ${rupee(paid)} Dr (payment)` : ''}.</p>
        </aside>
      </div>
    </DemoFrame>
  );
}
