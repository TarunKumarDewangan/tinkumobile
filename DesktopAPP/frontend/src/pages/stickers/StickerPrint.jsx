import { useState, useEffect, useMemo } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../../contexts/AuthContext';
import { downloadLabelTemplates } from '../../utils/labelTemplate';
import { toast } from 'react-toastify';
import { canPrintDirect, printDirect, downloadStickerImages, renderSticker, escposForCanvases, sendToRawBT, printCanvasesInBrowser, DEFAULT_LAYOUT, normalizeLayout, PRINT_WIDTH_MM } from '../../utils/thermalSticker';

const SETTINGS_KEY = 'stickerPrintSettings';
// Bump when DEFAULT_LAYOUT changes for the shop's roll: a device whose saved setup is from an
// older version starts once from the new defaults (its copies count is kept).
const LAYOUT_VERSION = 2;
const RAWBT_BATCH = 12; // stickers per send — keeps the Android hand-off small and reliable
const isAndroid = typeof navigator !== 'undefined' && /Android/i.test(navigator.userAgent);

function loadSettings() {
  try {
    const s = JSON.parse(localStorage.getItem(SETTINGS_KEY) || '{}');
    const layout = s.layoutVersion === LAYOUT_VERSION ? normalizeLayout(s.layout) : { ...DEFAULT_LAYOUT };
    return { copies: Math.min(10, Math.max(1, parseInt(s.copies) || 1)), layout, layoutVersion: LAYOUT_VERSION };
  } catch {
    return { copies: 1, layout: { ...DEFAULT_LAYOUT }, layoutVersion: LAYOUT_VERSION };
  }
}

const LAYOUT_FIELDS = [
  { key: 'heightMm', label: 'Label height' },
  { key: 'gapMm', label: 'Gap between labels' },
  { key: 'widthMm', label: 'Print width' },
  { key: 'shiftMm', label: 'Move right' },
  { key: 'topMm', label: 'Move down' },
];

