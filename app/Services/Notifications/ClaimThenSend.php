<?php

namespace App\Services\Notifications;

use App\Models\SentNotification;

/**
 * Versão C: reivindica a notificação com um UPDATE condicional e só envia
 * se a reivindicação afetou uma linha.
 *
 * Dois workers não enviam a mesma notificação: o banco decide qual deles
 * faz a transição. O custo é que 'sent' passa a significar "reivindicada",
 * não "entregue". Se o processo morrer entre o UPDATE e o fim do envio, a
 * notificação fica 'sent' sem ter sido enviada, e a reentrega não a envia
 * (at-most-once).
 */
class ClaimThenSend implements NotificationSendingStrategy
{
    public const NAME = 'claim_then_send';

    public function __construct(private readonly SimulatedNotificationProvider $provider) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function send(int $notificationId, DeliveryAttempt $attempt): bool
    {
        $claimed = SentNotification::query()
            ->whereKey($notificationId)
            ->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'sent', 'sent_at' => now()]);

        if ($claimed !== 1) {
            return false;
        }

        $this->provider->deliver($notificationId, self::NAME, $attempt);

        return true;
    }
}
