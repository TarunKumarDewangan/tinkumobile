import { useState } from 'react';
import { toast } from 'react-toastify';
import api from '../api/axios';
import { useAuth } from '../contexts/AuthContext';
import { buildLedgerPdf, ledgerPdfFileName, printPdf, tallyDate } from '../utils/ledgerPdf';

const today = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const monthStart = () => { const d = new Date(); return iso(new Date(d.getFullYear(), d.getMonth(), 1)); };
// Indian financial year starts 1 April
const fyStart = () => { const d = new Date(); return iso(new Date(d.getMonth() >= 3 ? d.getFullYear() : d.getFullYear() - 1, 3, 1)); };

const MODES = [
  { id: 'all', label: 'All' },
  { id: 'day', label: 'Specific Date' },
  { id: 'range', label: 'Date Range' },
];

/**
 * Download or print one entity's ledger as a Tally-style PDF — the whole
 * ledger, one specific day, or a date range.
 */
export default function LedgerPdfModal({ show, entityId, entityName, defaultFrom = '', defaultTo = '', exchangeDetails = false, onClose }) {
  const { user } = useAuth();
  const [state, setState] = useState(null); // lazily seeded from the page's own filter on open

  if (!show) return null;
  const s = state || {
    mode: defaultFrom || defaultTo ? (defaultFrom && defaultFrom === defaultTo ? 'day' : 'range') : 'all',
    day: defaultFrom || today(),
    from: defaultFrom || fyStart(),
    to: defaultTo || today(),
    busy: false,
  };
  const set = (patch) => setState({ ...s, ...patch });

  const period = s.mode === 'day' ? { from: s.day, to: s.day }
    : s.mode === 'range' ? { from: s.from, to: s.to }
    : { from: '', to: '' };
  const invalid = (s.mode === 'day' && !s.day)
    || (s.mode === 'range' && (!s.from || !s.to || s.from > s.to));

  const close = () => { setState(null); onClose(); };

  const run = async (action) => {
    if (invalid) return;
    set({ busy: action });
    try {
      const { data } = await api.get(`/ledgers/statement/${entityId}`, {
        params: { start_date: period.from || undefined, end_date: period.to || undefined, simple: exchangeDetails ? undefined : 1 },
      });
      const doc = buildLedgerPdf({
        entity: { ...data.entity, name: data.entity?.name || entityName },
        openingBalance: data.opening_balance,
        entries: data.entries || [],
        shop: user?.shop,
        from: period.from,
        to: period.to,
      });
      if (action === 'print') printPdf(doc);
      else doc.save(ledgerPdfFileName(entityName, period.from, period.to));
      setState({ ...s, busy: false });
    } catch {
      toast.error('Could not make the ledger PDF');
      setState({ ...s, busy: false });
    }
  };

  const quick = (from, to) => setState({ ...s, mode: 'range', from, to });

  return (
    <div className="modal show d-block" style={{ backgroundColor: 'rgba(0,0,0,0.5)', zIndex: 1060 }}>
      <div className="modal-dialog modal-dialog-centered">
        <div className="modal-content border-0 shadow-lg rounded-4">
          <div className="modal-header border-0 bg-dark text-white rounded-top-4 px-4 pt-4 pb-3">
            <div>
              <h5 className="modal-title fw-bold mb-0">🧾 Ledger PDF</h5>
              <div className="small opacity-75 text-uppercase">{entityName}</div>
            </div>
            <button className="btn-close btn-close-white" onClick={close} disabled={!!s.busy}></button>
          </div>
          <div className="modal-body px-4 py-3">
            <label className="form-label fw-bold x-small text-uppercase text-muted">Which entries</label>
            <div className="btn-group w-100 mb-3" role="group">
              {MODES.map(m => (
                <button
                  key={m.id}
                  type="button"
                  className={`btn btn-sm fw-bold ${s.mode === m.id ? 'btn-dark' : 'btn-outline-dark'}`}
                  onClick={() => set({ mode: m.id })}
                >
                  {m.label}
                </button>
              ))}
            </div>

            {s.mode === 'day' && (
              <div className="mb-2">
                <label className="form-label fw-bold x-small text-uppercase text-muted">Date</label>
                <input type="date" className="form-control" value={s.day} max={today()} onChange={e => set({ day: e.target.value })} />
              </div>
            )}

            {s.mode === 'range' && (
              <>
                <div className="row g-2 mb-2">
                  <div className="col-6">
                    <label className="form-label fw-bold x-small text-uppercase text-muted">From</label>
                    <input type="date" className="form-control" value={s.from} onChange={e => set({ from: e.target.value })} />
                  </div>
                  <div className="col-6">
                    <label className="form-label fw-bold x-small text-uppercase text-muted">To</label>
                    <input type="date" className="form-control" value={s.to} onChange={e => set({ to: e.target.value })} />
                  </div>
                </div>
                <div className="d-flex flex-wrap gap-2 mb-2">
                  <button type="button" className="btn btn-sm btn-outline-secondary rounded-pill" onClick={() => quick(monthStart(), today())}>This Month</button>
                  <button type="button" className="btn btn-sm btn-outline-secondary rounded-pill" onClick={() => quick(fyStart(), today())}>This Financial Year</button>
                </div>
                {s.from && s.to && s.from > s.to && (
                  <div className="text-danger x-small fw-bold">"From" date is after the "To" date.</div>
                )}
              </>
            )}

            <div className="bg-light border rounded-3 p-2 px-3 mt-2 small">
              <span className="text-muted">PDF will show: </span>
              <span className="fw-bold">
                {s.mode === 'all' ? 'All transactions'
                  : s.mode === 'day' ? (s.day ? `Only ${tallyDate(s.day)}` : '—')
                  : (s.from && s.to ? `${tallyDate(s.from)} to ${tallyDate(s.to)}` : '—')}
              </span>
              {s.mode !== 'all' && <div className="x-small text-muted">Opening balance as on the start date is carried in, like Tally.</div>}
            </div>
          </div>
          <div className="modal-footer border-0 px-4 pb-4 pt-2 gap-2">
            <button type="button" className="btn btn-light fw-bold px-3" onClick={close} disabled={!!s.busy}>Cancel</button>
            <button type="button" className="btn btn-outline-dark fw-bold px-3" onClick={() => run('print')} disabled={invalid || !!s.busy}>
              {s.busy === 'print' ? <span className="spinner-border spinner-border-sm me-2"></span> : '🖨️ '}Print
            </button>
            <button type="button" className="btn btn-primary fw-bold px-3" onClick={() => run('download')} disabled={invalid || !!s.busy}>
              {s.busy === 'download' ? <span className="spinner-border spinner-border-sm me-2"></span> : '⬇️ '}Download PDF
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
