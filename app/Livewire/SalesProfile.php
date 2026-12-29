<?php

namespace App\Livewire;

use App\Livewire\Concerns\UsesAiBriefing;
use App\Models\Empresa;
use App\Services\Prospecting\ApproachProfile;
use App\Services\Prospecting\CommercialContext;
use App\Services\Prospecting\OutreachMessageValidator;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Minha Empresa → Vendas": what the empresa sells and to whom. The AI scores leads against it and
 * writes outreach from it, so it must hold only true facts.
 */
class SalesProfile extends Component
{
    use UsesAiBriefing;

    private const MAX_PROVAS = 10;
    private const MAX_LINKS = 10;

    public string $linkTeste = '';
    public string $linkContratacao = '';
    public string $feedback = '';

    #[Locked]
    public Empresa $empresa;

    public string $nomeVendedor = '';
    public string $descricaoEmpresa = '';
    public string $tipoClienteAlvo = '';
    public string $ofertaPrincipal = '';
    public string $problemaQueResolve = '';
    public string $diferencial = '';
    /** One proof per line. */
    public string $provasSociais = '';
    public string $ofertaDeEntrada = '';
    public string $segmentosExcluidos = '';
    /** One address per line: the only links the bot may send in a reply (signup, help, docs). */
    public string $linksPermitidos = '';
    public array $contextoComercial = [];
    /** @var list<array{segmentos: string, foco?: string, exemplos?: string}> */
    public array $abordagensSegmento = [];

    public function mount(): void
    {
        $this->nomeVendedor = trim((string) $this->empresa->nome_vendedor);
        $this->descricaoEmpresa = (string) $this->empresa->descricao_empresa;
        $this->tipoClienteAlvo = (string) $this->empresa->tipo_cliente_alvo;
        $this->ofertaPrincipal = (string) $this->empresa->oferta_principal;
        $this->problemaQueResolve = (string) $this->empresa->problema_que_resolve;
        $this->diferencial = (string) $this->empresa->diferencial;
        $this->provasSociais = implode("\n", $this->empresa->provas_sociais ?? []);
        $this->ofertaDeEntrada = (string) $this->empresa->oferta_de_entrada;
        $this->segmentosExcluidos = (string) $this->empresa->segmentos_excluidos;
        $this->linkTeste = (string) $this->empresa->link_teste;
        $this->linkContratacao = (string) $this->empresa->link_contratacao;
        $this->linksPermitidos = implode("\n", $this->empresa->links_permitidos ?? []);
        $this->contextoComercial = array_replace(
            array_fill_keys(array_keys(CommercialContext::FIELDS), ''),
            CommercialContext::data($this->empresa),
        );
        $this->abordagensSegmento = ApproachProfile::normalize($this->empresa->abordagens_segmento);
    }

    public function addAbordagem(): void
    {
        if (count($this->abordagensSegmento) < ApproachProfile::MAX_OVERRIDES) {
            $this->abordagensSegmento[] = ['segmentos' => '', 'foco' => '', 'exemplos' => ''];
        }
    }

    public function removeAbordagem(int $index): void
    {
        unset($this->abordagensSegmento[$index]);
        $this->abordagensSegmento = array_values($this->abordagensSegmento);
    }

