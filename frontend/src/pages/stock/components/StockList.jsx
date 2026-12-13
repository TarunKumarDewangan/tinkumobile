import { useState, useEffect } from 'react';
import pinGate from '../../../utils/pinGate';
import { useNavigate } from 'react-router-dom';
import { toast } from 'react-toastify';
import api from '../../../api/axios';
import Modal from '../../../components/Modal';
import { useAuth } from '../../../contexts/AuthContext';
import { roundRupee, exactRupee } from '../../../utils/rupee';
import { unitItem, startStickerBatch, stockRowItems } from '../../../utils/stickerBatch';

const inr = (n) => `₹${Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;

// A config group can hold units bought at different costs — show the range
// instead of implying they all cost the first batch's price.
// Same, incl. GST (rate + its bill's GST), rounded to the rupee; exact in the tooltip.
const purchaseInclGstLabel = (p) => {
  const min = Number(p.purchase_price_incl_gst_min ?? p.purchase_price_incl_gst ?? 0);
  const max = Number(p.purchase_price_incl_gst_max ?? p.purchase_price_incl_gst ?? 0);
  if (!max) return '—';
  return min === max ? roundRupee(min) : `${roundRupee(min)} – ${roundRupee(max)}`;
};
const purchaseInclGstExact = (p) => {
  const min = Number(p.purchase_price_incl_gst_min ?? p.purchase_price_incl_gst ?? 0);
  const max = Number(p.purchase_price_incl_gst_max ?? p.purchase_price_incl_gst ?? 0);
  return min === max ? `Exact: ${exactRupee(min)}` : `Exact: ${exactRupee(min)} – ${exactRupee(max)}`;
};

const purchasePriceLabel = (p) => {
  const min = Number(p.purchase_price_min ?? p.purchase_price ?? 0);
  const max = Number(p.purchase_price_max ?? p.purchase_price ?? 0);
  if (!max) return '—';
  return min === max ? inr(min) : `${inr(min)} – ${inr(max)}`;
};

export default function StockList({ products, loading, filters, handleFilterChange, refresh }) {
  const { hasFullAccess } = useAuth();
  const showPurchasePrice = hasFullAccess();
  const [editingItem, setEditingItem] = useState(null);
  const [editForm, setEditForm] = useState({});
  const [saving, setSaving] = useState(false);
  const navigate = useNavigate();

  const [stickerBusy, setStickerBusy] = useState(null);

  // Rows ticked for printing stickers together — kept across pages, keyed by row id.
  const [picked, setPicked] = useState({});
  const pickedRows = Object.values(picked);
  const pickedStickers = pickedRows.reduce((n, r) => n + stockRowItems(r).length, 0);
  const togglePick = (row) => setPicked(prev => {
    const next = { ...prev };
    if (next[row.id]) delete next[row.id]; else next[row.id] = row;
    return next;
  });
  const printPicked = () => {
    if (!pickedRows.length) return;
    startStickerBatch(navigate, pickedRows.flatMap(stockRowItems));
  };

  // Print one sticker for this stock row: look the piece up in the sticker
  // list (it knows each phone's own IMEI/config and the purchase cost incl.
  // GST), then go straight to Set Prices with just this item.
  const printSticker = async (p) => {
    const productId = p.product_id || p.id;
    const imei = p.attributes?.imei || '';
    setStickerBusy(p.id);
    let item = { product_id: productId, qty: 1 };
    try {
      const { data } = await api.get('/products/sticker-list', {
        params: { search: imei || p.sku || p.name, per_page: 100 },
      });
      const rows = data.data || [];
      const unit = imei && rows.find(r => r.is_unit && r.imei === imei);
      const prod = rows.find(r => !r.is_unit && String(r.id) === String(productId));
      if (unit) item = unitItem(unit);
      else if (prod) item = { product_id: productId, qty: 1, purchase_price: prod.purchase_price };
    } catch {
      // no access to the sticker list — print with the product's own details
    } finally {
      setStickerBusy(null);
    }
    startStickerBatch(navigate, [item]);
  };

  const [currentPage, setCurrentPage] = useState(1);
  const itemsPerPage = 20;

  useEffect(() => {
    setCurrentPage(1);
  }, [filters]);

  // grouped and single rows have different ids — start the selection over
  useEffect(() => { setPicked({}); }, [filters.group_by_config]);

  const totalItems = products.length;
  const totalPages = Math.ceil(totalItems / itemsPerPage) || 1;
  const startIndex = (currentPage - 1) * itemsPerPage;
  const endIndex = Math.min(startIndex + itemsPerPage, totalItems);
  const currentItems = products.slice(startIndex, endIndex);

  const openEdit = (p) => {
      setEditingItem(p);
      const count = Math.max(1, parseInt(p.current_stock) || 1);
      const existing = p.attributes?.imeis?.length ? p.attributes.imeis : (p.attributes?.imei ? [p.attributes.imei] : []);
      const imeis = Array.from({ length: count }, (_, i) => existing[i] || '');
      setEditForm({
          imeis,
          color: p.attributes?.color || '',
          ram: p.attributes?.ram || '',
          storage: p.attributes?.storage || '',
          selling_price: p.selling_price || '',
          wholeseller_price: p.wholeseller_price || '',
          min_selling_price: p.min_selling_price || '',
          incentive_amount: p.incentive_amount || '',
          unit_price: p.purchase_price || ''
      });
  };

  const submitEdit = async (e) => {
      e.preventDefault();
      setSaving(true);
      try {
          await api.put(`/products/stock/${editingItem.id}`, editForm);
          toast.success('Stock updated successfully');
          setEditingItem(null);
          refresh();
      } catch (err) {
          toast.error(err.response?.data?.message || 'Update failed');
      } finally {
          setSaving(false);
      }
  };

  const handleDelete = async (id) => {
      if (!await pinGate.confirm()) return;
      try {
          await api.delete(`/products/stock/${id}`);
          toast.success('Stock item deleted successfully');
          refresh();
      } catch (err) {
          toast.error(err.response?.data?.message || 'Delete failed');
      }
  };
  return (
    <div className="fade-in">
      <div className="d-flex justify-content-between align-items-center mb-3">
        <label style={{display:'flex',alignItems:'center',gap:10,background:'#fff',padding:'8px 18px',borderRadius:12,cursor:'pointer',border:'1.5px solid #e2e8f0',boxShadow:'0 2px 8px rgba(0,0,0,.04)'}}>
          <input 
            type="checkbox" 
            checked={filters.group_by_config}
            onChange={e => handleFilterChange('group_by_config', e.target.checked)}
            style={{accentColor:'#6366f1',width:18,height:18}}
          />
          <span style={{fontSize:'.75rem',fontWeight:800,color:'#475569',letterSpacing:.5}}>GROUP BY SAME CONFIGURATION</span>
        </label>

        <div className="d-flex align-items-center gap-2 me-auto ms-3">
          <button
            className="btn btn-primary btn-sm fw-bold rounded-pill px-3"
            disabled={!pickedRows.length}
            onClick={printPicked}
            title="Tick rows below, then print a sticker for each phone"
          >
            🏷️ PRINT STICKERS{pickedRows.length ? ` (${pickedStickers})` : ''}
          </button>
          {pickedRows.length > 0 && (
            <button className="btn btn-link btn-sm text-muted p-0" onClick={() => setPicked({})}>Clear</button>
          )}
        </div>
        
        <button className="pm-clear-btn" style={{borderColor:'#6366f1',color:'#6366f1',background:'#f5f3ff'}}>
          📊 VIEW FULL REPORT
        </button>
      </div>

      <div className="pm-table-wrap">
        <div className="table-responsive">
          <table className="custom-tally-table">
            <thead>
              <tr>
                <th className="ps-3" style={{ width: 36 }}>
                  <input
                    type="checkbox"
                    className="form-check-input"
                    title="Tick all on this page"
                    checked={currentItems.length > 0 && currentItems.every(r => picked[r.id])}
                    onChange={e => setPicked(prev => {
                      const next = { ...prev };
                      currentItems.forEach(r => { if (e.target.checked) next[r.id] = r; else delete next[r.id]; });
                      return next;
                    })}
                  />
                </th>
                <th className="ps-2">Product Name</th>
                <th>Configuration</th>
                <th>IMEI / SN</th>
                <th>Location</th>
                <th className="text-center">Stock</th>
                {showPurchasePrice && <th className="text-end">Purchase (ex-GST)</th>}
                {showPurchasePrice && <th className="text-end">Purchase (incl. GST)</th>}
                <th className="text-end">{showPurchasePrice ? 'Sale Price' : 'Price'}</th>
                <th className="text-end pe-4">Actions</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr><td colSpan={10} className="text-center py-5"><div className="spinner-border text-primary"/></td></tr>
              ) : currentItems.map(p => (
                <tr key={p.id} className="tally-row" style={picked[p.id] ? { background: '#eef2ff' } : undefined}>
                  <td className="ps-3">
                    <input type="checkbox" className="form-check-input" checked={!!picked[p.id]} onChange={() => togglePick(p)} />
                  </td>
                  <td className="ps-2">
                    <div className="fw-bold text-dark" style={{ fontSize: '.88rem' }}>
                      {p.brand ? p.brand.name.toUpperCase() + ' ' : ''}{p.name.toUpperCase()}
                    </div>
                  </td>
                  <td>
                    {['mobile-new', 'mobile-old'].includes((p.category?.slug || p.category?.name || '').toLowerCase()) ? (
                      <div className="d-flex align-items-center gap-1 flex-wrap">
                        <span className="pm-badge text-uppercase" style={{ background: '#f8fafc', color: '#1e293b', border: '1px solid #cbd5e1' }}>
                          {p.attributes?.color || '-'}
                        </span>
                        <span className="pm-badge" style={{ background: '#f8fafc', color: '#1e293b', border: '1px solid #cbd5e1' }}>
                          {p.attributes?.ram || '-' } / {p.attributes?.storage || '-'}
                        </span>
                      </div>
                    ) : (
                      <span className="fw-bold text-muted small text-uppercase">{p.attributes?.description || '—'}</span>
                    )}
                  </td>
                  <td>
                    <div className="d-flex flex-wrap gap-1">
                      {filters.group_by_config ? (
                        p.attributes?.imeis?.length > 0 ? (
                          p.attributes.imeis.map((imei, idx) => (
                            <span key={idx} className="pm-badge" 
                                  style={{background:'#f8fafc',color:'#1e293b',border:'1px solid #cbd5e1',fontSize:'.65rem', cursor:'pointer'}}
                                  onClick={() => navigate(`/sales/new?imei=${imei}`)}
                                  title="Click to sell this IMEI"
                            >
                              {imei}
                            </span>
                          ))
                        ) : (
                          <span className="text-muted small">—</span>
                        )
                      ) : (
                        p.attributes?.imei ? (
                          <span className="pm-badge" 
                                style={{background:'#f8fafc',color:'#1e293b',border:'1px solid #cbd5e1',fontSize:'.65rem', cursor:'pointer'}}
                                onClick={() => navigate(`/sales/new?imei=${p.attributes.imei}`)}
                                title="Click to sell this IMEI"
                          >
                            {p.attributes.imei}
                          </span>
                        ) : (
                          <span className="text-muted small">—</span>
                        )
                      )}
                    </div>
                  </td>
                  <td>
                    <div 
                      className="d-flex align-items-center clickable-location" 
                      style={{ cursor: 'pointer', fontSize: '.75rem', fontWeight: 600 }}
                      onClick={async () => {
                        const loc = window.prompt("Enter Location for " + p.name, p.location || '');
                        if (loc !== null) {
                          try {
                            await api.put(`/products/${p.product_id || p.id}`, { location: loc });
                            refresh();
                            toast.success("Location updated!");
                          } catch(e) { toast.error("Failed to update location"); }
                        }
                      }}
                    >
                      <span className="me-1">📍</span>
                      <span className={p.location ? 'text-dark fw-bold' : 'text-secondary text-decoration-underline'}>
                        {p.location ? p.location.toUpperCase() : 'SET LOCATION'}
                      </span>
                    </div>
                  </td>
                  <td className="text-center">
                    <span className="pm-badge" style={{ background: '#f8fafc', color: '#1e293b', border: '1px solid #cbd5e1', fontWeight: 'bold' }}>
                      {p.current_stock} PCS
                    </span>
                  </td>
                  {showPurchasePrice && (
                    <td className="text-end text-nowrap" style={{ fontSize: '.85rem', color: '#64748b' }}>
                      {purchasePriceLabel(p)}
                    </td>
                  )}
                  {showPurchasePrice && (
                    <td className="text-end text-nowrap fw-bold" style={{ fontSize: '.85rem', color: '#15803d' }} title={purchaseInclGstExact(p)}>
                      {purchaseInclGstLabel(p)}
                    </td>
                  )}
                  <td className="text-end fw-bold" style={{ fontSize: '.9rem', color: '#1e293b' }}>
                    ₹{parseFloat(p.selling_price || 0).toLocaleString('en-IN')}
                  </td>
                  <td className="text-end pe-4">
                    {!filters.group_by_config && p.id && (
                      <div className="d-flex justify-content-end gap-1 flex-wrap">
                        {p.attributes?.imei && (
                          <button 
                            className="btn btn-outline-success btn-xs rounded-pill px-3 fw-bold"
                            onClick={() => navigate(`/sales/new?imei=${p.attributes.imei}`)}
                          >
                            SELL
                          </button>
                        )}
                        <button
                          className="btn btn-outline-primary btn-xs rounded-pill px-3 fw-bold"
                          title="Print a sticker for this item"
                          disabled={stickerBusy === p.id}
                          onClick={() => printSticker(p)}
                        >
                          {stickerBusy === p.id ? '…' : 'STICKER'}
                        </button>
                        <button 
                          className="btn btn-outline-secondary btn-xs rounded-pill px-3 fw-bold"
                          onClick={() => openEdit(p)}
                        >
                          EDIT
                        </button>
                        <button 
                          className="btn btn-outline-danger btn-xs rounded-pill px-3 fw-bold"
                          onClick={() => handleDelete(p.id)}
                        >
                          DEL
                        </button>
                      </div>
                    )}
                  </td>
                </tr>
              ))}
              {products.length === 0 && !loading && (
                <tr><td colSpan={10} className="text-center py-5 text-muted fw-bold">No matching stocks found</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* Pagination Controls */}
      {totalItems > 0 && (
        <div className="d-flex justify-content-between align-items-center mt-3 px-2 flex-wrap gap-2 no-print">
          <div className="text-muted small">
            Showing <strong className="text-dark">{startIndex + 1}</strong> to{' '}
            <strong className="text-dark">{endIndex}</strong> of{' '}
            <strong className="text-dark">{totalItems}</strong> entries
          </div>
          <div className="d-flex align-items-center gap-1">
            <button
              className="btn btn-sm btn-outline-secondary rounded-pill px-3"
              disabled={currentPage === 1}
              onClick={() => setCurrentPage(1)}
              style={{ fontSize: '0.72rem', fontWeight: 'bold' }}
            >
              First
            </button>
            <button
              className="btn btn-sm btn-outline-secondary rounded-pill px-3"
              disabled={currentPage === 1}
              onClick={() => setCurrentPage(p => Math.max(p - 1, 1))}
              style={{ fontSize: '0.72rem', fontWeight: 'bold' }}
            >
              Prev
            </button>
            
            {(() => {
              const pages = [];
              const maxVisible = 5;
              let start = Math.max(1, currentPage - 2);
              let end = Math.min(totalPages, start + maxVisible - 1);
              
              if (end - start + 1 < maxVisible) {
                start = Math.max(1, end - maxVisible + 1);
              }
              
              for (let i = start; i <= end; i++) {
                pages.push(i);
              }
              
              return pages.map(pageNum => (
                <button
                  key={pageNum}
                  className={`btn btn-sm rounded-circle d-flex align-items-center justify-content-center ${currentPage === pageNum ? 'btn-primary text-white shadow-sm' : 'btn-outline-secondary'}`}
                  style={{ width: '32px', height: '32px', fontSize: '0.72rem', fontWeight: 'bold' }}
                  onClick={() => setCurrentPage(pageNum)}
                >
                  {pageNum}
                </button>
              ));
            })()}

            <button
              className="btn btn-sm btn-outline-secondary rounded-pill px-3"
              disabled={currentPage === totalPages}
              onClick={() => setCurrentPage(p => Math.min(p + 1, totalPages))}
              style={{ fontSize: '0.72rem', fontWeight: 'bold' }}
            >
              Next
            </button>
            <button
              className="btn btn-sm btn-outline-secondary rounded-pill px-3"
              disabled={currentPage === totalPages}
              onClick={() => setCurrentPage(totalPages)}
              style={{ fontSize: '0.72rem', fontWeight: 'bold' }}
            >
              Last
            </button>
          </div>
        </div>
      )}

      <Modal show={!!editingItem} onClose={() => setEditingItem(null)} title="EDIT STOCK ITEM">
        {editingItem && (
          <form onSubmit={submitEdit}>
            <div className="row g-3">
              <div className="col-12 col-md-12">
                <label className="form-label text-uppercase small fw-bold text-muted">
                  IMEI / SN {editForm.imeis?.length > 1 ? `(${editForm.imeis.length} units in this batch)` : ''}
                </label>
                <div className="d-flex flex-column gap-2">
                  {(editForm.imeis || ['']).map((val, idx) => (
                    <input
                      key={idx}
                      type="text"
                      className="form-control"
                      placeholder={editForm.imeis.length > 1 ? `Unit ${idx + 1} IMEI / SN` : ''}
                      value={val}
                      onChange={e => {
                        const next = [...editForm.imeis];
                        next[idx] = e.target.value;
                        setEditForm({ ...editForm, imeis: next });
                      }}
                    />
                  ))}
                </div>
              </div>
              <div className="col-12 col-md-4">
                <label className="form-label text-uppercase small fw-bold text-muted">Color</label>
                <input 
                  type="text" 
                  className="form-control" 
                  value={editForm.color} 
                  onChange={e => setEditForm({...editForm, color: e.target.value})} 
                />
              </div>
              <div className="col-12 col-md-4">
                <label className="form-label text-uppercase small fw-bold text-muted">RAM</label>
                <input 
                  type="text" 
                  className="form-control" 
                  value={editForm.ram} 
                  onChange={e => setEditForm({...editForm, ram: e.target.value})} 
                />
              </div>
              <div className="col-12 col-md-4">
                <label className="form-label text-uppercase small fw-bold text-muted">Storage</label>
                <input 
                  type="text" 
                  className="form-control" 
                  value={editForm.storage} 
                  onChange={e => setEditForm({...editForm, storage: e.target.value})} 
                />
              </div>
              
              <div className="col-12 col-md-12 pt-2"><hr className="my-0 text-muted" style={{opacity:0.15}} /></div>
              
              <div className="col-12 col-md-4">
                <label className="form-label text-uppercase small fw-bold" style={{color:'#059669'}}>MOP (Selling) ₹</label>
                <input 
                  type="number" 
                  className="form-control fw-bold" 
                  style={{borderColor:'#6ee7b7',color:'#059669'}}
                  value={editForm.selling_price} 
                  onChange={e => setEditForm({...editForm, selling_price: e.target.value})} 
                  required
                />
              </div>
              <div className="col-12 col-md-4">
                <label className="form-label text-uppercase small fw-bold" style={{color:'#6366f1'}}>Wholesale ₹</label>
                <input 
                  type="number" 
                  className="form-control" 
                  style={{borderColor:'#a5b4fc'}}
                  value={editForm.wholeseller_price} 
                  onChange={e => setEditForm({...editForm, wholeseller_price: e.target.value})} 
                />
              </div>
              <div className="col-12 col-md-4">
                <label className="form-label text-uppercase small fw-bold" style={{color:'#dc2626'}}>Min Price ₹</label>
                <input 
                  type="number" 
                  className="form-control" 
                  style={{borderColor:'#fca5a5'}}
                  value={editForm.min_selling_price} 
                  onChange={e => setEditForm({...editForm, min_selling_price: e.target.value})} 
                />
              </div>

              <div className="col-12 col-md-6">
                <label className="form-label text-uppercase small fw-bold" style={{color:'#d97706'}}>Margin / Com ₹</label>
                <input 
                  type="number" 
                  className="form-control" 
                  style={{borderColor:'#fcd34d'}}
                  value={editForm.incentive_amount} 
                  onChange={e => setEditForm({...editForm, incentive_amount: e.target.value})} 
                />
              </div>
              <div className="col-12 col-md-6">
                <label className="form-label text-uppercase small fw-bold text-muted">Purchase Rate (ex-GST) ₹</label>
                <input 
                  type="number" 
                  className="form-control bg-light" 
                  value={editForm.unit_price} 
                  onChange={e => setEditForm({...editForm, unit_price: e.target.value})} 
                  placeholder="Keep unchanged"
                />
              </div>
            </div>
            
            <div className="alert alert-warning mt-4 mb-0 x-small py-2 border-warning-subtle text-uppercase fw-bold">
              Note: Editing configuration (Color, RAM, Storage) will affect all identical units received in the same invoice.
            </div>

            <div className="d-flex justify-content-end gap-2 mt-4">
              <button type="button" className="btn btn-light fw-bold" onClick={() => setEditingItem(null)}>CANCEL</button>
              <button type="submit" className="btn btn-primary fw-bold" disabled={saving}>
                {saving ? 'SAVING...' : 'SAVE CHANGES'}
              </button>
            </div>
          </form>
        )}
      </Modal>
      <style>{`
        .custom-tally-table {
          width: 100%;
          border-collapse: collapse !important;
          border: 1px solid #cbd5e1 !important;
        }
        .custom-tally-table thead th {
          position: sticky;
          top: 0;
          z-index: 10;
          background: #f8fafc;
          color: #475569;
          font-size: 0.72rem;
          font-weight: 700;
          text-transform: uppercase;
          padding: 0.65rem 0.5rem;
          border-bottom: 2px solid #cbd5e1 !important;
          border-right: 1px solid #cbd5e1 !important;
        }
        .custom-tally-table thead th:last-child {
          border-right: none !important;
        }
        .custom-tally-table tbody tr td {
          padding: 0.6rem 0.5rem;
          border-bottom: 1px solid #cbd5e1 !important;
          border-right: 1px solid #cbd5e1 !important;
          vertical-align: middle;
        }
        .custom-tally-table tbody tr td:last-child {
          border-right: none !important;
        }
        .custom-tally-table tbody tr.tally-row:hover {
          background-color: #f1f5f9 !important;
        }
        .clickable-location:hover {
          text-decoration: underline !important;
        }
        .btn-xs { font-size: 0.7rem; padding: 2px 8px; }
      `}</style>
    </div>
  );
}