export default function StickerPrint() {
  const { user } = useAuth();
  const shopName = user?.shop?.name || 'TINKU MOBILE';
  const [stickers, setStickers] = useState([]);
  const [error, setError] = useState('');
  const [settings, setSettings] = useState(loadSettings);

  useEffect(() => {
    let rows = [];
    try { rows = JSON.parse(sessionStorage.getItem('stickerPrintBatch') || '[]'); } catch { rows = []; }
    if (rows.length === 0) {
      setError('No priced stickers found. Go to Generate Stickers first.');
      return;
    }
    setStickers(rows);
  }, []);

  useEffect(() => {
    try { localStorage.setItem(SETTINGS_KEY, JSON.stringify(settings)); } catch { /* ignore */ }
  }, [settings]);

  const layout = useMemo(() => normalizeLayout(settings.layout), [settings.layout]);
  const setLayout = (key, value) => setSettings(s => ({ ...s, layout: { ...s.layout, [key]: value } }));

  const rendered = useMemo(
    () => stickers.map(s => ({ key: s.key, canvas: renderSticker(s, { shopName, layout }) })),
    [stickers, shopName, layout]
  );
  const previews = useMemo(() => rendered.map(r => ({ key: r.key, src: r.canvas.toDataURL('image/png') })), [rendered]);
  // Copies repeat each sticker back-to-back.
  const canvases = useMemo(() => rendered.flatMap(r => Array(settings.copies).fill(r.canvas)), [rendered, settings.copies]);

  const batches = useMemo(() => {
    const out = [];
    for (let i = 0; i < canvases.length; i += RAWBT_BATCH) out.push({ from: i + 1, to: Math.min(i + RAWBT_BATCH, canvases.length), items: canvases.slice(i, i + RAWBT_BATCH) });
    return out;
  }, [canvases]);

  const direct = canPrintDirect && !isAndroid;
  const [sending, setSending] = useState(false);
  const printPc = (items = canvases) => printCanvasesInBrowser(items, layout);
  const printMobile = (items) => sendToRawBT(escposForCanvases(items, layout.gapMm, layout.autoGap, layout.topMm));
  // PC direct: raw printer data straight to the printer's COM/USB port — sharp, no print dialog
  const printPcDirect = async (items = canvases, choosePort = false) => {
    setSending(true);
    try {
      await printDirect(escposForCanvases(items, layout.gapMm, layout.autoGap, layout.topMm), { choosePort });
      toast.success(`Sent ${items.length} sticker${items.length === 1 ? '' : 's'} to the printer`);
    } catch (e) {
      if (e?.name === 'NotFoundError') return; // port picker closed
      toast.error(`Printer port could not be used: ${e?.message || e}. Close other apps using the printer (label software, RawBT) and try again, or choose the port again.`);
    } finally {
      setSending(false);
    }
  };
  const printSome = (items) => (isAndroid ? printMobile(items) : direct ? printPcDirect(items) : printPc(items));
  const testPrint = () => printSome(canvases.slice(0, 1));
  // the first sticker 5 times in a row — to see whether a run drifts
  const CAL_RUN = 5;
  const testRun = () => printSome(Array.from({ length: CAL_RUN }, () => canvases[0]).filter(Boolean));

  // Calibrate: after N stickers the print had moved X mm. Printed too early (moved up) →
  // each sticker needs X/N mm more feed; too late (moved down) → X/N mm less.
  const [cal, setCal] = useState({ count: CAL_RUN, mm: '', dir: 'up' });
  const calStep = (parseFloat(cal.mm) || 0) / Math.max(1, parseInt(cal.count) || 1);
  const applyCalibration = () => {
    if (!(calStep > 0)) return;
    const newGap = Math.round((layout.gapMm + (cal.dir === 'up' ? calStep : -calStep)) * 10) / 10;
    setSettings(s => ({ ...s, layout: normalizeLayout({ ...s.layout, gapMm: newGap }) }));
    setCal(c => ({ ...c, mm: '' }));
    toast.success(`Gap between labels set to ${normalizeLayout({ ...layout, gapMm: newGap }).gapMm} mm — print a test run to check`);
  };
  const saveImages = () => downloadStickerImages(rendered.map((r, i) => {
    const s = stickers[i];
    return { canvas: r.canvas, name: `${s.name || 'Sticker'}${s.imei ? `_${String(s.imei).slice(-4)}` : ''}` };
  }));

  const pcBtn = direct ? (
    <>
      <button className="btn btn-sm fw-bold btn-primary" disabled={sending} onClick={() => printPcDirect()}
        title="Prints straight to the label printer's port (best quality). First time: pick the printer's port (e.g. the Bluetooth COM port marked Outgoing).">
        {sending ? 'Printing…' : '🖨️ Print (PC direct)'}
      </button>
      <button className="btn btn-sm btn-outline-secondary" disabled={sending} onClick={() => printPcDirect(canvases, true)} title="Pick a different printer port">
        🔌 Change port
      </button>
      <button className="btn btn-sm btn-outline-secondary fw-bold" onClick={() => printPc()} title="Old way: through the Windows print window and printer driver">
        Print window
      </button>
    </>
  ) : (
    <button className={`btn btn-sm fw-bold ${isAndroid ? 'btn-outline-secondary' : 'btn-primary'}`} onClick={() => printPc()}>
      🖨️ Print (PC)
    </button>
  );
  const mobileBtns = batches.length <= 1 ? (
    <button className={`btn btn-sm fw-bold ${isAndroid ? 'btn-primary' : 'btn-outline-secondary'}`} onClick={() => printMobile(canvases)}>
      📱 Print on Mobile (RawBT)
    </button>
  ) : batches.map(b => (
    <button key={b.from} className={`btn btn-sm fw-bold ${isAndroid ? 'btn-primary' : 'btn-outline-secondary'}`} onClick={() => printMobile(b.items)}>
      📱 RawBT {b.from}–{b.to}
    </button>
  ));

  return (
    <div>
      <div className="page-header">
        <h2>🖨️ Sticker Print</h2>
        <div className="d-flex gap-2 flex-wrap">
          <Link to="/stickers/prices" className="btn btn-outline-secondary btn-sm">← Back to Prices</Link>
          {stickers.length > 0 && (isAndroid ? <>{mobileBtns}{pcBtn}</> : <>{pcBtn}{mobileBtns}</>)}
          {stickers.length > 0 && (
            <button className="btn btn-sm btn-outline-secondary fw-bold" title="One file per sticker, for the label printer's own software (48 × 30 mm). QR not included yet."
              onClick={() => downloadLabelTemplates(stickers, { shopName })}>
              💾 Save label file
            </button>
          )}
          {stickers.length > 0 && (
            <button className="btn btn-sm btn-outline-secondary fw-bold" title="One PNG per sticker at the real label size (48 mm wide, 203 dpi)" onClick={saveImages}>
              🖼️ Save image
            </button>
          )}
        </div>
      </div>

      {error && <div className="alert alert-warning">{error}</div>}

      {stickers.length > 0 && (
        <>
          <div className="card mb-3">
            <div className="card-body py-2 d-flex flex-wrap gap-3 align-items-center">
              <label className="d-flex align-items-center gap-2 mb-0">
                <span className="small fw-semibold">Copies each</span>
                <input type="number" min="1" max="10" className="form-control form-control-sm" style={{ width: 70 }} value={settings.copies}
                  onChange={e => setSettings(s => ({ ...s, copies: Math.min(10, Math.max(1, parseInt(e.target.value) || 1)) }))} />
              </label>
              <span className="small text-muted">{canvases.length} sticker{canvases.length === 1 ? '' : 's'} · purchase &amp; selling price printed as code</span>
            </div>
            <div className="card-body py-2 border-top">
              <div className="small fw-semibold mb-2">Label setup (mm) — saved on this device</div>
              <div className="d-flex flex-wrap gap-3 align-items-end">
                {LAYOUT_FIELDS.map(f => (
                  <label key={f.key} className="mb-0">
                    <span className="small d-block text-muted">{f.label}</span>
                    <input type="number" step="0.5" className="form-control form-control-sm" style={{ width: 90 }}
                      value={settings.layout?.[f.key] ?? ''}
                      onChange={e => setLayout(f.key, e.target.value)}
                      onBlur={() => setSettings(s => ({ ...s, layout: normalizeLayout(s.layout) }))} />
                  </label>
                ))}
                <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => setSettings(s => ({ ...s, layout: { ...DEFAULT_LAYOUT } }))}>Reset</button>
                <button type="button" className="btn btn-outline-primary btn-sm fw-bold" onClick={testPrint}>🧪 Test print 1 sticker</button>
                <button type="button" className="btn btn-outline-primary btn-sm" onClick={testRun} title="Prints the first sticker 5 times in a row, to check drifting">🧪 Test {CAL_RUN} in a row</button>
              </div>
              <div className="small text-muted mt-2">
                Cut on the right? Lower <b>Print width</b>. Too close to the left edge? Raise <b>Move right</b>. Sitting too high on the label? Raise <b>Move down</b> (without Auto gap, up to the gap).
                Each print drifting into the next label? Adjust <b>Gap between labels</b> — or use the two options below.
              </div>

              <div className="d-flex flex-wrap gap-3 align-items-start mt-3 pt-2 border-top">
                {/* Option 1: let the printer find each label */}
                <div style={{ minWidth: 260, maxWidth: 380 }}>
                  <div className="form-check form-switch mb-1">
                    <input className="form-check-input" type="checkbox" id="autoGap" checked={!!layout.autoGap}
                      onChange={e => setSettings(s => ({ ...s, layout: normalizeLayout({ ...s.layout, autoGap: e.target.checked }) }))} />
                    <label className="form-check-label small fw-semibold" htmlFor="autoGap">Auto gap (printer finds each label)</label>
                  </div>
                  <div className="small text-muted">
                    The printer's gap sensor moves to the start of the next label after every sticker, so a long run can't drift.
                    Works with <b>Print (PC direct)</b> and RawBT. Try <b>Test {CAL_RUN} in a row</b>; if the printer skips a whole label or
                    feeds a lot of paper, it isn't in label mode — switch this off.
                  </div>
                </div>

                {/* Option 2: work out the right gap from a test run */}
                <div style={{ minWidth: 300 }}>
                  <div className="small fw-semibold mb-1">Calibrate the gap</div>
                  <div className="d-flex flex-wrap gap-2 align-items-center small">
                    <span>After</span>
                    <input type="number" min="1" className="form-control form-control-sm" style={{ width: 60 }}
                      value={cal.count} onChange={e => setCal(c => ({ ...c, count: e.target.value }))} />
                    <span>stickers the print had moved</span>
                    <input type="number" min="0" step="0.5" placeholder="mm" className="form-control form-control-sm" style={{ width: 70 }}
                      value={cal.mm} onChange={e => setCal(c => ({ ...c, mm: e.target.value }))} />
                    <span>mm</span>
                    <select className="form-select form-select-sm" style={{ width: 'auto' }} value={cal.dir} onChange={e => setCal(c => ({ ...c, dir: e.target.value }))}>
                      <option value="up">up (starts too early)</option>
                      <option value="down">down (starts too late)</option>
                    </select>
                    <button type="button" className="btn btn-success btn-sm fw-bold" disabled={!(calStep > 0) || layout.autoGap} onClick={applyCalibration}>Apply</button>
                  </div>
                  <div className="small text-muted mt-1">
                    Measure on the last sticker of a test run how far its print sits from where it should.
                    {calStep > 0 && <> Gap will change by <b>{cal.dir === 'up' ? '+' : '−'}{calStep.toFixed(2)} mm</b> per sticker ({layout.gapMm} → {Math.round((layout.gapMm + (cal.dir === 'up' ? calStep : -calStep)) * 10) / 10} mm).</>}
                  </div>
                </div>
              </div>
            </div>
          </div>

          <details className="mb-3 small">
            <summary className="fw-semibold">Printer setup help (Posiflow 58 mm)</summary>
            <div className="mt-2">
              <div><b>PC (Chrome / Edge):</b> use <b>Print (PC direct)</b>. The first time, pick the printer's port — for Bluetooth it is the COM port marked <b>Outgoing</b> for the printer in Windows → Bluetooth → More Bluetooth settings → COM Ports. Close the label software and RawBT while printing. <b>Print window</b> is the old way through the driver (Margins <b>None</b>, Scale <b>Default</b>).</div>
              <div className="mt-1"><b>Android:</b> install <b>RawBT</b> from the Play Store, pair the printer by Bluetooth inside RawBT once, then use <b>Print on Mobile</b>.</div>
            </div>
          </details>

          <div className="sticker-preview">
            {previews.map(p => (
              <div key={p.key} className="sticker-preview-item">
                <img src={p.src} alt="sticker" />
                <div className="sticker-preview-area" style={{ left: `${(layout.shiftMm / PRINT_WIDTH_MM) * 100}%`, width: `${(layout.widthMm / PRINT_WIDTH_MM) * 100}%` }} />
              </div>
            ))}
          </div>
        </>
      )}

      <style dangerouslySetInnerHTML={{ __html: `
        .sticker-preview { display: flex; flex-wrap: wrap; gap: 12px; }
        .sticker-preview-item { position: relative; width: 288px; max-width: 100%; border: 1px solid #ccc; background: #fff; }
        .sticker-preview-item img { display: block; width: 100%; height: auto; image-rendering: pixelated; }
        .sticker-preview-area { position: absolute; top: 0; bottom: 0; border: 1px dashed #0d6efd; pointer-events: none; }
      `}} />
    </div>
  );
}
