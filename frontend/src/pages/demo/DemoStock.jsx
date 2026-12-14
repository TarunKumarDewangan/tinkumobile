import { Fragment, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { toast } from 'react-toastify';
import { demoApi, rupee, errorText, useDemoMeta } from './demoLib';
import { DemoFrame, CatChip } from './demoShared';

const attrText = a => Object.values(a || {}).filter(Boolean).join(' · ');

export default function DemoStock() {
  const meta = useDemoMeta();
  const [category, setCategory] = useState('');
  const [q, setQ] = useState('');
  const [data, setData] = useState(null);
  const [open, setOpen] = useState({});

  useEffect(() => {
    const t = setTimeout(() => {
      demoApi.get('/stock', { category, q }).then(setData).catch(e => toast.error(errorText(e)));
    }, 200);
    return () => clearTimeout(t);
  }, [category, q]);

  return (
    <DemoFrame title="Stock" sub="Demo me kya kharida, kya bika, kya bacha."
      actions={<><Link className="dl-btn" to="/demo/purchase">+ Purchase</Link><Link className="dl-btn primary" to="/demo/sale">+ Sale</Link></>}>
      {data && (
        <div className="dl-stats">
          <div className="dl-stat"><span>Pieces in stock</span><b>{data.totals.pieces}</b></div>
          <div className="dl-stat"><span>Stock value (incl. GST)</span><b>{rupee(data.totals.value)}</b></div>
          <div className="dl-stat"><span>Low stock</span><b style={{ color: data.totals.low ? 'var(--dl-bad)' : undefined }}>{data.totals.low}</b></div>
        </div>
      )}
      <div className="dl-row" style={{ marginBottom: 12 }}>
        <div className="dl-seg">
          <button type="button" className={!category ? 'on' : ''} onClick={() => setCategory('')}>All</button>
          {Object.entries(meta?.categories || {}).map(([k, c]) => (
            <button key={k} type="button" className={category === k ? 'on' : ''} onClick={() => setCategory(k)}>{c.label}</button>
          ))}
        </div>
        <input value={q} onChange={e => setQ(e.target.value)} placeholder="Naam / brand / IMEI / serial" style={{ maxWidth: 280 }} aria-label="Search stock" />
      </div>
      <div className="dl-card dl-table-wrap">
        {!data ? <div className="dl-empty">Loading…</div> : data.rows.length === 0 ? <div className="dl-empty">Kuch nahi mila. Lab page se "sample data" daal ke dekho.</div> : (
          <table>
            <thead><tr><th>Product</th><th>Type</th><th className="r">In stock</th><th className="r">Sold</th><th className="r">Cost / pc (incl. GST)</th><th className="r">Selling</th><th className="r">Value</th></tr></thead>
            <tbody>
              {data.rows.map(p => {
                const serial = meta?.categories?.[p.category]?.serial;
                return (
                  <Fragment key={p.id}>
                    <tr>
                      <td>
                        <b>{p.name}</b>{p.brand ? <span className="dl-hint"> · {p.brand}</span> : null}
                        {attrText(p.attributes) && <div className="dl-hint">{attrText(p.attributes)}</div>}
                        {serial && p.units.length > 0 && (
                          <button type="button" className="dl-link" onClick={() => setOpen(o => ({ ...o, [p.id]: !o[p.id] }))}>
                            {open[p.id] ? 'Chhupao' : `${p.units.length} ${serial} dekho`}
                          </button>
                        )}
                      </td>
                      <td><CatChip cat={p.category} meta={meta} />{p.type ? <div className="dl-hint">{p.type}</div> : null}</td>
                      <td className="r">
                        <b style={{ color: p.low ? 'var(--dl-bad)' : undefined }}>{p.stock}</b>
                        {p.low && <div><span className="dl-chip bad">Low</span></div>}
                      </td>
                      <td className="r">{serial ? p.sold_units : '—'}</td>
                      <td className="r">{rupee(p.last_cost_incl_gst, 2)}<div className="dl-hint">ex {rupee(p.last_cost, 2)}</div></td>
                      <td className="r">{Number(p.selling_price) ? rupee(p.selling_price) : '—'}</td>
                      <td className="r">{rupee(p.stock_value)}</td>
                    </tr>
                    {open[p.id] && p.units.map(u => (
                      <tr key={`u${u.id}`} className="in-grp">
                        <td colSpan="2" style={{ paddingLeft: 24 }}>{serial} <b>{u.serial}</b> {attrText(u.attributes) && <span className="dl-hint">· {attrText(u.attributes)}</span>}</td>
                        <td colSpan="2" />
                        <td className="r">{rupee(u.cost_incl_gst, 2)}</td>
                        <td colSpan="2" />
                      </tr>
                    ))}
                  </Fragment>
                );
              })}
            </tbody>
          </table>
        )}
      </div>
    </DemoFrame>
  );
}
