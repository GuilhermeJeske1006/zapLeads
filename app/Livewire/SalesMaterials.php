<?php

namespace App\Livewire;

use App\Models\Empresa;
use App\Models\SalesMaterial;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/** "Minha Empresa → Vendas": the screenshots the bot may show to an interested prospect. */
class SalesMaterials extends Component
{
    use WithFileUploads;

    private const MAX_MATERIALS = 8;

    #[Locked]
    public Empresa $empresa;

    public string $titulo = '';
    public string $descricao = '';
    public $arquivo = null;

    public function adicionar(): void
    {
        $this->validate([
            'titulo'    => 'required|string|max:80',
            'descricao' => 'required|string|max:300',
            'arquivo'   => 'required|image|mimes:png,jpg,jpeg|max:2048',
        ]);

        if ($this->materials()->count() >= self::MAX_MATERIALS) {
            $this->addError('arquivo', __('messages.materials_max', ['max' => self::MAX_MATERIALS]));
            return;
        }

        $this->materials()->create([
            'titulo'    => trim($this->titulo),
            'descricao' => trim($this->descricao),
            'path'      => $this->arquivo->store("sales-materials/{$this->empresa->id}", SalesMaterial::DISK),
        ]);

        $this->reset('titulo', 'descricao', 'arquivo');
        $this->dispatch('toast', type: 'success', message: __('messages.materials_saved'));
    }

    public function alternar(int $id): void
    {
        $material = $this->materials()->findOrFail($id);
        $material->update(['ativo' => !$material->ativo]);
    }

    public function remover(int $id): void
    {
        $material = $this->materials()->findOrFail($id);
        Storage::disk(SalesMaterial::DISK)->delete($material->path);
        $material->delete();
    }

    private function materials()
    {
        return $this->empresa->salesMaterials();
    }

    public function render()
    {
        return view('livewire.sales-materials', ['materials' => $this->materials()->orderBy('id')->get()]);
    }
}
