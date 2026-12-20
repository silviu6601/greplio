<?php

namespace App\Jobs;

use App\Models\ProspectAuditDraft;
use App\Services\Prospects\ProspectAuditDraftService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DiscoverSearchFocusJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public int $draftId) {}

    public function uniqueId(): string
    {
        return 'prospect-audit-draft:'.$this->draftId;
    }

    public function handle(ProspectAuditDraftService $drafts): void
    {
        $draft = ProspectAuditDraft::query()->find($this->draftId);

        if ($draft instanceof ProspectAuditDraft) {
            $drafts->discover($draft);
        }
    }
}
