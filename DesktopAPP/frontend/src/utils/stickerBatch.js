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
