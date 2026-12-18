@php($testNames = array_combine(array_keys(\App\Services\Simulator\ConversationSuite::CASES), __('suite.cases')))
<details class="ui-card text-sm text-gray-300" wire:ignore
    x-data="{
        names: @js($testNames), results: {}, totalCost: 0, current: '', stop: false,
        async run(keys) {
            if (this.current) return
            this.stop = false
            if (keys.length > 1) this.results = {}
            try {
                for (const key of keys) {
                    this.current = key
                    const result = await this.$wire.executarTeste(key)
                    this.totalCost += Number(result.cost || 0)
                    this.results[key] = { name: this.names[key], ...result }
                    if (this.stop || result.error) break
                }
            } catch {
                this.results[this.current] = { name: this.names[this.current], ok: false, error: true, messages: [] }
            } finally { this.current = '' }
        },
        download() {
            const link = document.createElement('a')
            link.href = URL.createObjectURL(new Blob([JSON.stringify({ company: @js($empresaNome), costUSD: this.totalCost, results: this.results }, null, 2)], {type:'application/json'}))
            link.download = 'veddi-' + new Date().toISOString().slice(0,10) + '.json'
            link.click()
            URL.revokeObjectURL(link.href)
        }
    }">
    <summary class="cursor-pointer font-semibold text-white">{{ __('suite.title') }}</summary>
    <p class="my-3 text-gray-400">{{ __('suite.info') }}</p>
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" class="{{ $primary }}" :disabled="!!current" @click="run(Object.keys(names))">{{ __('suite.all') }}</button>
        <select class="ui-control max-w-xs" aria-label="{{ __('suite.choose') }}" :disabled="!!current"
                @change="if ($event.target.value) run([$event.target.value]); $event.target.value = ''">
            <option value="">{{ __('suite.choose') }}</option>
            @foreach ($testNames as $key => $name)
                <option value="{{ $key }}">{{ $name }}</option>
            @endforeach
        </select>
        <button type="button" class="{{ $secondary }}" x-cloak x-show="current" :disabled="stop" @click="stop = true">{{ __('suite.stop') }}</button>
        <button type="button" class="{{ $secondary }}" x-cloak x-show="Object.keys(results).length" @click="download()">{{ __('suite.download') }}</button>
    </div>
    <p role="status" class="mt-3">
        <span x-text="Object.keys(results).length + '/' + Object.keys(names).length"></span>
        · {{ __('suite.pass') }} <span x-text="Object.values(results).filter(r => r.ok).length"></span>
        · {{ __('suite.cost') }} US$ <span x-text="totalCost.toFixed(4)"></span>
        <span class="text-blue-300" x-show="current" x-text="names[current]"></span>
    </p>
    <template x-for="(result,key) in results" :key="key">
        <details class="mt-2 border-t border-gray-800 pt-2">
            <summary class="cursor-pointer">
                <span class="ui-badge" :class="result.ok ? 'ui-badge-green' : 'ui-badge-amber'"
                      x-text="result.ok ? @js(__('suite.pass')) : @js(__('suite.review'))"></span>
                <span x-text="result.name"></span>
            </summary>
            <p x-show="result.error" class="text-amber-300">{{ __('suite.error') }}</p>
            <template x-for="(message,index) in result.messages" :key="index">
                <p class="my-2 break-words whitespace-pre-wrap"><b x-text="message[0] ? @js(__('simulator.lead_name')) : @js($empresaNome)"></b> · <span x-text="message[1]"></span></p>
            </template>
            <button type="button" class="{{ $secondary }}" :disabled="!!current" @click="run([key])">{{ __('suite.retry') }}</button>
        </details>
    </template>
</details>
