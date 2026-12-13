<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Database\DatabaseConnectionInspector;
use Illuminate\Contracts\View\View;

class DatabaseInfoController extends Controller
{
    public function __invoke(DatabaseConnectionInspector $inspector): View
    {
        return view('admin.db-info', [
            'databaseInfo' => $inspector->inspect(),
        ]);
    }
}
