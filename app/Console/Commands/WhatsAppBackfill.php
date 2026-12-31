<?php

namespace App\Console\Commands;

use App\Models\WhatsAppConversation;
use App\Services\WhatsApp\WhatsAppInbox;
use Illuminate\Console\Command;

/**
 * Recupera del Evolution API los mensajes que sí se enviaron/recibieron por WhatsApp
 * pero no quedaron registrados en la bandeja del panel (p. ej. avisos anteriores al
 * registro centralizado). Solo completa el historial: no envía nada ni dispara el bot.
 */
class WhatsAppBackfill extends Command
{
    protected $signature = 'app:whatsapp-backfill
        {--conversation= : Id de una conversación concreta (por defecto, todas)}
        {--limit=200 : Máximo de mensajes a consultar por chat}';

    protected $description = 'Recupera mensajes históricos de WhatsApp que falten en el chat del panel';

    public function handle(WhatsAppInbox $inbox): int
    {
        $evolution = $inbox->evolution();
        if (! $evolution->isConfigured()) {
            $this->error('Evolution API no está configurada: no hay de dónde recuperar el historial.');

            return self::FAILURE;
        }

        $conversations = WhatsAppConversation::query()
            ->when($this->option('conversation'), fn ($query, $id) => $query->whereKey((int) $id))
            ->orderBy('id')
            ->get();

        if ($conversations->isEmpty()) {
            $this->info('No hay conversaciones que revisar.');

            return self::SUCCESS;
        }

        $total = 0;
        foreach ($conversations as $conversation) {
            $records = $evolution->findMessages((string) $conversation->jid, (int) $this->option('limit'));
            if ($records === null) {
                $this->warn('Chat '.$conversation->id.' ('.$conversation->contactLabel().'): Evolution no respondió.');

                continue;
            }

            $added = $inbox->backfill($conversation, $records);
            $total += $added;
            $this->line('Chat '.$conversation->id.' ('.$conversation->contactLabel().'): '.$added.' mensajes recuperados.');
        }

        $this->info('Mensajes recuperados en total: '.$total);

        return self::SUCCESS;
    }
}