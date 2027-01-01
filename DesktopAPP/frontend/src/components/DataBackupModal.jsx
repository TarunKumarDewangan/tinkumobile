import { useState, useEffect } from 'react';
import pinGate from '../utils/pinGate';
import { toast } from 'react-toastify';
import api from '../api/axios';
import Modal from './Modal';

export default function DataBackupModal({ isOpen, onClose, onRefresh, title, endpoint, typeLabel }) {
  const [tab, setTab] = useState('export');
  const [backupType, setBackupType] = useState('full');
  const [dates, setDates] = useState({ start_date: '', end_date: '' });
  const [loading, setLoading] = useState(false);
  const [file, setFile] = useState(null);
  const [confirmRestore, setConfirmRestore] = useState(false);

  // Warn user if they try to close/refresh while a restore is in progress
  useEffect(() => {
    if (!loading) return;
    const handler = (e) => {
      e.preventDefault();
      e.returnValue = 'A system restore is in progress. Are you sure you want to leave?';
    };
    window.addEventListener('beforeunload', handler);
    return () => window.removeEventListener('beforeunload', handler);
  }, [loading]);

  const handleExport = async () => {
    if (backupType === 'duration' && (!dates.start_date || !dates.end_date)) {
      return toast.warning('Please select both start and end dates.');
    }

    try {
      setLoading(true);
      const params = backupType === 'duration' ? dates : {};
      
      const response = await api.get(`${endpoint}/backup`, {
        params,
        responseType: 'blob'
      });

      const url = window.URL.createObjectURL(new Blob([response.data]));
      const link = document.createElement('a');
      link.href = url;
      
      const disposition = response.headers['content-disposition'];
      let filename = `${typeLabel.toLowerCase()}_backup.json`;
      if (disposition && disposition.includes('filename=')) {
          filename = disposition.split('filename=')[1].replace(/"/g, '');
      }
      
      link.setAttribute('download', filename);
      document.body.appendChild(link);
      link.click();
      // Delay revoke to let the browser start the download
      setTimeout(() => {
        document.body.removeChild(link);
        window.URL.revokeObjectURL(url);
      }, 1000);
      
      toast.success('Backup downloaded successfully!');
      onClose();
    } catch (e) {
      toast.error('Failed to generate backup.');
      console.error(e);
    } finally {
      setLoading(false);
    }
  };

  const handleImport = async () => {
    if (!file) return toast.warning('Please select a backup file to restore.');
    setConfirmRestore(true);
  };

  const executeRestore = async () => {
    setConfirmRestore(false);
    if (!file) return;

    try {
      setLoading(true);
      const formData = new FormData();
      formData.append('backup_file', file);

      const res = await api.post(`${endpoint}/restore-backup`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      });

      toast.success(res.data.message || 'Backup restored successfully!');
      if (onRefresh) onRefresh();
      onClose();
    } catch (e) {
      const serverMsg = e.response?.data?.message || '';
      if (serverMsg) {
        toast.error(`Restore failed: ${serverMsg}. If the database was partially cleared, contact support immediately.`);
      } else {
        toast.error('Restore failed — the database may be in an inconsistent state. Do NOT refresh. Contact support.');
      }
    } finally {
      setLoading(false);
    }
  };

  return (
    <Modal show={isOpen} onClose={onClose} title={title} size="md">
      <div className="mb-4">
        <ul className="nav nav-pills nav-fill">
          <li className="nav-item">
            <button className={`nav-link ${tab === 'export' ? 'active' : ''}`} onClick={() => setTab('export')}>
               💾 Export Backup
            </button>
          </li>
          <li className="nav-item">
            <button className={`nav-link ${tab === 'import' ? 'active' : ''}`} onClick={() => setTab('import')}>
               📥 Import Backup
            </button>
          </li>
        </ul>
      </div>

      {tab === 'export' ? (
        <div className="px-2">
          {endpoint === '/system' && <TelegramBackupBox />}
          <div className="mb-4">
            <div className="form-check mb-2">
              <input className="form-check-input" type="radio" name="backupType" id="fullBackup" 
                checked={backupType === 'full'} onChange={() => setBackupType('full')} />
              <label className="form-check-label fw-bold" htmlFor="fullBackup">Full Backup</label>
              <div className="text-muted small">Download all {typeLabel.toLowerCase()} currently in the system.</div>
            </div>
            
            <div className="form-check">
              <input className="form-check-input" type="radio" name="backupType" id="durationBackup" 
                checked={backupType === 'duration'} onChange={() => setBackupType('duration')} />
              <label className="form-check-label fw-bold" htmlFor="durationBackup">Duration Backup</label>
              <div className="text-muted small">Download records within a specific date range.</div>
            </div>
          </div>

          {backupType === 'duration' && (
            <div className="row g-3 mb-4 bg-light p-3 rounded">
              <div className="col-6">
                <label className="form-label x-small text-uppercase text-muted fw-bold">From Date</label>
                <input type="date" className="form-control form-control-sm" 
                  value={dates.start_date} onChange={e => setDates(p => ({...p, start_date: e.target.value}))} />
              </div>
              <div className="col-6">
                <label className="form-label x-small text-uppercase text-muted fw-bold">To Date</label>
                <input type="date" className="form-control form-control-sm" 
                  value={dates.end_date} onChange={e => setDates(p => ({...p, end_date: e.target.value}))} />
              </div>
            </div>
          )}

          <div className="d-grid mt-4">
            <button className="btn btn-primary" onClick={handleExport} disabled={loading}>
               {loading ? 'Processing...' : 'Download Backup JSON'}
            </button>
          </div>
        </div>
      ) : (
        <div className="px-2">
          <div className="alert alert-info py-2 small">
            <strong>Note:</strong> Uploading a backup will update existing records that match by ID and insert any new records found in the file.
          </div>
          
          <div className="mb-4">
            <label className="form-label fw-bold">Select Backup File (.json)</label>
            <input type="file" className="form-control" accept=".json" 
              onChange={e => setFile(e.target.files[0])} />
          </div>

          <div className="d-grid mt-4">
            <button className="btn btn-success" onClick={handleImport} disabled={loading || !file}>
               {loading ? 'Restoring...' : 'Restore Backup'}
            </button>
          </div>
        </div>
      )}

      {/* Custom confirmation modal (replaces window.confirm) */}
      {confirmRestore && (
        <div style={{position:'fixed',inset:0,background:'rgba(0,0,0,.5)',zIndex:9999,display:'flex',alignItems:'center',justifyContent:'center'}} onClick={() => setConfirmRestore(false)}>
          <div style={{background:'#fff',borderRadius:16,padding:'28px 32px',maxWidth:440,width:'90%',boxShadow:'0 20px 60px rgba(0,0,0,.3)'}} onClick={e => e.stopPropagation()}>
            <div style={{fontSize:'1.5rem',fontWeight:800,marginBottom:8}}>⚠️ Confirm Restore</div>
            <p style={{fontSize:'.85rem',color:'#475569',lineHeight:1.6,marginBottom:20}}>
              This will <strong>replace all data</strong> in the system with the backup file contents. 
              Existing records will be deleted and re-inserted. This action <strong>cannot be undone</strong>.
            </p>
            <p style={{fontSize:'.82rem',color:'#dc2626',background:'#fef2f2',padding:'10px 14px',borderRadius:8,marginBottom:20,fontWeight:600}}>
              Make sure you have a current backup downloaded before proceeding.
            </p>
            <div style={{display:'flex',gap:10,justifyContent:'flex-end'}}>
              <button onClick={() => setConfirmRestore(false)} style={{background:'#f1f5f9',border:'1.5px solid #e2e8f0',borderRadius:10,padding:'8px 20px',fontSize:'.82rem',fontWeight:600,cursor:'pointer'}}>Cancel</button>
              <button onClick={executeRestore} style={{background:'#ef4444',border:'none',color:'#fff',borderRadius:10,padding:'8px 20px',fontSize:'.82rem',fontWeight:700,cursor:'pointer'}}>Yes, Restore System</button>
            </div>
          </div>
        </div>
      )}
      <style>{`
        .x-small { font-size: 0.7rem; }
      `}</style>
    </Modal>
  );
}

