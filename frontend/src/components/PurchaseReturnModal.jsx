import { useEffect, useMemo, useState } from 'react';
import { Modal, Button } from 'react-bootstrap';
import { toast } from 'react-toastify';
import api from '../api/axios';
import pinGate from '../utils/pinGate';
import { formatDate } from '../utils/formatters';
import { isAssetEntityType } from '../utils/assetEntityTypes';
import { buildModeOptions } from '../utils/paymentSplit';

const fmt = (n) => Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const today = () => new Date().toISOString().slice(0, 10);

/**
 * Send goods from one purchase bill back to its supplier — some or all.
 * IMEI units are ticked one by one; plain items take a quantity. The rate is
 * the bought rate (incl. GST) unless "New rate" is chosen. Settles either in
 * the supplier's account (default) or as money received back.
 */
export default function PurchaseReturnModal({ show, invoiceId, onHide, onDone }) {
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [rateMode, setRateMode] = useState('same');
  const [picks, setPicks] = useState({});        // purchase_item_id => { imeis: Set, qty, damagedQty, damagedImeis: bool, rate }
  const [settle, setSettle] = useState('adjust'); // adjust | refund
  const [refund, setRefund] = useState({ amount: '', mode: 'CASH' });
  const [returnDate, setReturnDate] = useState(today());
  const [notes, setNotes] = useState('');
  const [banks, setBanks] = useState([]);

  useEffect(() => {
    if (!show || !invoiceId) return;
    setLoading(true);
    setData(null); setPicks({}); setRateMode('same'); setSettle('adjust');
    setRefund({ amount: '', mode: 'CASH' }); setReturnDate(today()); setNotes('');
    api.get(`/purchase-invoices/${invoiceId}/returnable`)
      .then(r => {
        setData(r.data);
        const init = {};
        r.data.lines.forEach(l => { init[l.purchase_item_id] = { imeis: new Set(), qty: 0, damagedQty: 0, damagedImeis: false, rate: l.purchase_rate }; });
        setPicks(init);
      })
      .catch(e => { toast.error(e.response?.data?.message || 'Could not load this purchase'); onHide(); })
      .finally(() => setLoading(false));
    api.get('/entities').then(r => setBanks((r.data || []).filter(e => isAssetEntityType(e.type)))).catch(() => {});
  }, [show, invoiceId]);

  const modeOptions = useMemo(() => buildModeOptions(
    [{ value: 'CASH', label: 'CASH' }, { value: 'PHONEPE', label: 'PHONEPE' }, { value: 'GPAY', label: 'GPAY' }, { value: 'BANK / NEFT', label: 'BANK / NEFT' }],
    banks
  ), [banks]);

  const setPick = (id, patch) => setPicks(p => ({ ...p, [id]: { ...p[id], ...patch } }));
  const toggleImei = (id, imei) => setPicks(p => {
    const s = new Set(p[id].imeis);
    s.has(imei) ? s.delete(imei) : s.add(imei);
    return { ...p, [id]: { ...p[id], imeis: s } };
  });

  const lines = data?.lines || [];
  const rateOf = (l) => rateMode === 'same' ? Number(l.purchase_rate) : Number(picks[l.purchase_item_id]?.rate || 0);

  const selectAll = () => setPicks(p => {
    const next = { ...p };
    lines.forEach(l => {
      next[l.purchase_item_id] = l.has_imei
        ? { ...p[l.purchase_item_id], imeis: new Set(l.imeis) }
        : { ...p[l.purchase_item_id], qty: l.good_available, damagedQty: l.damaged_available };
    });
    return next;
  });
  const clearAll = () => setPicks(p => {
    const next = {};
    Object.entries(p).forEach(([id, v]) => { next[id] = { ...v, imeis: new Set(), qty: 0, damagedQty: 0, damagedImeis: false }; });
    return next;
  });

  // The request lines + totals, from what's ticked.
  const { payload, units, total, value } = useMemo(() => {
    const out = []; let u = 0; let t = 0; let v = 0;
    lines.forEach(l => {
      const p = picks[l.purchase_item_id]; if (!p) return;
      const rate = rateOf(l);
      const add = (entry, n) => { out.push({ purchase_item_id: l.purchase_item_id, return_rate: rate, ...entry }); u += n; t += n * rate; v += n * Number(l.purchase_rate); };
      if (l.has_imei) {
        if (p.imeis.size > 0) add({ imeis: [...p.imeis], is_damaged: !!p.damagedImeis }, p.imeis.size);
      } else {
        if (Number(p.qty) > 0) add({ quantity: Number(p.qty), is_damaged: false }, Number(p.qty));
        if (Number(p.damagedQty) > 0) add({ quantity: Number(p.damagedQty), is_damaged: true }, Number(p.damagedQty));
      }
    });
    return { payload: out, units: u, total: Math.round(t * 100) / 100, value: Math.round(v * 100) / 100 };
  }, [lines, picks, rateMode]);

  const refundAmount = settle === 'refund' ? (refund.amount === '' ? total : Number(refund.amount)) : 0;

  const submit = async () => {
    if (payload.length === 0) return toast.warn('Tick the items to send back.');
    if (rateMode === 'new' && payload.some(p => !(Number(p.return_rate) >= 0))) return toast.warn('Enter a rate for every item.');
    if (settle === 'refund' && (refundAmount <= 0 || refundAmount > total + 0.004)) return toast.warn('Money received back must be more than 0 and not above the return amount.');
    if (!await pinGate.confirm()) return;
    setSaving(true);
    try {
      const { data: ret } = await api.post(`/purchase-invoices/${invoiceId}/returns`, {
        return_date: returnDate,
        notes: notes || null,
        refund_amount: refundAmount,
        refund_mode: settle === 'refund' ? refund.mode : null,
        lines: payload,
      });
      toast.success(`Return ${ret.return_no} saved — ${units} unit(s), ₹${fmt(ret.total_amount)}`);
      onDone?.(ret);
      onHide();
    } catch (e) {
      toast.error(e.response?.data?.message || 'Could not save the return');
    } finally {
      setSaving(false);
    }
  };

  const nothingLeft = lines.length > 0 && lines.every(l => l.good_available === 0 && l.damaged_available === 0);

  return (
    <Modal show={show} onHide={onHide} centered size="lg" scrollable>
      <Modal.Header closeButton style={{ background: 'linear-gradient(135deg,#7f1d1d,#b91c1c)', borderBottom: 'none' }}>
        <Modal.Title style={{ color: '#fff', fontWeight: 700, fontSize: '1rem' }}>
          ↩ Return to supplier{data ? ` — ${data.invoice.supplier || ''}` : ''}
          {data && <div style={{ fontSize: '.7rem', fontWeight: 500, opacity: .85 }}>Bill #{data.invoice.invoice_no} · {formatDate(data.invoice.purchase_date)}</div>}
        </Modal.Title>
      </Modal.Header>
      <Modal.Body style={{ padding: 18, fontSize: '.82rem' }}>
        {loading || !data ? (
          <div className="text-center py-5"><div className="spinner-border text-danger" /></div>
        ) : (
          <>
            <div className="d-flex flex-wrap gap-2 align-items-center justify-content-between mb-3">
              <div className="btn-group btn-group-sm" role="group" aria-label="Return rate">
                <button type="button" className={`btn fw-bold ${rateMode === 'same' ? 'btn-danger' : 'btn-outline-danger'}`} onClick={() => setRateMode('same')}>Same rate as purchase</button>
                <button type="button" className={`btn fw-bold ${rateMode === 'new' ? 'btn-danger' : 'btn-outline-danger'}`} onClick={() => setRateMode('new')}>New rate</button>
              </div>
              <div className="d-flex gap-2">
                <button type="button" className="btn btn-sm btn-outline-secondary fw-bold" onClick={selectAll} disabled={nothingLeft}>Select all (full return)</button>
                <button type="button" className="btn btn-sm btn-outline-secondary fw-bold" onClick={clearAll}>Clear</button>
              </div>
            </div>

            {nothingLeft && <div className="alert alert-warning py-2 small fw-bold">Nothing from this bill is left to return — every unit is sold, transferred or already returned.</div>}

            <div className="d-flex flex-column gap-2">
              {lines.map(l => {
                const p = picks[l.purchase_item_id] || {};
                const config = [l.ram, l.storage, l.color].filter(Boolean).join(' / ');
                const left = l.good_available + l.damaged_available;
                return (
                  <div key={l.purchase_item_id} className="border rounded-3 p-2" style={{ background: left ? '#fff' : '#f8fafc', opacity: left ? 1 : .7 }}>
                    <div className="d-flex flex-wrap justify-content-between gap-2">
                      <div>
                        <div className="fw-bold text-uppercase">{l.product_name}</div>
                        <div className="text-muted" style={{ fontSize: '.72rem' }}>
                          {config && <>{config} · </>}Bought {l.quantity}
                          {l.returned_quantity > 0 && <> · <span className="text-danger fw-bold">returned {l.returned_quantity}</span></>}
                          {' · '}<span className="fw-bold text-success">can return {l.good_available}</span>
                          {l.damaged_available > 0 && <> + <span className="fw-bold text-danger">{l.damaged_available} damaged</span></>}
                        </div>
                      </div>
                      <div className="text-end" style={{ minWidth: 150 }}>
                        <div className="text-muted" style={{ fontSize: '.68rem' }}>BOUGHT @ (incl. GST)</div>
                        <div className="fw-bold">₹{fmt(l.purchase_rate)}</div>
                        {rateMode === 'new' && (
                          <div className="input-group input-group-sm mt-1">
                            <span className="input-group-text">Return @ ₹</span>
                            <input type="number" min="0" step="0.01" className="form-control fw-bold text-end" aria-label={`Return rate for ${l.product_name}`}
                              value={p.rate} onChange={e => setPick(l.purchase_item_id, { rate: e.target.value })} />
                          </div>
                        )}
                      </div>
                    </div>

                    {l.has_imei ? (
                      <div className="mt-2">
                        {l.imeis.length === 0 && l.sold_imeis.length === 0 && <div className="text-muted small">No unit left on this line.</div>}
                        <div className="d-flex flex-wrap gap-2">
                          {l.imeis.map(imei => (
                            <label key={imei} className={`border rounded-2 px-2 py-1 d-flex align-items-center gap-1 ${p.imeis?.has(imei) ? 'border-danger bg-danger-subtle' : ''}`} style={{ cursor: 'pointer', fontFamily: 'monospace' }}>
                              <input type="checkbox" className="form-check-input m-0" checked={!!p.imeis?.has(imei)} onChange={() => toggleImei(l.purchase_item_id, imei)} />
                              {imei}
                            </label>
                          ))}
                          {l.sold_imeis.map(imei => (
                            <span key={imei} className="border rounded-2 px-2 py-1 text-muted text-decoration-line-through" style={{ fontFamily: 'monospace' }} title="Already sold — can't be returned">{imei} · sold</span>
                          ))}
                        </div>
                        {l.damaged_available > 0 && p.imeis?.size > 0 && (
                          <div className="form-check mt-2">
                            <input type="checkbox" className="form-check-input" id={`dmg-${l.purchase_item_id}`} checked={!!p.damagedImeis}
                              onChange={e => setPick(l.purchase_item_id, { damagedImeis: e.target.checked })} />
                            <label className="form-check-label small fw-bold text-danger" htmlFor={`dmg-${l.purchase_item_id}`}>
                              These are the damaged units (marked on receipt — not in stock)
                            </label>
                          </div>
                        )}
                      </div>
                    ) : (
                      <div className="d-flex flex-wrap gap-3 mt-2">
                        <div className="input-group input-group-sm" style={{ maxWidth: 210 }}>
                          <span className="input-group-text">Return qty</span>
                          <input type="number" min="0" max={l.good_available} className="form-control fw-bold text-center" aria-label={`Quantity of ${l.product_name} to return`}
                            value={p.qty} disabled={l.good_available === 0}
                            onChange={e => setPick(l.purchase_item_id, { qty: Math.max(0, Math.min(l.good_available, parseInt(e.target.value || '0', 10))) })} />
                          <span className="input-group-text">/ {l.good_available}</span>
                        </div>
                        {l.damaged_available > 0 && (
                          <div className="input-group input-group-sm" style={{ maxWidth: 230 }}>
                            <span className="input-group-text text-danger fw-bold">Damaged qty</span>
                            <input type="number" min="0" max={l.damaged_available} className="form-control fw-bold text-center text-danger" aria-label={`Damaged quantity of ${l.product_name} to return`}
                              value={p.damagedQty}
                              onChange={e => setPick(l.purchase_item_id, { damagedQty: Math.max(0, Math.min(l.damaged_available, parseInt(e.target.value || '0', 10))) })} />
                            <span className="input-group-text">/ {l.damaged_available}</span>
                          </div>
                        )}
                      </div>
                    )}
                  </div>
                );
              })}
            </div>

            <div className="row g-3 mt-1">
              <div className="col-12 col-md-6">
                <label className="small fw-bold text-muted mb-1" htmlFor="prn-date">Return date</label>
                <input id="prn-date" type="date" className="form-control form-control-sm" value={returnDate} onChange={e => setReturnDate(e.target.value)} />
                <label className="small fw-bold text-muted mb-1 mt-2" htmlFor="prn-notes">Reason / note</label>
                <textarea id="prn-notes" rows="2" className="form-control form-control-sm" placeholder="e.g. display faulty, wrong colour" value={notes} onChange={e => setNotes(e.target.value)} />
              </div>
              <div className="col-12 col-md-6">
                <div className="small fw-bold text-muted mb-1">How does {data.invoice.supplier || 'the supplier'} settle it?</div>
                <div className="form-check">
                  <input className="form-check-input" type="radio" id="settle-adjust" checked={settle === 'adjust'} onChange={() => setSettle('adjust')} />
                  <label className="form-check-label fw-bold" htmlFor="settle-adjust">Adjust in supplier account <span className="text-muted fw-normal">(we owe them less)</span></label>
                </div>
                <div className="form-check">
                  <input className="form-check-input" type="radio" id="settle-refund" checked={settle === 'refund'} onChange={() => setSettle('refund')} />
                  <label className="form-check-label fw-bold" htmlFor="settle-refund">Money received back</label>
                </div>
                {settle === 'refund' && (
                  <div className="d-flex gap-2 mt-2">
                    <div className="input-group input-group-sm">
                      <span className="input-group-text">₹</span>
                      <input type="number" min="0" step="0.01" className="form-control fw-bold" aria-label="Money received back"
                        placeholder={fmt(total)} value={refund.amount} onChange={e => setRefund({ ...refund, amount: e.target.value })} />
                    </div>
                    <select className="form-select form-select-sm" aria-label="Received in" value={refund.mode} onChange={e => setRefund({ ...refund, mode: e.target.value })}>
                      {modeOptions.map((o, i) => <option key={`${o.value}-${i}`} value={o.value} disabled={o.disabled}>{o.label}</option>)}
                    </select>
                  </div>
                )}
              </div>
            </div>
          </>
        )}
      </Modal.Body>
      <Modal.Footer className="d-flex justify-content-between" style={{ borderTop: '1px solid #f1f5f9' }}>
        <div style={{ fontSize: '.8rem', fontVariantNumeric: 'tabular-nums' }}>
          <span className="fw-bold">{units} unit(s)</span>
          {' · '}Return amount <span className="fw-bold text-danger">₹{fmt(total)}</span>
          {Math.abs(value - total) > 0.004 && <> · <span className="text-muted">bought at ₹{fmt(value)} ({value > total ? 'loss' : 'gain'} ₹{fmt(Math.abs(value - total))})</span></>}
          {settle === 'refund' && units > 0 && <div className="text-muted">Received back ₹{fmt(refundAmount)} · adjusted ₹{fmt(Math.max(0, total - refundAmount))}</div>}
        </div>
        <div className="d-flex gap-2">
          <Button variant="light" className="fw-bold" onClick={onHide}>Close</Button>
          <Button variant="danger" className="fw-bold px-4" disabled={saving || units === 0} onClick={submit}>
            {saving ? 'Saving…' : `↩ Return ${units || ''} item(s)`}
          </Button>
        </div>
      </Modal.Footer>
    </Modal>
  );
}
