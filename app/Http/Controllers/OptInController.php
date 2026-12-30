<?php

namespace App\Http\Controllers;

use App\Models\ContactPermission;
use App\Models\Empresa;
use App\Models\Lead;
use App\Services\Prospecting\ContactPermissionService;
use App\Services\WhatsApp\ChannelDirectory;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * /autorizar/{slug}: the contact asks, in their own words and with the exact text shown, to be
 * approached on WhatsApp. It is the "landing" permission source: the text and its version are
 * stored with the permission, and nothing is sent from here.
 */
class OptInController extends Controller
{
    public function show(string $slug): View
    {
        $empresa = $this->empresa($slug);

        return view('public.optin', [
            'empresa' => $empresa,
            'consentText' => self::consentText($empresa),
            'marketingText' => self::marketingText($empresa),
        ]);
    }

    /** /privacidade/{slug}: what is kept about contacts and leads, why, and how to stop. */
    public function privacy(string $slug): View
    {
        $empresa = $this->empresa($slug);

        return view('public.privacy', [
            'empresa' => $empresa,
            'locale' => $empresa->locale ?: 'pt_BR',
            'support' => app(ChannelDirectory::class)->manualChannels($empresa)['suporte'] ?? null,
        ]);
    }

    public function store(Request $request, string $slug): RedirectResponse
    {
        $empresa = $this->empresa($slug);

        // A filled honeypot is a bot: answered as a success, recorded as nothing.
        if (filled($request->input('site'))) {
            return redirect()->route('optin.show', $slug)->with('optin_ok', true);
        }

        $data = $request->validate([
            'nome' => 'required|string|max:120',
            'telefone' => 'required|string|max:30',
            'negocio' => 'nullable|string|max:160',
            'aceite' => 'accepted',
            'marketing' => 'nullable|boolean',
            'versao' => ['required', Rule::in([config('prospecting.optin_text_version')])],
        ], ['aceite.accepted' => __('autonomy.optin_accept_required')]);

        $phone = Phone::canonical($data['telefone'], $empresa->country ?: 'BR');
        if (!$phone || Phone::isLid($phone)) {
            return back()->withInput()->withErrors(['telefone' => __('autonomy.optin_invalid_phone')]);
        }

        $purposes = [ContactPermission::PURPOSE_PROSPECTING, ...(!empty($data['marketing']) ? [ContactPermission::PURPOSE_MARKETING] : [])];
        $text = self::consentText($empresa) . (!empty($data['marketing']) ? "\n" . self::marketingText($empresa) : '');

        DB::transaction(function () use ($empresa, $data, $phone, $purposes, $text, $request) {
            $lead = Lead::where('empresa_id', $empresa->id)->where('telefone_e164', $phone)->first()
                ?? Lead::create([
                    'empresa_id' => $empresa->id,
                    'nome' => trim($data['negocio'] ?? '') ?: trim($data['nome']),
                    'telefone' => $data['telefone'],
                    'source' => 'manual',
                    'external_source' => 'optin',
                    'status' => 'novo',
                ]);

            app(ContactPermissionService::class)->grant($empresa, $phone, 'landing',
                __('autonomy.optin_evidence', [
                    'nome' => trim($data['nome']),
                    'url' => route('optin.show', $empresa->slug),
                    'data' => now()->toDateTimeString(),
                    'ip' => (string) $request->ip(),
                ], $empresa->locale ?: 'pt_BR'),
                purposes: $purposes,
                terms: ['texto_aceito' => $text, 'versao_texto' => (string) config('prospecting.optin_text_version'),
                    'lead_contact_id' => $lead->contacts()->where('valor_e164', $phone)->value('id')],
            );
        });

        return redirect()->route('optin.show', $slug)->with('optin_ok', true);
    }

    public static function consentText(Empresa $empresa): string
    {
        return __('autonomy.optin_consent', ['empresa' => $empresa->nome], $empresa->locale ?: 'pt_BR');
    }

    public static function marketingText(Empresa $empresa): string
    {
        return __('autonomy.optin_marketing', ['empresa' => $empresa->nome], $empresa->locale ?: 'pt_BR');
    }

    /** Only an active empresa has a public page. */
    private function empresa(string $slug): Empresa
    {
        return Empresa::where('slug', $slug)->where('ativo', true)->firstOrFail();
    }
}
