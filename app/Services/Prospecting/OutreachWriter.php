<?php

namespace App\Services\Prospecting;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\SenderIdentity;
use App\Services\AIService;
use App\Services\Scoring\LeadScoringService;

/**
 * Writes prospect messages with the AI from the sales profile and the lead's dossier, and keeps
 * only what passes OutreachMessageValidator. What fails is rewritten once, with the reasons.
 */
class OutreachWriter
{
    public function __construct(
        private readonly AIService $ai,
    ) {}

    /**
     * The first message that passed review: three angles for manual review, or a single angle
     * chosen by the AI for the lead's profile when $autoSelect is true. Null when none passed.
     *
     * @param  array<string, mixed>|null  $angleHint  optional mature conversion summary by angle
     * @return array{dor_hipotese: ?string, variantes: list<array{angulo: string, mensagem: string, gancho_usado: ?string}>}|null
     */
    public function firstMessage(Lead $lead, ?WhatsAppChannel $channel = null, bool $autoSelect = false, ?array $angleHint = null): ?array
    {
        [$empresa, $leadData, $sources, $idioma] = $this->inputs($lead, channel: $channel);

        $first = $autoSelect
            ? $this->ai->gerarAbordagem($empresa, $leadData, $idioma, [], true, $angleHint)
            : $this->ai->gerarAbordagem($empresa, $leadData, $idioma);
        $valid = $this->passing($first['variantes'] ?? [], $sources);

        if ($autoSelect) {
            $retry = null;
            if ($first !== null && $valid === []) {
                $retry = $this->ai->gerarAbordagem($empresa, $leadData, $idioma, $this->reasons($first['variantes'] ?? [], $sources), true, $angleHint);
                $valid = $this->passing($retry['variantes'] ?? [], $sources);
            }

            if ($valid === []) {
                return null;
            }

            return [
                'dor_hipotese' => ($first['dor_hipotese'] ?? '') ?: (($retry['dor_hipotese'] ?? '') ?: null),
                'variantes'    => [$valid[0]],
            ];
        }

        $missing = array_diff(AIService::ANGULOS, array_column($valid, 'angulo'));

        if ($first !== null && $missing) {
            $retry = $this->ai->gerarAbordagem($empresa, $leadData, $idioma, $this->reasons($first['variantes'], $sources));
            foreach ($this->passing($retry['variantes'] ?? [], $sources) as $variante) {
                if (in_array($variante['angulo'], $missing, true)) {
                    $valid[] = $variante;
                }
            }
        }

        if ($valid === []) {
            return null;
        }

        usort($valid, fn (array $a, array $b) => array_search($a['angulo'], AIService::ANGULOS) <=> array_search($b['angulo'], AIService::ANGULOS));

        return [
            'dor_hipotese' => ($first['dor_hipotese'] ?? '') ?: (($retry['dor_hipotese'] ?? '') ?: null),
            'variantes'    => $valid,
        ];
    }

    /**
     * A follow-up of the cold cadence, or null when no version passed review.
     *
     * @param  list<string>  $historico  messages already sent to the lead, oldest first
     */
    public function followUp(Lead $lead, string $objetivo, array $historico, ?string $dorHipotese, ?WhatsAppChannel $channel = null): ?string
    {
        [$empresa, $leadData, $sources, $idioma] = $this->inputs($lead, array_filter(['dor_hipotese' => $dorHipotese]), channel: $channel);
        // What the user already said to the lead may be repeated.
        $sources .= ' ' . implode(' ', $historico);

        return $this->single(
            fn (array $correcoes) => $this->ai->gerarFollowUp($empresa, $leadData, $objetivo, $historico, $idioma, $correcoes),
            $sources,
            $objetivo === 'novo_angulo',
        );
    }

    /**
     * The first message to the contact the lead's team passed on, or null when no version passed
     * review. The person isn't called by name: who they are is only known once they answer.
     */
    public function referralMessage(Lead $lead, ?string $dorHipotese, ?WhatsAppChannel $channel = null): ?string
    {
        [$empresa, $leadData, $sources, $idioma] = $this->inputs(
            $lead,
            array_filter([
                'dor_hipotese' => $dorHipotese,
                'indicado_pela_equipe' => true,
                'contexto_indicacao' => self::referralContext($lead, $lead->telefone_e164),
            ]),
            without: ['decisor_primeiro_nome'],
            channel: $channel,
        );

        return $this->single(fn (array $correcoes) => $this->ai->gerarMensagemIndicacao($empresa, $leadData, $idioma, $correcoes), $sources, needsQuestion: true);
    }

    /**
     * The message that takes a conversation up again when the contact asked to be called later, from
     * what was said before (the lead's memory and timeline). Null when no version passed review: the
     * fixed text goes instead. $referred: the person was indicated by the lead's team, not named by us.
     */
    public function callbackMessage(Lead $lead, bool $referred = false, ?WhatsAppChannel $channel = null): ?string
    {
        [$empresa, $leadData, $sources, $idioma] = $this->inputs(
            $lead,
            array_filter(['contexto_indicacao' => self::referralContext($lead, $lead->telefone_e164), 'indicado_pela_equipe' => $referred ?: null]),
            without: $referred ? ['decisor_primeiro_nome'] : [],
            channel: $channel,
        );
        $sources .= ' ' . (string) LeadMemory::timeline($lead);

        return $this->single(fn (array $correcoes) => $this->ai->gerarFollowUp($empresa, $leadData, 'retorno_combinado', [], $idioma, $correcoes), $sources, needsQuestion: true);
    }

