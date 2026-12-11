<?php

namespace App\Services\Simulator;

/** What happened during one simulator action and isn't stored anywhere (AI stage, owner alerts). */
class SimulatorLog
{
    /** @var list<array{tipo: string, dados: array<string, string>}> */
    private array $events = [];

    /** @param array<string, string> $dados */
    public function add(string $tipo, array $dados = []): void
    {
        $this->events[] = ['tipo' => $tipo, 'dados' => $dados];
    }

    /** @return list<array{tipo: string, dados: array<string, string>}> */
    public function flush(): array
    {
        [$events, $this->events] = [$this->events, []];

        return $events;
    }
}
