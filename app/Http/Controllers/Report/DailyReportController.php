<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Models\Emicollection;
use App\Models\EmicollectionDetail;
use App\Models\Expense;
use App\Models\LoanAssign;
use App\Models\CollectionSummary;
use App\Models\Branch;
use App\Models\Route;
class DailyReportController extends Controller
{
    public function daily_rep()
    {
        $today = now()->toDateString();
        $getbranches = Branch::all();
        $getroutes = Route::all();

        return view('Admin.Report.daily', compact('today', 'getbranches', 'getroutes'));
    }

    public function getRoutesByBranch($branchId)
    {
        $routes = Route::where('branch_id', $branchId)->get();
        return response()->json([
            'status' => true,
            'data' => $routes
        ]);
    }

    public function dailyFilter(Request $request)
    {
        $getbranches = Branch::all();
        $getroutes = Route::all();
        $branchId = $request->branch_id;
        //$routeId = $request->route_id;
        $today = Carbon::today()->format('Y-m-d');
        $selectedDate = $request->monthlydue_date ?? $today;
        $date = Carbon::parse($selectedDate);

        // Find existing summary for the selected date and branch (if any)
        $existingSummary = CollectionSummary::whereDate(
            'current_date',
            $date->toDateString()
        )->when(
            $branchId,
            fn($q) => $q->where('branch_id', $branchId),
            fn($q) => $q->whereNull('branch_id')
        )->where(function ($q) {
            $q->whereNull('report_type')->orWhere('report_type', 'daily');
        })->first();

        // Find the latest previous daily collection summary before the selected date for this branch
        $previousSummary = CollectionSummary::whereDate('current_date', '<', $date->toDateString())
            ->when(
                $branchId,
                fn($q) => $q->where('branch_id', $branchId),
                fn($q) => $q->whereNull('branch_id')
            )
            ->where(function ($q) {
                $q->whereNull('report_type')->orWhere('report_type', 'daily');
            })
            ->orderBy('current_date', 'desc')
            ->first();

        if ($existingSummary && $existingSummary->previous_total_paidamount > 0) {
            $previousFinalBalance = (float) $existingSummary->previous_total_paidamount;
            $previousDate = $existingSummary->previous_date
                ? Carbon::parse($existingSummary->previous_date)
                : ($previousSummary ? Carbon::parse($previousSummary->current_date) : $date->copy()->subDay());
        } elseif ($previousSummary) {
            $previousFinalBalance = (float) $previousSummary->final_balance_amount;
            $previousDate = Carbon::parse($previousSummary->current_date);
        } else {
            $previousDate = $date->copy()->subDay();
            $previousFinalBalance = 0;
        }

        $previousDateLabel = $previousDate->format('d-m-Y');
        $previousDateYmd = $previousDate->toDateString();
        // Get EMI collections paid on the selected date (for individual records table)
        $emiCollections = Emicollection::with([
            'clientname','branch','routename',
            'loanassign.loan',
            'details' => function ($query) use ($date) {
                $query->whereDate('paid_date', $date->toDateString());
            }
        ])->when($branchId, function ($query) use ($branchId) {
            $query->whereHas('loanassign', function ($q) use ($branchId) {
                $q->where('branch_id', $branchId);
            });
        })->whereHas('details', function ($query) use ($date) {
            $query->whereDate('paid_date', $date->toDateString());
        })->orderBy('id', 'desc')->get();


        //previous total paid amount
        $previous_emiCollections = Emicollection::with([
            'clientname',
            'loanassign.loan',
            'details' => function ($query) use ($previousDate) {
                $query->whereDate('paid_date', $previousDate->format('Y-m-d'));
            }
        ])->when($branchId, function ($query) use ($branchId) {
            $query->whereHas('loanassign', function ($q) use ($branchId) {
                $q->where('branch_id', $branchId);
            });
        })->whereHas('details', function ($query) use ($previousDate) {
            $query->whereDate('paid_date', $previousDate->format('Y-m-d'));
        })->get();
        // 1. Current Day Collection Amount Logic
        // Sum of all EMI payments made today (filtered by branch when selected)
        $currentPayments = EmicollectionDetail::whereDate('paid_date', $date->toDateString())
            ->when($branchId, function ($query) use ($branchId) {
                $query->whereHas('emiCollection.loanassign', function ($q) use ($branchId) {
                    $q->where('branch_id', $branchId);
                });
            })
            ->sum('paid_amount');

        // Upfront Deductions (Interest/Fees kept by the system when giving loans today)
        $currentUpfrontDeductions = LoanAssign::whereDate('created_at', $date->toDateString())
        ->when($branchId, function ($query) use ($branchId) {
            $query->where('branch_id', $branchId);
        })
        ->get()
        ->sum(function ($loan) {
        if ($loan->total_distribution > 0 && $loan->loan_amount > $loan->total_distribution) {
            return $loan->loan_amount - $loan->total_distribution;
        }

        return 0;
        });

        // Total Current Collection = EMI Payments + Upfront Deductions
        $currentCollection = $currentPayments + $currentUpfrontDeductions;

        // 2. Previous Collection Amount (Starting Balance)
        // Previous EMI Payments (filtered by branch when selected)
        $prevPaymentsTotal = EmicollectionDetail::whereDate('paid_date', '<', $date->toDateString())
            ->when($branchId, function ($query) use ($branchId) {
                $query->whereHas('emiCollection.loanassign', function ($q) use ($branchId) {
                    $q->where('branch_id', $branchId);
                });
            })
            ->sum('paid_amount');

        // Previous Upfront Deductions
        $prevUpfrontTotal = LoanAssign::whereDate('created_at', '<', $date->toDateString())
        ->when($branchId, function ($query) use ($branchId) {
        $query->where('branch_id', $branchId);
        })->get()
            ->sum(function ($loan) {
                if ($loan->total_distribution > 0 && $loan->loan_amount > $loan->total_distribution) {
                    return $loan->loan_amount - $loan->total_distribution;
                }
                return 0;
            });
        $totalPrevIn = $prevPaymentsTotal + $prevUpfrontTotal;

        // Previous Loans (Gross Amount)
       $totalPrevLoans = LoanAssign::whereDate('created_at', '<', $date->toDateString())
    ->when($branchId, function ($query) use ($branchId) {
        $query->where('branch_id', $branchId);
    })
            ->get()
            ->sum(fn($loan) => $this->getLoanAmount($loan));
        // Previous Expenses
        $totalPrevExpenses = Expense::whereDate('expense_date', '<', $date->toDateString())->sum('expense_amount');

        // Previous Balance = (Total Money In) - (Total Money Out)
        $previousCollection = $totalPrevIn - $totalPrevLoans - $totalPrevExpenses;

        // 3. Total Amount (Carry Forward + Today's Collection)
        $totalAmount = $previousCollection + $currentCollection;

        // 4. Expenses Amount Current Day (filtered by branch when selected)
        $expenseQuery = Expense::whereDate('expense_date', $date->toDateString())
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId));

        if ($expenseQuery->exists()) {
            $totalExpenses = (clone $expenseQuery)->sum('expense_amount');
        } else {
            $totalExpenses = $existingSummary->expense_amount_currentdate ?? 0;
        }

        // 5. Total Loan Amount (Gross) today
        // First check loan assign table current date record (filtered by branch when selected)
        $loanExists = LoanAssign::whereDate('created_at', $date->toDateString())
            ->when($branchId, function ($query) use ($branchId) {
                $query->where('branch_id', $branchId);
            })
            ->exists();

        if ($loanExists) {

            // Get from loan assign table
           $totalLoanAmountToday = LoanAssign::whereDate('created_at', $date->toDateString())
    ->when($branchId, function ($query) use ($branchId) {
        $query->where('branch_id', $branchId);
    })
                ->get()
                ->sum(fn($loan) => $this->getLoanAmount($loan));

            $totalLoansTodayCount = LoanAssign::whereDate('created_at', $date->toDateString())
    ->when($branchId, function ($query) use ($branchId) {
        $query->where('branch_id', $branchId);
    })
    ->count();

        } else {

            // If no loan records means get from collection summary table for this branch
            $summary = CollectionSummary::whereDate(
                'current_date',
                $date->toDateString()
            )->when(
                $branchId,
                fn($q) => $q->where('branch_id', $branchId),
                fn($q) => $q->whereNull('branch_id')
            )->first();

            $totalLoanAmountToday = $summary->total_loanamount ?? 0;

            $totalLoansTodayCount = $summary->total_loan ?? 0;
        }

        // 6. Final Balance Amount
        // final balance = total amount - total loan amount - total expenses
        $finalBalance = $totalAmount - $totalLoanAmountToday - $totalExpenses;

        // For individual records total in footer
        $totalPaidAmount = 0;
        foreach ($emiCollections as $collection) {
            $totalPaidAmount += $collection->details->sum('paid_amount');
        }
        //Previous total paid amount
        $previous_totalPaidAmount = 0;
        foreach ($previous_emiCollections as $collection) {
            $previous_totalPaidAmount += $collection->details->sum('paid_amount');
        }
        //dd($previous_totalPaidAmount);
        $md_fund_in = $existingSummary->md_fund_in ?? 0;
        $md_fund_out = $existingSummary->md_fund_out ?? 0;

        /*
        |--------------------------------------------------------------------------
        | Current Date Total Paid Amount
        |--------------------------------------------------------------------------
        */

        // Always recompute from actual daily records; saved summary can become stale
        // if new payments are added after the summary was saved.
        $currentTotalPaidAmount = $totalPaidAmount;

        /*
        |--------------------------------------------------------------------------
        | Total Amount
        |--------------------------------------------------------------------------
        */

        $totalAmount = $previousFinalBalance + $currentTotalPaidAmount + $md_fund_in;

        /*
        |--------------------------------------------------------------------------
        | Final Balance Amount
        |--------------------------------------------------------------------------
        */

        $finalBalanceAmount = $totalAmount - $totalLoanAmountToday - $totalExpenses - $md_fund_out;

        /*
        |--------------------------------------------------------------------------
        | Form Array
        |--------------------------------------------------------------------------
        */

        $collectionSummaryForm = [

            'previous_date' => $previousDateYmd,

            'previous_total_paidamount' => $previousFinalBalance,

            'current_date' => $date->toDateString(),

            'current_total_paidamount' => $currentTotalPaidAmount,

            'total_amount' => $totalAmount,

            'total_loan' => $totalLoansTodayCount,

            'total_loanamount' => $totalLoanAmountToday,

            'expense_amount_currentdate' => $totalExpenses,

            'final_balance_amount' => $finalBalanceAmount,
        ];


        return view('Admin.Report.daily', compact(
            'getbranches',
            'getroutes',
            'emiCollections',
            'selectedDate',
            'today',
            'md_fund_in',
            'md_fund_out',
            'previousCollection',
            'previousDate',
            'previousDateLabel',
            'previousDateYmd',
            'currentCollection',
            'totalAmount',
            'totalExpenses',
            'totalLoanAmountToday',
            'totalLoansTodayCount',
            'totalPaidAmount',
            'previous_totalPaidAmount',
            'previousFinalBalance',
            'existingSummary',
            'branchId',
        ));
    }

    private function getLoanAmount($loan)
    {
        if ($loan->collection_type_id == 2) {
            return (float) ($loan->total_distribution ?? 0);
        }

        if ($loan->collection_type_id == 3) {
            $loanAmount = (float) ($loan->loan_amount ?? 0);
            $documentCharges = (float) ($loan->document_charges ?? 0);

            return $loanAmount - $documentCharges;
        }

        return (float) ($loan->loan_amount ?? 0);
    }

    public function loan_collection()
    {
        return $this->loanFilter(new Request());
    }

    public function loanFilter(Request $request)
    {
        $branches = Branch::all();
        $today = Carbon::today()->format('Y-m-d');
        $startOfMonth = Carbon::today()->startOfMonth()->format('Y-m-d');

        $from_date = $request->input('from_date', $startOfMonth);
        $to_date = $request->input('to_date', $today);
        $branch_id = $request->branch_id;

        $query = LoanAssign::with([
            'client_name:id,name',
            'loan:id,loan_name',
            'branches:id,branch_name',
            'routes:id,route_name',
            'employee:id,name,route_id'
        ])
        ->select([
            'id', 'client_id', 'phone', 'loan_type_id', 'collection_type_id',
            'total_distribution', 'loan_amount', 'document_charges',
            'branch_id', 'route_id', 'created_at'
        ])
        ->orderBy('id', 'desc');

        if ($from_date && $to_date) {
            $query->whereDate('created_at', '>=', $from_date)
                ->whereDate('created_at', '<=', $to_date);
        }

        if ($branch_id) {
            $query->where('branch_id', $branch_id);
        }

        $loanAssignments = $query->get();

        if ($request->ajax()) {
            return view('Admin.Report.partials.loan_table', compact('loanAssignments', 'from_date', 'to_date', 'branch_id'))->render();
        }

        return view('Admin.Report.loan_collection', compact('loanAssignments', 'from_date', 'to_date', 'branches', 'branch_id'));
    }

    public function total()
    {
        return view('Admin.Report.total');
    }


