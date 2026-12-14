<?php

namespace App\Console\Commands;

use App\Models\Ledger;
use App\Models\SaleInvoice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Bring sale bills saved before cash discounts got their own SALE_DISCOUNT
 * ledger row up to date.
 *
 * - Cash discount NOT on the receipt: the bill's grand_total still holds the
 *   full price, so the customer shows as owing the discount too. The fix
 *   lowers grand_total by the discount, re-posts the ledger and recomputes
 *   the paid / partial status. The customer's balance drops by the discount.
 * - Cash discount on the receipt: grand_total is already right; the ledger is
 *   only re-posted in the new form (sale + discount rows). No balance changes.
 *
 * Dry run by default — it only lists the bills. Pass --force to apply, and
 * --skip=INVOICE_NO,... for bills whose discount was already adjusted by hand.
 */
class FixSaleCashDiscountsCommand extends Command
{
    protected $signature = 'sales:fix-cash-discounts {--skip= : comma-separated invoice numbers to leave alone} {--force : apply the changes}';

    protected $description = 'Post cash discounts of older sale bills to the ledger (dry run unless --force)';

    public function handle(): int
    {
        $skip = array_filter(array_map('trim', explode(',', (string) $this->option('skip'))));

        $done = Ledger::where('voucher_type', 'SALE_DISCOUNT')->pluck('voucher_id');
        $bills = SaleInvoice::with('customer:id,name')
            ->where('is_cancelled', false)
            ->where('cash_discount', '>', 0)
            ->whereNotIn('id', $done)
            ->orderBy('sale_date')
            ->get();

        if ($bills->isEmpty()) {
            $this->info('Nothing to fix: every cash discount is already in the ledger.');
            return self::SUCCESS;
        }

        $rows = $bills->map(function ($b) use ($skip) {
            $hidden = !$b->is_cash_discount_on_bill;
            $cd = (float) $b->cash_discount;
            return [
                $b->invoice_no,
                optional($b->sale_date)->format('d-m-Y') ?? (string) $b->sale_date,
                $b->customer?->name ?? '—',
                number_format($cd, 2),
                $hidden ? 'NOT on receipt' : 'on receipt',
                number_format((float) $b->grand_total, 2),
                $hidden ? number_format((float) $b->grand_total - $cd, 2) : 'same',
                number_format((float) $b->total_paid, 2),
                in_array($b->invoice_no, $skip, true) ? 'SKIP' : ($hidden ? 'balance -' . number_format($cd, 2) : 'ledger only'),
            ];
        });

        $this->table(['Invoice', 'Date', 'Customer', 'Cash disc', 'Shown', 'Grand total', 'New total', 'Paid', 'Action'], $rows->all());

        $hiddenCount = $bills->where('is_cash_discount_on_bill', false)->reject(fn($b) => in_array($b->invoice_no, $skip, true))->count();
        $this->line("Bills to change: {$bills->count()} (" . $hiddenCount . ' lower the customer balance), skipped: ' . count($skip));

        if (!$this->option('force')) {
            $this->warn('Dry run — nothing changed. Re-run with --force (and --skip=... for bills already adjusted by hand).');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($bills, $skip) {
            foreach ($bills as $b) {
                if (in_array($b->invoice_no, $skip, true)) continue;
                if (!$b->is_cash_discount_on_bill) {
                    $b->grand_total = round((float) $b->grand_total - (float) $b->cash_discount, 2);
                    $b->save();               // re-posts the ledger (sale + discount rows)
                    $b->updatePaymentStatus();
                } else {
                    $b->postToLedger();
                }
            }
        });

        $this->info('Done.');
        return self::SUCCESS;
    }
}
