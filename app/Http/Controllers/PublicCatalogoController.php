<?php

namespace App\Http\Controllers;

use App\Http\Requests\CaptureLeadRequest;
use App\Models\Empresa;
use App\Support\Phone;
use App\Services\LeadService;
use App\Services\WhiteLabel\BrandContext;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class PublicCatalogoController extends Controller
{
    public function __construct(
        private LeadService $leadService,
    ) {}

    public function show(string $slug): View
    {
        $empresa = $this->empresaDoCatalogo($slug);
        $produtos = $empresa->produtos()->where('ativo', true)->orderBy('ordem')->get();

        return view('public.catalogo', ['loja' => $empresa, 'produtos' => $produtos]);
    }

    public function capturarLead(CaptureLeadRequest $request, string $slug): JsonResponse
    {
        $empresa = $this->empresaDoCatalogo($slug);

        $lead = $this->leadService->capturar($empresa, $request->validated());

        return response()->json([
            'success' => true,
            'whatsapp_url' => $this->buildWhatsAppUrl($empresa, $lead->nome),
            'is_nearby' => $lead->is_nearby,
        ]);
    }

    /** A custom domain only serves its own catalogs: its empresa's, or its brand's empresas. */
    private function empresaDoCatalogo(string $slug): Empresa
    {
        $empresa = Empresa::where('slug', $slug)->where('ativo', true)->firstOrFail();
        $domain = app(BrandContext::class)->domain();

        if ($domain !== null) {
            abort_unless($domain->empresa_id !== null
                ? (int) $domain->empresa_id === (int) $empresa->id
                : (int) $domain->brand_id === (int) $empresa->brand_id, 404);
        }

        return $empresa;
    }

    private function buildWhatsAppUrl(Empresa $empresa, string $nome): string
    {
        $message = __('messages.whatsapp_greeting', ['nome' => $nome, 'loja' => $empresa->nome]);

        // The stored number is usually national ("4792801006"): wa.me needs the country code.
        return Phone::waMeLink($empresa->whatsapp, $empresa->country ?? 'BR', $message) ?? 'https://wa.me/';
    }
}
