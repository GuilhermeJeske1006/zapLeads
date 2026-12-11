<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A screenshot of the product the bot may send to a prospect who wants to see how it works.
 * "descricao" says what it shows, so the AI can pick the one about the pain the contact named.
 */
class SalesMaterial extends Model
{
    public const DISK = 'public';

    /** Images the bot sends to one conversation, ever. */
    public const MAX_PER_CONVERSATION = 2;

    protected $fillable = ['empresa_id', 'titulo', 'descricao', 'path', 'ativo'];

    protected $casts = ['ativo' => 'boolean'];

    protected $attributes = ['ativo' => true];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function url(): string
    {
        return Storage::disk(self::DISK)->url($this->path);
    }

    /** The file as WuzAPI takes it, so it needn't be reachable from there; null when it is gone. */
    public function dataUrl(): ?string
    {
        $disk = Storage::disk(self::DISK);

        if (!$disk->exists($this->path)) {
            return null;
        }

        return 'data:' . ($disk->mimeType($this->path) ?: 'image/png') . ';base64,' . base64_encode($disk->get($this->path));
    }
}
