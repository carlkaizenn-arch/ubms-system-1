<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use Illuminate\View\View;

class RefundController extends Controller
{
    public function index(): View
    {
        $refunds = Sale::query()->where('status', 'refunded')
            ->orderByDesc('voided_at')->orderByDesc('id')->paginate(20);

        return view('finance.refunds.index', compact('refunds'));
    }
}
