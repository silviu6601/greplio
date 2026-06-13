<?php

namespace App\Filament\Dashboard\Widgets;

class GreplioAttentionSummaryWidget extends GreplioAttentionWidget
{
    protected string $view = 'filament.dashboard.widgets.greplio-attention-summary-widget';

    protected int|string|array $columnSpan = 1;
}
