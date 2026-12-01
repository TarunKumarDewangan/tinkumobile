<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Entity;
use App\Models\Ledger;
use App\Models\RechargePurchase;
use App\Models\RechargeSale;
use App\Models\Supplier;
use App\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Completely remove a test party (e.g. "DEMO1") and everything it was used for:
 * its recharge purchases/sales, their payments (and auto-posted bank copies),
 * its ledger rows, and its entity / supplier / customer records.
 *
 * Dry run by default — it only lists what it would remove. Pass --force to
 * delete. It refuses a party that has real bills (sale/purchase invoices,
 * repairs, old-mobile purchases, loans, follow-ups), since those aren't test data.
 */
class RemoveTestEntityCommand extends Command
{
    protected $signature = 'test-data:remove-entity {name* : exact entity name(s), e.g. DEMO1 DEMO} {--force : actually delete}';

    protected $description = 'Remove a test party and its recharge entries, payments and ledger rows (dry run unless --force)';

    // tables that mean "this party has real business" → don't touch it
    private const BLOCKING = [
        'customer' => ['sale_invoices', 'repair_requests', 'repairs_followups', 'old_mobile_purchases', 'loans'],
        'supplier' => ['purchase_invoices'],
    ];

    public function handle(): int
    {
        $plan = [];
        $blocked = false;

        foreach ($this->argument('name') as $name) {
            $entity = Entity::withTrashed()->where('name', $name)->first();
            $supplier = Supplier::withTrashed()->where('name', $name)->first();
            $customer = Customer::withTrashed()->where('name', $name)->first();
            if (!$entity && !$supplier && !$customer) {
                $this->warn("{$name}: nothing found with this exact name");
                continue;
            }

            foreach (['customer' => $customer, 'supplier' => $supplier] as $kind => $row) {
                if (!$row) continue;
                $col = "{$kind}_id";
                foreach (self::BLOCKING[$kind] as $table) {
                    if (!Schema::hasTable($table) || !Schema::hasColumn($table, $col)) continue;
                    $n = DB::table($table)->where($col, $row->id)->count();
                    if ($n) {
                        $this->error("{$name}: has {$n} row(s) in {$table} — real business, not removing it");
                        $blocked = true;
                    }
                }
            }

            $purchases = $supplier ? RechargePurchase::where('supplier_id', $supplier->id)->get() : collect();
            $sales = $customer ? RechargeSale::where('customer_id', $customer->id)->get() : collect();

            $txs = Transaction::withTrashed()->where(function ($q) use ($entity, $purchases, $sales) {
                $q->whereRaw('1 = 0');
                if ($entity) $q->orWhere('accounting_entity_id', $entity->id);
                if ($purchases->isNotEmpty()) {
                    $q->orWhere(fn($w) => $w->where('entity_type', RechargePurchase::class)->whereIn('entity_id', $purchases->pluck('id')));
                }
                if ($sales->isNotEmpty()) {
                    $q->orWhere(fn($w) => $w->where('entity_type', RechargeSale::class)->whereIn('entity_id', $sales->pluck('id')));
                }
            })->get();
            $mirrors = $txs->isEmpty() ? collect()
                : Transaction::withTrashed()->whereIn('mirror_of_transaction_id', $txs->pluck('id'))->get();
            $allTxIds = $txs->pluck('id')->merge($mirrors->pluck('id'))->unique();

            $ledgers = Ledger::withTrashed()->where(function ($q) use ($entity, $allTxIds, $purchases, $sales) {
                $q->whereRaw('1 = 0');
                if ($entity) $q->orWhere('entity_id', $entity->id);
                if ($allTxIds->isNotEmpty()) {
                    $q->orWhere(fn($w) => $w->whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])->whereIn('voucher_id', $allTxIds));
                }
                // recharge rows are keyed PURCHASE/SALE + their own id; only take the ones that are theirs
                if ($purchases->isNotEmpty()) {
                    $q->orWhere(fn($w) => $w->whereIn('voucher_type', ['RECHARGE_PURCHASE', 'PURCHASE'])->whereIn('voucher_id', $purchases->pluck('id'))
                        ->where('particulars', 'like', 'Recharge stock purchased:%'));
                }
                if ($sales->isNotEmpty()) {
                    $q->orWhere(fn($w) => $w->whereIn('voucher_type', ['RECHARGE_SALE', 'SALE'])->whereIn('voucher_id', $sales->pluck('id'))
                        ->where('particulars', 'like', 'Recharge sale:%'));
                }
            })->get();

