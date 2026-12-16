{{-- Global accessible confirmation modal replacing native browser confirmation dialogs. --}}
<div
    x-data="confirmModal(@js([
        'actionTitle' => __('messages.confirm_action_title'),
        'deleteTitle' => __('messages.confirm_delete_title'),
        'confirmLabel' => __('messages.confirm_button'),
        'cancelLabel' => __('messages.cancel'),
        'promptPlaceholder' => __('messages.confirm_prompt_placeholder'),
    ]))"
    x-on:app-confirm.window="handleRequest($event.detail)"
    x-on:keydown.escape.window="if (open) { $event.stopImmediatePropagation(); cancel(); }"
    x-show="open"
    x-cloak
    x-trap.noscroll.inert="open"
    role="alertdialog"
    aria-modal="true"
    aria-labelledby="app-confirm-title"
    aria-describedby="app-confirm-message"
    class="fixed inset-0 z-[70] flex items-center justify-center overflow-y-auto p-4"
>
    {{-- Backdrop --}}
    <div
        x-show="open"
        x-transition:enter="ease-out duration-200"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        @click="cancel()"
        class="fixed inset-0 bg-black/70 backdrop-blur-[1px]"
        aria-hidden="true"
    ></div>

    {{-- Dialog panel --}}
    <div
        x-show="open"
        x-transition:enter="ease-out duration-200"
        x-transition:enter-start="opacity-0 scale-95 translate-y-2"
        x-transition:enter-end="opacity-100 scale-100 translate-y-0"
        x-transition:leave="ease-in duration-150"
        x-transition:leave-start="opacity-100 scale-100 translate-y-0"
        x-transition:leave-end="opacity-0 scale-95 translate-y-2"
        class="relative z-10 w-full max-w-md ui-card p-0 overflow-hidden shadow-2xl"
    >
        <div class="p-5 sm:p-6">
            <div class="flex items-start gap-4">
                {{-- Tone icon --}}
                <div
                    class="w-10 h-10 rounded-xl flex items-center justify-center shrink-0 border"
                    :class="{
                        'bg-red-500/10 border-red-500/30 text-red-400': tone === 'danger',
                        'bg-amber-500/10 border-amber-500/30 text-amber-300': tone === 'warning',
                        'bg-emerald-500/10 border-emerald-500/30 text-emerald-400': tone !== 'danger' && tone !== 'warning',
                    }"
                    aria-hidden="true"
                >
                    <svg x-show="tone === 'danger'" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                    </svg>
                    <svg x-show="tone === 'warning'" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <svg x-show="tone !== 'danger' && tone !== 'warning'" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </div>

                <div class="min-w-0 flex-1 space-y-2">
                    <h2 id="app-confirm-title" class="text-base font-semibold text-white" x-text="title"></h2>
                    <p id="app-confirm-message" class="text-sm text-gray-300 leading-relaxed whitespace-pre-line break-words" x-text="message"></p>

                    <template x-if="promptExpected !== null">
                        <div class="pt-2">
                            <input
                                type="text"
                                x-ref="promptInput"
                                x-model="promptValue"
                                @keydown.enter.prevent="accept()"
                                :placeholder="promptPlaceholder"
                                autocomplete="off"
                                class="ui-control"
                            >
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <div class="px-5 py-3.5 sm:px-6 bg-gray-950/60 border-t border-gray-800 flex flex-wrap items-center justify-end gap-2.5">
            <button
                type="button"
                @click="cancel()"
                class="ui-btn ui-btn-secondary"
                x-text="cancelLabel"
            ></button>
            <button
                type="button"
                x-ref="confirmButton"
                @click="accept()"
                :disabled="!canConfirm"
                class="ui-btn"
                :class="{
                    'ui-btn-danger': tone === 'danger',
                    'ui-btn-warning': tone === 'warning',
                    'ui-btn-primary': tone !== 'danger' && tone !== 'warning',
                }"
                x-text="confirmLabel"
            ></button>
        </div>
    </div>
</div>
