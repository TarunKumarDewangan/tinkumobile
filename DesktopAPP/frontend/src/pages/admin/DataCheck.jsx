import { useState, useEffect, useCallback } from 'react';
import { Modal, Button } from 'react-bootstrap';
import { Link } from 'react-router-dom';
import { toast } from 'react-toastify';
import api from '../../api/axios';
import { useAuth } from '../../contexts/AuthContext';
import pinGate from '../../utils/pinGate';
import ExchangeCreditIssues from './ExchangeCreditIssues';

const money = (n) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
const fmtDate = (d) => d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '—';

const TYPES = {
  credit_without_phone: 'Credit laga, phone ka record nahi',
  wallet_wrong: 'Exchange wallet galat',
  purchase_entries_removed: '2nd hand purchase ki ledger entry hati hui',
  cancelled_bill_entries: 'Cancel/delete bill ki entry bachi hui',
  deleted_purchase_entries: 'Delete hui purchase ki entry bachi hui',
  bill_counted_twice: 'Bill do baar juda (kaccha + pakka)',
  bill_without_items: 'Bill me item nahi',
};

export default function DataCheck() {
  const { hasFullAccess } = useAuth();
  const allowed = hasFullAccess();
  const [rows, setRows] = useState([]);
  const [state, setState] = useState('loading'); // loading | ready | error
  const [type, setType] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [showIgnored, setShowIgnored] = useState(false);
  const [picked, setPicked] = useState(null);
  const [action, setAction] = useState(null);
  const [imei, setImei] = useState('');
  const [saving, setSaving] = useState(false);

  const load = useCallback(() => api.get('/data-check')
    .then(r => { setRows(r.data); setState('ready'); })
    .catch(() => setState('error')), []);

  useEffect(() => { if (allowed) load(); }, [allowed, load]);

  if (!allowed) {
    return <div className="container py-5 text-center"><div className="alert alert-danger fw-bold">⛔ ADMIN ACCESS ONLY</div></div>;
  }

  const open = rows.filter(r => !r.ignored);
  const shown = (showIgnored ? rows.filter(r => r.ignored) : open)
    .filter(r => (!type || r.type === type) && (!from || r.date >= from) && (!to || r.date <= to));
  const refresh = () => { setState('loading'); load(); };
  const openFix = (r) => { setPicked(r); setAction(r.actions.length === 1 ? r.actions[0] : null); setImei(''); };

  const setIgnored = async (r, ignored) => {
    try {
      await api.post('/data-check/ignore', { key: r.key, ignored });
      setRows(prev => prev.map(x => x.key === r.key ? { ...x, ignored } : x));
    } catch (e) { toast.error(e.response?.data?.message || 'Nahi hua, dobara try karo'); }
  };

  const applyFix = async () => {
    if (!await pinGate.confirm()) return;
    setSaving(true);
    try {
      await api.post('/data-check/fix', { key: picked.key, action: action.id, imei: action.asks_imei ? imei : undefined });
      toast.success('Theek ho gaya');
      setPicked(null);
      refresh();
    } catch (e) {
      toast.error(e.response?.data?.message || 'Theek nahi ho paya');
      if (e.response?.status === 409) { setPicked(null); refresh(); }
    } finally { setSaving(false); }
  };

  return (
    <div className="container-fluid py-3">
      <div className="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
        <div>
          <h2 className="fw-bold mb-0">🔍 Check</h2>
          <div className="small text-muted mt-1">
            Jin entries ka hisaab nahi milta, wo yahan dikhti hain. Dekhne se data nahi badalta, sirf Sudharo dabane se badalta hai.
          </div>
        </div>
        <button className="btn btn-sm btn-outline-primary fw-bold" onClick={refresh} disabled={state === 'loading'}>🔄 Dobara check karo</button>
      </div>

      <div className="alert alert-warning py-2 small">
        <strong>Sudharne se pehle backup lo:</strong> Dashboard → Full System Sync → Send backup to Telegram now.
      </div>

      <div className="d-flex flex-wrap gap-2 align-items-center mb-3">
        <select className="form-select form-select-sm w-auto" aria-label="Case ka prakar" value={type} onChange={e => setType(e.target.value)}>
          <option value="">Sab case ({open.length})</option>
          {Object.entries(TYPES).map(([k, label]) => {
            const n = open.filter(r => r.type === k).length;
            return n ? <option key={k} value={k}>{label} ({n})</option> : null;
          })}
        </select>
        <input type="date" className="form-control form-control-sm w-auto" aria-label="Tarikh se" value={from} onChange={e => setFrom(e.target.value)} />
        <span className="small text-muted">se</span>
        <input type="date" className="form-control form-control-sm w-auto" aria-label="Tarikh tak" value={to} onChange={e => setTo(e.target.value)} />
        <span className="small text-muted">tak</span>
        <label className="small ms-md-2 d-flex align-items-center gap-1">
          <input type="checkbox" checked={showIgnored} onChange={e => setShowIgnored(e.target.checked)} />
          Chhode hue dikhao ({rows.length - open.length})
        </label>
      </div>

      <div className="card border-0 shadow-sm mb-4">
        {state === 'loading' ? (
          <div className="text-center py-5"><div className="spinner-border text-primary" role="status" aria-label="Loading" /></div>
        ) : state === 'error' ? (
          <div className="text-center py-5 text-danger fw-bold">Check nahi chal paya. Dobara check karo dabao.</div>
        ) : shown.length === 0 ? (
          <div className="text-center py-5 fw-bold text-success">
            {showIgnored ? 'Koi chhoda hua case nahi.' : open.length ? 'Is filter me koi case nahi.' : '✅ Sab theek hai, koi gadbad nahi mili.'}
          </div>
        ) : (
          <div className="table-responsive">
            <table className="table table-hover align-middle mb-0" style={{ fontSize: '0.85rem' }}>
              <thead className="table-light">
                <tr><th>Tarikh</th><th>Customer</th><th style={{ minWidth: 320 }}>Kya gadbad hai</th><th className="text-end">Farak</th><th className="text-end">Kaam</th></tr>
              </thead>
              <tbody>
                {shown.map(r => (
                  <tr key={r.key}>
                    <td className="text-nowrap">{fmtDate(r.date)}</td>
                    <td>
                      <div className="fw-bold">{r.customer_name || '—'}</div>
                      <div className="small text-muted">{r.customer_phone}</div>
                    </td>
                    <td>
                      <div className="fw-bold">{TYPES[r.type] || r.type}</div>
                      <div>{r.detail}</div>
                      {r.refs.map(ref => <Link key={ref.to + ref.label} to={ref.to} className="small me-3">{ref.label}</Link>)}
                    </td>
                    <td className="text-end fw-bold text-nowrap">{money(r.amount)}</td>
                    <td className="text-end">
                      <div className="d-flex flex-wrap gap-1 justify-content-end">
                        {r.entity_id && (
                          <Link className="btn btn-sm btn-outline-secondary" to={`/accounts/entity-ledger?id=${r.entity_id}&name=${encodeURIComponent(r.customer_name || '')}`}>Ledger kholo</Link>
                        )}
                        {!r.ignored && r.actions.length > 0 && <button className="btn btn-sm btn-primary fw-bold" onClick={() => openFix(r)}>Sudharo</button>}
                        <button className="btn btn-sm btn-outline-secondary" onClick={() => setIgnored(r, !r.ignored)}>
                          {r.ignored ? 'Wapas list me lao' : 'Theek hai, chhod do'}
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <ExchangeCreditIssues embedded />

      <Modal show={!!picked} onHide={() => !saving && setPicked(null)} centered>
        <Modal.Header closeButton><Modal.Title className="fs-5 fw-bold">Sudharo: {picked?.customer_name}</Modal.Title></Modal.Header>
        <Modal.Body>
          <p>{picked?.detail}</p>
          <div className="d-grid gap-2">
            {picked?.actions.map(a => (
              <label key={a.id} className={`border rounded p-3 d-flex gap-2 ${action?.id === a.id ? 'border-primary bg-light' : ''}`} style={{ cursor: 'pointer' }}>
                <input type="radio" name="check-action" checked={action?.id === a.id} onChange={() => setAction(a)} />
                <span><span className="fw-bold d-block">{a.label}</span><span className="small text-muted">{a.hint}</span></span>
              </label>
            ))}
          </div>
          {action?.asks_imei && (
            <div className="mt-3">
              <label className="form-label small fw-bold" htmlFor="check-imei">Phone ka IMEI (pata ho to)</label>
              <input id="check-imei" className="form-control" maxLength={20} value={imei} onChange={e => setImei(e.target.value)} />
            </div>
          )}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={() => setPicked(null)} disabled={saving}>Rehne do</Button>
          <Button variant="primary" className="fw-bold" onClick={applyFix} disabled={!action || saving}>{saving ? 'Ho raha hai…' : 'Sudharo'}</Button>
        </Modal.Footer>
      </Modal>
    </div>
  );
}
