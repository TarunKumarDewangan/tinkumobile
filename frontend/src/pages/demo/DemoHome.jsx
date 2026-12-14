import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { toast } from 'react-toastify';
import pinGate from '../../utils/pinGate';
import { demoApi, errorText, CAT_ICON } from './demoLib';
import { DemoFrame } from './demoShared';

export default function DemoHome() {
  const [meta, setMeta] = useState(null);
  const [busy, setBusy] = useState(false);
  const load = () => demoApi.get('/meta').then(setMeta).catch(e => toast.error(errorText(e)));
  useEffect(() => { load(); }, []);

  const run = async (url, msg, guard) => {
    if (guard && !await pinGate.confirm()) return;
    setBusy(true);
    try { await demoApi.post(url); toast.success(msg); await load(); } catch (e) { toast.error(errorText(e)); }
    setBusy(false);
  };

  return (
    <DemoFrame title="🧪 Demo Lab" sub="Naye Purchase aur Sale screen yahan try karo. Sab theek lage to asli Master Purchase / Master Sale me laayenge.">
      <div className="dl-stats">
        <div className="dl-stat"><span>Products</span><b>{meta?.counts?.products ?? '—'}</b></div>
        <div className="dl-stat"><span>Purchases</span><b>{meta?.counts?.purchases ?? '—'}</b></div>
        <div className="dl-stat"><span>Sales</span><b>{meta?.counts?.sales ?? '—'}</b></div>
      </div>

      <div className="dl-grid" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(240px, 1fr))' }}>
        {[
          ['/demo/purchase', '🛒 Purchase', 'Supplier bill ya 2nd hand (insaan se) — mobile, laptop, accessory.'],
          ['/demo/sale', '🧾 Sale', 'Scan karo, bill banao, exchange, cash discount, split payment.'],
          ['/demo/stock', '📦 Stock', 'Har product ka stock, IMEI / serial, low stock.'],
          ['/demo/books', '📖 Daybook & Reports', 'Daybook, party ledger, GST aur profit.'],
        ].map(([to, t, d]) => (
          <Link key={to} to={to} className="dl-card" style={{ textDecoration: 'none', color: 'inherit' }}>
            <h2 style={{ fontSize: '.95rem', textTransform: 'none', letterSpacing: 0, color: 'var(--dl-ink)' }}>{t}</h2>
            <p className="dl-sub" style={{ margin: 0 }}>{d}</p>
          </Link>
        ))}
      </div>

      <div className="dl-card" style={{ marginTop: 12 }}>
        <h2>Kya-kya kharid-bech sakte ho</h2>
        <div className="dl-tiles">
          {Object.entries(meta?.categories || {}).map(([k, c]) => (
            <span key={k} className="dl-tile" style={{ cursor: 'default' }}>
              <span className="ico">{CAT_ICON[k]}</span>
              <span>{c.label}<small>{c.serial ? `${c.serial} har piece` : 'qty me'}{c.second_hand ? ' · 2nd hand, GST nahi' : ` · GST ${c.gst}%`}</small></span>
            </span>
          ))}
        </div>
      </div>

      <div className="dl-card">
        <h2>Test data</h2>
        <p className="dl-sub">Sample data: 2 supplier bill (Vivo phone, boAt neckband, glass, HP laptop) aur ek 2nd hand Dell laptop.</p>
        <div className="dl-row">
          <button type="button" className="dl-btn primary" disabled={busy} onClick={() => run('/sample', 'Sample data added')}>+ Sample data daalo</button>
          <button type="button" className="dl-btn danger" disabled={busy} onClick={() => run('/reset', 'Demo data cleared', true)}>Saara demo data saaf karo</button>
        </div>
      </div>
    </DemoFrame>
  );
}
