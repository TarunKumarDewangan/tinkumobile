<?php

namespace App\Console\Commands;

use App\Services\DataCheckService;
use Illuminate\Console\Command;

class DataCheckCommand extends Command
{
    protected $signature = 'data:check';
    protected $description = 'List records that do not add up (same list as Settings > Check). Read only, changes nothing.';

    public function handle(DataCheckService $checks): int
    {
        $cases = $checks->run();
        if ($cases->isEmpty()) {
            $this->info('No problem cases found.');
            return self::SUCCESS;
        }
        $this->table(['Case', 'Count'], $cases->countBy('type')->map(fn ($n, $t) => [$t, $n])->values()->all());
        foreach ($cases as $c) {
            $this->line("{$c['date']}  [{$c['type']}]  {$c['customer_name']}  Rs {$c['amount']}  (ledger id: {$c['entity_id']})");
            $this->line("    {$c['detail']}");
        }
        return self::SUCCESS;
    }
}
