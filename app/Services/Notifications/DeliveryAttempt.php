<?php

namespace App\Services\Notifications;

/**
 * Identifica a execução de job que tenta entregar uma notificação.
 *
 * O UUID do payload é o mesmo em todas as tentativas de um job, ao contrário
 * do ID da tabela jobs, que muda quando o job é reenfileirado. UUIDs diferentes
 * para a mesma notificação indicam jobs distintos; o mesmo UUID com tentativas
 * diferentes indica retry.
 */
final readonly class DeliveryAttempt
{
    public function __construct(
        public string $jobUuid,
        public int $attempt,
    ) {}
}
