<?php

namespace App\Console\Commands\Lab;

use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Experimento #006: resume uma rodada a partir de notification_deliveries.
 *
 * Rode depois que a fila esvaziar e antes do próximo lab:reset: as
 * notificações da rodada só existem até a limpeza.
 *
 * Termina com falha quando a conferência não fecha (estratégia ou run_id
 * diferentes do esperado, fila não vazia, jobs falhos). Nesse caso os números
 * não devem entrar nos resultados.
 */
class LabReportCommand extends Command
{
    protected $signature = 'lab:report
        {--run= : run_id da rodada}
        {--strategy= : Estratégia esperada em todos os envios}
        {--json : Imprime só o JSON, para arquivar}';

    protected $description = 'Experimento #006: duplicatas, sobreposições, tempo e conferência de uma rodada';

    /**
     * Faixas do intervalo entre envios consecutivos: limite superior exclusivo, em ms.
     */
    private const GAP_BUCKETS = [
        'overlap' => 0,
        '0-1ms' => 1,
        '1-10ms' => 10,
        '10-100ms' => 100,
        '100ms-1s' => 1000,
        '1s+' => PHP_INT_MAX,
    ];

    public function handle(): int
    {
        $run = (string) $this->option('run');
        $expectedStrategy = (string) $this->option('strategy');

        if ($run === '' || $expectedStrategy === '') {
            $this->components->error('Informe --run e --strategy.');

            return self::FAILURE;
        }

        $report = $this->buildReport($run);
        $checks = $this->checks($report, $expectedStrategy);
        $passed = ! in_array(false, array_column($checks, 'ok'), true);

        if ($this->option('json')) {
            $this->line(json_encode(
                ['report' => $report, 'checks' => $checks, 'passed' => $passed],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
        } else {
            $this->render($report, $checks, $passed);
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(string $run): array
    {
        $deliveries = fn () => DB::table('notification_deliveries')->where('run_id', $run);

        $perNotification = $deliveries()
            ->select('notification_id')
            ->selectRaw('COUNT(*) AS sends, COUNT(DISTINCT job_uuid) AS jobs')
            ->groupBy('notification_id')
            ->get();

        $duplicated = $perNotification->filter(fn (object $row): bool => $row->sends > 1);

        $overlaps = DB::table('notification_deliveries AS a')
            ->join('notification_deliveries AS b', function (JoinClause $join): void {
                $join->on('a.notification_id', '=', 'b.notification_id')
                    ->on('a.id', '<', 'b.id');
            })
            ->where('a.run_id', $run)
            ->where('b.run_id', $run)
            ->whereColumn('a.started_at', '<', 'b.finished_at')
            ->whereColumn('b.started_at', '<', 'a.finished_at')
            ->selectRaw('COUNT(*) AS pairs, COALESCE(SUM(CASE WHEN a.worker_pid <> b.worker_pid THEN 1 ELSE 0 END), 0) AS cross_worker_pairs')
            ->first();

        $window = $deliveries()
            ->selectRaw('MIN(started_at) AS first_started, MAX(finished_at) AS last_finished')
            ->selectRaw('MIN(latency_ms) AS latency_min, MAX(latency_ms) AS latency_max, AVG(latency_ms) AS latency_avg')
            ->first();

        $currentNotificationIds = DB::table('sent_notifications')->select('id');

        $consecutive = $this->consecutiveSends($deliveries()
            ->whereIn('notification_id', $duplicated->pluck('notification_id'))
            ->orderBy('notification_id')->orderBy('started_at')->orderBy('id')
            ->get(['notification_id', 'job_uuid', 'attempt', 'worker_pid', 'started_at', 'finished_at']));

        return [
            'run_id' => $run,
            'database' => DB::connection()->getDatabaseName(),
            'deliveries' => [
                'total' => $deliveries()->count(),
                'strategies' => $deliveries()->distinct()->orderBy('strategy')->pluck('strategy')->all(),
                'workers' => $deliveries()->distinct()->count('worker_pid'),
            ],
            'notifications' => [
                'total' => DB::table('sent_notifications')->count(),
                'by_status' => DB::table('sent_notifications')
                    ->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->orderBy('status')
                    ->pluck('total', 'status')->map(fn ($total): int => (int) $total)->all(),
                'with_delivery' => $perNotification->count(),
                // Base do post 2: 'sent' no banco sem envio registrado.
                'sent_without_delivery' => DB::table('sent_notifications')
                    ->where('status', 'sent')
                    ->whereNotIn('id', $deliveries()->select('notification_id'))
                    ->count(),
            ],
            'duplicates' => [
                'notifications' => $duplicated->count(),
                'extra_sends' => (int) $duplicated->sum(fn (object $row): int => $row->sends - 1),
                'max_sends_per_notification' => (int) ($perNotification->max('sends') ?? 0),
                // Duas ou mais execuções de jobs distintos: a race do experimento.
                'from_distinct_jobs' => $duplicated->filter(fn (object $row): bool => $row->jobs > 1)->count(),
                // O mesmo job enviou mais de uma vez: retry, outra causa.
                'from_retry_only' => $duplicated->filter(fn (object $row): bool => (int) $row->jobs === 1)->count(),
                'overlapping_pairs' => (int) $overlaps->pairs,
                'overlapping_pairs_across_workers' => (int) $overlaps->cross_worker_pairs,
            ],
            'consecutive_sends' => $consecutive,
            'timing' => [
                'first_started_at' => $window->first_started,
                'last_finished_at' => $window->last_finished,
                'duration_ms' => $this->durationMs($window->first_started, $window->last_finished),
                'latency_ms' => [
                    'min' => $window->latency_min === null ? null : (int) $window->latency_min,
                    'max' => $window->latency_max === null ? null : (int) $window->latency_max,
                    'avg' => $window->latency_avg === null ? null : round((float) $window->latency_avg, 1),
                ],
            ],
            'queue' => [
                'jobs_remaining' => DB::table('jobs')->count(),
                'failed_jobs' => DB::table('failed_jobs')->count(),
            ],
            // Envios das notificações desta rodada gravados com outro run_id:
            // indica worker com configuração antiga.
            'deliveries_with_other_run_id' => DB::table('notification_deliveries')
                ->whereIn('notification_id', $currentNotificationIds)
                ->where('run_id', '<>', $run)
                ->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<array{check: string, ok: bool, detail: string}>
     */
    private function checks(array $report, string $expectedStrategy): array
    {
        $strategies = $report['deliveries']['strategies'];

        return [
            [
                'check' => 'Há envios com este run_id',
                'ok' => $report['deliveries']['total'] > 0,
                'detail' => "{$report['deliveries']['total']} envio(s)",
            ],
            [
                'check' => 'Todos os envios usaram a estratégia esperada',
                'ok' => $strategies === [$expectedStrategy],
                'detail' => 'encontradas: '.($strategies === [] ? 'nenhuma' : implode(', ', $strategies)),
            ],
            [
                'check' => 'Nenhum envio da rodada gravado com outro run_id',
                'ok' => $report['deliveries_with_other_run_id'] === 0,
                'detail' => "{$report['deliveries_with_other_run_id']} envio(s)",
            ],
            [
                'check' => 'Fila vazia (rodada terminou)',
                'ok' => $report['queue']['jobs_remaining'] === 0,
                'detail' => "{$report['queue']['jobs_remaining']} job(s)",
            ],
            [
                'check' => 'Nenhum job falhou',
                'ok' => $report['queue']['failed_jobs'] === 0,
                'detail' => "{$report['queue']['failed_jobs']} job(s)",
            ],
        ];
    }

    /**
     * Intervalo entre envios consecutivos da mesma notificação:
     * started_at do seguinte menos finished_at do anterior.
     *
     * Negativo: os envios se sobrepuseram (a leitura caiu durante o envio).
     * Zero ou positivo: um começou depois do outro terminar. Na versão B, isso
     * é compatível com a segunda janela (entre o registro do envio e o UPDATE),
     * que a métrica de sobreposição não enxerga. O relatório não decide a
     * causa: mostra a distribuição e, no JSON, cada par com PIDs e tentativas.
     *
     * @param  Collection<int, object>  $rows  envios das notificações duplicadas
     * @return array<string, mixed>
     */
    private function consecutiveSends(Collection $rows): array
    {
        $buckets = array_fill_keys(array_keys(self::GAP_BUCKETS), 0);
        $pairs = [];

        foreach ($rows->groupBy('notification_id') as $sends) {
            $sends = $sends->values();

            for ($i = 1; $i < $sends->count(); $i++) {
                [$first, $second] = [$sends[$i - 1], $sends[$i]];
                $gapMs = round(
                    Carbon::parse($first->finished_at)->diffInMicroseconds(Carbon::parse($second->started_at), false) / 1000,
                    3,
                );
                $sameJob = $first->job_uuid === $second->job_uuid;

                $pairs[] = [
                    'notification_id' => (int) $first->notification_id,
                    'gap_ms' => $gapMs,
                    'same_job' => $sameJob,
                    'same_worker' => (int) $first->worker_pid === (int) $second->worker_pid,
                    'first' => ['job_uuid' => $first->job_uuid, 'attempt' => (int) $first->attempt, 'worker_pid' => (int) $first->worker_pid],
                    'second' => ['job_uuid' => $second->job_uuid, 'attempt' => (int) $second->attempt, 'worker_pid' => (int) $second->worker_pid],
                ];

                if (! $sameJob) {
                    $buckets[$this->gapBucket($gapMs)]++;
                }
            }
        }

        $sameJobPairs = count(array_filter($pairs, fn (array $pair): bool => $pair['same_job']));

        return [
            'distinct_job_pairs' => count($pairs) - $sameJobPairs,
            'distinct_job_pairs_by_gap' => $buckets,
            'same_job_pairs' => $sameJobPairs,
            'pairs' => $pairs,
        ];
    }

    private function gapBucket(float $gapMs): string
    {
        foreach (self::GAP_BUCKETS as $bucket => $upperBoundMs) {
            if ($gapMs < $upperBoundMs) {
                return $bucket;
            }
        }

        return array_key_last(self::GAP_BUCKETS);
    }

    private function durationMs(?string $start, ?string $end): ?float
    {
        if ($start === null || $end === null) {
            return null;
        }

        return round(Carbon::parse($start)->diffInMicroseconds(Carbon::parse($end)) / 1000, 3);
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<array{check: string, ok: bool, detail: string}>  $checks
     */
    private function render(array $report, array $checks, bool $passed): void
    {
        $this->components->twoColumnDetail('Run', $report['run_id']);
        $this->components->twoColumnDetail('Banco', $report['database']);

        $this->newLine();
        $this->table(['Métrica', 'Valor'], [
            ['Envios registrados', $report['deliveries']['total']],
            ['Workers distintos (PID)', $report['deliveries']['workers']],
            ['Notificações na rodada', $report['notifications']['total']],
            ['  por status', collect($report['notifications']['by_status'])->map(fn ($n, $s) => "{$s}: {$n}")->implode(', ')],
            ['  com pelo menos um envio', $report['notifications']['with_delivery']],
            ['  sent sem envio registrado', $report['notifications']['sent_without_delivery']],
            ['Notificações duplicadas', $report['duplicates']['notifications']],
            ['  envios a mais', $report['duplicates']['extra_sends']],
            ['  máximo de envios por notificação', $report['duplicates']['max_sends_per_notification']],
            ['  por jobs distintos (race)', $report['duplicates']['from_distinct_jobs']],
            ['  só por retry do mesmo job', $report['duplicates']['from_retry_only']],
            ['Pares de envios sobrepostos', $report['duplicates']['overlapping_pairs']],
            ['  entre workers diferentes', $report['duplicates']['overlapping_pairs_across_workers']],
            ['Envios consecutivos de jobs distintos', $report['consecutive_sends']['distinct_job_pairs']],
            ...collect($report['consecutive_sends']['distinct_job_pairs_by_gap'])
                ->map(fn (int $count, string $bucket): array => ["  intervalo {$bucket}", $count])
                ->values()->all(),
            ['Envios consecutivos do mesmo job (retry)', $report['consecutive_sends']['same_job_pairs']],
            ['Primeiro início', $report['timing']['first_started_at'] ?? '-'],
            ['Último fim', $report['timing']['last_finished_at'] ?? '-'],
            ['Duração (ms)', $report['timing']['duration_ms'] ?? '-'],
            ['Latência min/média/max (ms)', implode(' / ', array_map(
                fn ($value) => $value ?? '-',
                [$report['timing']['latency_ms']['min'], $report['timing']['latency_ms']['avg'], $report['timing']['latency_ms']['max']],
            ))],
        ]);

        $this->newLine();
        foreach ($checks as $check) {
            $this->components->twoColumnDetail(
                $check['check'],
                ($check['ok'] ? '<fg=green>OK</>' : '<fg=red>FALHOU</>')." ({$check['detail']})",
            );
        }

        $this->newLine();
        $passed
            ? $this->components->info('Conferência OK.')
            : $this->components->error('Conferência FALHOU: não use estes números sem investigar.');
    }
}
