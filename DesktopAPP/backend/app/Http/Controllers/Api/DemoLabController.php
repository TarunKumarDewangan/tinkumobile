<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Demo Lab — the new purchase / sale screens running on their own demo_*
 * tables. Nothing here reads or writes the real products, stock, ledger,
 * daybook or reports. Owner / Admin only.
 */
class DemoLabController extends Controller
{
    /** What each product category needs. The screens read this from /demo/meta. */
    public const CATEGORIES = [
        'mobile_new' => ['label' => 'New Mobile', 'group' => 'mobile', 'serial' => 'IMEI', 'second_hand' => false, 'gst' => 18, 'hsn' => '8517'],
        'mobile_old' => ['label' => 'Old Mobile', 'group' => 'mobile', 'serial' => 'IMEI', 'second_hand' => true, 'gst' => 0, 'hsn' => '8517'],
        'laptop_new' => ['label' => 'New Laptop', 'group' => 'laptop', 'serial' => 'Serial No', 'second_hand' => false, 'gst' => 18, 'hsn' => '8471'],
        'laptop_old' => ['label' => 'Old Laptop', 'group' => 'laptop', 'serial' => 'Serial No', 'second_hand' => true, 'gst' => 0, 'hsn' => '8471'],
        'accessory'  => ['label' => 'Accessory', 'group' => 'accessory', 'serial' => null, 'second_hand' => false, 'gst' => 18, 'hsn' => '8518'],
    ];

    public const PAYMENT_MODES = ['CASH', 'UPI', 'CARD', 'BANK', 'PAYABLE'];

    private function guard(Request $request): void
    {
        abort_unless($request->user()?->hasFullAccess(), 403, 'Demo Lab is for the owner / admin only.');
    }

    private function money($v): float
    {
        return round((float) $v, 2);
    }

    private function cat(string $key): array
    {
        if (!isset(self::CATEGORIES[$key])) {
            throw ValidationException::withMessages(['category' => "Unknown category: {$key}"]);
        }
        return self::CATEGORIES[$key];
    }

    // ─────────────────────────────────────────────── meta / lookups ──

    public function meta(Request $request)
    {
        $this->guard($request);
        return response()->json([
            'categories' => self::CATEGORIES,
            'payment_modes' => $this->paymentModes(),
            'accessory_types' => [
                'Tempered Glass', 'Back Cover', 'Charger', 'Data Cable', 'Earphones', 'Neckband', 'TWS Buds',
                'Headphones', 'Bluetooth Speaker', 'Power Bank', 'Smart Watch', 'Memory Card', 'Pen Drive',
                'OTG / Converter', 'Mobile Stand', 'Car Holder', 'Selfie Stick', 'Ring Light',
                'Laptop Charger', 'Laptop Bag', 'Mouse', 'Keyboard', 'Cooling Pad', 'USB Hub', 'Webcam',
                'Antivirus / Software', 'Other',
            ],
            'counts' => [
                'products' => DB::table('demo_products')->count(),
                'purchases' => DB::table('demo_purchases')->count(),
                'sales' => DB::table('demo_sales')->count(),
            ],
        ]);
    }

    /** CASH / UPI / CARD / BANK plus the shop's real bank and counter accounts (names only, read-only). */
    private function paymentModes(): array
    {
        $real = DB::table('entities')->whereNull('deleted_at')->whereIn('type', ['BANK', 'CASH COUNTER'])
            ->orderBy('name')->pluck('name')->map(fn($n) => strtoupper(trim($n)))->filter()->all();
        $base = array_values(array_diff(self::PAYMENT_MODES, ['PAYABLE']));
        return array_values(array_unique(array_merge($base, $real, ['PAYABLE'])));
    }

    // Real categories a demo category reads its suggestions from.
    private const REAL_CATEGORY = [
        'mobile_new' => ['mobile-new'], 'mobile_old' => ['mobile-old'],
        'laptop_new' => ['laptop', 'tablet'], 'laptop_old' => ['laptop', 'tablet'], 'accessory' => ['accessory'],
    ];

