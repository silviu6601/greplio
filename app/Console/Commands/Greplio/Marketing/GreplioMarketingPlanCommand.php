<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Services\Greplio\Marketing\MarketingAutomationPlanner;
use Illuminate\Console\Command;

class GreplioMarketingPlanCommand extends Command
{
    protected $signature = 'greplio:marketing:plan';

    protected $description = 'Run the lightweight marketing automation due check';

    public function handle(MarketingAutomationPlanner $planner): int
    {
        $result = $planner->plan();

        $this->table(['Channel', 'Status', 'Due at', 'Dispatched'], [
            ['social', $result['social']['status'], $result['social']['due_at'], $result['social']['dispatched'] ? 'yes' : 'no'],
            ['blog', $result['blog']['status'], $result['blog']['due_at'], $result['blog']['dispatched'] ? 'yes' : 'no'],
        ]);

        return self::SUCCESS;
    }
}
