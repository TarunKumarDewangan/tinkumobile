// Shared by Generate Stickers and the Stocks list: the sticker batch that
// Set Prices (/stickers/prices) reads from sessionStorage.

// An in-stock phone ("unit" from /products/sticker-list) carries its own
// IMEI, config and prices from its purchase line.
export const unitItem = (u) => ({
  product_id: u.product_id,
  qty: 1,
  unit: {
    imei: u.imei,
    ram: u.attributes?.ram || '',
    storage: u.attributes?.storage || '',
    color: u.attributes?.color || '',
    purchase_price: u.purchase_price,
    selling_price: u.selling_price,
    max_selling_price: u.max_selling_price,
  },
});

export const startStickerBatch = (navigate, items) => {
  sessionStorage.setItem('stickerBatch', JSON.stringify(items));
  navigate('/stickers/prices');
};

// A row of the Stocks list → sticker items: one per IMEI (a grouped row
// carries all its config's IMEIs), or one for a no-IMEI item. The purchase
// price is what the owner paid — incl. the bill's GST when it had GST.
export const stockRowItems = (row) => {
  const productId = row.product_id || row.id;
  const purchase = row.purchase_price_incl_gst ?? row.purchase_price;
  const imeis = row.attributes?.imei ? [row.attributes.imei] : (row.attributes?.imeis || []);
  if (!imeis.length) return [{ product_id: productId, qty: 1, purchase_price: purchase }];
  return imeis.map(imei => ({
    product_id: productId,
    qty: 1,
    unit: {
      imei,
      ram: row.attributes?.ram || '',
      storage: row.attributes?.storage || '',
      color: row.attributes?.color || '',
      purchase_price: purchase,
      selling_price: row.selling_price,
      max_selling_price: row.max_selling_price,
    },
  }));
};
