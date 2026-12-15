<?php

namespace Tests\Feature\Http;

use App\Http\Controllers\ReportController;
use Tests\TestCase;

/** QA (tester): report CSV outputs are opened in Excel — a cell starting with a formula must not run. */
class ReportCsvScenarioTest extends TestCase
{
    public function test_csv_neutralises_formula_cells(): void
    {
        $text = ReportController::csvText(['columns' => [['guest', 'text'], ['amount', 'money']],
            'rows' => [['guest' => '=HYPERLINK("http://x.test","Tıkla")', 'amount' => 10.0], ['guest' => '@SUM(A1)', 'amount' => -5.0], ['guest' => '+90 533', 'amount' => 1.0]], 'totals' => null]);
        $lines = array_slice(preg_split('/\r?\n/', trim(substr($text, 3))), 1);
        foreach ($lines as $l) {
            $this->assertDoesNotMatchRegularExpression('/^"?[=+@]/', $l, "formula cell reaches Excel as is: {$l}");
        }
        $this->assertStringContainsString('-5,00', $text);   // negative numbers must stay numbers
    }
}
