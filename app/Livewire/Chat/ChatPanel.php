<?php

namespace App\Livewire\Chat;

use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\CustomFieldDefinition;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Repositories\ConversationRepository;
use App\Services\AIService;
use App\Services\Templates\CustomFieldService;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsApp\ChannelDirectory;
use App\Services\WhatsAppService;
use InvalidArgumentException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ChatPanel extends Component
{
    #[Locked]
    public ?int $activeConversationId = null;
    public ?Conversation $activeConversation = null;
    public string $newMessage = '';
    public string $search = '';
    public string $channelFilterId = '';
    public string $modeFilter = 'all';
    public string $aiSuggestion = '';
    public bool $loadingAI = false;
    #[Locked]
    public ?int $selectedChannelId = null;
    /** @var array<string, mixed> */
    public array $customFieldValues = [];

    protected ConversationRepository $conversationRepo;
    protected AIService $aiService;
    protected WhatsAppService $whatsApp;
    protected Empresa $empresa;

    public function boot(ConversationRepository $conversationRepo, AIService $aiService, WhatsAppService $whatsApp): void
    {
        $this->conversationRepo = $conversationRepo;
        $this->aiService = $aiService;
        $this->whatsApp = $whatsApp;
        $this->empresa = app(TenantContext::class)->empresa()
            ?? auth()->user()->resolvedEmpresa()
            ?? auth()->user()->empresa()->firstOrCreate([]);
    }

    public function mount(): void
    {
        if (request()->query('filter') === 'awaiting_human') {
            $this->modeFilter = 'awaiting_human';
        }

        $requestedId = request()->integer('conversation');
        if ($requestedId > 0) {
            $conversation = $this->empresa->conversations()->with('messages')->find($requestedId);
            if ($conversation) {
                $this->selectConversation($conversation->id);
            }
        }
    }

    public function closeConversation(): void
    {
        $this->activeConversationId = null;
        $this->activeConversation = null;
        $this->selectedChannelId = null;
        $this->newMessage = '';
        $this->aiSuggestion = '';
        $this->resetValidation();
    }

    public function updatedChannelFilterId(): void
    {
        if ($this->channelFilterId !== '' && $this->channelFilterId !== (string) $this->activeConversation?->whatsapp_channel_id) {
            $this->closeConversation();
        }
    }

    public function getListeners(): array
    {
        $listeners = [];

        if ($empresaId = $this->empresa?->id) {
            $listeners["echo-private:empresa.{$empresaId}.chat,.message.received"] = 'onMessageReceived';
            $listeners["echo-private:empresa.{$empresaId}.chat,.conversation.activity"] = 'onConversationActivity';
        }

        if ($this->activeConversationId) {
            $listeners["echo-private:conversation.{$this->activeConversationId},.message.status.updated"] = 'onMessageStatusUpdated';
        }

        return $listeners;
    }

    public function selectConversation(int $id): void
    {
        // Only the empresa's own conversations: the id comes from the browser.
        $this->activeConversation = $this->empresa->conversations()->with('messages')->findOrFail($id);
        if ($this->activeConversationId !== $id) {
            $this->newMessage = '';
            $this->resetValidation();
        }
        $this->activeConversationId = $this->activeConversation->id;
        $this->conversationRepo->markAsRead($this->activeConversation);
        $this->aiSuggestion = '';
        $this->customFieldValues = app(CustomFieldService::class)->allFor($this->empresa, 'conversation', $this->activeConversation->id);

        $this->selectedChannelId = $this->activeConversation->whatsapp_channel_id;

        $this->dispatch('conversation-selected', id: $id);
    }

    public function prepareChannelRedirect(int $channelId, ChannelDirectory $directory): void
    {
        $conversation = $this->empresa->conversations()->find($this->activeConversationId);
        $destination = $conversation ? ($directory->destinations($conversation)[$channelId] ?? null) : null;
        if ($destination) {
            $this->newMessage = $directory->message($conversation, $destination);
        }
    }

    public function changeChannel(int $channelId): void
    {
        if (!$this->activeConversation || $this->activeConversation->channel_scope_id || $this->activeConversation->whatsappChannel?->isManual()) {
            return;
        }

        $channel = WhatsAppChannel::where('id', $channelId)
            ->where('empresa_id', $this->empresa->id)
            ->sendable()
            ->first();

        if (!$channel || $channel->isManual()) {
            return;
        }

        if ($this->channelFilterId !== '') {
            $this->channelFilterId = (string) $channelId;
        }
        $this->selectedChannelId = $channelId;
        $this->activeConversation->update(['whatsapp_channel_id' => $channelId]);
        $this->activeConversation->refresh();
    }

    public function sendMessage(): void
    {
        $this->validate(['newMessage' => 'required|string|max:4096']);

        if (!$this->activeConversation) {
            return;
        }

        $this->activeConversation = $this->empresa->conversations()->findOrFail($this->activeConversation->id);
        $channel = $this->activeConversation->whatsappChannel;
        if (!$channel || !$channel->canSend() || $channel->isUnlinked()
            || $channel->id !== $this->selectedChannelId
            || ($this->activeConversation->channel_scope_id && $channel->id !== $this->activeConversation->channel_scope_id)) {
            $this->addError('newMessage', __('operations.chat_check_sender'));

            return;
        }
        $this->activeConversation->takeOver();

        $message = Message::create([
            'conversation_id' => $this->activeConversation->id,
            'whatsapp_channel_id' => $channel->id,
            'sender' => 'user',
            'message' => $this->newMessage,
            'type' => 'text',
            'status' => 'sending',
            'origem' => Message::ORIGEM_PAINEL,
        ]);

        $this->activeConversation->update([
            'last_message' => $this->newMessage,
            'last_message_at' => now(),
        ]);

        $this->newMessage = '';
        $this->aiSuggestion = '';

        $phone     = $this->activeConversation->telefone;
        $empresaId = $this->activeConversation->empresa_id;

        $result = match ($message->type) {
            'image' => $this->whatsApp->sendImageMessage($phone, $message->media_url, $message->message, $empresaId, $channel, $message),
            default => $this->whatsApp->sendTextMessage($phone, $message->message, $empresaId, $channel, $message),
        };

        if ($result['success']) {
            $message->update(['provider_message_id' => $result['data']['id'] ?: null]);
            $message->advanceStatus(WhatsAppService::localStatus($result['data']['status']));
        } else {
            // It may have gone out: shown as unknown, so nobody sends it twice on a guess.
            $message->advanceStatus(($result['ambiguous'] ?? false) ? 'unknown' : 'failed', $result['code'] ?? null);
        }

        if ($result['success'] && !$channel->isManual()) {
            $e164 = $this->activeConversation->telefone_e164;
            $lead = $this->activeConversation->lead_id
                ? $this->activeConversation->lead
                : ($e164 ? Lead::where('empresa_id', $empresaId)->where('telefone_e164', $e164)->first() : null);

            $lead?->markApproached();
        } elseif (!$result['success']) {
            Log::warning('WhatsApp message failed', ['message_id' => $message->id]);
        }

        broadcast(new MessageSent($message));

        $this->dispatch('message-sent');
        $this->activeConversation->refresh();
    }

    /** Pauses the bot on this conversation without writing anything: a person answers from now on. */
    public function takeOverConversation(): void
    {
        if ($this->activeConversationId) {
            $this->activeConversation = $this->empresa->conversations()->findOrFail($this->activeConversationId);
            if ($this->activeConversation->status !== 'blocked' && $this->activeConversation->automation_mode !== 'human') {
                $this->activeConversation->takeOver();
            }
        }
    }

    public function returnToBot(): void
    {
        if ($this->activeConversationId) {
            $this->activeConversation = $this->empresa->conversations()->findOrFail($this->activeConversationId);
            $this->activeConversation->returnToBot();
        }
    }

    public function suggestWithAI(): void
    {
        if (!$this->activeConversation || $this->activeConversation->whatsappChannel?->isManual()) {
            return;
        }

        $this->loadingAI = true;
        try {
            $this->aiSuggestion = $this->aiService->gerarMensagem($this->activeConversation);
        } catch (\Throwable $e) {
            Log::warning('AI suggestion failed', ['conversation_id' => $this->activeConversation->id, 'error_class' => $e::class]);
            $this->aiSuggestion = '';
        }
        $this->loadingAI = false;

        if (trim($this->aiSuggestion) === '') {
            $this->dispatch('toast', type: 'error', message: __('messages.ai_suggestion_failed'));
        }
    }

    public function useAISuggestion(): void
    {
        $this->newMessage = $this->aiSuggestion;
        $this->aiSuggestion = '';
    }

    public function onMessageReceived(array $data): void
    {
        if ($this->activeConversationId === $data['conversation']['id']) {
            $this->activeConversation?->refresh();
            $this->conversationRepo->markAsRead($this->activeConversation);
        }
        $this->dispatch('new-message-notification',
            conversation: $data['conversation'],
            activeConversationId: $this->activeConversationId,
        );
    }

    /** A bot, automation, panel or phone message in any conversation: the list re-renders with it. */
    public function onConversationActivity(array $data): void
    {
        if ($this->activeConversationId === (int) ($data['conversation_id'] ?? 0)) {
            $this->activeConversation?->refresh();
            $this->dispatch('message-sent');
        }
    }

    public function onMessageStatusUpdated(array $data): void
    {
        $this->activeConversation?->refresh();
    }

    public function saveCustomFields(): void
    {
        if (!$this->activeConversationId) {
            return;
        }
        $conversation = $this->empresa->conversations()->findOrFail($this->activeConversationId);
        $defs = CustomFieldDefinition::where('empresa_id', $this->empresa->id)
            ->where('entity_type', 'conversation')
            ->where('ativo', true)
            ->get();

        $service = app(CustomFieldService::class);
        try {
            foreach ($defs as $def) {
                $raw = $this->customFieldValues[$def->key] ?? null;
                $typed = match (true) {
                    $def->field_type === 'boolean' => (bool) $raw,
                    $raw === '' || $raw === null => null,
                    $def->field_type === 'integer' => (int) $raw,
                    $def->field_type === 'number' => (float) $raw,
                    default => (string) $raw,
                };
                $service->set($this->empresa, 'conversation', $conversation->id, $def->key, $typed);
            }
        } catch (InvalidArgumentException $e) {
            $this->addError('customFieldValues', $e->getMessage());

            return;
        }

        $this->dispatch('toast', type: 'success', message: 'Campos da conversa salvos.');
    }

    public function render()
    {
        $filterChannels = WhatsAppChannel::where('empresa_id', $this->empresa->id)
            ->orderByDesc('is_default')
            ->orderBy('nome')
            ->get();

        $channelId = $this->channelFilterId !== '' && $filterChannels->contains('id', (int) $this->channelFilterId)
            ? (int) $this->channelFilterId
            : null;

        $conversations = $this->conversationRepo->getForEmpresa($this->empresa, $this->search, $channelId, $this->modeFilter);

        $awaitingHumanCount = Conversation::query()
            ->where('empresa_id', $this->empresa->id)
            ->where('status', 'active')
            ->where('automation_mode', 'awaiting_human')
            ->when($channelId !== null, fn ($q) => $q->where('whatsapp_channel_id', $channelId))
            ->count();

        $messages = $this->activeConversation
            ? $this->activeConversation->messages()->orderBy('created_at')->get()
            : collect();

        $channels = $filterChannels->filter(fn (WhatsAppChannel $channel) => $channel->canSend() && !$channel->isManual())->values();

        $unreadByChannel = Conversation::query()
            ->where('empresa_id', $this->empresa->id)
            ->where('status', 'active')
            ->where('unread_count', '>', 0)
            ->groupBy('whatsapp_channel_id')
            ->selectRaw('whatsapp_channel_id, SUM(unread_count) AS unread')
            ->pluck('unread', 'whatsapp_channel_id')
            ->map(fn ($unread) => (int) $unread);

        $customFieldDefs = CustomFieldDefinition::where('empresa_id', $this->empresa->id)
            ->where('entity_type', 'conversation')
            ->where('ativo', true)
            ->orderBy('id')
            ->get();

        $redirectChannels = $this->activeConversation
            ? app(ChannelDirectory::class)->destinations($this->activeConversation)
            : [];

        // Stored in UTC, read in the empresa's time.
        $timezone = $this->empresa->timezone ?: config('app.timezone');

        return view('livewire.chat.chat-panel', compact('conversations', 'messages', 'channels', 'filterChannels', 'customFieldDefs', 'redirectChannels', 'awaitingHumanCount', 'unreadByChannel', 'timezone'));
    }
}
