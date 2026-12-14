<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('loja.{lojaId}.chat', function ($user, $lojaId) {
    return false;
});

Broadcast::channel('conversation.{conversationId}', function ($user, $conversationId) {
    $conversation = \App\Models\Conversation::find($conversationId);
    if (!$conversation) return false;
    return $user->belongsToEmpresa((int) $conversation->empresa_id);
});

Broadcast::channel('empresa.{empresaId}.chat', function ($user, $empresaId) {
    return $user->belongsToEmpresa((int) $empresaId);
});

Broadcast::channel('empresa.{empresaId}.prospecting', function ($user, $empresaId) {
    return $user->belongsToEmpresa((int) $empresaId);
});
