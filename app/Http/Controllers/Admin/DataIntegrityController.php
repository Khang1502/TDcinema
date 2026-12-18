<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\DataReconciliationService;
use Illuminate\View\View;

class DataIntegrityController extends Controller
{
    public function __invoke(DataReconciliationService $reconciliation): View
    {
        return view('admin.data-integrity.index', [
            'report' => $reconciliation->report(),
        ]);
    }
}
