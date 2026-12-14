import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { toast } from 'react-toastify';
import pinGate from '../../utils/pinGate';
import { demoApi, rupee, errorText, useDemoMeta } from './demoLib';
import { DemoFrame, CatChip } from './demoShared';

const fmtDate = d => (d ? new Date(d).toLocaleDateString('en-GB') : '');
const attrText = a => Object.entries(a || {}).filter(([, v]) => v).map(([, v]) => v).join(' · ');

function LedgerPreview({ rows }) {
  if (!rows?.length) return null;
  return (
    <div className="dl-card">
      <h2>Ledger me kya gaya (demo)</h2>
      <div className="dl-table-wrap">
        <table>
          <thead><tr><th>Party</th><th>Type</th><th>Narration</th><th className="r">Dr</th><th className="r">Cr</th></tr></thead>
          <tbody>
            {rows.map(r => (
              <tr key={r.id}>
                <td>{r.party_name}</td><td><span className="dl-chip muted">{r.voucher_type}</span></td><td>{r.particulars}</td>
                <td className="r">{Number(r.debit) ? rupee(r.debit) : '—'}</td><td className="r">{Number(r.credit) ? rupee(r.credit) : '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

// ───────────────────────────── purchases

export function DemoPurchases() {
  const [rows, setRows] = useState(null);
  const [mode, setMode] = useState('');
  useEffect(() => { demoApi.get('/purchases', { mode }).then(setRows).catch(e => toast.error(errorText(e))); }, [mode]);
  const label = { bill: 'Supplier bill', second_hand: '2nd hand', exchange: 'Exchange' };
  return (
    <DemoFrame title="Purchases" actions={<Link className="dl-btn primary" to="/demo/purchase">+ New purchase</Link>}>
      <div className="dl-seg" style={{ marginBottom: 12 }}>
        {[['', 'All'], ['bill', 'Supplier bill'], ['second_hand', '2nd hand'], ['exchange', 'Exchange']].map(([k, l]) => (
          <button key={k} type="button" className={mode === k ? 'on' : ''} onClick={() => setMode(k)}>{l}</button>
        ))}
      </div>
      <div className="dl-card dl-table-wrap">
        {!rows ? <div className="dl-empty">Loading…</div> : rows.length === 0 ? <div className="dl-empty">Abhi koi purchase nahi.</div> : (
          <table>
            <thead><tr><th>Date</th><th>No.</th><th>Type</th><th>Party</th><th className="r">Pieces</th><th className="r">Total</th><th className="r">Paid</th><th className="r">Baaki</th></tr></thead>
            <tbody>
              {rows.map(p => (
                <tr key={p.id}>
                  <td>{fmtDate(p.date)}</td>
                  <td><Link to={`/demo/purchases/${p.id}`}>{p.voucher_no}</Link>{p.bill_no ? <div className="dl-hint">bill {p.bill_no}</div> : null}</td>
                  <td><span className={`dl-chip ${p.mode === 'bill' ? 'muted' : 'old'}`}>{label[p.mode]}</span></td>
                  <td>{p.party_name}</td>
                  <td className="r">{p.item_count}</td>
                  <td className="r">{rupee(p.grand_total)}</td>
                  <td className="r">{rupee(p.paid)}</td>
                  <td className="r">{p.mode === 'exchange' ? '—' : rupee(Number(p.grand_total) - Number(p.paid))}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>
    </DemoFrame>
  );
}

export function DemoPurchaseView() {
  const { id } = useParams();
  const navigate = useNavigate();
  const meta = useDemoMeta();
  const [data, setData] = useState(null);
  useEffect(() => { demoApi.get(`/purchases/${id}`).then(setData).catch(e => toast.error(errorText(e))); }, [id]);
  if (!data) return <DemoFrame title="Purchase"><div className="dl-empty">Loading…</div></DemoFrame>;
  const p = data.purchase;
  const remove = async () => {
    if (!await pinGate.confirm()) return;
    try { await demoApi.del(`/purchases/${id}`); toast.success('Deleted'); navigate('/demo/purchases'); } catch (e) { toast.error(errorText(e)); }
  };
  return (
    <DemoFrame title={`Purchase ${p.voucher_no}`} sub={`${fmtDate(p.date)} · ${p.party_name || ''}${p.bill_no ? ` · bill ${p.bill_no}` : ''}`}
      actions={<>{p.mode !== 'exchange' && <button type="button" className="dl-btn danger" onClick={remove}>Delete</button>}<Link className="dl-btn" to="/demo/purchases">← Back</Link></>}>
      <div className="dl-card dl-table-wrap">
        <table>
          <thead><tr><th>Item</th><th>Serials</th><th className="r">Qty</th><th className="r">Rate</th><th className="r">Disc</th><th className="r">GST</th><th className="r">Total</th></tr></thead>
          <tbody>
            {data.items.map(i => (
              <tr key={i.id}>
                <td><CatChip cat={i.category} meta={meta} /> <b>{i.name}</b>{attrText(i.attributes?.[0]) && <div className="dl-hint">{attrText(i.attributes?.[0])}</div>}</td>
                <td className="dl-hint">{(i.serials || []).join(', ') || '—'}</td>
                <td className="r">{i.qty}</td>
                <td className="r">{rupee(i.rate_ex_gst, 2)}<div className="dl-hint">list {rupee(i.list_rate, 2)}</div></td>
                <td className="r">{Number(i.trade_disc_pct) || Number(i.cash_disc_pct) ? `${Number(i.trade_disc_pct)}% + ${Number(i.cash_disc_pct)}%` : '—'}</td>
                <td className="r">{Number(i.gst_rate)}%<div className="dl-hint">{rupee(i.line_gst, 2)}</div></td>
                <td className="r">{rupee(i.line_total, 2)}</td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr><td colSpan="6" className="r">Ex-GST {rupee(p.items_ex_gst, 2)} + GST {rupee(p.gst_total, 2)} − disc {rupee(p.bill_discount, 2)} + round {rupee(p.round_off, 2)} =</td><td className="r">{rupee(p.grand_total)}</td></tr>
            <tr><td colSpan="6" className="r">Paid {(p.payments || []).map(x => `${x.mode} ${rupee(x.amount)}`).join(' + ') || '—'}</td><td className="r">{rupee(p.paid)}</td></tr>
          </tfoot>
        </table>
      </div>
      <LedgerPreview rows={data.ledger} />
    </DemoFrame>
  );
}

// ───────────────────────────── sales

export function DemoSales() {
  const [rows, setRows] = useState(null);
  useEffect(() => { demoApi.get('/sales').then(setRows).catch(e => toast.error(errorText(e))); }, []);
  return (
    <DemoFrame title="Sales" actions={<Link className="dl-btn primary" to="/demo/sale">+ New sale</Link>}>
      <div className="dl-card dl-table-wrap">
        {!rows ? <div className="dl-empty">Loading…</div> : rows.length === 0 ? <div className="dl-empty">Abhi koi sale nahi.</div> : (
          <table>
            <thead><tr><th>Date</th><th>Bill</th><th>Customer</th><th className="r">Total</th><th className="r">Discount</th><th className="r">Exchange</th><th className="r">Paid</th><th className="r">Baaki</th><th className="r">Profit</th></tr></thead>
            <tbody>
              {rows.map(s => (
                <tr key={s.id}>
                  <td>{fmtDate(s.date)}</td>
                  <td><Link to={`/demo/sales/${s.id}`}>{s.invoice_no}</Link> <span className="dl-chip muted">{s.bill_type}</span></td>
                  <td>{s.party_name}</td>
                  <td className="r">{rupee(s.grand_total)}</td>
                  <td className="r">{Number(s.extra_discount) + Number(s.cash_discount) ? rupee(Number(s.extra_discount) + Number(s.cash_discount)) : '—'}
                    {Number(s.cash_discount) > 0 && !s.cash_discount_on_receipt ? <div className="dl-hint">receipt pe nahi</div> : null}</td>
                  <td className="r">{Number(s.exchange_total) ? rupee(s.exchange_total) : '—'}</td>
                  <td className="r">{rupee(s.paid)}</td>
                  <td className="r" style={{ color: s.balance > 0.5 ? 'var(--dl-bad)' : undefined }}>{rupee(s.balance)}</td>
                  <td className="r" style={{ color: Number(s.profit) < 0 ? 'var(--dl-bad)' : 'var(--dl-good)' }}>{rupee(s.profit)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>
    </DemoFrame>
  );
}

export function DemoSaleView() {
  const { id } = useParams();
  const navigate = useNavigate();
  const meta = useDemoMeta();
  const [data, setData] = useState(null);
  useEffect(() => { demoApi.get(`/sales/${id}`).then(setData).catch(e => toast.error(errorText(e))); }, [id]);
  if (!data) return <DemoFrame title="Sale"><div className="dl-empty">Loading…</div></DemoFrame>;
  const s = data.sale;
  const showCash = !!s.cash_discount_on_receipt && Number(s.cash_discount) > 0;
  const remove = async () => {
    if (!await pinGate.confirm()) return;
    try { await demoApi.del(`/sales/${id}`); toast.success('Deleted'); navigate('/demo/sales'); } catch (e) { toast.error(errorText(e)); }
  };
  return (
    <DemoFrame title={`Sale ${s.invoice_no}`}
      actions={<>
        <button type="button" className="dl-btn primary" onClick={() => window.print()}>🖨 Print receipt</button>
        <button type="button" className="dl-btn danger" onClick={remove}>Delete</button>
        <Link className="dl-btn" to="/demo/sale">+ New sale</Link>
      </>}>
      <div className="dl-receipt">
        <div className="dl-row" style={{ justifyContent: 'space-between', alignItems: 'flex-start' }}>
          <div><h3>TINKU MOBILE</h3><div className="dl-hint">DEMO RECEIPT · {s.bill_type === 'pakka' ? 'TAX INVOICE' : 'ESTIMATE'}</div></div>
          <div style={{ textAlign: 'right' }}><b>{s.invoice_no}</b><div className="dl-hint">{fmtDate(s.date)}</div></div>
        </div>
        <div style={{ margin: '12px 0', fontSize: '.88rem' }}>
          <b>{s.party_name}</b>{s.party_phone ? ` · ${s.party_phone}` : ''}{s.party_address ? <div className="dl-hint">{s.party_address}</div> : null}
        </div>
        <table>
          <thead><tr><th>Item</th><th className="r">Qty</th><th className="r">Price</th><th className="r">Amount</th></tr></thead>
          <tbody>
            {data.items.map(i => (
              <tr key={i.id}>
                <td><b>{i.name}</b> <CatChip cat={i.category} meta={meta} />
                  {i.serial && <div className="dl-hint">{meta?.categories?.[i.category]?.serial}: {i.serial}</div>}
                  {attrText(i.unit_attributes) && <div className="dl-hint">{attrText(i.unit_attributes)}</div>}
                  {i.warranty && <div className="dl-hint">Warranty: {i.warranty}</div>}
                  {s.bill_type === 'pakka' && <div className="dl-hint">HSN {i.hsn || '—'} · GST {Number(i.gst_rate)}% ({rupee(i.line_gst, 2)})</div>}
                </td>
                <td className="r">{i.qty}</td><td className="r">{rupee(i.price)}</td><td className="r">{rupee(i.line_total)}</td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            {Number(s.extra_discount) > 0 && <tr><td colSpan="3" className="r">Discount</td><td className="r">− {rupee(s.extra_discount)}</td></tr>}
            {showCash && <tr><td colSpan="3" className="r">Cash discount</td><td className="r">− {rupee(s.cash_discount)}</td></tr>}
            {Math.abs(Number(s.round_off)) > 0.009 && <tr><td colSpan="3" className="r">Round off</td><td className="r">{rupee(s.round_off, 2)}</td></tr>}
            <tr><td colSpan="3" className="r">TOTAL</td><td className="r">{rupee(s.receipt_total)}</td></tr>
            {data.exchange.map((x, k) => <tr key={k}><td colSpan="3" className="r">Exchange: {x.name} ({x.serial})</td><td className="r">− {rupee(x.value)}</td></tr>)}
            {(s.payments || []).map((p, k) => <tr key={`p${k}`}><td colSpan="3" className="r">Paid {p.mode}</td><td className="r">{rupee(p.amount)}</td></tr>)}
            <tr><td colSpan="3" className="r">Baaki</td><td className="r">{rupee(Math.max(0, s.balance))}</td></tr>
          </tfoot>
        </table>
        {s.bill_type === 'pakka' && <p className="dl-hint" style={{ marginTop: 10 }}>Prices include GST. GST in this bill: {rupee(s.gst_total, 2)}.</p>}
      </div>

      <div className="dl-noprint">
        <div className="dl-card" style={{ marginTop: 12 }}>
          <h2>Andar ka hisaab (receipt pe nahi chhapta)</h2>
          <div className="dl-stats">
            <div className="dl-stat"><span>Customer ko dena</span><b>{rupee(s.grand_total)}</b></div>
            {Number(s.cash_discount) > 0 && <div className="dl-stat"><span>Cash discount {s.cash_discount_on_receipt ? '' : '(chhupa)'}</span><b>{rupee(s.cash_discount)}</b></div>}
            <div className="dl-stat"><span>Baaki</span><b>{rupee(s.balance)}</b></div>
            <div className="dl-stat"><span>Profit</span><b style={{ color: Number(s.profit) < 0 ? 'var(--dl-bad)' : 'var(--dl-good)' }}>{rupee(s.profit)}</b></div>
          </div>
        </div>
        <LedgerPreview rows={data.ledger} />
      </div>
    </DemoFrame>
  );
}
