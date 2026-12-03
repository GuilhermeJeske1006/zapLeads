<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class AutopilotController extends Controller
{
    public function index(): View
    {
        $empresa = auth()->user()->empresa()->firstOrCreate([]);

        return view('piloto.index', compact('empresa'));
    }
}
