import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { toast } from 'react-toastify';
import { demoApi, rupee, today, errorText, useDemoMeta } from './demoLib';
import { DemoFrame } from './demoShared';

const fmtDate = d => (d ? new Date(d).toLocaleDateString('en-GB') : '');
const monthStart = () => { const d = new Date(); return new Date(d.getFullYear(), d.getMonth(), 1).toLocaleDateString('en-CA'); };
const TYPE_LABEL = {
  SALE: 'SALE', EXCHANGE: 'EXCHANGE', SALE_RECEIPT: 'RECEIPT', PURCHASE: 'PURCHASE', OLD_PURCHASE: '2ND HAND', PURCHASE_PAYMENT: 'PAYMENT',
};

export default function DemoBooks() {
  const meta = useDemoMeta();
  const [tab, setTab] = useState('daybook');
  const [from, setFrom] = useState(today());
  const [to, setTo] = useState(today());
  const [data, setData] = useState(null);
  const [parties, setParties] = useState([]);
  const [partyId, setPartyId] = useState('');

  useEffect(() => { demoApi.get('/parties').then(setParties).catch(() => {}); }, []);

  useEffect(() => {
    const url = tab === 'ledger' ? (partyId ? `/parties/${partyId}/ledger` : null) : `/${tab}`;
    if (!url) return;
    demoApi.get(url, { from, to }).then(setData).catch(e => toast.error(errorText(e)));
  }, [tab, from, to, partyId]);

  const switchTab = (t) => {
    setTab(t);
    if (t !== 'daybook' && from === today()) setFrom(monthStart());
  };

  return (
    <DemoFrame title="Daybook & Reports" sub="Demo ke hisaab — asli books me kuch nahi jata.">
      <div className="dl-row" style={{ marginBottom: 12, justifyContent: 'space-between' }}>
        <div className="dl-seg">
          {[['daybook', 'Daybook'], ['ledger', 'Party ledger'], ['gst', 'GST'], ['profit', 'Profit']].map(([k, l]) => (
            <button key={k} type="button" className={tab === k ? 'on' : ''} onClick={() => switchTab(k)}>{l}</button>
          ))}
        </div>
        {tab === 'ledger' ? (
          <select value={partyId} onChange={e => setPartyId(e.target.value)} style={{ maxWidth: 320 }} aria-label="Party">
            <option value="">— party chuno —</option>
            {parties.map(p => <option key={p.id} value={p.id}>{p.name} · {Number(p.balance) > 0 ? `${rupee(p.balance)} Dr` : Number(p.balance) < 0 ? `${rupee(-p.balance)} Cr` : '₹0'}</option>)}
          </select>
        ) : (
          <div className="dl-row">
            <input type="date" value={from} onChange={e => setFrom(e.target.value)} aria-label="From" style={{ width: 150 }} />
            <span className="dl-hint">to</span>
            <input type="date" value={to} onChange={e => setTo(e.target.value)} aria-label="To" style={{ width: 150 }} />
          </div>
        )}
      </div>

      {tab === 'daybook' && data?.money_in !== undefined && (
        <>
          <div className="dl-stats">
            <div className="dl-stat"><span>Total Dr</span><b>{rupee(data.totals.debit)}</b></div>
            <div className="dl-stat"><span>Total Cr</span><b>{rupee(data.totals.credit)}</b></div>
            <div className="dl-stat"><span>Paisa aaya</span><b style={{ color: 'var(--dl-good)' }}>{rupee(data.money_in)}</b></div>
            <div className="dl-stat"><span>Paisa gaya</span><b style={{ color: 'var(--dl-bad)' }}>{rupee(data.money_out)}</b></div>
          </div>
          <div className="dl-card dl-table-wrap">
            {data.entries.length === 0 ? <div className="dl-empty">Is din kuch nahi.</div> : (
              <table>
                <thead><tr><th>Date</th><th>Party</th><th>Type</th><th>Narration</th><th>Mode</th><th className="r">Dr</th><th className="r">Cr</th></tr></thead>
                <tbody>
                  {data.entries.map((r, i) => (
                    <tr key={r.id} className={`${r.group_start && i > 0 ? 'grp-start' : ''} ${r.group_size > 1 ? 'in-grp' : ''}`}>
                      <td>{fmtDate(r.date)}</td><td><b>{r.party_name}</b></td>
                      <td><span className="dl-chip muted">{TYPE_LABEL[r.voucher_type] || r.voucher_type}</span></td>
                      <td>{r.particulars}</td><td>{r.mode || '—'}</td>
                      <td className="r">{Number(r.debit) ? rupee(r.debit) : '—'}</td>
                      <td className="r">{Number(r.credit) ? rupee(r.credit) : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </>
      )}

      {tab === 'ledger' && !partyId && <div className="dl-card dl-empty">Upar se party chuno.</div>}
      {tab === 'ledger' && data?.party && (
        <div className="dl-card dl-table-wrap">
          <h2>{data.party.name} {data.party.phone ? `· ${data.party.phone}` : ''}</h2>
          <table>
            <thead><tr><th>Date</th><th>Type</th><th>Narration</th><th className="r">Dr</th><th className="r">Cr</th><th className="r">Balance</th></tr></thead>
            <tbody>
              {data.entries.map(r => (
                <tr key={r.id}>
                  <td>{fmtDate(r.date)}</td><td><span className="dl-chip muted">{TYPE_LABEL[r.voucher_type] || r.voucher_type}</span></td>
                  <td>{r.particulars}</td>
                  <td className="r">{Number(r.debit) ? rupee(r.debit) : '—'}</td>
                  <td className="r">{Number(r.credit) ? rupee(r.credit) : '—'}</td>
                  <td className="r">{rupee(Math.abs(r.balance))} {r.balance > 0 ? 'Dr' : r.balance < 0 ? 'Cr' : ''}</td>
                </tr>
              ))}
            </tbody>
            <tfoot><tr><td colSpan="5" className="r">Closing ({data.closing > 0 ? 'party se lena' : data.closing < 0 ? 'party ko dena' : 'barabar'})</td><td className="r">{rupee(Math.abs(data.closing))} {data.closing > 0 ? 'Dr' : data.closing < 0 ? 'Cr' : ''}</td></tr></tfoot>
          </table>
        </div>
      )}

      {tab === 'gst' && data?.output && (
        <>
          <div className="dl-stats">
            <div className="dl-stat"><span>Output GST (sale, pakka)</span><b>{rupee(data.output_gst, 2)}</b></div>
            <div className="dl-stat"><span>Input GST (purchase bill)</span><b>{rupee(data.input_gst, 2)}</b></div>
            <div className="dl-stat"><span>{data.payable >= 0 ? 'GST bharna hai' : 'Credit bacha'}</span><b>{rupee(Math.abs(data.payable), 2)}</b></div>
          </div>
          <div className="dl-split" style={{ gridTemplateColumns: '1fr 1fr' }}>
            {[['Sales (output)', data.output], ['Purchases (input)', data.input]].map(([t, rows]) => (
              <div className="dl-card dl-table-wrap" key={t}>
                <h2>{t}</h2>
                <table>
                  <thead><tr><th>Rate</th><th className="r">Taxable</th><th className="r">GST</th></tr></thead>
                  <tbody>{rows.length === 0 ? <tr><td colSpan="3" className="dl-empty">—</td></tr> : rows.map(r => (
                    <tr key={r.gst_rate}><td>{Number(r.gst_rate)}%</td><td className="r">{rupee(r.taxable, 2)}</td><td className="r">{rupee(r.gst, 2)}</td></tr>
                  ))}</tbody>
                </table>
              </div>
            ))}
          </div>
        </>
      )}

      {tab === 'profit' && data?.by_category && (
        <>
          <div className="dl-stats">
            <div className="dl-stat"><span>Sales</span><b>{rupee(data.totals.sales)}</b></div>
            <div className="dl-stat"><span>Discount diya</span><b>{rupee(data.totals.discount)}</b></div>
            <div className="dl-stat"><span>Profit</span><b style={{ color: data.totals.profit < 0 ? 'var(--dl-bad)' : 'var(--dl-good)' }}>{rupee(data.totals.profit)}</b></div>
          </div>
          <div className="dl-card dl-table-wrap">
            <h2>Category ke hisaab se (discount se pehle)</h2>
            <table>
              <thead><tr><th>Category</th><th className="r">Qty</th><th className="r">Sales</th><th className="r">Margin</th></tr></thead>
              <tbody>{data.by_category.map(c => (
                <tr key={c.category}><td>{meta?.categories?.[c.category]?.label || c.category}</td><td className="r">{c.qty}</td><td className="r">{rupee(c.sales)}</td><td className="r">{rupee(c.margin)}</td></tr>
              ))}</tbody>
            </table>
          </div>
          <div className="dl-card dl-table-wrap">
            <h2>Bill ke hisaab se</h2>
            <table>
              <thead><tr><th>Date</th><th>Bill</th><th>Customer</th><th className="r">Total</th><th className="r">Discount</th><th className="r">Profit</th></tr></thead>
              <tbody>{data.rows.map(r => (
                <tr key={r.id}>
                  <td>{fmtDate(r.date)}</td><td><Link to={`/demo/sales/${r.id}`}>{r.invoice_no}</Link></td><td>{r.party_name}</td>
                  <td className="r">{rupee(r.grand_total)}</td><td className="r">{rupee(Number(r.extra_discount) + Number(r.cash_discount))}</td>
                  <td className="r" style={{ color: Number(r.profit) < 0 ? 'var(--dl-bad)' : 'var(--dl-good)' }}>{rupee(r.profit)}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        </>
      )}
    </DemoFrame>
  );
}
