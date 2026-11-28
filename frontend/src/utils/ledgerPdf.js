// Tally-style "Ledger Account" PDF for one entity: shop header, party name,
// period, then Date | Particulars | Vch Type | Debit | Credit with
// "To Opening Balance", To/By rows, column totals, "By/To Closing Balance"
// and equal grand totals — the way a Tally ledger prints.
import { jsPDF } from 'jspdf';
import { autoTable } from 'jspdf-autotable';
import { voucherTypeLabel } from './voucherTypeLabels';

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

// 2026-04-01 → 1-Apr-2026 (Tally's date style)
export const tallyDate = (d) => {
  if (!d) return '';
  const dt = typeof d === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(d) ? new Date(`${d}T00:00:00`) : new Date(d);
  if (Number.isNaN(dt.getTime())) return '';
  return `${dt.getDate()}-${MONTHS[dt.getMonth()]}-${dt.getFullYear()}`;
};

// Indian grouping, always 2 decimals, no currency sign (Tally prints plain amounts)
// SALE_FINANCE → Sale Finance (Tally's voucher-type style)
const vchType = (e) => String(voucherTypeLabel(e.display_type || e.voucher_type) || '')
  .replace(/_/g, ' ').toLowerCase().replace(/\b\w/g, c => c.toUpperCase());

const amt = (n) => (Math.abs(Number(n) || 0) > 0.004
  ? Math.abs(Number(n)).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  : '');

/**
 * @param {object} p
 * @param {object} p.entity   statement.entity (name, phone, address, gst_number, is_asset_account, balance_type)
 * @param {number} p.openingBalance  statement.opening_balance (signed: + = Dr for parties, + = money held for bank accounts)
 * @param {Array}  p.entries  statement.entries
 * @param {object} p.shop     { name, address, phone, gstin }
 * @param {string} p.from     YYYY-MM-DD or ''
 * @param {string} p.to       YYYY-MM-DD or ''
 * @returns {jsPDF}
 */
