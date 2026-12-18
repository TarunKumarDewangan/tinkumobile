<?php

namespace App\Console\Commands;

use App\Models\Entity;
use App\Models\Ledger;
use App\Models\SaleFinancePlan;
use App\Models\SaleInvoice;
use App\Services\EntityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Find Shop Finance processing fee / interest ledger rows whose sale bill was
 * cancelled or deleted. Before the cancel/delete fix those rows stayed behind,
 * so the customer still showed the fee as owed.
 *
 * Dry run by default — it only lists the rows. Pass --force to soft delete
 * them and recalculate the affected balances. A row whose bill still has an
 * EMI plan with money received is only listed, never touched.
 */
class FixCancelledSaleFeesCommand extends Command
{
    protected $signature = 'fix:cancelled-sale-fees {--force : remove the listed rows}';

    protected $description = 'Remove processing fee / interest left by cancelled or deleted sale bills (dry run unless --force)';

    public function handle(): int
    {
        $rows = Ledger::with('entity:id,name')
            ->whereIn('voucher_type', SaleInvoice::FINANCE_CHARGE_TYPES)
            ->orderBy('date')
            ->get();

        $bills = SaleInvoice::withTrashed()
            ->whereIn('id', $rows->pluck('voucher_id')->unique())
            ->get(['id', 'invoice_no', 'is_cancelled', 'deleted_at'])
            ->keyBy('id');

        $paidBillIds = SaleFinancePlan::whereIn('sale_invoice_id', $rows->pluck('voucher_id')->unique())
            ->where(function ($q) {
                $q->where('total_paid', '>', 0)->orWhereHas('payments');
            })
            ->pluck('sale_invoice_id')
            ->all();

        $found = [];
        foreach ($rows as $row) {
            $bill = $bills->get($row->voucher_id);
            if ($bill && !$bill->is_cancelled && !$bill->trashed()) continue; // live bill: fee is real

            $state = !$bill ? 'bill missing' : ($bill->trashed() ? 'deleted' : 'cancelled');
            $found[] = [
                'row' => $row,
                'invoice' => $bill?->invoice_no ?? ('#' . $row->voucher_id),
                'state' => $state,
                'skip' => in_array($row->voucher_id, $paidBillIds),
            ];
        }

        if (empty($found)) {
            $this->info('Nothing to fix: no processing fee or interest is left on a cancelled or deleted bill.');
            return self::SUCCESS;
        }

        $this->table(
            ['Ledger id', 'Date', 'Account', 'Type', 'Debit', 'Credit', 'Bill', 'Bill is', 'Action'],
            array_map(fn($f) => [
                $f['row']->id,
                optional($f['row']->date)->format('d-m-Y'),
                $f['row']->entity?->name ?? '—',
                $f['row']->voucher_type,
                number_format((float) $f['row']->debit, 2),
                number_format((float) $f['row']->credit, 2),
                $f['invoice'],
                $f['state'],
                $f['skip'] ? 'SKIP (EMI money received)' : 'remove',
            ], $found)
        );

        $toRemove = array_values(array_filter($found, fn($f) => !$f['skip']));
        $total = array_sum(array_map(fn($f) => (float) $f['row']->debit - (float) $f['row']->credit, $toRemove));
        $this->line('Rows to remove: ' . count($toRemove) . ' (₹' . number_format($total, 2) . '), skipped: ' . (count($found) - count($toRemove)));

        if (!$this->option('force')) {
            $this->warn('Dry run — nothing changed. Take a backup (php artisan backup:database), then re-run with --force.');
            return self::SUCCESS;
        }

        $entityIds = [];
        DB::transaction(function () use ($toRemove, &$entityIds) {
            foreach ($toRemove as $f) {
                $entityIds[] = $f['row']->entity_id;
                $f['row']->delete(); // soft delete: can be restored
            }
        });

        $service = app(EntityService::class);
        foreach (Entity::whereIn('id', array_unique(array_filter($entityIds)))->get() as $entity) {
            $service->syncBalance($entity);
        }

        $this->info('Removed ' . count($toRemove) . ' row(s) and recalculated ' . count(array_unique($entityIds)) . ' balance(s).');
        return self::SUCCESS;
    }
}