    public function salvar(): void
    {
        $this->validate([
            'linkTeste' => 'nullable|url:https|max:200',
            'linkContratacao' => 'nullable|url:https|max:200',
            'nomeVendedor'       => 'nullable|string|max:80',
            'descricaoEmpresa'   => 'nullable|string|max:1000',
            'tipoClienteAlvo'    => 'nullable|string|max:818',
            'ofertaPrincipal'    => 'nullable|string|max:255',
            'problemaQueResolve' => 'nullable|string|max:1000',
            'diferencial'        => 'nullable|string|max:1000',
            'provasSociais'      => 'nullable|string|max:3000',
            'ofertaDeEntrada'    => 'nullable|string|max:255',
            'segmentosExcluidos' => 'nullable|string|max:500',
            'linksPermitidos'    => 'nullable|string|max:2000',
            'abordagensSegmento' => 'array|max:' . ApproachProfile::MAX_OVERRIDES,
            'abordagensSegmento.*.segmentos' => 'nullable|string|max:200',
            'abordagensSegmento.*.foco' => 'nullable|string|max:500',
            'abordagensSegmento.*.exemplos' => 'nullable|string|max:800',
            'contextoComercial' => 'array:'.implode(',', array_keys(CommercialContext::FIELDS)),
            ...collect(CommercialContext::FIELDS)->mapWithKeys(
                fn (int $limit, string $field) => ["contextoComercial.{$field}" => "nullable|string|max:{$limit}"],
            )->all(),
        ]);

        $provas = array_values(array_filter(array_map(
            fn (string $line) => mb_substr(trim($line), 0, 300),
            preg_split('/\R/', $this->provasSociais) ?: [],
        )));

        if (count($provas) > self::MAX_PROVAS) {
            $this->addError('provasSociais', __('messages.sales_provas_max', ['max' => self::MAX_PROVAS]));
            return;
        }

        $links = [];
        foreach (preg_split('/\R/', $this->linksPermitidos) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (mb_strlen($line) > 200 || preg_match('/\s/', $line) || OutreachMessageValidator::hosts([$line]) === []) {
                $this->addError('linksPermitidos', __('messages.sales_links_invalid', ['link' => mb_substr($line, 0, 60)]));
                return;
            }
            $links[] = str_contains($line, '://') ? $line : "https://{$line}";
        }
        $links = array_values(array_unique($links));
        if (count($links) > self::MAX_LINKS) {
            $this->addError('linksPermitidos', __('messages.sales_links_max', ['max' => self::MAX_LINKS]));
            return;
        }

        $this->empresa->update([
            'nome_vendedor'        => self::nullable($this->nomeVendedor),
            'descricao_empresa'    => self::nullable($this->descricaoEmpresa),
            'tipo_cliente_alvo'    => self::nullable($this->tipoClienteAlvo),
            'oferta_principal'     => self::nullable($this->ofertaPrincipal),
            'problema_que_resolve' => self::nullable($this->problemaQueResolve),
            'diferencial'          => self::nullable($this->diferencial),
            'provas_sociais'       => $provas ?: null,
            'oferta_de_entrada'    => self::nullable($this->ofertaDeEntrada),
            'segmentos_excluidos'  => self::nullable($this->segmentosExcluidos),
            'contexto_comercial'   => CommercialContext::normalize($this->contextoComercial) ?: null,
            'abordagens_segmento'  => ApproachProfile::normalize($this->abordagensSegmento) ?: null,
            'link_teste' => self::nullable($this->linkTeste),
            'link_contratacao' => self::nullable($this->linkContratacao),
            'links_permitidos'     => $links ?: null,
        ]);
        $this->linksPermitidos = implode("\n", $links);

        $this->abordagensSegmento = ApproachProfile::normalize($this->abordagensSegmento);

        $this->provasSociais = implode("\n", $provas);
        $this->feedback = '';
        $this->dispatch('toast', type: 'success', message: __('messages.sales_saved'));
    }

    /** Superadmin only: the AI rewrites the profile as asked. It fills the form; "Salvar" still stores it. */
    public function reviseProfileWithAi(): void
    {
        $draft = $this->revisionFromBriefing('sales_profile', [
            'nome_vendedor' => $this->nomeVendedor,
            'descricao_empresa' => $this->descricaoEmpresa,
            'tipo_cliente_alvo' => $this->tipoClienteAlvo,
            'oferta_principal' => $this->ofertaPrincipal,
            'problema_que_resolve' => $this->problemaQueResolve,
            'diferencial' => $this->diferencial,
            'provas_sociais' => $this->provasSociais,
            'oferta_de_entrada' => $this->ofertaDeEntrada,
            'segmentos_excluidos' => $this->segmentosExcluidos,
        ]);
        if ($draft === null) {
            return;
        }

        $this->nomeVendedor = $draft['nome_vendedor'];
        $this->descricaoEmpresa = $draft['descricao_empresa'];
        $this->tipoClienteAlvo = $draft['tipo_cliente_alvo'];
        $this->ofertaPrincipal = $draft['oferta_principal'];
        $this->problemaQueResolve = $draft['problema_que_resolve'];
        $this->diferencial = $draft['diferencial'];
        $this->provasSociais = $draft['provas_sociais'];
        $this->ofertaDeEntrada = $draft['oferta_de_entrada'];
        $this->segmentosExcluidos = $draft['segmentos_excluidos'];
        $this->resetErrorBag();
        $this->feedback = 'A IA ajustou o perfil abaixo. Confira se tudo é verdade e clique em Salvar.';
    }

    private static function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    public function render()
    {
        return view('livewire.sales-profile');
    }
}
