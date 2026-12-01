// Purchase cost incl. GST, shown under (or next to) the ex-GST figure.
// Rounded to the nearest rupee on screen; the exact amount is in the tooltip.
import { roundRupee, exactRupee } from '../utils/rupee';

export default function InclGstPrice({ value, label = 'incl. GST', block = true }) {
  const n = Number(value);
  if (value === null || value === undefined || !(n > 0)) return null;
  const Tag = block ? 'div' : 'span';
  return (
    <Tag className="text-success fw-semibold" style={{ fontSize: '.72rem' }} title={`Exact: ${exactRupee(n)} (rate + its share of the bill's GST)`}>
      {roundRupee(n)} {label}
    </Tag>
  );
}
