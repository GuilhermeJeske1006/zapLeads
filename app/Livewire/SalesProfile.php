<?php

namespace App\Livewire;

use App\Models\Empresa;
use App\Services\Prospecting\ApproachProfile;
use App\Services\Prospecting\CommercialContext;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Minha Empresa → Vendas": what the empresa sells and to whom. The AI scores leads against it and
 * writes outreach from it, so it must hold only true facts.
 */
class SalesProfile extends Component
{
    private const MAX_PROVAS = 10;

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
    public array $contextoComercial = [];
    /** @var list<array{segmentos: string, foco?: string, exemplos?: string}> */
    public array $abordagensSegmento = [];

    public function mount(): void
    {
        $this->nomeVendedor = trim((string) $this->empresa->nome_vendedor) ?: 'Lucas';
        $this->descricaoEmpresa = (string) $this->empresa->descricao_empresa;
        $this->tipoClienteAlvo = (string) $this->empresa->tipo_cliente_alvo;
        $this->ofertaPrincipal = (string) $this->empresa->oferta_principal;
        $this->problemaQueResolve = (string) $this->empresa->problema_que_resolve;
        $this->diferencial = (string) $this->empresa->diferencial;
        $this->provasSociais = implode("\n", $this->empresa->provas_sociais ?? []);
        $this->ofertaDeEntrada = (string) $this->empresa->oferta_de_entrada;
        $this->segmentosExcluidos = (string) $this->empresa->segmentos_excluidos;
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
            'nomeVendedor'       => 'nullable|string|max:80',
            'descricaoEmpresa'   => 'nullable|string|max:1000',
            'tipoClienteAlvo'    => 'nullable|string|max:500',
            'ofertaPrincipal'    => 'nullable|string|max:255',
            'problemaQueResolve' => 'nullable|string|max:1000',
            'diferencial'        => 'nullable|string|max:1000',
            'provasSociais'      => 'nullable|string|max:3000',
            'ofertaDeEntrada'    => 'nullable|string|max:255',
            'segmentosExcluidos' => 'nullable|string|max:500',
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
        ]);

        $this->abordagensSegmento = ApproachProfile::normalize($this->abordagensSegmento);

        $this->provasSociais = implode("\n", $provas);
        $this->dispatch('toast', type: 'success', message: __('messages.sales_saved'));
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