export function buildLedgerPdf({ entity, openingBalance, entries, shop, from, to }) {
  const doc = new jsPDF({ unit: 'mm', format: 'a4' });
  const pageW = doc.internal.pageSize.getWidth();
  const cx = pageW / 2;
  const isAsset = !!entity?.is_asset_account;

  // ── header (centred, like Tally)
  let y = 14;
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(14);
  doc.text(String(shop?.name || 'TINKU MOBILES').toUpperCase(), cx, y, { align: 'center' });
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(9);
  if (shop?.address) {
    for (const ln of doc.splitTextToSize(String(shop.address), 150)) { y += 4.5; doc.text(ln, cx, y, { align: 'center' }); }
  }
  const contact = [shop?.phone && `Ph: ${shop.phone}`, shop?.gstin && `GSTIN: ${shop.gstin}`].filter(Boolean).join('   ');
  if (contact) { y += 4.5; doc.text(contact, cx, y, { align: 'center' }); }

  y += 9;
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(12);
  doc.text(String(entity?.name || '').toUpperCase(), cx, y, { align: 'center' });
  y += 5;
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(9);
  doc.text('Ledger Account', cx, y, { align: 'center' });
  const partyLine = [entity?.address, entity?.phone && `Ph: ${entity.phone}`, entity?.gst_number && `GSTIN: ${entity.gst_number}`]
    .filter(Boolean).join('   ');
  if (partyLine) {
    for (const ln of doc.splitTextToSize(partyLine, 150)) { y += 4.5; doc.text(ln, cx, y, { align: 'center' }); }
  }
  y += 6;
  doc.setFont('helvetica', 'bold');
  const period = from && to
    ? (from === to ? tallyDate(from) : `${tallyDate(from)} to ${tallyDate(to)}`)
    : from ? `${tallyDate(from)} onwards`
    : to ? `Up to ${tallyDate(to)}`
    : 'All Transactions';
  doc.text(period, cx, y, { align: 'center' });

  // ── body rows
  // Parties: + balance = Dr. Bank/UPI/Card accounts in this app keep money IN
  // on the credit side, so a + balance there sits on the Cr side.
  const open = Number(openingBalance) || 0;
  const openDr = isAsset ? (open < 0 ? -open : 0) : (open > 0 ? open : 0);
  const openCr = isAsset ? (open > 0 ? open : 0) : (open < 0 ? -open : 0);

  const body = [];
  let totalDr = openDr;
  let totalCr = openCr;
  if (openDr > 0.004 || openCr > 0.004) {
    body.push([
      from ? tallyDate(from) : '',
      { content: `${openDr > 0 ? 'To' : 'By'} Opening Balance`, styles: { fontStyle: 'bold' } },
      '',
      amt(openDr),
      amt(openCr),
    ]);
  }

  for (const e of entries || []) {
    const dr = Number(e.debit) || 0;
    const cr = Number(e.credit) || 0;
    totalDr += dr;
    totalCr += cr;
    const lines = [`${dr > 0 ? 'To' : 'By'} ${e.particulars || voucherTypeLabel(e.display_type || e.voucher_type)}`];
    if (e.payment_mode) lines.push(`Mode: ${String(e.payment_mode).toUpperCase()}`);
    if (e.product_names) lines.push(e.product_names);
    body.push([
      tallyDate(e.date),
      lines.join('\n'),
      vchType(e),
      amt(dr),
      amt(cr),
    ]);
  }

  // closing balance goes on the smaller side so both columns total the same
  const diff = totalDr - totalCr;
  const foot = [
    ['', '', '', amt(totalDr) || '0.00', amt(totalCr) || '0.00'],
  ];
  if (Math.abs(diff) > 0.004) {
    foot.push([
      '',
      diff > 0 ? 'By Closing Balance' : 'To Closing Balance',
      '',
      diff < 0 ? amt(-diff) : '',
      diff > 0 ? amt(diff) : '',
    ]);
  }
  const grand = Math.max(totalDr, totalCr);
  foot.push(['', '', '', amt(grand) || '0.00', amt(grand) || '0.00']);

  autoTable(doc, {
    startY: y + 4,
    head: [['Date', 'Particulars', 'Vch Type', 'Debit', 'Credit']],
    body,
    foot,
    theme: 'plain',
    margin: { left: 12, right: 12, bottom: 16 },
    styles: { font: 'helvetica', fontSize: 8.5, cellPadding: { top: 1.4, bottom: 1.4, left: 1.5, right: 1.5 }, textColor: 20, valign: 'top' },
    headStyles: { fontStyle: 'bold', lineWidth: { top: 0.3, bottom: 0.3 }, lineColor: 0 },
    footStyles: { fontStyle: 'bold', textColor: 20 },
    columnStyles: {
      0: { cellWidth: 22 },
      1: { cellWidth: 'auto' },
      2: { cellWidth: 26 },
      3: { cellWidth: 28, halign: 'right' },
      4: { cellWidth: 28, halign: 'right' },
    },
    didParseCell: (data) => {
      if (data.section !== 'body' && data.column.index >= 3) data.cell.styles.halign = 'right';
      if (data.section === 'foot') {
        const last = data.row.index === foot.length - 1;
        const first = data.row.index === 0;
        if (data.column.index >= 3 && (first || last)) {
          data.cell.styles.lineWidth = first ? { top: 0.3 } : { top: 0.3, bottom: 0.6 };
          data.cell.styles.lineColor = 0;
        }
        if (!first && !last) data.cell.styles.fontStyle = 'normal';
      }
    },
    didDrawPage: () => {
      const h = doc.internal.pageSize.getHeight();
      doc.setFont('helvetica', 'normal');
      doc.setFontSize(7.5);
      doc.setTextColor(110);
      doc.text(`Printed on ${tallyDate(new Date())}`, 12, h - 8);
      doc.text(`Page ${doc.getCurrentPageInfo().pageNumber}`, pageW - 12, h - 8, { align: 'right' });
      doc.setTextColor(0);
    },
  });

  return doc;
}

export const ledgerPdfFileName = (name, from, to) => {
  const safe = String(name || 'ledger').replace(/[^\w-]+/g, '_').replace(/_+/g, '_').replace(/^_|_$/g, '');
  const period = from && to ? (from === to ? from : `${from}_to_${to}`) : from ? `from_${from}` : to ? `upto_${to}` : 'all';
  return `${safe}_ledger_${period}.pdf`;
};

// Open the PDF in a new tab with the print dialog already up.
export function printPdf(doc) {
  doc.autoPrint();
  const url = doc.output('bloburl');
  const w = window.open(url, '_blank');
  if (!w) {
    // pop-up blocked — fall back to a hidden iframe in this page
    const f = document.createElement('iframe');
    f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
    f.src = url;
    document.body.appendChild(f);
    f.onload = () => { try { f.contentWindow.print(); } catch { /* ignore */ } };
    setTimeout(() => f.remove(), 60000);
  }
}
