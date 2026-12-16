@props(['id', 'label', 'placeholder', 'actions', 'model' => 'aiBriefing', 'audioModel' => 'aiAudio', 'busy' => 'Gerando prévia…'])

<div class="space-y-3 rounded-xl border border-violet-500/30 bg-violet-500/5 p-3 sm:p-4"
     x-data="{
         recording: false,
         microphoneError: '',
         recognition: null,
         toggleMicrophone() {
             if (this.recording) {
                 this.recognition.stop();
                 return;
             }
             const Speech = window.SpeechRecognition || window.webkitSpeechRecognition;
             if (!Speech) {
                 this.microphoneError = 'Ditado indisponível neste navegador. Você pode anexar um áudio.';
                 return;
             }
             this.microphoneError = '';
             const recognition = new Speech();
             this.recognition = recognition;
             recognition.lang = 'pt-BR';
             recognition.continuous = true;
             recognition.onresult = (event) => {
                 for (let i = event.resultIndex; i < event.results.length; i++) {
                     const text = event.results[i][0].transcript.trim();
                     if (event.results[i].isFinal && text) {
                         const current = ($wire.get('{{ $model }}') || '').trim();
                         $wire.set('{{ $model }}', [current, text].filter(Boolean).join(' ').slice(0, 4000), false);
                     }
                 }
             };
             recognition.onerror = () => {
                 this.recording = false;
                 this.microphoneError = 'Não foi possível usar o microfone. Confira a permissão ou anexe um áudio.';
             };
             recognition.onend = () => { this.recording = false; };
             try {
                 recognition.start();
                 this.recording = true;
             } catch {
                 this.microphoneError = 'Não foi possível iniciar o ditado.';
             }
         },
         destroy() { this.recognition?.abort(); }
     }">
    <label for="{{ $id }}" class="ui-label">{{ $label }}</label>
    <textarea id="{{ $id }}" wire:model="{{ $model }}" maxlength="4000" rows="3"
              class="ui-control" placeholder="{{ $placeholder }}"
              @error($model) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror></textarea>
    @error($model) <p id="{{ $id }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
    @error($audioModel) <p class="ui-error" role="alert">{{ $message }}</p> @enderror
    <p x-show="microphoneError" x-cloak x-text="microphoneError" class="ui-error" role="alert"></p>
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" @click="toggleMicrophone()" :aria-pressed="recording"
                wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">
            <span x-text="recording ? 'Parar ditado' : 'Ditar'"></span>
        </button>
        <label class="ui-btn ui-btn-sm ui-btn-secondary cursor-pointer">
            <span wire:loading.remove wire:target="{{ $audioModel }}">Anexar áudio</span>
            <span wire:loading wire:target="{{ $audioModel }}" role="status">Transcrevendo…</span>
            <input type="file" aria-label="Anexar áudio" wire:model="{{ $audioModel }}" wire:loading.attr="disabled"
                   accept="audio/*,.ogg,.opus,.m4a,.mp3,.wav,.webm" class="sr-only">
        </label>
        @foreach ($actions as $method => $caption)
            <button type="button" wire:click="{{ $method }}" wire:loading.attr="disabled" :disabled="recording"
                    class="ui-btn ui-btn-sm ui-btn-accent">
                <span wire:loading.remove wire:target="{{ $method }}">{{ $caption }}</span>
                <span wire:loading wire:target="{{ $method }}" role="status">{{ $busy }}</span>
            </button>
        @endforeach
    </div>
</div>
