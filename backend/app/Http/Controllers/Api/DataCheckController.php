<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\DataCheckService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Settings > Check: lists records that don't add up, and corrects them one at a time. */
class DataCheckController extends Controller
{
    public function __construct(private DataCheckService $checks) {}

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()->hasFullAccess(), 403, 'Unauthorized');
    }

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);
        $ignored = DB::table('data_check_ignores')->pluck('issue_key')->flip();

        return response()->json($this->checks->run()->map(fn ($c) => $c + ['ignored' => isset($ignored[$c['key']])]));
    }

    public function fix(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'key'    => 'required|string|max:120',
            'action' => 'required|string|max:60',
            'imei'   => 'nullable|string|max:20',
        ]);
        $imei = trim((string) ($data['imei'] ?? '')) ?: null;
        if ($imei && \App\Models\Product::withTrashed()->where('imei', $imei)->exists()) {
            return response()->json(['message' => "IMEI {$imei} is already recorded on another product."], 422);
        }

        $case = $this->checks->fix($data['key'], $data['action'], $imei, $request->user());
        if (!$case) {
            return response()->json(['message' => 'Ye case badal chuka hai ya theek ho chuka hai. List dobara dekho.'], 409);
        }
        ActivityLog::log('DATA_CHECK_FIXED', $request->user(),
            "Check: {$data['action']} — {$case['customer_name']} ₹{$case['amount']} — {$case['detail']}");

        return response()->json(['message' => 'Theek ho gaya']);
    }

    public function ignore(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['key' => 'required|string|max:120', 'ignored' => 'required|boolean']);

        if ($data['ignored']) {
            DB::table('data_check_ignores')->insertOrIgnore([
                'issue_key' => $data['key'], 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            DB::table('data_check_ignores')->where('issue_key', $data['key'])->delete();
        }
        ActivityLog::log($data['ignored'] ? 'DATA_CHECK_IGNORED' : 'DATA_CHECK_REOPENED', $request->user(), "Check: {$data['key']}");

        return response()->json(['message' => 'OK']);
    }
}