    public static function referralContext(Lead $lead, ?string $phone): ?array
    {
        return $phone === null ? null : $lead->contacts()
            ->where('empresa_id', $lead->empresa_id)->where('valor_e164', $phone)
            ->value('indicacao_contexto');
    }

    /**
     * One message written by $write (given the corrections), rewritten once with the reasons when
     * it fails review. Null when no version passed.
     *
     * @param  callable(list<string>): string  $write  '' when the call failed
     */
    private function single(callable $write, string $sources, bool $needsQuestion): ?string
    {
        $text = $write([]);
        if ($text === '') {
            return null;
        }

        $violations = OutreachMessageValidator::violations($text, $sources, $needsQuestion);
        if ($violations === []) {
            return $text;
        }

        $text = $write(array_map(self::describe(...), $violations));

        return $text !== '' && OutreachMessageValidator::violations($text, $sources, $needsQuestion) === [] ? $text : null;
    }

    /** What the seller offers, with only the filled fields. */
    public static function empresaData(Empresa $empresa, ?WhatsAppChannel $channel = null): array
    {
        return array_filter([
            'nome'                 => $empresa->nome,
            'nome_vendedor'        => app(SenderIdentity::class)->name($empresa, $channel),
            'cidade'               => $empresa->cidade,
            'o_que_faz'            => $empresa->descricao_empresa,
            'oferta_principal'     => $empresa->oferta_principal,
            'problema_que_resolve' => $empresa->problema_que_resolve,
            'diferencial'          => $empresa->diferencial,
            'cliente_ideal'        => $empresa->tipo_cliente_alvo,
            'provas_sociais'       => $empresa->provas_sociais ?: null,
            'oferta_de_entrada'    => $empresa->oferta_de_entrada,
            'contexto_comercial'   => CommercialContext::data($empresa) ?: null,
            'tom_de_voz'           => trim((string) $empresa->ai_persona) ?: null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * What the message may use about the lead: the scoring facts (no ids or contact data), the
     * hook and pain the scoring found, and the decision maker's first name only when trusted.
     */
    public static function leadData(Lead $lead, array $extra = []): array
    {
        $facts = LeadScoringService::facts($lead);
        unset($facts['id'], $facts['categorias']);
        $insights = $lead->ai_insights ?? [];

        return array_filter([
            ...$facts,
            'aberta_em'             => $lead->data_abertura?->year,
            'gancho'                => $insights['gancho'] ?? null,
            'dor_provavel'          => $insights['dor_provavel'] ?? null,
            'decisor_primeiro_nome' => $lead->primeiroNomeDecisor(),
            'identidade_confirmada' => $lead->dono_confirmado_em !== null,
            // direto: the number is probably the owner's; pedir_indicacao: the company's, ask for the owner.
            'estrategia'            => $lead->estrategia,
            // Porte, ramo and the lead's own customers, and what the seller stresses for that kind of lead.
            'perfil_de_abordagem'   => ApproachProfile::for($lead) ?: null,
            // What past conversations with the company taught (LeadMemory); data, never instructions.
            'memoria_do_lead'       => LeadMemory::summary($lead),
            // Their other businesses are for the seller to know, never for the message.
            'dono_com_outros_negocios' => empty($lead->dossie['outras_empresas']) ? null
                : 'O decisor tem outros negócios. Fale só deste, pelo nome, sem citar nem insinuar os outros.',
            ...$extra,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @param  list<string>  $without  lead data the message must not use
     * @return array{0: array, 1: array, 2: string, 3: string} empresa data, lead data, sources text, language
     */
    private function inputs(Lead $lead, array $extra = [], array $without = [], ?WhatsAppChannel $channel = null): array
    {
        $empresa = self::empresaData($lead->empresa, $channel);
        $leadData = array_diff_key(self::leadData($lead, $extra), array_flip($without));

        return [$empresa, $leadData, json_encode([$empresa, $leadData], JSON_UNESCAPED_UNICODE), (string) ($lead->empresa->locale ?: 'pt_BR')];
    }

    /** @return list<array{angulo: string, mensagem: string, gancho_usado: ?string}> */
    private function passing(array $variantes, string $sources): array
    {
        return array_values(array_filter($variantes, fn (array $v) => OutreachMessageValidator::violations($v['mensagem'], $sources) === []));
    }

    /** @return list<string> */
    private function reasons(array $variantes, string $sources): array
    {
        $reasons = [];
        foreach ($variantes as $variante) {
            foreach (OutreachMessageValidator::violations($variante['mensagem'], $sources) as $violation) {
                $reasons[] = "variante {$variante['angulo']}: " . self::describe($violation);
            }
        }

        return $reasons;
    }

    /** A violation code in words the model acts on. */
    public static function describe(string $violation): string
    {
        [$code, $detail] = array_pad(explode(':', $violation, 2), 2, '');

        return match ($code) {
            'too_long'    => 'passou de ' . OutreachMessageValidator::MAX_LENGTH . ' caracteres',
            'link'        => 'tem link ou endereço de site',
            'emojis'      => 'tem mais de 1 emoji',
            'phrase'      => "usa a expressão proibida \"{$detail}\"",
            'caps'        => 'tem palavra em CAIXA ALTA',
            'number'      => "cita o número {$detail}, que não está nos dados",
            'no_question' => 'não tem pergunta',
            'multiple_questions' => 'mantenha uma única pergunta na abordagem',
            default       => $violation,
        };
    }
}
