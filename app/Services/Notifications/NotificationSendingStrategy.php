<?php

namespace App\Services\Notifications;

interface NotificationSendingStrategy
{
    /**
     * Nome gravado em cada envio, para conferir qual código o worker executou.
     */
    public function name(): string;

    /**
     * Tenta enviar a notificação. Retorna true quando houve envio.
     */
    public function send(int $notificationId, DeliveryAttempt $attempt): bool;
}
