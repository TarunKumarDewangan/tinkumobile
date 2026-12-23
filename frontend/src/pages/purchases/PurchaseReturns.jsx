import { Fragment, useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { toast } from 'react-toastify';
import api from '../../api/axios';
import pinGate from '../../utils/pinGate';
import { formatDate } from '../../utils/formatters';

const fmt = (n) => Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** Every return to a supplier, with day / month / year totals. */
export default function PurchaseReturns() {
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const [rows, setRows] = useState([]);
  const [totals, setTotals] = useState({});
  const [periods, setPeriods] = useState([]);
  const [loading, setLoading] = useState(true);
  const [suppliers, setSuppliers] = useState([]);
  const [open, setOpen] = useState({});
  const [filters, setFilters] = useState({
    from: '', to: '', supplier_id: '', search: '', include_cancelled: false, group_by: 'day',
    purchase_invoice_id: params.get('purchase_invoice_id') || '',
  });

  const fetchRows = (f) =>
    api.get('/purchase-returns', { params: f })
      .then(r => {
        setRows(r.data.rows); setTotals(r.data.totals); setPeriods(r.data.periods || []);
        const want = params.get('open');
        if (want) setOpen({ [want]: true });
      })
      .catch(e => toast.error(e.response?.data?.message || 'Could not load returns'))
      .finally(() => setLoading(false));

  const load = (f = filters) => { setLoading(true); fetchRows(f); };

  useEffect(() => {
    fetchRows(filters);
    api.get('/suppliers').then(r => setSuppliers(r.data || [])).catch(() => {});
  }, []);

  const setGroupBy = (g) => { const f = { ...filters, group_by: g }; setFilters(f); load(f); };
  const reset = () => {
    const f = { from: '', to: '', supplier_id: '', search: '', include_cancelled: false, group_by: filters.group_by, purchase_invoice_id: '' };
    setFilters(f); load(f);
  };

  const periodLabel = (p) => {
    if (filters.group_by === 'year') return p;
    if (filters.group_by === 'month') {
      const [y, m] = p.split('-');
      return new Date(Number(y), Number(m) - 1, 1).toLocaleString('en-IN', { month: 'short', year: 'numeric' });
    }
    return formatDate(p);
  };

  const cancelReturn = async (r) => {
    if (!await pinGate.confirm()) return;
    try {
      const { data } = await api.post(`/purchase-returns/${r.id}/cancel`);
      toast.success(data.message || 'Return cancelled');
      load();
    } catch (e) {
      toast.error(e.response?.data?.message || 'Could not cancel the return');
    }
  };

  // One line per returned unit/quantity — opens in Excel.
  const exportCsv = () => {
    const head = ['Return No', 'Date', 'Supplier', 'Purchase Bill', 'Item', 'Category', 'IMEI / Serial', 'Qty', 'Damaged', 'Bought @', 'Returned @', 'Line Total', 'Settled', 'Status', 'Note'];
    const esc = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
    const lines = [head.map(esc).join(',')];
    rows.forEach(r => r.items.forEach(i => lines.push([
      r.return_no, r.return_date, r.supplier_name, r.invoice_no, i.product_name, i.category, i.imei, i.quantity,
      i.is_damaged ? 'Yes' : '', i.purchase_rate, i.return_rate, i.total,
      r.refund_amount > 0 ? `Received ₹${r.refund_amount} (${r.refund_mode}), adjusted ₹${r.adjusted_amount}` : 'Adjusted in account',
      r.is_cancelled ? 'CANCELLED' : 'Active', r.notes,
    ].map(esc).join(','))));
    const blob = new Blob(['\uFEFF' + lines.join('\n')], { type: 'text/csv;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `purchase-returns-${new Date().toISOString().slice(0, 10)}.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
  };

  return (
    <div className="container-fluid py-3">
      <style>{`@media print { .no-print { display: none !important; } }`}</style>
      <div className="page-header mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div className="d-flex align-items-center gap-2">
          <button className="btn btn-sm btn-outline-secondary fw-bold no-print" onClick={() => navigate(-1)}>← Back</button>
          <div>
            <h2 className="mb-0 fw-bold">↩ Purchase Returns</h2>
            <p className="text-muted small mb-0 text-uppercase">Goods sent back to suppliers — full or partial, at the bought rate or a new one</p>
          </div>
        </div>
        <div className="d-flex gap-2 no-print">
          <button className="btn btn-sm btn-outline-success fw-bold" onClick={exportCsv} disabled={rows.length === 0}>⬇ Excel (CSV)</button>
          <button className="btn btn-sm btn-outline-dark fw-bold" onClick={() => window.print()}>🖨️ Print</button>
        </div>
      </div>

      <div className="card shadow-sm border-0 mb-3 p-3 bg-white rounded-3 no-print">
        <div className="row g-2 align-items-end">
          <div className="col-6 col-md-2">
            <label className="small fw-bold text-muted mb-1" htmlFor="pr-from">From Date</label>
            <input id="pr-from" type="date" className="form-control form-control-sm" value={filters.from} onChange={e => setFilters({ ...filters, from: e.target.value })} />
          </div>
          <div className="col-6 col-md-2">
            <label className="small fw-bold text-muted mb-1" htmlFor="pr-to">To Date</label>
            <input id="pr-to" type="date" className="form-control form-control-sm" value={filters.to} onChange={e => setFilters({ ...filters, to: e.target.value })} />
          </div>
          <div className="col-12 col-md-3">
            <label className="small fw-bold text-muted mb-1" htmlFor="pr-supplier">Supplier</label>
            <select id="pr-supplier" className="form-select form-select-sm" value={filters.supplier_id} onChange={e => setFilters({ ...filters, supplier_id: e.target.value })}>
              <option value="">All suppliers</option>
              {suppliers.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </div>
          <div className="col-12 col-md-3">
            <label className="small fw-bold text-muted mb-1" htmlFor="pr-search">Search</label>
            <input id="pr-search" className="form-control form-control-sm" placeholder="Return no, bill no, item, IMEI"
              value={filters.search} onChange={e => setFilters({ ...filters, search: e.target.value })}
              onKeyDown={e => e.key === 'Enter' && load()} />
          </div>
          <div className="col-auto">
            <div className="form-check">
              <input type="checkbox" className="form-check-input" id="pr-cancelled" checked={filters.include_cancelled}
                onChange={e => setFilters({ ...filters, include_cancelled: e.target.checked })} />
              <label className="form-check-label small fw-bold" htmlFor="pr-cancelled">Show cancelled</label>
            </div>
          </div>
          <div className="col-auto d-flex gap-2">
            <button className="btn btn-sm btn-primary fw-bold px-3" onClick={() => load()}>Apply</button>
            <button className="btn btn-sm btn-outline-secondary fw-bold" onClick={reset}>Reset</button>
          </div>
        </div>
        {filters.purchase_invoice_id && (
          <div className="small mt-2 text-danger fw-bold">Showing returns of one purchase bill only — Reset to see all.</div>
        )}
      </div>

      <div className="row g-3 mb-3">
        {[
          { label: 'Returns', value: totals.count, color: 'dark', isCount: true, sub: `${totals.units || 0} unit(s)` },
          { label: 'Return Amount', value: totals.total_amount, color: 'danger', sub: `bought at ₹${fmt(totals.purchase_value)}` },
          { label: 'Rate Loss', value: totals.rate_loss, color: 'warning', sub: 'bought value − return value' },
          { label: 'Money Received Back', value: totals.refund_amount, color: 'success', sub: `₹${fmt(totals.adjusted)} adjusted in accounts` },
        ].map(c => (
          <div key={c.label} className="col-6 col-md-3">
            <div className={`card border-0 shadow-sm rounded-3 border-start border-4 border-${c.color}`}>
              <div className="card-body py-3">
                <div className="small text-muted fw-bold text-uppercase">{c.label}</div>
                <div className={`h5 fw-black mb-0 text-${c.color === 'warning' ? 'dark' : c.color}`} style={{ fontVariantNumeric: 'tabular-nums' }}>{c.isCount ? (c.value || 0) : `₹${fmt(c.value)}`}</div>
                <div className="small text-muted">{c.sub}</div>
              </div>
            </div>
          </div>
        ))}
      </div>

      <div className="card shadow-sm border-0 bg-white rounded-3 overflow-hidden mb-3">
        <div className="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
          <span className="fw-bold small text-uppercase text-muted">Return totals</span>
          <div className="btn-group btn-group-sm no-print">
            {[['day', 'Day'], ['month', 'Month'], ['year', 'Year']].map(([g, label]) => (
              <button key={g} type="button" className={`btn fw-bold ${filters.group_by === g ? 'btn-primary' : 'btn-outline-primary'}`} onClick={() => setGroupBy(g)}>{label}</button>
            ))}
          </div>
        </div>
        {!loading && (
          <div className="table-responsive">
            <table className="table table-sm mb-0 align-middle" style={{ fontSize: '0.82rem', fontVariantNumeric: 'tabular-nums' }}>
              <thead className="bg-light fw-bold text-uppercase">
                <tr>
                  <th className="ps-3">{filters.group_by === 'day' ? 'Date' : filters.group_by === 'month' ? 'Month' : 'Year'}</th>
                  <th className="text-end">Returns</th>
                  <th className="text-end">Units</th>
                  <th className="text-end">Bought Value</th>
                  <th className="text-end">Return Amount</th>
                  <th className="text-end">Rate Loss</th>
                  <th className="text-end pe-3">Received Back</th>
                </tr>
              </thead>
              <tbody>
                {periods.length === 0 ? (
                  <tr><td colSpan="7" className="text-center text-muted py-3">No returns in this period</td></tr>
                ) : periods.map(p => (
                  <tr key={p.period}>
                    <td className="ps-3 fw-bold">{periodLabel(p.period)}</td>
                    <td className="text-end">{p.count}</td>
                    <td className="text-end">{p.units}</td>
                    <td className="text-end">₹{fmt(p.purchase_value)}</td>
                    <td className="text-end fw-bold text-danger">₹{fmt(p.total_amount)}</td>
                    <td className="text-end">{p.rate_loss ? `₹${fmt(p.rate_loss)}` : '—'}</td>
                    <td className="text-end pe-3 text-success">{p.refund_amount ? `₹${fmt(p.refund_amount)}` : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <div className="card shadow-sm border-0 bg-white rounded-3 overflow-hidden">
        {loading ? (
          <div className="text-center py-5"><div className="spinner-border text-primary" /></div>
        ) : (
          <div className="table-responsive">
            <table className="table table-hover mb-0 align-middle" style={{ fontSize: '0.82rem', fontVariantNumeric: 'tabular-nums' }}>
              <thead className="bg-light fw-bold text-uppercase">
                <tr>
                  <th className="ps-3">Return #</th>
                  <th>Date</th>
                  <th>Supplier</th>
                  <th>Purchase Bill</th>
                  <th>Items</th>
                  <th className="text-end">Bought Value</th>
                  <th className="text-end">Return Amount</th>
                  <th>Settled</th>
                  <th className="text-end pe-3 no-print">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map(r => (
                  <Fragment key={r.id}>
                    <tr className={r.is_cancelled ? 'text-muted' : ''} style={r.is_cancelled ? { textDecoration: 'line-through' } : undefined}>
                      <td className="ps-3 fw-bold text-danger">{r.return_no}{r.is_cancelled && <span className="badge bg-secondary ms-1" style={{ textDecoration: 'none' }}>CANCELLED</span>}</td>
                      <td>{formatDate(r.return_date)}</td>
                      <td className="fw-bold">{r.supplier_name}</td>
                      <td><Link to={`/purchases/${r.purchase_invoice_id}`} className="fw-bold">{r.invoice_no}</Link></td>
                      <td>
                        <button type="button" className="btn btn-link btn-sm p-0 fw-bold text-start" onClick={() => setOpen(o => ({ ...o, [r.id]: !o[r.id] }))} aria-expanded={!!open[r.id]}>
                          {r.units} unit(s) {open[r.id] ? '▲' : '▼'}
                        </button>
                        <div className="small text-muted text-truncate" style={{ maxWidth: 260 }}>{[...new Set(r.items.map(i => i.product_name))].join(', ')}</div>
                      </td>
                      <td className="text-end">₹{fmt(r.purchase_value)}</td>
                      <td className="text-end fw-bold text-danger">
                        ₹{fmt(r.total_amount)}
                        {r.rate_loss > 0.004 && <div className="small text-muted fw-normal">loss ₹{fmt(r.rate_loss)}</div>}
                      </td>
                      <td className="small">
                        {r.refund_amount > 0
                          ? <><span className="badge bg-success-subtle text-success border border-success-subtle">₹{fmt(r.refund_amount)} {r.refund_mode}</span>{r.adjusted_amount > 0.004 && <div className="text-muted">+ ₹{fmt(r.adjusted_amount)} adjusted</div>}</>
                          : <span className="badge bg-light text-dark border">Adjusted in account</span>}
                      </td>
                      <td className="text-end pe-3 no-print">
                        {!r.is_cancelled && <button className="btn btn-sm btn-outline-danger fw-bold" onClick={() => cancelReturn(r)} title="Undo this return — the items go back into stock">Cancel</button>}
                      </td>
                    </tr>
                    {open[r.id] && (
                      <tr className="bg-light">
                        <td colSpan="9" className="ps-4 py-2">
                          <table className="table table-sm table-borderless mb-1" style={{ fontSize: '.78rem' }}>
                            <thead><tr className="text-muted text-uppercase"><th>Item</th><th>IMEI / Serial</th><th className="text-end">Qty</th><th className="text-end">Bought @</th><th className="text-end">Returned @</th><th className="text-end">Total</th></tr></thead>
                            <tbody>
                              {r.items.map((i, idx) => (
                                <tr key={idx}>
                                  <td className="fw-bold">{i.product_name}{i.is_damaged && <span className="badge bg-danger ms-1">DAMAGED</span>}<div className="text-muted fw-normal">{i.category}</div></td>
                                  <td style={{ fontFamily: 'monospace' }}>{i.imei || '—'}</td>
                                  <td className="text-end">{i.quantity}</td>
                                  <td className="text-end">₹{fmt(i.purchase_rate)}</td>
                                  <td className="text-end">₹{fmt(i.return_rate)}</td>
                                  <td className="text-end fw-bold">₹{fmt(i.total)}</td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                          <div className="small text-muted">
                            {r.notes && <>Note: <span className="fw-bold text-dark">{r.notes}</span> · </>}
                            By {r.created_by || '—'}{r.shop_name && <> · {r.shop_name}</>}
                            {r.accounting_entity_id && <> · <Link to={`/accounts/entity-ledger?id=${r.accounting_entity_id}&name=${encodeURIComponent(r.supplier_name || '')}`}>Supplier ledger</Link></>}
                          </div>
                        </td>
                      </tr>
                    )}
                  </Fragment>
                ))}
                {rows.length === 0 && (
                  <tr><td colSpan="9" className="text-center py-5 text-muted fw-bold">No purchase returns yet. Use “↩ Return” on a received purchase bill.</td></tr>
                )}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}
