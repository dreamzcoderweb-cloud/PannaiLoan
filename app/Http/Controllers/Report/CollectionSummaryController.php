<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\CollectionSummary;
use Illuminate\Http\Request;

class CollectionSummaryController extends Controller
{
    public function saveFromDailyReport(Request $request)
    {

        $report_type = $request->input("report_type");
        if ($report_type == "daily") {
            $data = $request->validate([
                'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
                'previous_date' => ['nullable', 'date'],
                'previous_total_paidamount' => ['required', 'numeric', 'min:0'],
                'current_date' => ['required', 'date'],
                'current_total_paidamount' => ['required', 'numeric', 'min:0'],
                'total_amount' => ['required', 'numeric', 'min:0'],
                'total_loan' => ['required', 'integer', 'min:0'],
                'total_loanamount' => ['required', 'numeric', 'min:0'],
                'expense_amount_currentdate' => ['required', 'numeric', 'min:0'],
                'final_balance_amount' => ['required', 'numeric'],
                'md_fund_in' => ['nullable', 'numeric'],
                'md_fund_out' => ['nullable', 'numeric'],
            ]);
            $data['report_type'] = 'daily';
            $data['branch_id'] = $data['branch_id'] ?? null;
            $savedSummary = CollectionSummary::updateOrCreate(
                [
                    'current_date' => $data['current_date'],
                    'branch_id' => $data['branch_id'],
                ],
                $data
            );

            $this->cascadeSubsequentSummaries($savedSummary);
        } else {
            $data = $request->validate([
                'from_date' => ['required', 'date'],
                'to_date' => ['required', 'date'],
                'current_total_paidamount' => ['required', 'numeric', 'min:0'],
                'md_fund_in' => ['nullable', 'numeric'],
                'md_fund_out' => ['nullable', 'numeric'],
                'total_amount' => ['required', 'numeric', 'min:0'],
                'total_loan' => ['required', 'integer', 'min:0'],
                'total_loanamount' => ['required', 'numeric', 'min:0'],
                'expense_amount_currentdate' => ['required', 'numeric', 'min:0'],
                'final_balance_amount' => ['required', 'numeric'],
            ]);

            CollectionSummary::updateOrCreate(
                [
                    'from_date' => $data['from_date'],
                    'to_date' => $data['to_date']
                ],
                $data
            );
        }


        return back()->with('success', 'Collection summary saved successfully.');
    }

    /**
     * Recalculate opening/closing balances for any later daily summaries of the same branch.
     */
    private function cascadeSubsequentSummaries(CollectionSummary $updatedSummary): void
    {
        $branchId = $updatedSummary->branch_id;
        $subsequentSummaries = CollectionSummary::whereDate('current_date', '>', $updatedSummary->current_date->toDateString())
            ->when(
                $branchId,
                fn($q) => $q->where('branch_id', $branchId),
                fn($q) => $q->whereNull('branch_id')
            )
            ->where(function ($q) {
                $q->whereNull('report_type')->orWhere('report_type', 'daily');
            })
            ->orderBy('current_date', 'asc')
            ->get();

        $prevDate = $updatedSummary->current_date->toDateString();
        $prevBalance = (float) $updatedSummary->final_balance_amount;

        foreach ($subsequentSummaries as $summary) {
            $totalAmount = $prevBalance + (float) $summary->current_total_paidamount + (float) $summary->md_fund_in;
            $finalBalance = $totalAmount - (float) $summary->total_loanamount - (float) $summary->expense_amount_currentdate - (float) $summary->md_fund_out;

            $summary->previous_date = $prevDate;
            $summary->previous_total_paidamount = $prevBalance;
            $summary->total_amount = $totalAmount;
            $summary->final_balance_amount = $finalBalance;
            $summary->save();

            $prevDate = $summary->current_date->toDateString();
            $prevBalance = $finalBalance;
        }
    }
}
