<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcCashMismatchColumnTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([UserRole::CmcStaff, WorkflowStepType::CmcAssessment])]
    #[TestWith([UserRole::CmcTeamLead, WorkflowStepType::CmcAssignment])]
    #[TestWith([UserRole::ManagerOperations, WorkflowStepType::AmCmcToScrutiny])]
    #[TestWith([UserRole::DeputyGeneralManager, WorkflowStepType::DgmApproval])]
    public function test_cmc_lists_and_chart_tables_display_tagged_cash_amounts_and_placeholders(UserRole $role, WorkflowStepType $stage): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role->value);
        $cases = [
            'EXCESS-HIDDEN' => [DeficiencyType::CashCheck, ['difference_amount' => '1250', 'hidden_cash_amount' => '300'], ['Excess amount: ₹1,250', 'Hidden amount: ₹300'], ['bg-red-100', 'bg-orange-100']],
            'SHORT' => [DeficiencyType::CashCheck, ['difference_amount' => '-250'], ['Short amount: ₹250'], ['bg-yellow-100']],
            'HIDDEN' => [DeficiencyType::CashCheck, ['hidden_cash_amount' => '75'], ['Hidden amount: ₹75'], ['bg-orange-100']],
            'OTHER' => [DeficiencyType::DressCode, ['difference_amount' => '999', 'hidden_cash_amount' => '888'], [], []],
            'NO-CHECK' => [DeficiencyType::CashCheck, null, [], []],
            'NO-AMOUNTS' => [DeficiencyType::CashCheck, [], [], []],
        ];
        foreach ($cases as $serial => [$deficiency, $cash]) {
            $memo = ServiceDeficiencyMemo::factory()->create([
                'serial_number' => $serial, 'status' => MemoStatus::Submitted,
                'contractor_name' => 'Agency', 'staff_name' => 'Operator', 'employee_number' => '000123',
                'cmc_staff_id' => $user->id, 'incident_date' => today(),
            ]);
            $memo->deficiencies()->create(['type' => $deficiency]);
            if ($cash !== null) {
                $memo->cashCheck()->create($cash);
            }
            $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => 1, 'stage' => $stage, 'role' => $role->value,
                'assigned_to' => $user->id, 'assigned_name' => $user->name, 'decision' => 'pending',
            ]);
        }

        $response = $this->actingAs($user)->get(route('sdm-memos.index'))->assertOk();

        $response->assertSeeInOrder(['Operator Emp NO', 'Cash mismatch', 'Incident date']);
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $column = (int) $xpath->evaluate('count(//table/thead/tr/th[normalize-space(.)="Cash mismatch"]/preceding-sibling::th)') + 1;
        foreach ($cases as $serial => [, , $labels, $colors]) {
            $cell = $xpath->query('//table/tbody/tr[td//a[normalize-space(.)="'.$serial.'"]]/td['.$column.']')->item(0);
            $this->assertNotNull($cell, $serial.' must have a cash mismatch cell');
            $text = preg_replace('/\s+/u', ' ', trim($cell->textContent));
            $this->assertSame($labels === [] ? '-' : implode(' ', $labels), $text, $serial);
            foreach ($colors as $color) {
                $this->assertStringContainsString($color, $document->saveHTML($cell));
            }
        }
        $chart = $this->getJson(route('dashboard.chart-sdms', [
            'date_from' => today()->toDateString(), 'date_to' => today()->toDateString(),
        ]))->assertOk()->assertJsonCount(6, 'memos');

        $rows = collect($chart->json('memos'))->keyBy('serial_number');
        $this->assertSame('000123', $rows['EXCESS-HIDDEN']['employee_number']);
        $this->assertSame([
            ['type' => 'excess', 'label' => 'Excess amount', 'amount' => '₹1,250'],
            ['type' => 'hidden', 'label' => 'Hidden amount', 'amount' => '₹300'],
        ], $rows['EXCESS-HIDDEN']['cash_mismatch'] ?? null);
        $this->assertSame([
            ['type' => 'short', 'label' => 'Short amount', 'amount' => '₹250'],
        ], $rows['SHORT']['cash_mismatch'] ?? null);
        foreach (['OTHER', 'NO-CHECK', 'NO-AMOUNTS'] as $serial) {
            $this->assertSame([], $rows[$serial]['cash_mismatch'] ?? null);
        }
        $this->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['Operator Emp NO', 'Cash mismatch', 'Incident date'])
            ->assertSee('memo.cash_mismatch', false);
    }
}
