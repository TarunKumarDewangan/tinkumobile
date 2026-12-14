import { useEffect, useState } from 'react';
import api from '../../api/axios';

// Everything here talks to /demo/* — demo_* tables only, never the real books.
export const demoApi = {
  get: (url, params) => api.get(`/demo${url}`, { params }).then(r => r.data),
  post: (url, body) => api.post(`/demo${url}`, body).then(r => r.data),
  del: (url) => api.delete(`/demo${url}`).then(r => r.data),
};

export const rupee = (n, dec = 0) =>
  '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: dec, maximumFractionDigits: dec === 0 ? 0 : 2 });

export const today = () => new Date().toLocaleDateString('en-CA');

export const errorText = (e) => {
  const d = e?.response?.data;
  if (d?.errors) return Object.values(d.errors).flat().join(' ');
  return d?.message || e?.message || 'Something went wrong';
};

export const CAT_ICON = { mobile_new: '📱', mobile_old: '📱', laptop_new: '💻', laptop_old: '💻', accessory: '🎧' };

/** Fields asked for each kind of product (shared by purchase and the exchange box). */
export const PRODUCT_FIELDS = {
  mobile: [
    { key: 'ram', label: 'RAM', options: ['2GB', '3GB', '4GB', '6GB', '8GB', '12GB', '16GB'] },
    { key: 'storage', label: 'Storage', options: ['32GB', '64GB', '128GB', '256GB', '512GB', '1TB'] },
    { key: 'color', label: 'Colour' },
  ],
  laptop: [
    { key: 'processor', label: 'Processor', placeholder: 'Core i5 12th Gen' },
    { key: 'ram', label: 'RAM', options: ['4GB', '8GB', '16GB', '32GB', '64GB'] },
    { key: 'storage', label: 'Storage', options: ['256GB SSD', '512GB SSD', '1TB SSD', '1TB HDD', '512GB SSD + 1TB HDD'] },
    { key: 'os', label: 'OS', options: ['Windows 11', 'Windows 10', 'macOS', 'DOS / None', 'Linux'] },
    { key: 'display', label: 'Display', options: ['13.3"', '14"', '15.6"', '16"', '17.3"'] },
    { key: 'gpu', label: 'Graphics', placeholder: 'Intel Iris Xe / RTX 3050' },
  ],
  accessory: [],
};

/** Condition of a second-hand piece. */
export const CONDITION_FIELDS = [
  { key: 'grade', label: 'Grade', options: ['A (like new)', 'B (light marks)', 'C (heavy use)'] },
  { key: 'charger', label: 'Charger', options: ['Yes', 'No'] },
  { key: 'battery', label: 'Battery health', placeholder: '85%' },
  { key: 'box', label: 'Box / bill', options: ['Box + bill', 'Box only', 'Bill only', 'None'] },
];

export function useDemoMeta() {
  const [meta, setMeta] = useState(null);
  useEffect(() => { demoApi.get('/meta').then(setMeta).catch(() => setMeta({ categories: {}, payment_modes: [], accessory_types: [] })); }, []);
  return meta;
}

