/**
 * Accessible confirmation modal controller that replaces native browser
 * confirm()/prompt() dialogs across Livewire (wire:confirm), HTML forms
 * (data-confirm), and Alpine click handlers (window.appConfirm).
 */

const DANGER_PATTERNS = /excluir|apagar|remover|deletar|desconectar|revogar|rejeitar|cancelar|definitivamente|não dá para desfazer|não pode ser desfeita|eliminar|revocar|rechazar|marcar como falha|kill switch/i;
const WARNING_PATTERNS = /pausar|desativar|rollback|substituir|voltar à revisão|desactivar|reemplazar/i;

function inferTone(el, message = '') {
    const explicit = el?.dataset?.confirmTone;
    if (explicit === 'danger' || explicit === 'warning' || explicit === 'primary') {
        return explicit;
    }

    const classes = `${el?.className || ''}`;
    if (/\b(ui-btn-danger|ui-btn-danger-soft)\b|\bbg-red-|\btext-red-/.test(classes)) {
        return 'danger';
    }
    if (/\bui-btn-warning\b|\btext-amber-|\bbg-amber-/.test(classes)) {
        return 'warning';
    }
    if (DANGER_PATTERNS.test(message)) {
        return 'danger';
    }
    if (WARNING_PATTERNS.test(message)) {
        return 'warning';
    }
    if (/\bui-btn-primary\b/.test(classes)) {
        return 'primary';
    }

    return 'primary';
}

function inferTitle(el, tone, message, defaults) {
    if (el?.dataset?.confirmTitle) {
        return el.dataset.confirmTitle;
    }
    if (tone === 'danger' && /excluir|apagar|remover|deletar|eliminar/i.test(message)) {
        return defaults.deleteTitle;
    }
    return defaults.actionTitle;
}

function normalizeMessage(raw) {
    const text = String(raw ?? '').replaceAll('\\n', '\n').trim();
    return text || '';
}

function dispatchConfirm(options) {
    return new Promise((resolve) => {
        const event = new CustomEvent('app-confirm', {
            detail: { ...options, resolve },
            cancelable: true,
        });
        window.dispatchEvent(event);

        // Fallback if the modal component is not mounted on a minimal/guest page.
        if (!event.detail._handled) {
            if (options.promptExpected) {
                resolve(window.prompt(options.message) === options.promptExpected);
            } else {
                resolve(window.confirm(options.message));
            }
        }
    });
}

function bindLivewireConfirmElement(el, rawExpression, isPrompt) {
    const raw = normalizeMessage(rawExpression);

    el.__livewire_confirm = (action, instead) => {
        let message = raw;
        let promptExpected = null;

        if (isPrompt) {
            const separator = raw.indexOf('|');
            if (separator === -1) {
                console.warn('Livewire: Must provide expectation with wire:confirm.prompt');
                instead();
                return;
            }
            message = raw.slice(0, separator);
            promptExpected = raw.slice(separator + 1);
        }

        const isToggleInput = el instanceof HTMLInputElement && (el.type === 'checkbox' || el.type === 'radio');
        const nextChecked = isToggleInput ? el.checked : null;
        if (isToggleInput) {
            el.checked = !nextChecked;
        }

        dispatchConfirm({
            message: message || 'Confirmar esta ação?',
            title: el.dataset.confirmTitle || null,
            confirmLabel: el.dataset.confirmAction || null,
            cancelLabel: el.dataset.confirmCancel || null,
            tone: inferTone(el, message),
            promptExpected,
        }).then((confirmed) => {
            if (confirmed) {
                if (isToggleInput) {
                    el.checked = nextChecked;
                }
                action();
            } else {
                instead();
            }
        });
    };
}

let livewireConfirmInstalled = false;

function installLivewireConfirmHook() {
    if (livewireConfirmInstalled || !window.Livewire?.hook) {
        return;
    }
    livewireConfirmInstalled = true;

    window.Livewire.hook('directive.init', ({ el, directive, cleanup }) => {
        if (directive.value !== 'confirm') {
            return;
        }
        bindLivewireConfirmElement(el, directive.expression, directive.modifiers.includes('prompt'));
        cleanup(() => {
            delete el.__livewire_confirm;
        });
    });

    // Upgrade any elements Livewire may have already initialized before this module loaded.
    document.querySelectorAll('[wire\\:confirm], [wire\\:confirm\\.prompt]').forEach((el) => {
        if (el.hasAttribute('wire:confirm.prompt')) {
            bindLivewireConfirmElement(el, el.getAttribute('wire:confirm.prompt'), true);
        } else if (el.hasAttribute('wire:confirm')) {
            bindLivewireConfirmElement(el, el.getAttribute('wire:confirm'), false);
        }
    });
}

