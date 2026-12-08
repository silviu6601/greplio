<?php

namespace Tests\Unit;

use App\Services\Prospects\ProspectReportPdf;
use Tests\TestCase;

class ProspectReportPdfTest extends TestCase
{
    public function test_calculator_assumptions_default_when_missing(): void
    {
        $service = app(ProspectReportPdf::class);

        $result = $service->calculatorAssumptions(null, null);

        $this->assertSame(1000.0, $result['customer_value']);
        $this->assertSame(5.0, $result['customers']);
    }

    public function test_calculator_assumptions_validate_values(): void
    {
        $service = app(ProspectReportPdf::class);

        $this->assertSame(1250.5, $service->calculatorAssumptions('1250.5', '6.5')['customer_value']);
        $this->assertSame(6.5, $service->calculatorAssumptions('1250.5', '6.5')['customers']);
        $this->assertSame(1000.0, $service->calculatorAssumptions('-10', '5')['customer_value']);
        $this->assertSame(5.0, $service->calculatorAssumptions('1000', 'not-a-number')['customers']);
        $this->assertSame(1000.0, $service->calculatorAssumptions('', '5')['customer_value']);
    }
}