            // a ledger row of this entity that isn't from the recharges/payments above = real activity
            if ($entity) {
                $foreign = $ledgers->filter(fn($l) => $l->entity_id === $entity->id
                    && !(in_array($l->voucher_type, ['RECEIPT', 'PAYMENT'], true) && $allTxIds->contains($l->voucher_id))
                    && !(in_array($l->voucher_type, ['RECHARGE_PURCHASE', 'PURCHASE'], true) && $purchases->pluck('id')->contains($l->voucher_id) && str_starts_with($l->particulars, 'Recharge stock purchased:'))
                    && !(in_array($l->voucher_type, ['RECHARGE_SALE', 'SALE'], true) && $sales->pluck('id')->contains($l->voucher_id) && str_starts_with($l->particulars, 'Recharge sale:')));
                foreach ($foreign as $l) {
                    $this->error("{$name}: ledger row #{$l->id} ({$l->voucher_type} {$l->particulars}) isn't a recharge/payment — not removing it");
                    $blocked = true;
                }
            }

            $this->info("── {$name}");
            $this->line('  entity:   ' . ($entity ? "#{$entity->id} {$entity->type}" : '—'));
            $this->line('  supplier: ' . ($supplier ? "#{$supplier->id}" : '—') . '   customer: ' . ($customer ? "#{$customer->id}" : '—'));
            foreach ($purchases as $p) $this->line("  recharge purchase #{$p->id}: {$p->operator} amount {$p->amount}, cost {$p->cost_price}, {$p->purchase_date}");
            foreach ($sales as $s) $this->line("  recharge sale #{$s->id}: {$s->operator} {$s->mobile_number} amount {$s->amount}, charged {$s->selling_price}, {$s->sale_date}");
            foreach ($txs->concat($mirrors) as $t) $this->line("  transaction #{$t->id}: {$t->type} {$t->amount} {$t->payment_mode} — {$t->description}" . ($t->mirror_of_transaction_id ? ' (bank copy)' : ''));
            foreach ($ledgers as $l) $this->line("  ledger #{$l->id}: entity {$l->entity_id} {$l->voucher_type} Dr {$l->debit} Cr {$l->credit} — {$l->particulars}" . ($l->deleted_at ? ' (already hidden)' : ''));

            $plan[] = compact('entity', 'supplier', 'customer', 'purchases', 'sales', 'txs', 'mirrors', 'ledgers');
        }

        if ($blocked) {
            $this->error('Nothing removed.');
            return self::FAILURE;
        }
        if (!$this->option('force')) {
            $this->warn('Dry run — nothing removed. Run again with --force to delete the above.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($plan) {
            foreach ($plan as $p) {
                // query-builder deletes: no model events, so nothing gets re-posted on the way out
                Ledger::withTrashed()->whereIn('id', $p['ledgers']->pluck('id'))->forceDelete();
                Transaction::withTrashed()->whereIn('id', $p['mirrors']->pluck('id'))->forceDelete();
                Transaction::withTrashed()->whereIn('id', $p['txs']->pluck('id'))->forceDelete();
                RechargePurchase::whereIn('id', $p['purchases']->pluck('id'))->delete();
                RechargeSale::whereIn('id', $p['sales']->pluck('id'))->delete();
                if ($p['entity']) {
                    if (Schema::hasTable('entity_balances')) DB::table('entity_balances')->where('entity_id', $p['entity']->id)->delete();
                    if (Schema::hasTable('entity_notes')) DB::table('entity_notes')->where('entity_id', $p['entity']->id)->delete();
                    Entity::withTrashed()->whereKey($p['entity']->id)->forceDelete();
                }
                // models, so the Supabase mirror hears about it
                $p['supplier']?->forceDelete();
                $p['customer']?->forceDelete();
            }
        });

        $this->info('Removed.');
        return self::SUCCESS;
    }
}