public function Filter(Request $request)
{
    $fromDate = Carbon::parse($request->from_date)->format('Y-m-d');
    $toDate = Carbon::parse($request->to_date)->format('Y-m-d');

    $emiCollections = Emicollection::with([
        'clientname',
        'loanassign.loan',
        'details' => function ($query) use ($fromDate, $toDate) {
            $query->whereBetween('due_date', [$fromDate, $toDate])
                ->orWhereBetween('paid_date', [$fromDate, $toDate]);
        }
    ])->whereHas('details', function ($query) use ($fromDate, $toDate) {
        $query->whereBetween('due_date', [$fromDate, $toDate])
            ->orWhereBetween('paid_date', [$fromDate, $toDate]);
    })->orderBy('id', 'desc')->get();

    $loans = LoanAssign::whereDate('created_at', '>=', $fromDate)
        ->whereDate('created_at', '<=', $toDate)
        ->get();

    $totalLoanCount = $loans->count();

    $totalLoanAmount = $loans->sum(
        fn($loan) => $this->getLoanAmount($loan)
    );

    $totalExpenseAmount = Expense::whereDate('expense_date', '>=', $fromDate)
        ->whereDate('expense_date', '<=', $toDate)
        ->sum('expense_amount');

    $CtotalPaidAmount = 0;

    foreach ($emiCollections as $collection) {
        $CtotalPaidAmount += $collection->details->sum('paid_amount');
    }

    CollectionSummary::updateOrCreate(
        [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'report_type' => 'total',
        ],
        [
            'total_loan' => $totalLoanCount,
            'total_loanamount' => $totalLoanAmount,
            'current_total_paidamount' => $CtotalPaidAmount,
        ]
    );

    $collections = CollectionSummary::whereDate('from_date', '>=', $fromDate)
        ->whereDate('to_date', '<=', $toDate)
        ->first();

    return view(
        'Admin.Report.total',
        compact(
            'emiCollections',
            'fromDate',
            'toDate',
            'totalLoanCount',
            'totalLoanAmount',
            'CtotalPaidAmount',
            'totalExpenseAmount',
            'collections'
        )
    );
}

}