let globalListenersInstalled = false;

export function bootConfirmModal() {
    if (typeof window === 'undefined') {
        return;
    }

    window.appConfirm = (optionsOrMessage) => {
        const options = typeof optionsOrMessage === 'string'
            ? { message: optionsOrMessage }
            : (optionsOrMessage || {});

        const message = normalizeMessage(options.message);
        return dispatchConfirm({
            message,
            title: options.title || null,
            confirmLabel: options.confirmLabel || null,
            cancelLabel: options.cancelLabel || null,
            tone: options.tone || inferTone(options.el || null, message),
            promptExpected: options.promptExpected || null,
        });
    };

    if (!globalListenersInstalled) {
        globalListenersInstalled = true;

        document.addEventListener('livewire:init', installLivewireConfirmHook);
        if (window.Livewire?.hook) {
            installLivewireConfirmHook();
        }

        // Intercept plain HTML forms with data-confirm="..."
        document.addEventListener('submit', (event) => {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !form.dataset.confirm || form.dataset.confirmBypass === '1') {
                return;
            }

            event.preventDefault();
            const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
            const message = normalizeMessage(form.dataset.confirm);

            dispatchConfirm({
                message,
                title: form.dataset.confirmTitle || null,
                confirmLabel: form.dataset.confirmAction || null,
                cancelLabel: form.dataset.confirmCancel || null,
                tone: form.dataset.confirmTone || inferTone(submitter || form, message),
                promptExpected: form.dataset.confirmPrompt || null,
            }).then((confirmed) => {
                if (!confirmed) {
                    return;
                }
                form.dataset.confirmBypass = '1';
                if (typeof form.requestSubmit === 'function') {
                    submitter ? form.requestSubmit(submitter) : form.requestSubmit();
                } else {
                    form.submit();
                }
                delete form.dataset.confirmBypass;
            });
        });
    }
}

export function confirmModal(defaults = {}) {
    const labels = {
        actionTitle: defaults.actionTitle || 'Confirmar ação',
        deleteTitle: defaults.deleteTitle || 'Confirmar exclusão',
        confirmLabel: defaults.confirmLabel || 'Confirmar',
        cancelLabel: defaults.cancelLabel || 'Cancelar',
        promptPlaceholder: defaults.promptPlaceholder || 'Digite para confirmar',
    };

    return {
        open: false,
        title: labels.actionTitle,
        message: '',
        tone: 'primary',
        confirmLabel: labels.confirmLabel,
        cancelLabel: labels.cancelLabel,
        promptExpected: null,
        promptValue: '',
        promptPlaceholder: labels.promptPlaceholder,
        _resolve: null,

        handleRequest(detail) {
            detail._handled = true;

            if (this._resolve) {
                const prev = this._resolve;
                this._resolve = null;
                prev(false);
            }

            const message = normalizeMessage(detail.message);
            const tone = detail.tone || 'primary';

            this.tone = tone;
            this.message = message;
            this.title = detail.title || inferTitle(null, tone, message, labels);
            this.confirmLabel = detail.confirmLabel || labels.confirmLabel;
            this.cancelLabel = detail.cancelLabel || labels.cancelLabel;
            this.promptExpected = detail.promptExpected ?? null;
            this.promptValue = '';
            this._resolve = detail.resolve;
            this.open = true;

            this.$nextTick(() => {
                if (this.promptExpected !== null && this.$refs.promptInput) {
                    this.$refs.promptInput.focus();
                } else if (this.$refs.confirmButton) {
                    this.$refs.confirmButton.focus();
                }
            });
        },

        get canConfirm() {
            return this.promptExpected === null || this.promptValue === this.promptExpected;
        },

        accept() {
            if (!this.open || !this.canConfirm) {
                return;
            }
            const resolve = this._resolve;
            this._resolve = null;
            this.open = false;
            this.promptValue = '';
            if (resolve) {
                resolve(true);
            }
        },

        cancel() {
            if (!this.open) {
                return;
            }
            const resolve = this._resolve;
            this._resolve = null;
            this.open = false;
            this.promptValue = '';
            if (resolve) {
                resolve(false);
            }
        },
    };
}
