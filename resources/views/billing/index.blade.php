<x-app-layout>
    <x-slot name="title">{{ __('Assinatura') }}</x-slot>

    @php
        $subStatus = $subscription['stripe_status'] ?? null;
        $subActive = in_array($subStatus, ['active', 'trialing'], true);
        $trialEnds = $user->trial_ends_at;
        $trialActive = $trialEnds && \Carbon\Carbon::parse($trialEnds)->isFuture();

        $badge = $user->is_master_admin
            ? 'bg-violet-500/15 text-violet-300 border-violet-500/30'
            : ($subActive ? 'bg-green-500/15 text-green-300 border-green-500/30' : ($trialActive ? 'bg-yellow-500/15 text-yellow-300 border-yellow-500/30' : 'bg-red-500/15 text-red-300 border-red-500/30'));
        $label = $user->is_master_admin
            ? 'MASTER'
            : ($subActive ? strtoupper((string) $subStatus) : ($trialActive ? __('TRIAL') : __('SEM ASSINATURA')));
    @endphp

    <div class="space-y-6">

        {{-- Plano atual --}}
        <div class="ui-card">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-lg font-semibold text-white">{{ $plan['name'] ?? 'Plano ZapLeads' }}</h2>
                    <p class="text-sm text-gray-400 mt-1">
                        R$ {{ number_format(($plan['price_brl'] ?? 0) / 100, 2, ',', '.') }}/mês
                    </p>
                    @if ($trialActive && !$subActive)
                        <p class="text-xs text-yellow-400 mt-2">
                            Trial ativo até {{ \Carbon\Carbon::parse($trialEnds)->format('d/m/Y') }}
                        </p>
                    @elseif (!empty($subscription['ends_at']))
                        <p class="text-xs text-red-400 mt-2">
                            Cancelamento agendado para {{ \Carbon\Carbon::parse($subscription['ends_at'])->format('d/m/Y') }}
                        </p>
                    @endif
                </div>

                <span class="inline-flex items-center px-2 py-1 text-xs rounded-lg border {{ $badge }}">
                    {{ $label }}
                </span>
            </div>

            @if (!($user->is_master_admin ?? false) && $subActive && empty($subscription['ends_at']))
                <div class="mt-5 pt-4 border-t border-gray-800">
                    <form method="POST" action="{{ route('billing.cancel') }}">
                        @csrf
                        <button type="submit"
                                onclick="return confirm('{{ __('messages.cancel_subscription_confirm') }}')"
                                class="ui-btn ui-btn-danger-soft">
                            {{ __('messages.cancel_subscription') }}
                        </button>
                    </form>
                    <p class="text-xs text-gray-500 mt-2">
                        {{ __('Ao cancelar, sua assinatura permanece ativa até o fim do período pago.') }}
                    </p>
                </div>
            @endif

            @if (!$subActive && !$trialActive && !$user->is_master_admin)
                <div class="mt-4 pt-4 border-t border-gray-800">
                    <p class="text-sm text-gray-400">
                        {{ __('Nenhuma assinatura ativa. Para reativar, acesse') }} <a href="{{ route('onboarding.plano') }}" class="text-blue-400 hover:underline">{{ __('Plano → Pagamento') }}</a>.
                    </p>
                </div>
            @endif
        </div>

        {{-- Pagamentos --}}
        <div class="ui-card">
            <h3 class="text-base font-semibold text-white mb-4">{{ __('Pagamentos') }}</h3>

            @if (!empty($invoices))
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Data') }}</th>
                                <th scope="col">{{ __('Total') }}</th>
                                <th scope="col">{{ __('Status') }}</th>
                                <th scope="col">Links</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($invoices as $inv)
                                <tr class="hover:bg-gray-800/20 transition-colors">
                                    <td>
                                        {{ method_exists($inv, 'date') ? $inv->date()->format('d/m/Y') : '—' }}
                                    </td>
                                    <td>
                                        {{ $inv->amountDue() }}
                                    </td>
                                    <td class="text-gray-400">
                                        {{ $inv->status ?? '—' }}
                                    </td>
                                    <td>
                                        @php $stripeInv = $inv->asStripeInvoice(); @endphp
                                        <div class="flex items-center gap-3">
                                            @if (!empty($stripeInv->hosted_invoice_url))
                                                <a class="text-blue-400 hover:text-blue-300 text-xs" target="_blank" rel="noopener noreferrer" href="{{ $stripeInv->hosted_invoice_url }}">{{ __('Ver') }}</a>
                                            @endif
                                            @if (!empty($stripeInv->invoice_pdf))
                                                <a class="text-blue-400 hover:text-blue-300 text-xs" target="_blank" rel="noopener noreferrer" href="{{ $stripeInv->invoice_pdf }}">PDF</a>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-400">{{ __('messages.no_payments_found') }}</p>
            @endif
        </div>

        {{-- Conta --}}
        <div class="bg-gray-900/40 border border-red-500/20 rounded-2xl p-6">
            <h3 class="text-base font-semibold text-white mb-1">{{ __('messages.delete_account') }}</h3>
            <p class="text-sm text-gray-400 mb-4">{{ __('messages.permanent_action_warning') }}</p>

            <form method="POST" action="{{ route('profile.destroy') }}">
                @csrf
                @method('DELETE')
                <button type="submit"
                        onclick="return confirm('{{ __('messages.delete_account_confirm') }}')"
                        class="ui-btn ui-btn-danger">
                    {{ __('messages.delete_my_account') }}
                </button>
            </form>
        </div>

    </div>
</x-app-layout>