    /**
     * Real suppliers / customers matching the text — read only. Ones already
     * copied into the demo are left out (the demo copy is listed instead).
     */
    private function realParties(string $s, ?string $kind)
    {
        $types = $kind === 'CUSTOMER'
            ? ['CUSTOMER', 'SHOP_CUSTOMER', 'SHOP', 'OTHER']
            : ($kind === 'SUPPLIER' ? ['SUPPLIER', 'DISTRIBUTOR', 'SHOP', 'SHOP_CUSTOMER', 'OTHER'] : null);
        $copied = DB::table('demo_parties')->whereNotNull('real_entity_id')->pluck('real_entity_id');
        $demoNames = DB::table('demo_parties')->pluck('name');
        return DB::table('entities')->whereNull('deleted_at')
            ->whereNotIn(DB::raw('UPPER(TRIM(name))'), $demoNames)
            ->whereNotIn('type', ['BANK', 'CASH COUNTER', 'STAFF'])
            ->when($types, fn($q) => $q->whereIn('type', $types))
            ->whereNotIn('id', $copied)
            ->where(fn($w) => $w->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"))
            ->orderBy('name')->limit(15)
            ->get(['id', 'name', 'type', 'phone', 'address', 'gst_number'])
            ->map(fn($e) => (object) [
                'id' => null, 'real_id' => $e->id, 'source' => 'real', 'kind' => $e->type,
                'name' => strtoupper(trim($e->name)), 'phone' => $e->phone, 'address' => $e->address,
                'gstin' => $e->gst_number, 'id_proof' => null, 'balance' => 0,
            ]);
    }

    public function parties(Request $request)
    {
        $this->guard($request);
        $q = DB::table('demo_parties as p')
            ->leftJoin('demo_ledger as l', 'l.party_id', '=', 'p.id')
            ->select('p.*', DB::raw('COALESCE(SUM(l.debit),0) - COALESCE(SUM(l.credit),0) as balance'))
            ->groupBy('p.id', 'p.kind', 'p.real_entity_id', 'p.name', 'p.phone', 'p.address', 'p.gstin', 'p.id_proof', 'p.created_at', 'p.updated_at')
            ->orderBy('p.name');
        if ($request->kind) $q->where('p.kind', $request->kind);
        if ($s = trim((string) $request->q)) {
            $q->where(fn($w) => $w->where('p.name', 'like', "%{$s}%")->orWhere('p.phone', 'like', "%{$s}%"));
        }
        $demo = $q->limit(50)->get()->map(function ($p) { $p->source = 'demo'; return $p; });
        $s = trim((string) $request->q);
        $real = $s !== '' ? $this->realParties($s, $request->kind) : collect();
        return response()->json($demo->concat($real)->values());
    }

    /** "8" → "8GB" so real attributes fit the demo's option lists. */
    private function realAttributes($raw): array
    {
        $a = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);
        $out = [];
        foreach (['ram', 'storage', 'color', 'processor', 'os', 'display', 'gpu'] as $k) {
            $v = trim((string) ($a[$k] ?? ''));
            if ($v === '') continue;
            if (in_array($k, ['ram', 'storage'], true) && is_numeric($v)) $v .= 'GB';
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * Real products (read only) for a demo category, shaped like demo products
     * with stock 0. Ones already copied into the demo are left out.
     */
    private function realProducts(string $s, ?string $category, int $limit = 10)
    {
        $slugs = $category ? (self::REAL_CATEGORY[$category] ?? []) : array_merge(...array_values(self::REAL_CATEGORY));
        if (!$slugs) return collect();
        $catIds = DB::table('categories')->whereIn('slug', $slugs)->pluck('slug', 'id');
        if ($catIds->isEmpty()) return collect();
        $copied = DB::table('demo_products')->whereNotNull('real_product_id')->pluck('real_product_id');
        $rows = DB::table('products as p')->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->whereNull('p.deleted_at')->whereIn('p.category_id', $catIds->keys())
            ->whereNotIn('p.id', $copied)
            ->where(fn($w) => $w->where('p.name', 'like', "%{$s}%")->orWhere('b.name', 'like', "%{$s}%"))
            ->orderByDesc('p.id')->limit($limit * 4)
            ->get(['p.id', 'p.category_id', 'p.name', 'p.attributes', 'p.purchase_price', 'p.selling_price',
                'p.wholeseller_price', 'p.min_selling_price', 'b.name as brand']);

        $seen = [];
        return $rows->map(function ($r) use ($catIds, $category) {
            $slug = $catIds[$r->category_id];
            $key = $category ?: (array_search([$slug], self::REAL_CATEGORY, true) ?: ($slug === 'accessory' ? 'accessory' : 'laptop_new'));
            $raw = json_decode((string) $r->attributes, true) ?: [];
            $cat = self::CATEGORIES[$key];
            $gst = isset($raw['gst_rate']) ? (float) preg_replace('/[^0-9.]/', '', (string) $raw['gst_rate']) : $cat['gst'];
            return (object) [
                'id' => null, 'real_id' => $r->id, 'source' => 'real', 'category' => $key,
                'name' => strtoupper(trim($r->name)), 'brand' => $r->brand, 'type' => $raw['type'] ?? null,
                'attributes' => $this->realAttributes($raw), 'barcode' => null,
                'hsn' => $cat['hsn'], 'gst_rate' => $cat['second_hand'] ? 0 : $gst,
                'mrp' => 0, 'selling_price' => (float) $r->selling_price, 'wholesale_price' => (float) $r->wholeseller_price,
                'min_price' => (float) $r->min_selling_price, 'last_cost' => (float) $r->purchase_price,
                'last_cost_incl_gst' => 0, 'qty' => 0, 'stock' => 0, 'units' => [], 'serial_label' => $cat['serial'],
            ];
        })->filter(function ($p) use (&$seen) {
            $k = $p->category . '|' . $p->name . '|' . json_encode($p->attributes);
            if (isset($seen[$k])) return false;
            return $seen[$k] = true;
        })->take($limit)->values();
    }

    private function productRows($query)
    {
        $rows = $query->get();
        $units = DB::table('demo_units')->where('status', 'in_stock')
            ->whereIn('product_id', $rows->pluck('id'))
            ->get()->groupBy('product_id');
        return $rows->map(function ($p) use ($units) {
            $p->attributes = $p->attributes ? json_decode($p->attributes, true) : [];
            $cat = self::CATEGORIES[$p->category] ?? null;
            $p->serial_label = $cat['serial'] ?? null;
            $p->units = $cat && $cat['serial'] ? ($units[$p->id] ?? collect())->map(function ($u) {
                $u->attributes = $u->attributes ? json_decode($u->attributes, true) : [];
                return $u;
            })->values() : [];
            $p->stock = $cat && $cat['serial'] ? count($p->units) : (int) $p->qty;
            return $p;
        });
    }

    public function products(Request $request)
    {
        $this->guard($request);
        $q = DB::table('demo_products')->orderBy('name');
        if ($request->category) $q->where('category', $request->category);
        if ($s = trim((string) $request->q)) {
            $q->where(fn($w) => $w->where('name', 'like', "%{$s}%")->orWhere('brand', 'like', "%{$s}%")
                ->orWhere('type', 'like', "%{$s}%")->orWhere('barcode', $s));
        }
        $limit = (int) ($request->limit ?: 30);
        $demo = $this->productRows($q->limit($limit))->map(function ($p) { $p->source = 'demo'; return $p; });
        $s = trim((string) $request->q);
        $real = $s !== '' ? $this->realProducts($s, $request->category, 10) : collect();
        return response()->json($demo->concat($real)->values());
    }

    /**
     * One box finds anything to sell: an IMEI / serial number (exact), a
     * barcode (exact), or a product name.
     */
    public function lookup(Request $request)
    {
        $this->guard($request);
        $s = trim((string) $request->q);
        if ($s === '') return response()->json(['matches' => []]);

        $unit = DB::table('demo_units')->where('serial', $s)->orderByRaw("status = 'in_stock' desc")->first();
        if ($unit) {
            if ($unit->status !== 'in_stock') {
                $sale = DB::table('demo_sales')->where('id', $unit->sale_id)->value('invoice_no');
                return response()->json(['sold' => true, 'message' => "{$s} is already sold" . ($sale ? " (bill {$sale})" : '')]);
            }
            $p = $this->productRows(DB::table('demo_products')->where('id', $unit->product_id))->first();
            $unit->attributes = $unit->attributes ? json_decode($unit->attributes, true) : [];
            return response()->json(['unit' => $unit, 'product' => $p]);
        }

        $byBarcode = DB::table('demo_products')->where('barcode', $s);
        if ((clone $byBarcode)->exists()) {
            return response()->json(['matches' => $this->productRows($byBarcode)]);
        }

        $q = DB::table('demo_products')->where(fn($w) => $w->where('name', 'like', "%{$s}%")
            ->orWhere('brand', 'like', "%{$s}%")->orWhere('type', 'like', "%{$s}%"))->orderBy('name')->limit(12);
        $demo = $this->productRows($q)->map(function ($p) { $p->source = 'demo'; return $p; });
        // real products only as a hint: they have no demo stock until a demo purchase brings them in
        return response()->json(['matches' => $demo->concat($this->realProducts($s, null, 5))->values()]);
    }

    // ─────────────────────────────────────────────── parties ──

    private function resolveParty(?array $p, string $kind): ?int
    {
        if (!$p) return null;
        if (!empty($p['real_id'])) {
            $copy = DB::table('demo_parties')->where('real_entity_id', $p['real_id'])->value('id');
            if ($copy) return $copy;
            $e = DB::table('entities')->whereNull('deleted_at')->where('id', $p['real_id'])->first();
            if ($e) {
                return DB::table('demo_parties')->insertGetId([
                    'kind' => $kind, 'real_entity_id' => $e->id, 'name' => strtoupper(trim($e->name)),
                    'phone' => ($p['phone'] ?? null) ?: $e->phone, 'address' => ($p['address'] ?? null) ?: $e->address,
                    'gstin' => ($p['gstin'] ?? null) ?: $e->gst_number, 'id_proof' => $p['id_proof'] ?? null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        if (!empty($p['id'])) {
            $exists = DB::table('demo_parties')->where('id', $p['id'])->first();
            if ($exists) {
                $fields = array_filter(array_intersect_key($p, array_flip(['phone', 'address', 'gstin', 'id_proof'])), fn($v) => $v !== null && $v !== '');
                if ($fields) DB::table('demo_parties')->where('id', $exists->id)->update($fields + ['updated_at' => now()]);
                return $exists->id;
            }
        }
        $name = strtoupper(trim((string) ($p['name'] ?? '')));
        if ($name === '') return null;
        $existing = DB::table('demo_parties')->where('name', $name)
            ->when(!empty($p['phone']), fn($q) => $q->where('phone', $p['phone']))->first();
        if ($existing) return $existing->id;
        return DB::table('demo_parties')->insertGetId([
            'kind' => $kind, 'name' => $name, 'phone' => $p['phone'] ?? null, 'address' => $p['address'] ?? null,
            'gstin' => $p['gstin'] ?? null, 'id_proof' => $p['id_proof'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ledger(string $date, ?int $party, string $type, int $voucherId, string $text, float $dr, float $cr, ?string $mode = null): void
    {
        if ($dr == 0 && $cr == 0) return;
        DB::table('demo_ledger')->insert([
            'date' => $date, 'party_id' => $party, 'voucher_type' => $type, 'voucher_id' => $voucherId,
            'particulars' => Str::limit($text, 250, ''), 'mode' => $mode,
            'debit' => $this->money($dr), 'credit' => $this->money($cr), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function cleanPayments($payments): array
    {
        return collect($payments ?: [])
            ->map(fn($p) => ['mode' => strtoupper(trim((string) ($p['mode'] ?? 'CASH'))) ?: 'CASH', 'amount' => $this->money($p['amount'] ?? 0)])
            ->filter(fn($p) => $p['amount'] > 0)->values()->all();
    }

    // ─────────────────────────────────────────────── purchases ──

    public function storePurchase(Request $request)
    {
        $this->guard($request);
        $data = $request->validate([
            'mode' => 'required|in:bill,second_hand',
            'date' => 'required|date',
            'bill_no' => 'nullable|string|max:60',
            'party' => 'required|array',
            'party.name' => 'required_without:party.id|nullable|string|max:120',
            'items' => 'required|array|min:1',
            'items.*.qty' => 'required|integer|min:1|max:500',
            'items.*.list_rate' => 'required|numeric|min:0',
            'bill_discount' => 'nullable|numeric|min:0',
            'payments' => 'nullable|array',
            'notes' => 'nullable|string|max:500',
        ]);
        $purchase = DB::transaction(fn() => $this->createPurchase($request->all()));
        return response()->json($this->purchasePayload($purchase->id), 201);
    }

    private function createPurchase(array $in, ?int $saleId = null)
    {
        $mode = $in['mode'];
        $secondHand = in_array($mode, ['second_hand', 'exchange'], true);
        $partyId = $this->resolveParty($in['party'] ?? null, $secondHand ? 'CUSTOMER' : 'SUPPLIER');
        $date = $in['date'] ?? now()->toDateString();

        // serial numbers: present, one per piece, not repeated, not already in stock
        $seen = [];
        foreach ($in['items'] as $i => $item) {
            $catKey = $item['product']['category'] ?? null;
            if (!empty($item['product_id'])) {
                $catKey = DB::table('demo_products')->where('id', $item['product_id'])->value('category');
            }
            $cat = $this->cat((string) $catKey);
            if ($secondHand && !$cat['second_hand']) {
                throw ValidationException::withMessages(["items.$i" => "{$cat['label']} can't be bought second hand — pick Old Mobile / Old Laptop."]);
            }
            if ($cat['serial']) {
                $serials = array_values(array_filter(array_map('trim', (array) ($item['serials'] ?? []))));
                if (count($serials) !== (int) $item['qty']) {
                    throw ValidationException::withMessages(["items.$i.serials" => "Line " . ($i + 1) . ": enter {$item['qty']} {$cat['serial']} number(s)."]);
                }
                foreach ($serials as $s) {
                    if (isset($seen[$s])) throw ValidationException::withMessages(["items.$i.serials" => "{$s} is entered twice."]);
                    $seen[$s] = true;
                    if (DB::table('demo_units')->where('serial', $s)->where('status', 'in_stock')->exists()) {
                        throw ValidationException::withMessages(["items.$i.serials" => "{$s} is already in stock."]);
                    }
                }
            }
        }

        $no = ($mode === 'bill' ? 'DP-' : 'DO-') . now()->format('ymd') . '-' . strtoupper(Str::random(4));
        $purchaseId = DB::table('demo_purchases')->insertGetId([
            'voucher_no' => $no, 'mode' => $mode, 'party_id' => $partyId, 'bill_no' => $in['bill_no'] ?? null,
            'date' => $date, 'sale_id' => $saleId, 'notes' => $in['notes'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $exTotal = 0; $gstTotal = 0; $labels = [];
        foreach ($in['items'] as $item) {
            $productId = $this->resolveProduct($item);
            $product = DB::table('demo_products')->where('id', $productId)->first();
            $cat = self::CATEGORIES[$product->category];
            $qty = (int) $item['qty'];
            $td = (float) ($item['trade_disc_pct'] ?? 0);
            $cd = (float) ($item['cash_disc_pct'] ?? 0);
            $list = (float) $item['list_rate'];
            $rate = round($list * (1 - $td / 100) * (1 - $cd / 100), 2);
            $gstRate = $secondHand ? 0.0 : (float) ($item['gst_rate'] ?? $product->gst_rate);
            $lineEx = round($rate * $qty, 2);
            $lineGst = round($lineEx * $gstRate / 100, 2);
            $exTotal += $lineEx; $gstTotal += $lineGst;
            $costIncl = round($rate * (1 + $gstRate / 100), 2);
            $serials = $cat['serial'] ? array_values(array_filter(array_map('trim', (array) ($item['serials'] ?? [])))) : [];

            DB::table('demo_purchase_items')->insert([
                'purchase_id' => $purchaseId, 'product_id' => $productId, 'qty' => $qty, 'list_rate' => $list,
                'trade_disc_pct' => $td, 'cash_disc_pct' => $cd, 'rate_ex_gst' => $rate, 'gst_rate' => $gstRate,
                'line_ex_gst' => $lineEx, 'line_gst' => $lineGst, 'line_total' => $lineEx + $lineGst,
                'serials' => json_encode($serials), 'attributes' => json_encode($item['unit_attributes'] ?? []),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach ($serials as $k => $s) {
                DB::table('demo_units')->insert([
                    'product_id' => $productId, 'serial' => $s,
                    'attributes' => json_encode(($item['unit_attributes'][$k] ?? null) ?: ($item['unit_attributes'][0] ?? [])),
                    'cost_ex_gst' => $rate, 'cost_incl_gst' => $costIncl, 'status' => 'in_stock', 'purchase_id' => $purchaseId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $update = ['last_cost' => $rate, 'last_cost_incl_gst' => $costIncl, 'updated_at' => now()];
            foreach (['selling_price', 'mrp', 'wholesale_price', 'min_price'] as $f) {
                if (isset($item[$f]) && (float) $item[$f] > 0) $update[$f] = (float) $item[$f];
            }
            if (!$cat['serial']) $update['qty'] = DB::raw('qty + ' . $qty);
            DB::table('demo_products')->where('id', $productId)->update($update);
            $labels[] = $product->name . ($qty > 1 ? " ×{$qty}" : '');
        }

        $billDisc = $this->money($in['bill_discount'] ?? 0);
        $raw = $exTotal + $gstTotal - $billDisc;
        $grand = round($raw);
        $payments = $this->cleanPayments($in['payments'] ?? []);
        $paid = array_sum(array_map(fn($p) => $p['mode'] === 'PAYABLE' ? 0 : $p['amount'], $payments));

        DB::table('demo_purchases')->where('id', $purchaseId)->update([
            'items_ex_gst' => $this->money($exTotal), 'gst_total' => $this->money($gstTotal), 'bill_discount' => $billDisc,
            'round_off' => $this->money($grand - $raw), 'grand_total' => $grand, 'paid' => $this->money($paid),
            'payments' => json_encode($payments),
        ]);

        // Exchange devices are settled inside their sale's own ledger rows.
        if ($mode !== 'exchange') {
            $what = implode(', ', array_slice($labels, 0, 3)) . (count($labels) > 3 ? ' +' . (count($labels) - 3) . ' more' : '');
            $type = $mode === 'bill' ? 'PURCHASE' : 'OLD_PURCHASE';
            $text = ($mode === 'bill' ? 'Purchase bill' : '2nd hand purchase') . " #{$no}" . (!empty($in['bill_no']) ? " (bill {$in['bill_no']})" : '') . " · {$what}";
            $this->ledger($date, $partyId, $type, $purchaseId, $text, 0, $grand);
            foreach ($payments as $p) {
                if ($p['mode'] === 'PAYABLE') continue;
                $this->ledger($date, $partyId, 'PURCHASE_PAYMENT', $purchaseId, "Paid via {$p['mode']} for #{$no}", $p['amount'], 0, $p['mode']);
            }
        }

        return DB::table('demo_purchases')->where('id', $purchaseId)->first();
    }

    /** An existing product, or a new one made from the line's product details. */
    private function resolveProduct(array $item): int
    {
        if (!empty($item['product_id']) && DB::table('demo_products')->where('id', $item['product_id'])->exists()) {
            return (int) $item['product_id'];
        }
        if (!empty($item['real_product_id'])) {
            $copy = DB::table('demo_products')->where('real_product_id', $item['real_product_id'])->value('id');
            if ($copy) return $copy;
        }
        $p = $item['product'] ?? [];
        $catKey = (string) ($p['category'] ?? '');
        $cat = $this->cat($catKey);
        $name = strtoupper(trim((string) ($p['name'] ?? '')));
        if ($name === '') throw ValidationException::withMessages(['items' => 'Every line needs a product name.']);
        $realId = !empty($item['real_product_id'])
            && DB::table('products')->where('id', $item['real_product_id'])->exists() ? (int) $item['real_product_id'] : null;
        $found = $realId ? null : DB::table('demo_products')->where('category', $catKey)->where('name', $name)
            ->where('attributes', json_encode($p['attributes'] ?? []))->value('id');
        if ($found) return $found;
        return DB::table('demo_products')->insertGetId([
            'category' => $catKey, 'real_product_id' => $realId, 'name' => $name, 'brand' => $p['brand'] ?? null, 'type' => $p['type'] ?? null,
            'attributes' => json_encode($p['attributes'] ?? []), 'barcode' => $p['barcode'] ?? null,
            'hsn' => $p['hsn'] ?? $cat['hsn'], 'gst_rate' => $p['gst_rate'] ?? $cat['gst'],
            'low_stock_at' => (int) ($p['low_stock_at'] ?? 0),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function purchases(Request $request)
    {
        $this->guard($request);
        $q = DB::table('demo_purchases as p')->leftJoin('demo_parties as pt', 'pt.id', '=', 'p.party_id')
            ->select('p.*', 'pt.name as party_name', 'pt.phone as party_phone')
            ->orderByDesc('p.date')->orderByDesc('p.id');
        if ($request->mode) $q->where('p.mode', $request->mode);
        return response()->json($q->limit(200)->get()->map(function ($p) {
            $p->payments = json_decode($p->payments ?: '[]', true);
            $p->item_count = DB::table('demo_purchase_items')->where('purchase_id', $p->id)->sum('qty');
            return $p;
        }));
    }

    private function purchasePayload(int $id): array
    {
        $p = DB::table('demo_purchases as p')->leftJoin('demo_parties as pt', 'pt.id', '=', 'p.party_id')
            ->select('p.*', 'pt.name as party_name', 'pt.phone as party_phone', 'pt.gstin as party_gstin', 'pt.id_proof as party_id_proof')
            ->where('p.id', $id)->first();
        abort_unless($p, 404);
        $p->payments = json_decode($p->payments ?: '[]', true);
        $items = DB::table('demo_purchase_items as i')->join('demo_products as pr', 'pr.id', '=', 'i.product_id')
            ->select('i.*', 'pr.name', 'pr.category', 'pr.brand', 'pr.type')->where('i.purchase_id', $id)->get()
            ->map(function ($i) {
                $i->serials = json_decode($i->serials ?: '[]', true);
                $i->attributes = json_decode($i->attributes ?: '[]', true);
                return $i;
            });
        return ['purchase' => $p, 'items' => $items, 'ledger' => $this->voucherLedger(['PURCHASE', 'OLD_PURCHASE', 'PURCHASE_PAYMENT'], $id)];
    }

    public function showPurchase(Request $request, $id)
    {
        $this->guard($request);
        return response()->json($this->purchasePayload((int) $id));
    }

    public function destroyPurchase(Request $request, $id)
    {
        $this->guard($request);
        $p = DB::table('demo_purchases')->where('id', $id)->first();
        abort_unless($p, 404);
        if ($p->mode === 'exchange') {
            throw ValidationException::withMessages(['purchase' => 'This device came in an exchange — delete its sale instead.']);
        }
        if (DB::table('demo_units')->where('purchase_id', $id)->where('status', 'sold')->exists()) {
            throw ValidationException::withMessages(['purchase' => 'Some pieces from this purchase are already sold — delete those sales first.']);
        }
        DB::transaction(function () use ($id) {
            $this->undoPurchaseStock((int) $id);
            DB::table('demo_ledger')->whereIn('voucher_type', ['PURCHASE', 'OLD_PURCHASE', 'PURCHASE_PAYMENT'])->where('voucher_id', $id)->delete();
            DB::table('demo_purchase_items')->where('purchase_id', $id)->delete();
            DB::table('demo_purchases')->where('id', $id)->delete();
        });
        return response()->json(['message' => 'Demo purchase deleted']);
    }

    private function undoPurchaseStock(int $purchaseId): void
    {
        foreach (DB::table('demo_purchase_items')->where('purchase_id', $purchaseId)->get() as $i) {
            $cat = DB::table('demo_products')->where('id', $i->product_id)->value('category');
            if (!(self::CATEGORIES[$cat]['serial'] ?? null)) {
                DB::table('demo_products')->where('id', $i->product_id)->update(['qty' => DB::raw('qty - ' . (int) $i->qty)]);
            }
        }
        DB::table('demo_units')->where('purchase_id', $purchaseId)->delete();
    }

    // ─────────────────────────────────────────────── sales ──

    public function storeSale(Request $request)
    {
        $this->guard($request);
        $request->validate([
            'date' => 'required|date',
            'party' => 'nullable|array',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.qty' => 'required|integer|min:1|max:500',
            'items.*.price' => 'required|numeric|min:0',
            'extra_discount' => 'nullable|numeric|min:0',
            'cash_discount' => 'nullable|numeric|min:0',
            'exchange' => 'nullable|array',
            'exchange.*.category' => 'required|in:mobile_old,laptop_old',
            'exchange.*.name' => 'required|string|max:120',
            'exchange.*.serial' => 'required|string|max:64',
            'exchange.*.value' => 'required|numeric|min:0',
            'payments' => 'nullable|array',
        ]);
        $sale = DB::transaction(fn() => $this->createSale($request->all()));
        return response()->json($this->salePayload($sale->id), 201);
    }

    private function createSale(array $in)
    {
        $date = $in['date'] ?? now()->toDateString();
        $partyId = $this->resolveParty(!empty($in['party']['name']) || !empty($in['party']['id']) ? $in['party'] : ['name' => 'WALK-IN CUSTOMER'], 'CUSTOMER');

        // check stock first
        $usedUnits = [];
        $needQty = [];
        foreach ($in['items'] as $i => $it) {
            $product = DB::table('demo_products')->where('id', $it['product_id'])->first();
            if (!$product) throw ValidationException::withMessages(["items.$i" => 'Product not found.']);
            $cat = self::CATEGORIES[$product->category];
            if ($cat['serial']) {
                $unit = DB::table('demo_units')->where('id', $it['unit_id'] ?? 0)->where('product_id', $product->id)->first();
                if (!$unit || $unit->status !== 'in_stock') {
                    throw ValidationException::withMessages(["items.$i" => "{$product->name}: that {$cat['serial']} is not in stock."]);
                }
                if (isset($usedUnits[$unit->id])) throw ValidationException::withMessages(["items.$i" => "{$unit->serial} is added twice."]);
                $usedUnits[$unit->id] = true;
            } else {
                $needQty[$product->id] = ($needQty[$product->id] ?? 0) + (int) $it['qty'];
                if ($needQty[$product->id] > (int) $product->qty) {
                    throw ValidationException::withMessages(["items.$i" => "{$product->name}: only {$product->qty} in stock."]);
                }
            }
        }

        $no = (($in['bill_type'] ?? 'pakka') === 'kaccha' ? 'DSK-' : 'DS-') . now()->format('ymd') . '-' . strtoupper(Str::random(4));
        $saleId = DB::table('demo_sales')->insertGetId([
            'invoice_no' => $no, 'date' => $date, 'party_id' => $partyId, 'bill_type' => $in['bill_type'] ?? 'pakka',
            'cash_discount_on_receipt' => (bool) ($in['cash_discount_on_receipt'] ?? true), 'notes' => $in['notes'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $itemsTotal = 0; $gstTotal = 0; $costEx = 0; $revenueEx = 0; $labels = [];
        foreach ($in['items'] as $it) {
            $product = DB::table('demo_products')->where('id', $it['product_id'])->first();
            $cat = self::CATEGORIES[$product->category];
            $qty = $cat['serial'] ? 1 : (int) $it['qty'];
            $price = $this->money($it['price']);
            $rate = (float) $product->gst_rate;
            $line = round($price * $qty, 2);
            $lineGst = $rate > 0 ? round($line - $line / (1 + $rate / 100), 2) : 0;
            $unit = $cat['serial'] ? DB::table('demo_units')->where('id', $it['unit_id'])->first() : null;
            $unitCost = $unit ? (float) $unit->cost_ex_gst : (float) $product->last_cost;
            $itemsTotal += $line; $gstTotal += $lineGst; $revenueEx += $line - $lineGst; $costEx += $unitCost * $qty;

            DB::table('demo_sale_items')->insert([
                'sale_id' => $saleId, 'product_id' => $product->id, 'unit_id' => $unit?->id, 'serial' => $unit?->serial,
                'qty' => $qty, 'price' => $price, 'gst_rate' => $rate, 'line_total' => $line, 'line_gst' => $lineGst,
                'cost_ex_gst' => $unitCost, 'warranty' => $it['warranty'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($unit) {
                DB::table('demo_units')->where('id', $unit->id)->update(['status' => 'sold', 'sale_id' => $saleId, 'updated_at' => now()]);
            } else {
                DB::table('demo_products')->where('id', $product->id)->update(['qty' => DB::raw('qty - ' . $qty)]);
            }
            $labels[] = $product->name . ($unit ? " ({$unit->serial})" : ($qty > 1 ? " ×{$qty}" : ''));
        }

        $extra = $this->money($in['extra_discount'] ?? 0);
        $cash = $this->money($in['cash_discount'] ?? 0);
        $raw = $itemsTotal - $extra - $cash;
        $grand = round($raw);

        // exchange: the customer's old device comes into 2nd hand stock
        $exchangeTotal = 0;
        foreach ($in['exchange'] ?? [] as $ex) {
            $value = $this->money($ex['value']);
            $exchangeTotal += $value;
            $this->createPurchase([
                'mode' => 'exchange', 'date' => $date, 'party' => ['id' => $partyId],
                'items' => [[
                    'product' => ['category' => $ex['category'], 'name' => $ex['name'], 'brand' => $ex['brand'] ?? null],
                    'qty' => 1, 'list_rate' => $value, 'serials' => [$ex['serial']],
                    'unit_attributes' => [$ex['attributes'] ?? []], 'selling_price' => $ex['selling_price'] ?? 0,
                ]],
                'notes' => "Taken in exchange on {$no}",
            ], $saleId);
        }

        $payments = $this->cleanPayments($in['payments'] ?? []);
        $paid = array_sum(array_map(fn($p) => $p['amount'], $payments));
        $profit = round($revenueEx - $costEx - $extra - $cash, 2);

        DB::table('demo_sales')->where('id', $saleId)->update([
            'items_total' => $this->money($itemsTotal), 'gst_total' => $this->money($gstTotal),
            'extra_discount' => $extra, 'cash_discount' => $cash, 'exchange_total' => $this->money($exchangeTotal),
            'round_off' => $this->money($grand - $raw), 'grand_total' => $grand, 'paid' => $this->money($paid),
            'payments' => json_encode($payments), 'profit' => $profit,
        ]);

        $what = implode(', ', array_slice($labels, 0, 3)) . (count($labels) > 3 ? ' +' . (count($labels) - 3) . ' more' : '');
        // Sale row carries the bill before its cash discount; the discount is its own row
        // (folded back into the sale row wherever the ledger is shown).
        $this->ledger($date, $partyId, 'SALE', $saleId, "Sale #{$no} · {$what}", $grand + $cash, 0);
        $this->ledger($date, $partyId, 'SALE_DISCOUNT', $saleId, "Cash discount on #{$no}", 0, $cash);
        $this->ledger($date, $partyId, 'EXCHANGE', $saleId, "Old device taken in exchange on #{$no}", 0, $exchangeTotal, 'EXCHANGE');
        foreach ($payments as $p) {
            $this->ledger($date, $partyId, 'SALE_RECEIPT', $saleId, "Received via {$p['mode']} for #{$no}", 0, $p['amount'], $p['mode']);
        }

        return DB::table('demo_sales')->where('id', $saleId)->first();
    }

    public function sales(Request $request)
    {
        $this->guard($request);
        $q = DB::table('demo_sales as s')->leftJoin('demo_parties as pt', 'pt.id', '=', 's.party_id')
            ->select('s.*', 'pt.name as party_name', 'pt.phone as party_phone')
            ->orderByDesc('s.date')->orderByDesc('s.id');
        return response()->json($q->limit(200)->get()->map(function ($s) {
            $s->payments = json_decode($s->payments ?: '[]', true);
            $s->balance = round((float) $s->grand_total - (float) $s->exchange_total - (float) $s->paid, 2);
            return $s;
        }));
    }

    private function salePayload(int $id): array
    {
        $s = DB::table('demo_sales as s')->leftJoin('demo_parties as pt', 'pt.id', '=', 's.party_id')
            ->select('s.*', 'pt.name as party_name', 'pt.phone as party_phone', 'pt.address as party_address')
            ->where('s.id', $id)->first();
        abort_unless($s, 404);
        $s->payments = json_decode($s->payments ?: '[]', true);
        $s->cash_discount_on_receipt = (bool) $s->cash_discount_on_receipt;
        $s->balance = round((float) $s->grand_total - (float) $s->exchange_total - (float) $s->paid, 2);
        // the printed bill adds back a cash discount kept off the receipt
        $s->receipt_total = $s->cash_discount_on_receipt ? (float) $s->grand_total : round((float) $s->grand_total + (float) $s->cash_discount, 2);
        $items = DB::table('demo_sale_items as i')->join('demo_products as pr', 'pr.id', '=', 'i.product_id')
            ->leftJoin('demo_units as u', 'u.id', '=', 'i.unit_id')
            ->select('i.*', 'pr.name', 'pr.category', 'pr.brand', 'pr.hsn', 'u.attributes as unit_attributes')
            ->where('i.sale_id', $id)->get()->map(function ($i) {
                $i->unit_attributes = json_decode($i->unit_attributes ?: '[]', true);
                return $i;
            });
        $exchange = DB::table('demo_purchases as p')->join('demo_purchase_items as i', 'i.purchase_id', '=', 'p.id')
            ->join('demo_products as pr', 'pr.id', '=', 'i.product_id')
            ->select('pr.name', 'pr.category', 'i.serials', 'i.line_total as value')
            ->where('p.sale_id', $id)->get()->map(function ($e) {
                $e->serial = json_decode($e->serials ?: '[]', true)[0] ?? null;
                unset($e->serials);
                return $e;
            });
        return ['sale' => $s, 'items' => $items, 'exchange' => $exchange,
            'ledger' => $this->voucherLedger(['SALE', 'SALE_DISCOUNT', 'EXCHANGE', 'SALE_RECEIPT'], $id)];
    }

    public function showSale(Request $request, $id)
    {
        $this->guard($request);
        return response()->json($this->salePayload((int) $id));
    }

    public function destroySale(Request $request, $id)
    {
        $this->guard($request);
        $s = DB::table('demo_sales')->where('id', $id)->first();
        abort_unless($s, 404);
        $exchangeIds = DB::table('demo_purchases')->where('sale_id', $id)->pluck('id');
        if (DB::table('demo_units')->whereIn('purchase_id', $exchangeIds)->where('status', 'sold')->exists()) {
            throw ValidationException::withMessages(['sale' => 'The device taken in exchange on this bill is already sold again — delete that sale first.']);
        }
        DB::transaction(function () use ($id, $exchangeIds) {
            foreach (DB::table('demo_sale_items')->where('sale_id', $id)->get() as $i) {
                if ($i->unit_id) {
                    DB::table('demo_units')->where('id', $i->unit_id)->update(['status' => 'in_stock', 'sale_id' => null, 'updated_at' => now()]);
                } else {
                    DB::table('demo_products')->where('id', $i->product_id)->update(['qty' => DB::raw('qty + ' . (int) $i->qty)]);
                }
            }
            foreach ($exchangeIds as $pid) {
                $this->undoPurchaseStock((int) $pid);
                DB::table('demo_purchase_items')->where('purchase_id', $pid)->delete();
                DB::table('demo_purchases')->where('id', $pid)->delete();
            }
            DB::table('demo_ledger')->whereIn('voucher_type', ['SALE', 'SALE_DISCOUNT', 'EXCHANGE', 'SALE_RECEIPT'])->where('voucher_id', $id)->delete();
            DB::table('demo_sale_items')->where('sale_id', $id)->delete();
            DB::table('demo_sales')->where('id', $id)->delete();
        });
        return response()->json(['message' => 'Demo sale deleted']);
    }

    // ─────────────────────────────────────────────── stock ──

    public function stock(Request $request)
    {
        $this->guard($request);
        $q = DB::table('demo_products')->orderBy('category')->orderBy('name');
        if ($request->category) $q->where('category', $request->category);
        if ($s = trim((string) $request->q)) {
            $serialHit = DB::table('demo_units')->where('serial', 'like', "%{$s}%")->pluck('product_id');
            $q->where(fn($w) => $w->where('name', 'like', "%{$s}%")->orWhere('brand', 'like', "%{$s}%")
                ->orWhere('type', 'like', "%{$s}%")->orWhereIn('id', $serialHit));
        }
        $rows = $this->productRows($q);
        $sold = DB::table('demo_units')->where('status', 'sold')->whereIn('product_id', $rows->pluck('id'))
            ->selectRaw('product_id, COUNT(*) as c')->groupBy('product_id')->pluck('c', 'product_id');
        $rows = $rows->map(function ($p) use ($sold) {
            $p->sold_units = (int) ($sold[$p->id] ?? 0);
            $p->stock_value = round($p->stock * (float) $p->last_cost_incl_gst, 2);
            $p->low = $p->low_stock_at > 0 && $p->stock <= $p->low_stock_at;
            return $p;
        });
        return response()->json([
            'rows' => $rows,
            'totals' => [
                'pieces' => $rows->sum('stock'),
                'value' => round($rows->sum('stock_value'), 2),
                'low' => $rows->where('low', true)->count(),
            ],
        ]);
    }

    // ─────────────────────────────────────────────── books ──

    private const PURCHASE_TYPES = ['PURCHASE', 'OLD_PURCHASE', 'PURCHASE_PAYMENT'];
    private const SALE_TYPES = ['SALE', 'SALE_DISCOUNT', 'EXCHANGE', 'SALE_RECEIPT'];

    /** Fold each cash-discount row into its sale row: one line per bill. */
    private function fold($rows)
    {
        $sales = [];
        foreach ($rows as $r) if ($r->voucher_type === 'SALE') $sales[$r->voucher_id] = $r;
        return $rows->reject(function ($r) use ($sales) {
            if ($r->voucher_type !== 'SALE_DISCOUNT' || !isset($sales[$r->voucher_id])) return false;
            $sale = $sales[$r->voucher_id];
            $gross = (float) $sale->debit;
            $sale->debit = round($gross - (float) $r->credit, 2);
            $sale->particulars .= ' · Bill ₹' . number_format($gross, 0) . ' − Cash discount ₹' . number_format((float) $r->credit, 0);
            return true;
        })->values();
    }

    private function voucherLedger(array $types, int $id)
    {
        return $this->fold(DB::table('demo_ledger as l')->leftJoin('demo_parties as p', 'p.id', '=', 'l.party_id')
            ->select('l.*', 'p.name as party_name')->whereIn('l.voucher_type', $types)->where('l.voucher_id', $id)
            ->orderBy('l.id')->get());
    }

    public function daybook(Request $request)
    {
        $this->guard($request);
        $from = $request->from ?: now()->toDateString();
        $to = $request->to ?: $from;
        $rows = $this->fold(DB::table('demo_ledger as l')->leftJoin('demo_parties as p', 'p.id', '=', 'l.party_id')
            ->select('l.*', 'p.name as party_name')->whereBetween('l.date', [$from, $to])->orderBy('l.id')->get());

        // a bill and its payments together; newest group on top, day by day
        $out = collect();
        foreach ($rows->groupBy('date')->sortKeysDesc() as $day) {
            $groups = $day->groupBy(fn($r) => (in_array($r->voucher_type, self::SALE_TYPES, true) ? 'S' : 'P') . ':' . $r->voucher_id)
                ->sortByDesc(fn($g) => $g->max('id'));
            foreach ($groups as $key => $g) {
                $g = $g->sortBy(fn($r) => [in_array($r->voucher_type, ['SALE', 'PURCHASE', 'OLD_PURCHASE'], true) ? 0 : 1, $r->id])->values();
                foreach ($g as $i => $r) {
                    $r->group_key = $key;
                    $r->group_start = $i === 0;
                    $r->group_size = $g->count();
                    $out->push($r);
                }
            }
        }
        return response()->json([
            'from' => $from, 'to' => $to, 'entries' => $out->values(),
            'totals' => ['debit' => round($out->sum('debit'), 2), 'credit' => round($out->sum('credit'), 2)],
            'money_in' => round($out->where('voucher_type', 'SALE_RECEIPT')->sum('credit'), 2),
            'money_out' => round($out->where('voucher_type', 'PURCHASE_PAYMENT')->sum('debit'), 2),
        ]);
    }

    public function partyLedger(Request $request, $id)
    {
        $this->guard($request);
        $party = DB::table('demo_parties')->where('id', $id)->first();
        abort_unless($party, 404);
        $rows = $this->fold(DB::table('demo_ledger')->where('party_id', $id)->orderBy('date')->orderBy('id')->get());
        $bal = 0;
        foreach ($rows as $r) {
            $bal += (float) $r->debit - (float) $r->credit;
            $r->balance = round($bal, 2);
        }
        return response()->json(['party' => $party, 'entries' => $rows, 'closing' => round($bal, 2)]);
    }

    public function gst(Request $request)
    {
        $this->guard($request);
        $from = $request->from ?: now()->startOfMonth()->toDateString();
        $to = $request->to ?: now()->toDateString();
        $out = DB::table('demo_sale_items as i')->join('demo_sales as s', 's.id', '=', 'i.sale_id')
            ->whereBetween('s.date', [$from, $to])->where('s.bill_type', 'pakka')
            ->selectRaw('i.gst_rate, SUM(i.line_total - i.line_gst) as taxable, SUM(i.line_gst) as gst')
            ->groupBy('i.gst_rate')->get();
        $in = DB::table('demo_purchase_items as i')->join('demo_purchases as p', 'p.id', '=', 'i.purchase_id')
            ->whereBetween('p.date', [$from, $to])->where('p.mode', 'bill')
            ->selectRaw('i.gst_rate, SUM(i.line_ex_gst) as taxable, SUM(i.line_gst) as gst')
            ->groupBy('i.gst_rate')->get();
        $o = round($out->sum('gst'), 2);
        $n = round($in->sum('gst'), 2);
        return response()->json(['from' => $from, 'to' => $to, 'output' => $out, 'input' => $in,
            'output_gst' => $o, 'input_gst' => $n, 'payable' => round($o - $n, 2)]);
    }

    public function profit(Request $request)
    {
        $this->guard($request);
        $from = $request->from ?: now()->startOfMonth()->toDateString();
        $to = $request->to ?: now()->toDateString();
        $rows = DB::table('demo_sales as s')->leftJoin('demo_parties as p', 'p.id', '=', 's.party_id')
            ->select('s.id', 's.invoice_no', 's.date', 'p.name as party_name', 's.grand_total', 's.gst_total',
                's.extra_discount', 's.cash_discount', 's.profit')
            ->whereBetween('s.date', [$from, $to])->orderByDesc('s.date')->orderByDesc('s.id')->get();
        $byCat = DB::table('demo_sale_items as i')->join('demo_sales as s', 's.id', '=', 'i.sale_id')
            ->join('demo_products as p', 'p.id', '=', 'i.product_id')
            ->whereBetween('s.date', [$from, $to])
            ->selectRaw('p.category, SUM(i.qty) as qty, SUM(i.line_total) as sales, SUM(i.line_total - i.line_gst - i.cost_ex_gst * i.qty) as margin')
            ->groupBy('p.category')->get();
        return response()->json(['from' => $from, 'to' => $to, 'rows' => $rows, 'by_category' => $byCat,
            'totals' => ['sales' => round($rows->sum('grand_total'), 2), 'profit' => round($rows->sum('profit'), 2),
                'discount' => round($rows->sum('extra_discount') + $rows->sum('cash_discount'), 2)]]);
    }

    // ─────────────────────────────────────────────── sample / reset ──

    public function sample(Request $request)
    {
        $this->guard($request);
        DB::transaction(function () {
            $today = now()->toDateString();
            $this->createPurchase([
                'mode' => 'bill', 'date' => $today, 'bill_no' => 'VM-1021',
                'party' => ['name' => 'VIJAY MARKETING', 'phone' => '9000000101', 'gstin' => '22ABCDE1234F1Z5'],
                'items' => [
                    ['product' => ['category' => 'mobile_new', 'name' => 'VIVO Y28 5G', 'brand' => 'VIVO', 'attributes' => ['ram' => '6GB', 'storage' => '128GB', 'color' => 'Crystal Purple']],
                     'qty' => 2, 'list_rate' => 12500, 'trade_disc_pct' => 3.85, 'cash_disc_pct' => 2, 'selling_price' => 15999, 'mrp' => 17999,
                     'serials' => ['861234500000011', '861234500000029']],
                    ['product' => ['category' => 'accessory', 'name' => 'BOAT ROCKERZ 255 NECKBAND', 'brand' => 'BOAT', 'type' => 'Neckband', 'barcode' => '8904130838372', 'low_stock_at' => 3],
                     'qty' => 10, 'list_rate' => 650, 'selling_price' => 999, 'mrp' => 1990],
                    ['product' => ['category' => 'accessory', 'name' => 'TEMPERED GLASS 9D UNIVERSAL', 'type' => 'Tempered Glass', 'barcode' => '8901000000017', 'low_stock_at' => 10],
                     'qty' => 50, 'list_rate' => 25, 'selling_price' => 150],
                ],
                'payments' => [['mode' => 'BANK', 'amount' => 20000]],
            ]);
            $this->createPurchase([
                'mode' => 'bill', 'date' => $today, 'bill_no' => 'HPW-77',
                'party' => ['name' => 'HP WORLD RAIPUR', 'phone' => '9000000102', 'gstin' => '22HPWRL4321K1Z2'],
                'items' => [
                    ['product' => ['category' => 'laptop_new', 'name' => 'HP 15S FQ5111TU', 'brand' => 'HP',
                        'attributes' => ['processor' => 'Core i5 12th Gen', 'ram' => '16GB', 'storage' => '512GB SSD', 'os' => 'Windows 11', 'display' => '15.6"']],
                     'qty' => 1, 'list_rate' => 46000, 'selling_price' => 58990, 'mrp' => 65000, 'serials' => ['5CD3341XYZ']],
                ],
                'payments' => [['mode' => 'PAYABLE', 'amount' => 0]],
            ]);
            $this->createPurchase([
                'mode' => 'second_hand', 'date' => $today,
                'party' => ['name' => 'RAHUL VERMA', 'phone' => '9000000103', 'id_proof' => 'Aadhaar XXXX-1234'],
                'items' => [
                    ['product' => ['category' => 'laptop_old', 'name' => 'DELL INSPIRON 3511', 'brand' => 'DELL',
                        'attributes' => ['processor' => 'Core i3 11th Gen', 'ram' => '8GB', 'storage' => '256GB SSD']],
                     'qty' => 1, 'list_rate' => 18000, 'selling_price' => 24000, 'serials' => ['DL3511ABC9'],
                     'unit_attributes' => [['grade' => 'B', 'charger' => 'Yes', 'battery' => '78%']]],
                ],
                'payments' => [['mode' => 'CASH', 'amount' => 18000]],
            ]);
        });
        return response()->json(['message' => 'Sample data added']);
    }

    public function reset(Request $request)
    {
        $this->guard($request);
        foreach (['demo_ledger', 'demo_sale_items', 'demo_sales', 'demo_units', 'demo_purchase_items',
                  'demo_purchases', 'demo_products', 'demo_parties'] as $table) {
            DB::table($table)->delete();
        }
        return response()->json(['message' => 'Demo data cleared']);
    }
}
