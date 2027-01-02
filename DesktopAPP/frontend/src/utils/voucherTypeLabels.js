// Display names for ledger voucher types. Only the label shown on screen
// changes — the stored code stays as-is, since backend code looks ledger
// rows up by it.
const LABELS = {
  SHOP_FINANCE_INTEREST: 'Shop Processing Fee',
  RECHARGE_PURCHASE: 'RECHARGE PURCHASE',
  RECHARGE_SALE: 'RECHARGE SALE',
  PURCHASE_RETURN: 'PURCHASE RETURN',
  EXCHANGE_CREDIT_GIVEN: 'EXCHANGE CREDIT GIVEN',
  EXCHANGE_CREDIT_USED: 'EXCHANGE CREDIT USED',
  OLD_MOBILE_PURCHASE: '2ND HAND PURCHASE',
};

export const voucherTypeLabel = (type) => LABELS[type] ?? type;
