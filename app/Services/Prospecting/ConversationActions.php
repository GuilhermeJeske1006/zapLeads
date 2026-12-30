<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Support\AutomaticReply;
use Illuminate\Support\Str;

/** Decisions that depend on a saved action or an exact value, before free-form generation. */
final class ConversationActions
{
    /** @return array{message:string,reason?:string,stage?:string}|null */
    public function resolve(Conversation $conversation, string $text, ?array $playbook): ?array
    {
        $company = $conversation->empresa;
        $input = Str::lower(Str::ascii(Str::squish($text)));
        $locale = $company->locale ?: 'pt_BR';
        $say = fn (string $key) => __('conversation.'.$key, [], $locale);

        if (preg_match('/\b(exclu\w*|apag\w*|remov\w*|elimin\w*|borrar)\b.{0,35}\b(dados|datos personales|meu cadastro)\b|\blgpd\b/', $input)) {
            return ['reason' => 'privacidade', 'message' => $say('privacy')];
        }
        if (preg_match('/\b(sistema|loja|operacao|plataforma|site|painel) (?:esta |ta |ficou )?(?:parad[oa]|parou|caiu|fora do ar|nao funciona|nao abre)\b|\bpix (?:nao (?:esta |ta )?confirm\w*|parou)\b/', $input)
            && !preg_match('/\b(se (?:o |a )?|quando (?:o |a )?)(sistema|loja|operacao|pix|site|painel)\b/', $input)) {
            return ['reason' => 'operacao_parada', 'message' => $say('outage')];
        }
        if (!$conversation->lead_id && !$conversation->whatsappChannel?->isOfficial()
            && preg_match('/sou responsavel pel[ao] .+quero saber mais/', $input) && !str_contains($input, 'codigo')) {
            return ['message' => $say('missing_code')];
        }
        if (!$playbook) {
            // Direct commercial inquiries can arrive before any outreach draft exists.
            if ($conversation->whatsappChannel?->isOfficial() || $conversation->lead_id
                || (!$company->link_teste && !$company->link_contratacao)) {
                return null;
            }

            return $this->registration($company, $input, $say);
        }

        // An away notice has nobody behind it: no answer to it.
        if (AutomaticReply::isAwayNotice($text)) {
            return ['message' => '', 'stage' => 'automatica'];
        }
        $lead = $playbook['lead'];
        if ($playbook['bridge_link'] && preg_match('/(texto|mensagem).{0,35}(encaminhar|repassar|copiar|passar)|o que (?:eu )?encaminho/', $input)) {
            return ['message' => $say('forward')."\n".app(OwnerBridge::class)->textFor($lead)."\n".$playbook['bridge_link']];
        }
        if (preg_match('/^(?:nao (?:tenho interesse|quero|me interessa)|sem interesse)(?:[,.! ]*(?:obrigad[oa]|valeu))?[.! ]*$/', $input)) {
            return ['message' => $say('declined'), 'stage' => 'encerrada'];
        }
        if (preg_match('/\b(me chama|me ligue|me liga|me chame|me procure|me retorne)\b.{0,40}\b(depois das|antes das|a partir das|pela (manha|tarde))\b/', $input)) {
            return ['message' => $say('exact_time'), 'stage' => 'retorno'];
        }
        if ($quote = app(VeddiQuote::class)->estimate($company, $input)) {
            return ['message' => $quote];
        }

        return $this->registration($company, $input, $say);
    }

    /** Wants to sign up, see a demo or talk to the seller: not to be left waiting for the usual delay. */
    public static function isBuyingSignal(string $text): bool
    {
        $input = Str::lower(Str::ascii(Str::squish($text)));
        if (self::wantsToBuy($text)) {
            return true;
        }
        if (preg_match('/\b(?:nao|nem|sem)\b/', $input)) {
            return false;
        }

        return preg_match('/\b(?:quero|queria|gostaria|podemos|pode|vamos|da pra|marca\w*|agend\w*)\b.{0,30}\b(?:demonstracao|demo|vendedor[a]?|consultor[a]?)\b'
            . '|^(?:uma )?(?:demonstracao|demo)\b/', $input) === 1;
    }

    /** The contact saying they want to sign up, so a person can follow it through. */
    public static function wantsToBuy(string $text): bool
    {
        $input = Str::lower(Str::ascii(Str::squish($text)));
        // Hiring staff is not signing up.
        $hire = 'contratar(?! (?:(?:um|uma|mais|outro|outra) )*(?:motoboy|entregador|funcionari|garco|atendente|cozinheir|pizzaiol|chapeiro|ajudante|pessoa|gente|alguem|caixa))';
        $verb = '(?:' . $hire . '|assinar|(?:fechar|comprar) (?:o plano|a assinatura|o sistema|negocio|contrato|com voces|com vcs))';

        if (preg_match('/\b(?:nao|nem|se eu|se a gente|antes de)\b[^.!?,]{0,25}(?:' . $verb . '|fechar)\b/', $input)) {
            return false;
        }

        return preg_match('/\b(?:quero|queremos|quiero|vou|vamos|bora|desejo|gostaria de|como (?:eu )?(?:faco|faz) (?:para|pra))(?: ja| sim| mesmo)* ' . $verb . '\b'
                . '|\blink (?:pra |para |de )(?:contratar|assinar|assinatura|contratacao)\b/', $input) === 1
            // A bare "vamos fechar", unless it's the shop closing for the day.
            || (preg_match('/\b(?:quero|queremos|vamos|bora)(?: ja| sim)? fechar\s*(?:[.!]|$)/', $input) === 1
                && !preg_match('/\b(?:hoje|amanha|domingo|feriado)\b/', $input));
    }

    private function registration(Empresa $company, string $input, callable $say): ?array
    {
        if (preg_match('/\b(nao|cancel\w*|desist\w*|ja (?:sou|tenho)|humano|atendente|se eu|quanto custa)\b/', $input)) {
            return null;
        }
        $purchase = preg_match('/\b(quero|vou|desejo|como faco (?:para|pra)) (?:contratar|assinar|comprar)\b|link (?:pra |para |de )(?:contratar|assinar|assinatura|contratacao)/', $input);
        $trial = preg_match('/\b(quero|vou|desejo|posso|como faco (?:para|pra)) (?:testar|(?:fazer |iniciar |comecar )?o teste|me cadastrar)\b|link (?:pra |para |de )(?:teste|testar|cadastro)/', $input);
        if (!$purchase && !$trial) {
            return null;
        }
        $url = $purchase ? $company->link_contratacao : $company->link_teste;
        if (!$url || !filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://') || parse_url($url, PHP_URL_USER)) {
            return ['reason' => 'negociacao', 'message' => $say('no_link')];
        }

        return ['message' => $say($purchase ? 'purchase' : 'trial')."\n".$url, 'stage' => 'cadastro'];
    }
}