// Full restorable database backup (.sql.gz) that goes to the Telegram backup channel.
// It also runs by itself every night and every hour of the shop day when data changed.
function TelegramBackupBox() {
  const [last, setLast] = useState(null);
  const [sending, setSending] = useState(false);

  useEffect(() => {
    api.get('/system/telegram-backup').then(r => setLast(r.data.last)).catch(() => {});
  }, []);

  const sendNow = async () => {
    setSending(true);
    try {
      const { data } = await api.post('/system/telegram-backup', {}, { timeout: 300000 });
      setLast(data.last);
      toast.success('✅ Backup sent to Telegram');
    } catch (e) {
      if (e.response?.data?.last) setLast(e.response.data.last);
      toast.error(e.response?.status === 429 ? 'Too many backups — wait a few minutes' : (e.response?.data?.message || 'Backup failed'));
    } finally {
      setSending(false);
    }
  };

  const when = last?.at ? new Date(last.at).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : null;

  return (
    <div className="mb-4 p-3 rounded" style={{ background: '#eff6ff', border: '1px solid #bfdbfe' }}>
      <div className="fw-bold mb-1">📤 Full backup to Telegram</div>
      <div className="text-muted small mb-2">
        Complete database file that can bring the whole system back. Sent automatically every night at 11 PM,
        and every hour from 9 AM to 10 PM when something changed.
      </div>
      <div className="small mb-2">
        {last ? (
          <>Last backup: <b>{when}</b> · {last.mb} MB · {last.sent ? <span className="text-success fw-bold">sent ✓</span> : <span className="text-danger fw-bold">NOT sent</span>}</>
        ) : <>Last backup: <b>none yet</b></>}
      </div>
      <button className="btn btn-outline-primary btn-sm" onClick={sendNow} disabled={sending}>
        {sending ? 'Sending… (can take a minute)' : '📤 Send backup to Telegram now'}
      </button>
    </div>
  );
}
