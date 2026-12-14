<?php

namespace App\Support\Lab;

use Illuminate\Support\Facades\DB;

/**
 * Experimento #006: inspeciona a fila database na ordem em que os workers a
 * consomem (id crescente).
 */
final class LabQueue
{
    public const ADJACENT = 'adjacent';

    public const SPREAD = 'spread';

    /**
     * IDs das notificações dos jobs pendentes, na ordem de entrega.
     *
     * Desserializa cada job; o SerializesModels recarrega a notificação do
     * banco. Adequado para as centenas de jobs de uma rodada.
     *
     * @return list<int>
     */
    public static function notificationIdsInDeliveryOrder(): array
    {
        return DB::table('jobs')
            ->orderBy('id')
            ->pluck('payload')
            ->map(fn (string $payload): int => unserialize(json_decode($payload, true)['data']['command'])
                ->notification
                ->getKey())
            ->all();
    }

    /**
     * Classifica a sequência:
     * - adjacent: as cópias de cada notificação são consecutivas (N, N, N, N+1...);
     * - spread: a mesma ordem de notificações se repete por inteiro (N, N+1..., N, N+1...);
     * - single: uma cópia por notificação;
     * - irregular: qualquer outra coisa, inclusive quantidades diferentes de cópias.
     *
     * @param  list<int>  $ids
     */
    public static function spacingOf(array $ids): string
    {
        if ($ids === []) {
            return 'empty';
        }

        $counts = array_count_values($ids);
        $copies = reset($counts);

        if (count(array_unique($counts)) !== 1) {
            return 'irregular';
        }

        if ($copies === 1) {
            return 'single';
        }

        if (self::eachIdIsContiguous($ids)) {
            return self::ADJACENT;
        }

        $firstPass = array_slice($ids, 0, count($counts));

        return array_merge(...array_fill(0, $copies, $firstPass)) === $ids ? self::SPREAD : 'irregular';
    }

    /**
     * @param  list<int>  $ids
     */
    private static function eachIdIsContiguous(array $ids): bool
    {
        $seen = [];
        $previous = null;

        foreach ($ids as $id) {
            if ($id !== $previous) {
                if (isset($seen[$id])) {
                    return false;
                }

                $seen[$id] = true;
                $previous = $id;
            }
        }

        return true;
    }
}
