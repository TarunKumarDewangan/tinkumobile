// Rupee formatting for cost figures: rounded to the rupee for display, exact for tooltips.
export const roundRupee = (n) => `₹${Math.round(Number(n) || 0).toLocaleString('en-IN')}`;
export const exactRupee = (n) => `₹${Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
