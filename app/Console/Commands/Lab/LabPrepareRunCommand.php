<?php

namespace App\Console\Commands\Lab;

use App\Jobs\SendOrderNotification;
use App\Models\NotificationDelivery;
use App\Models\SentNotification;
use App\Services\Notifications\NotificationSendingStrategy;
use App\Support\Lab\LabQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Experimento #006: prepara uma rodada com os workers parados.
 *
 * Cria os pedidos por HTTP (cada POST enfileira o job original) e despacha as
 * cópias que simulam o reenvio pelo produtor. A fila database entrega em ordem
 * de id, então a ordem de inserção define a distância entre duplicatas:
 *
 * - adjacent: cópias logo após o POST de cada pedido (N, N, N, N+1, N+1, N+1...);
 * - spread: todos os POSTs primeiro, depois as cópias em passadas completas
 *   (N, N+1... | N, N+1... | N, N+1...).
 *
 * Exige --run e --strategy iguais à configuração carregada: o comando roda
 * com a mesma configuração que os workers vão ler ao iniciar.
 */
class LabPrepareRunCommand extends Command
{
    protected $signature = 'lab:prepare-run
        {--run= : Deve ser igual a LAB_RUN_ID}
        {--strategy= : Deve ser igual à estratégia efetiva (NOTIFICATION_STRATEGY)}
        {--spacing= : adjacent ou spread}
        {--orders=200 : Pedidos criados por HTTP}
        {--copies=2 : Cópias extras por notificação}
        {--url=http://127.0.0.1 : Base da API}';

    protected $description = 'Experimento #006: cria pedidos por HTTP e enfileira duplicatas na ordem escolhida';

    /**
     * Payload do README: 530,00 em três itens.
     */
    private const ORDER_PAYLOAD = [
        'customer_id' => 1,
        'items' => [
            ['product_id' => 101, 'quantity' => 2],
            ['product_id' => 205, 'quantity' => 3],
            ['product_id' => 310, 'quantity' => 1],
        ],
    ];

    public function handle(): int
    {
        $run = (string) $this->option('run');
        $spacing = (string) $this->option('spacing');
        $orders = filter_var($this->option('orders'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $copies = filter_var($this->option('copies'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $url = rtrim((string) $this->option('url'), '/').'/api/orders';

        $problems = $this->configurationProblems($run, (string) $this->option('strategy'), $spacing, $orders, $copies);

        if ($problems === []) {
            $problems = $this->statePreconditions($run);
        }

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->components->error($problem);
            }

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Banco', DB::connection()->getDatabaseName());
        $this->components->twoColumnDetail('Run', $run);
        $this->components->twoColumnDetail('Estratégia', (string) $this->option('strategy'));
        $this->components->twoColumnDetail('Latência', config('lab.latency_ms.min').'–'.config('lab.latency_ms.max').' ms');
        $this->components->twoColumnDetail('Distância', $spacing);
        $this->components->twoColumnDetail('Pedidos × jobs por notificação', "{$orders} × ".($copies + 1));
        $this->components->twoColumnDetail('Configuração em cache', app()->configurationIsCached() ? 'sim' : 'não');

        $notifications = [];

        for ($i = 1; $i <= $orders; $i++) {
            $response = Http::acceptJson()->timeout(10)->post($url, self::ORDER_PAYLOAD);

            if ($response->status() !== 201) {
                $this->components->error(
                    "Pedido {$i}: HTTP {$response->status()} em {$url}. ".mb_substr($response->body(), 0, 300)
                    .' Estado parcial: rode lab:reset antes de tentar de novo.'
                );

                return self::FAILURE;
            }

            $notification = SentNotification::where('order_id', $response->json('order_id'))->first();

            if ($i === 1 && ($problem = $this->serverMismatch($notification, $response->json('order_id'), $url)) !== null) {
                $this->components->error($problem);

                return self::FAILURE;
            }

            if ($notification === null) {
                $this->components->error(
                    "Pedido {$i}: a API respondeu order_id {$response->json('order_id')}, sem notificação no banco "
                    .DB::connection()->getDatabaseName().'. Rode lab:reset e investigue.'
                );

                return self::FAILURE;
            }

            $notifications[] = $notification;

            if ($spacing === LabQueue::ADJACENT) {
                $this->enqueueCopies($notification, $copies);
            }
        }

        if ($spacing === LabQueue::SPREAD) {
            for ($pass = 1; $pass <= $copies; $pass++) {
                foreach ($notifications as $notification) {
                    $this->enqueueCopies($notification, 1);
                }
            }
        }

        return $this->verifyQueue($orders, $copies, $spacing);
    }

    /**
     * @return list<string>
     */
    private function configurationProblems(string $run, string $strategy, string $spacing, int|false $orders, int|false $copies): array
    {
        $problems = [];

        if ($run === '' || $run === 'unset') {
            $problems[] = 'Informe --run com o mesmo valor de LAB_RUN_ID.';
        } elseif ($run !== config('lab.run_id')) {
            $problems[] = "--run={$run}, mas a configuração carregada tem LAB_RUN_ID=".config('lab.run_id')
                .'. Atualize o .env e rode config:cache.';
        }

        try {
            $effective = app(NotificationSendingStrategy::class)->name();
        } catch (Throwable $exception) {
            $effective = null;
            $problems[] = $exception->getMessage();
        }

        if ($effective !== null && $strategy !== $effective) {
            $problems[] = "--strategy={$strategy}, mas a estratégia efetiva é {$effective}."
                .' Atualize o .env e rode config:cache.';
        }

        if (! in_array($spacing, [LabQueue::ADJACENT, LabQueue::SPREAD], true)) {
            $problems[] = '--spacing deve ser adjacent ou spread.';
        }

        if ($orders === false || $copies === false) {
            $problems[] = '--orders deve ser inteiro ≥ 1 e --copies inteiro ≥ 0.';
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function statePreconditions(string $run): array
    {
        $problems = [];

        foreach (['orders', 'sent_notifications', 'jobs', 'failed_jobs'] as $table) {
            if (($count = DB::table($table)->count()) > 0) {
                $problems[] = "{$table} tem {$count} linha(s). Rode lab:reset.";
            }
        }

        if (($existing = NotificationDelivery::where('run_id', $run)->count()) > 0) {
            $problems[] = "Já existem {$existing} envio(s) com run_id {$run}. Use outro LAB_RUN_ID.";
        }

        return $problems;
    }

    /**
     * O servidor HTTP e este comando precisam usar o mesmo banco e a mesma
     * fila. Como a preparação exige um banco limpo, o primeiro pedido só pode
     * estar aqui se foi o servidor que o gravou aqui. Também não pode haver
     * mais de um pedido nem job além do original.
     */
    private function serverMismatch(?SentNotification $notification, mixed $orderId, string $url): ?string
    {
        $database = DB::connection()->getDatabaseName();

        if ($notification === null || DB::table('orders')->count() !== 1) {
            return "A API em {$url} criou o pedido {$orderId}, mas o banco deste comando ({$database}) "
                .'tem '.DB::table('orders')->count().' pedido(s) e nenhuma notificação correspondente. '
                .'O servidor web provavelmente usa outro banco: ele precisa ler o mesmo arquivo de ambiente '
                .'deste comando. Rode lab:reset e confira o servidor antes de tentar de novo.';
        }

        if (($jobs = DB::table('jobs')->count()) !== 1) {
            return "O pedido {$orderId} está no banco {$database}, mas a fila deste banco tem {$jobs} job(s) "
                .'em vez do job original. O servidor web provavelmente usa outra QUEUE_CONNECTION '
                .'(por exemplo sync, que executa o job durante a requisição). Rode lab:reset e confira.';
        }

        return null;
    }

    private function enqueueCopies(SentNotification $notification, int $copies): void
    {
        for ($copy = 1; $copy <= $copies; $copy++) {
            Bus::dispatch(new SendOrderNotification($notification));
        }
    }

    /**
     * Um worker rodando durante a preparação consumiria jobs e quebraria a
     * contagem; a reserva ou a falta de jobs aparece aqui.
     */
    private function verifyQueue(int $orders, int $copies, string $spacing): int
    {
        $ids = LabQueue::notificationIdsInDeliveryOrder();
        $expectedJobs = $orders * ($copies + 1);
        $reserved = DB::table('jobs')->whereNotNull('reserved_at')->count();
        $detected = LabQueue::spacingOf($ids);
        // Com um único pedido, juntas e espalhadas geram a mesma fila.
        $expectedSpacing = match (true) {
            $copies === 0 => 'single',
            $orders === 1 => LabQueue::ADJACENT,
            default => $spacing,
        };

        $this->components->twoColumnDetail('Jobs na fila', count($ids)." (esperado {$expectedJobs})");
        $this->components->twoColumnDetail('Jobs reservados', (string) $reserved);
        $this->components->twoColumnDetail('Distância detectada', $detected);
        $this->components->twoColumnDetail('Início da fila (notification_id)', implode(', ', array_slice($ids, 0, 9)));

        if (count($ids) !== $expectedJobs || $reserved > 0 || $detected !== $expectedSpacing) {
            $this->components->error('A fila não corresponde ao planejado. Algum worker estava rodando? Rode lab:reset.');

            return self::FAILURE;
        }

        $this->components->info('Rodada preparada. Inicie os workers.');

        return self::SUCCESS;
    }
}
