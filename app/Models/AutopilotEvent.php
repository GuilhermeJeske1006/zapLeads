<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What the autopilot did or why it didn't, for the panel. */
class AutopilotEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['empresa_id', 'tipo', 'dados'];

    protected $casts = ['dados' => 'array'];

    /** @param  array<string, scalar>  $dados  replacements of the message "autopilot_event_{$tipo}" */
    public static function record(Empresa $empresa, string $tipo, array $dados = []): self
    {
        return self::create(['empresa_id' => $empresa->id, 'tipo' => $tipo, 'dados' => $dados]);
    }

    /** Records only if the same event wasn't recorded in the last $hours: a blocker repeats every run. */
    public static function recordOnce(Empresa $empresa, string $tipo, array $dados = [], int $hours = 12): void
    {
        $same = self::where('empresa_id', $empresa->id)
            ->where('tipo', $tipo)
            ->where('created_at', '>', now()->subHours($hours))
            ->get()
            ->contains(fn (self $event) => $event->dados == $dados);

        if (!$same) {
            self::record($empresa, $tipo, $dados);
        }
    }

    public function description(): string
    {
        $dados = $this->dados ?? [];
        if (isset($dados['motivo'])) {
            $dados['motivo'] = __("messages.autopilot_blocker_{$dados['motivo']}");
        }

        return __("messages.autopilot_event_{$this->tipo}", $dados);
    }
}
