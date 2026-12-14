<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ProspectingController extends Controller
{
    public function index(): View|RedirectResponse
    {
        $empresa = $this->resolveTenantEmpresa();
        if (!$empresa) {
            return redirect()->route('admin.operations.index');
        }

        return view('prospeccao.index', compact('empresa'));
    }
}
