<?php

namespace App\Services\Notifications;

use App\Models\SentNotification;

/**
 * Versão B — VULNERÁVEL, existe apenas para o Experimento #006.
 *
 * Lê o status, envia e só depois grava 'sent'. Entre a leitura e a gravação
 * existe uma janela do tamanho do envio: outro worker que leia o status
 * nesse intervalo também encontra 'pending' e envia de novo.
 *
 * A gravação final é incondicional, como na versão B do Experimento #002.
 * Se o processo morrer durante o envio, a notificação continua 'pending' e
 * a reentrega envia (at-least-once).
 */
class ReadThenWrite implements NotificationSendingStrategy
{
    public const NAME = 'read_then_write';

    public function __construct(private readonly SimulatedNotificationProvider $provider) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function send(int $notificationId, DeliveryAttempt $attempt): bool
    {
        $status = SentNotification::query()->whereKey($notificationId)->value('status');

        if (! in_array($status, ['pending', 'failed'], true)) {
            return false;
        }

        $this->provider->deliver($notificationId, self::NAME, $attempt);

        SentNotification::query()
            ->whereKey($notificationId)
            ->update(['status' => 'sent', 'sent_at' => now()]);

        return true;
    }
}
