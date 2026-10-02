<?php

namespace App\Services\Receita;

use RuntimeException;

class ReceitaDownloadException extends RuntimeException
{
    /** The file isn't published (404): retrying won't help. */
    public bool $missing = false;

    public static function missing(string $url): self
    {
        $e = new self("Not found: {$url}");
        $e->missing = true;

        return $e;
    }
}
