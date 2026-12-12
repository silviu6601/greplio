<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use Barryvdh\DomPDF\PDF;

/**
 * Shared DomPDF configuration for the Growth Audit report.
 *
 * Embeds the native Poppins typeface and enables the page-numbering
 * script so the PDF matches the web report without a second design system.
 */
class ProspectReportPdf
{
    /**
     * Validate and clamp the optional calculator assumptions passed with a
     * PDF download. Invalid or absent values fall back to the safe defaults.
     *
     * @return array{customer_value: float, customers: float}
     */
    public function calculatorAssumptions(?string $customerValue, ?string $customers, float $defaultValue = 1000.0, float $defaultCustomers = 5.0): array
    {
        $value = $this->assumptionNumber($customerValue, $defaultValue);
        $count = $this->assumptionNumber($customers, $defaultCustomers);

        return [
            'customer_value' => $value,
            'customers' => $count,
        ];
    }

    private function assumptionNumber(?string $raw, float $default): float
    {
        if ($raw === null || $raw === '') {
            return $default;
        }

        if (! is_numeric($raw)) {
            return $default;
        }

        $value = (float) $raw;

        if (! is_finite($value) || $value < 0 || $value > 100000000) {
            return $default;
        }

        return $value;
    }

    public function configure(PDF $pdf, ProspectReport $report): PDF
    {
        $fonts = [
            ['family' => 'Poppins', 'style' => 'normal', 'weight' => 'normal', 'file' => 'Poppins-400.ttf'],
            ['family' => 'Poppins', 'style' => 'normal', 'weight' => '600', 'file' => 'Poppins-600.ttf'],
            ['family' => 'Poppins', 'style' => 'normal', 'weight' => 'bold', 'file' => 'Poppins-700.ttf'],
        ];

        $fontMetrics = $pdf->getDomPDF()->getFontMetrics();
        foreach ($fonts as $font) {
            $fontMetrics->registerFont(
                ['family' => $font['family'], 'style' => $font['style'], 'weight' => $font['weight']],
                'file://'.base_path('storage/fonts/poppins/'.$font['file']),
            );
        }

        $pdf->setPaper('a4');
        $pdf->setOption([
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'isFontSubsettingEnabled' => true,
        ]);

        $pdf->render();

        $pdf->getDomPDF()->getCanvas()->page_script(function (
            int $pageNumber,
            int $pageCount,
            $canvas,
            $fontMetrics,
        ) use ($report): void {
            $font = $fontMetrics->getFont('Poppins', 'normal');
            $size = 8;
            $color = [148, 163, 184];
            $left = 'Greplio Growth Audit · '.$report->business_name;
            $right = 'Page '.$pageNumber.' of '.$pageCount;

            $canvas->text(34, 824, $left, $font, $size, $color);
            $canvas->text(561 - $fontMetrics->getTextWidth($right, $font, $size), 824, $right, $font, $size, $color);
        });

        return $pdf;
    }
}
