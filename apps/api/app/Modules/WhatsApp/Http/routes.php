<?php

use App\Modules\WhatsApp\Http\Controllers\MyWhatsAppController;
use App\Modules\WhatsApp\Http\Controllers\PublicDocumentLinkController;
use App\Modules\WhatsApp\Http\Controllers\WhatsAppContactController;
use App\Modules\WhatsApp\Http\Controllers\WhatsAppConversationController;
use App\Modules\WhatsApp\Http\Controllers\WhatsAppSettingsController;
use App\Modules\WhatsApp\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // WHA-1 · WHA-2 · Configuración del canal (número, proveedor, secreto del webhook, trámites y entrega de documentos).
    Route::get('/channels/whatsapp/settings', [WhatsAppSettingsController::class, 'show'])->middleware('permission:integrations.whatsapp.view');
    Route::put('/channels/whatsapp/settings', [WhatsAppSettingsController::class, 'update'])->middleware('permission:integrations.whatsapp.update');
    Route::post('/channels/whatsapp/connect', [WhatsAppSettingsController::class, 'connect'])->middleware('permission:integrations.whatsapp.update');
    // WHA-1 · Mi número vinculado; desvincular es una acción (regla 3).
    Route::get('/me/whatsapp', [MyWhatsAppController::class, 'show'])->middleware('permission:integrations.whatsapp.use');
    Route::post('/me/whatsapp/unlink', [MyWhatsAppController::class, 'unlink'])->middleware('permission:integrations.whatsapp.use');
    // WHA-1 · Números vinculados y revocación por RRHH.
    Route::get('/whatsapp/contacts', [WhatsAppContactController::class, 'index'])->middleware('permission:integrations.whatsapp.view');
    Route::post('/whatsapp/contacts/{id}/revoke', [WhatsAppContactController::class, 'revoke'])->middleware('permission:integrations.whatsapp.update');
    // WHA-2 · RN-WHA-07 · Conversaciones derivadas a RRHH.
    Route::get('/whatsapp/conversations', [WhatsAppConversationController::class, 'index'])->middleware('permission:integrations.whatsapp.view_conversations');
    Route::post('/whatsapp/conversations/{id}/close', [WhatsAppConversationController::class, 'close'])->middleware('permission:integrations.whatsapp.view_conversations');
});

// WHA-1 · Webhook del proveedor (sin sesión; organización por el host y firma verificada).
Route::prefix('api/v1')->middleware(['api', 'throttle:600,1'])->group(function (): void {
    Route::get('/channels/whatsapp/webhook', [WhatsAppWebhookController::class, 'verify']);
    Route::post('/channels/whatsapp/webhook', [WhatsAppWebhookController::class, 'receive']);
});

// WHA-3 · Enlace de un solo uso a una boleta o constancia (sin sesión; organización por el host).
Route::prefix('api/v1')->middleware(['api', 'throttle:30,1'])->group(function (): void {
    Route::get('/public/whatsapp-links/{token}/file', [PublicDocumentLinkController::class, 'file']);
});
