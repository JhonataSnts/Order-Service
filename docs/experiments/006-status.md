# Experimento #006 — Estado atual (arquivo de retomada)

Arquivo de trabalho para retomar o experimento. Não é o documento final do #006.

Última atualização: 17/12/2026.

## Linha de chegada do projeto

O Order Service termina em três entregas. Depois delas, o projeto está concluído: um README com o mapa dos experimentos fecha o repositório. Voltar a ele depois é escolha, não obrigação.

| # | Entrega | O que demonstra |
|---|---|---|
| 1 | **#006 completo:** 3 rodadas locais, 7 na EC2, documento final e post 1 | Race condition real, sem `sleep`, medida |
| 2 | **Post 2:** `kill -9` durante o envio na versão C | At-most-once contra at-least-once: o custo da solução |
| 3 | **Notification Service mínimo:** chave de idempotência, timeout, retry e DLQ | Idempotência entre sistemas e falhas de comunicação |

A entrega 3 só começa com o escopo fechado e escrito.

**"Real o suficiente":** EC2, HTTP real, workers concorrentes, MySQL real e medição com microssegundos. O objetivo não é chegar o mais perto possível da produção, e sim perto o bastante para que os resultados signifiquem algo.

**Fora do escopo, de propósito:**
- mais de uma EC2 ou load balancer;
- Redis Cluster ou failover;
- Kafka ou RabbitMQ (a fila `database` basta);
- Kubernetes ou contêineres;
- stack de observabilidade (Prometheus, Grafana e similares).

**Sugestão em aberto, não decidida:** publicar um post sobre um experimento já concluído (por exemplo, o #004: "detectar um conflito não é resolvê-lo") enquanto o #006 termina.

## 1. Decisões em vigor

- **Instrumento congelado.** Não adicionar funcionalidades. Só executar e corrigir o que quebrar.
- **Plano reduzido para a EC2:** 7 rodadas, alternando B e C.
  - B juntas × 3
  - C juntas × 3
  - B espalhadas × 1
  - Latência 0 fica para depois.
- **Teste local encerrado (16/12) só com C juntas.** As rodadas locais B juntas e B espalhadas foram canceladas: a rodada C já validou o caminho principal (servidor, banco, fila, workers concorrentes, relatório e microssegundos no MySQL). **Os números locais não entram nos resultados.**
- **Piloto na EC2 (passo 7):** B juntas, 10 pedidos. Valida a versão B com workers reais e as métricas de duplicata antes das 7 rodadas oficiais. **Os números do piloto não entram nos resultados.**
- **Risco aceito:** a distância "espalhadas" não passa por nenhuma rodada de validação. A primeira execução real dela é a rodada oficial B espalhadas. Se falhar, essa rodada é refeita.

## 2. Commits da branch `lab/realistic-race`

| Commit | Descrição |
|---|---|
| `ef2ed34` | Tabela `notification_deliveries` (DATETIME(6), sem UNIQUE e sem FK) e teste de precisão no MySQL |
| `cd929de` | Proteção global da suíte: recusa recriar bancos que não sejam SQLite em memória ou `*_test` |
| `98e8695` | Estratégias `claim_then_send` (C, padrão) e `read_then_write` (B), provedor simulado com latência de 100 a 300 ms |
| `9b6093a` | Comandos `lab:reset`, `lab:prepare-run` e `lab:report` |
| `a5a64ab` | `lab:prepare-run` detecta servidor web usando outro banco ou outra fila |
| `747dd35` | Relatório mostra o intervalo entre envios consecutivos (segunda janela da versão B) |
| `add398d` | Correção: latência do relatório exibida na ordem mínima/média/máxima |

## 3. Procedimento de cada rodada

### Local (Windows, Git Bash)

Configuração em `.env.lab006` (banco `order_service_lab_006`). O `.env` padrão não é alterado.

```sh
# Terminal A, aberto durante toda a sessão
php artisan serve --env=lab006 --port=8006

# Terminal B: editar NOTIFICATION_STRATEGY e LAB_RUN_ID no .env.lab006 (sem config:cache)
php artisan lab:reset --env=lab006
php artisan lab:prepare-run --env=lab006 --run=<RUN> --strategy=<ESTRATEGIA> --spacing=<adjacent|spread> --orders=10 --url=http://127.0.0.1:8006
php.exe artisan queue:work --env=lab006 --stop-when-empty & php.exe artisan queue:work --env=lab006 --stop-when-empty & wait
php artisan lab:report --env=lab006 --run=<RUN> --strategy=<ESTRATEGIA>
```

### EC2 (configurada em 16–17/12)

Estado da EC2: branch `lab/realistic-race` (commit `3f222fb`), migration de `notification_deliveries` aplicada (`datetime(6)` confirmado no SQL), backup do `.env` original em `.env.backup`, sem `composer install` (nenhuma dependência mudou).

Variáveis acrescentadas ao `.env`: `NOTIFICATION_STRATEGY`, `LAB_RUN_ID`, `LAB_LATENCY_MIN_MS=100`, `LAB_LATENCY_MAX_MS=300`.

Convenção de `run_id`: `006-ec2-pilot-B-adjacent` para o piloto; `006-ec2-<B|C>-<adjacent|spread>-r<N>` para as rodadas oficiais.

Supervisor 4.2.5, arquivo `/etc/supervisor/conf.d/order-lab-worker.conf`: 4 processos `order-lab-worker_00..03`, `queue:work database --stop-when-empty`, `user=ubuntu`, `autostart=false`, `autorestart=unexpected`, `exitcodes=0`, `startsecs=0`, saída em `storage/logs/lab-worker.log` (10 MB × 3). Ao fim de cada rodada, os workers ficam `EXITED`.

```bash
# editar NOTIFICATION_STRATEGY e LAB_RUN_ID no .env
php artisan config:cache
php artisan lab:reset            # responder Yes (produção)
php artisan lab:prepare-run --run=<RUN> --strategy=<ESTRATEGIA> --spacing=<adjacent|spread> --orders=<N> --url=http://127.0.0.1
vmstat 1 <SEGUNDOS> > storage/logs/<RUN>.vmstat.log &
sudo supervisorctl start 'order-lab-worker:*'
sudo supervisorctl status; grep -c ' DONE' storage/logs/lab-worker.log; grep -c ' FAIL' storage/logs/lab-worker.log
php artisan lab:report --run=<RUN> --strategy=<ESTRATEGIA>
php artisan lab:report --run=<RUN> --strategy=<ESTRATEGIA> --json > storage/logs/<RUN>.report.json; echo "exit=$?"
```

O `lab-worker.log` acumula entre rodadas. Ele é `root:root` 644 (quem grava é o `supervisord`, como root), então `: >` como `ubuntu` dá `Permission denied`. Entre rodadas, arquivar e esvaziar com `sudo truncate`, que mantém dono e permissões:

```bash
cp storage/logs/lab-worker.log storage/logs/<RUN_ANTERIOR>.worker.log && sudo truncate -s 0 storage/logs/lab-worker.log && wc -l storage/logs/lab-worker.log
```

Linha de base de memória (16/12, antes do Supervisor e dos workers): 1905 MiB no total, 767 MiB em uso, 1138 MiB disponíveis, swap 0 de 1023 MiB.

## 4. Regras aprendidas

- **Nunca usar `config:cache` localmente.** O cache é um arquivo único (`bootstrap/cache/config.php`) e faria o Laragon usar a configuração do lab.
- **O servidor web e os workers precisam usar o mesmo banco.** O `lab:prepare-run` confere isso no primeiro POST.
- **No Git Bash, `php` é um apelido para `winpty php.exe`.** Com `&`, o `winpty` fica suspenso e a saída se perde. Em segundo plano, usar `php.exe`.
- **Ao trocar a estratégia ou o `run_id`, reiniciar os workers.** Eles leem a configuração só ao iniciar.
- **Rodar o `lab:report` antes do `lab:reset`.** O reset apaga as notificações da rodada. Os envios ficam.
- **A rodada só vale se "Workers distintos (PID)" for maior que 1 e a conferência fechar.**
- **Na EC2, não apagar o `laravel.log`.** O arquivo é `ubuntu:www-data` 664. Se for recriado pelo `www-data`, os workers (`ubuntu`) perdem a escrita e cada job falha ao logar. Para limpar: `: > storage/logs/laravel.log`.
- **No `--pretend` e no `lab:reset` em produção, o Laravel pede confirmação com `No` pré-selecionado.** Escolher `Yes` com a seta. Não criar o hábito de usar `--force` em migrations.
- **Limitação para o post 2:** com `--stop-when-empty`, um worker reiniciado após `kill -9` encontra o job morto ainda reservado (por 90 s), considera a fila vazia e encerra. Ninguém processa a reentrega. O post 2 vai precisar de workers contínuos.

## 5. Resultados locais até agora

| Rodada | Situação | Workers | Envios | Duplicatas | Conferência |
|---|---|---|---|---|---|
| `006-local-C-adjacent-r1` | Válida | 2 | 10 | 0 | OK |

- Latência dessa rodada: mínima 119 ms, média 220,7 ms, máxima 284 ms.
- Essa rodada revelou um bug de exibição: o relatório imprimia a latência na ordem mínima/máxima/média com o rótulo mínima/média/máxima. Foi corrigido em `add398d`. Os outros números não foram afetados.
- Na versão C, as rejeições não deixam linha em `notification_deliveries`. As 20 rejeições dessa rodada foram deduzidas de 30 jobs e 10 envios.

### Resultados oficiais na EC2 (t3.small, 4 workers, 200 pedidos)

| Rodada | Situação | Workers | Envios | Notif. duplicadas | Envios a mais | 3 / 2 / 1 envios | Gaps ≥ 0 | Duração | Conferência |
|---|---|---|---|---|---|---|---|---|---|
| `006-ec2-B-adjacent-r1` | Válida | 4 | 568 | 191 (95,5%) | 368 de 400 | 177 / 14 / 9 | 5 de 368 | 34,7 s | OK |
| `006-ec2-C-adjacent-r1` | Válida | 4 | 200 | 0 | 0 | 0 / 0 / 200 | — | 14,7 s | OK |
| `006-ec2-B-adjacent-r2` | Válida | 4 | 571 | 192 (96%) | 371 de 400 | 179 / 13 / 8 | 4 de 371 | 34,5 s | OK |
| `006-ec2-C-adjacent-r2` | Válida | 4 | 200 | 0 | 0 | 0 / 0 / 200 | — | 14,7 s | OK |
| `006-ec2-B-adjacent-r3` | Válida | 4 | 571 | 196 (98%) | 371 de 400 | 175 / 21 / 4 | 10 de 371 | 33,8 s | OK |

**Dados brutos:** os 18 arquivos (piloto e 5 rodadas × `.report.json`, `.vmstat.log`, `.worker.log`) foram copiados por `scp` para `docs/experiments/006-data/` em 18/12. Os 6 JSONs foram conferidos localmente: `passed=true` em todos e números iguais às tabelas. Nenhum segredo aparente.

**Faixas finais.** B (3 rodadas): 568 a 571 envios, 95,5% a 98% das notificações duplicadas, 368 a 371 envios a mais, 33,8 a 34,7 s. C (2 rodadas): 200 envios, 0 duplicatas, 14,7 s.

- **`006-ec2-B-adjacent-r1` (17/12, 19:43 UTC):**
  - 600 `DONE` e 0 `FAIL`; 191 duplicatas por race e 0 por retry.
  - Latência: mínima 100 ms, média 204,6 ms, máxima 300 ms.
  - Pares sobrepostos: 528. `CPUCreditBalance` antes da rodada: 361,58.
  - Notificações com 1 envio: 21, 35, 42, 53, 123, 132, 161, 199 e 201. Estão espalhadas pela fila.
  - Gaps ≥ 0: notificações 13 (17,696 ms), 62 (16,956), 69 (10,857), 145 (6,436) e 203 (9,305), todos entre workers diferentes e com `attempt` 1. Também estão espalhados.
  - Previsões:
    - Usuário: as 9 notificações com 1 envio estariam no fim da fila. Errou: só a 199 e a 201 estão perto do fim.
    - Mentor: estariam espalhadas, talvez com a 13. Acertou o espalhamento e errou a 13, que teve um gap positivo.
    - Sem previsão registrada para duplicatas e duração. A estimativa de duração do mentor era de ~35 s.
  - Arquivos: `storage/logs/006-ec2-B-adjacent-r1.{report.json,vmstat.log,worker.log}` (`vmstat -t`, com hora; 1204 linhas no log dos workers = 600 × 2 + 4 aberturas).
- **`006-ec2-C-adjacent-r1` (18/12, 03:07 UTC):**
  - 600 `DONE` e 0 `FAIL`. 200 envios e 400 rejeições, deduzidas de 600 − 200, porque na C as rejeições não deixam linha.
  - Latência: mínima 100 ms, média 199 ms, máxima 300 ms.
  - `CPUCreditBalance` antes da rodada: 532,96 às 03:05 UTC. O ponto foi lido depois, durante o preparo da rodada 3; o CloudWatch publica com atraso de alguns minutos.
  - Previsão do usuário, registrada antes: 200 envios, 0 duplicatas, ~12 s. Acertou envios e duplicatas; a duração real foi de 14,7 s. A estimativa do mentor era de ~13 s.
  - Fator de overhead, isto é, duração ÷ (envios × latência média ÷ 4): C = 14,69 ÷ 9,95 ≈ 1,48; B (r1) = 34,74 ÷ 29,05 ≈ 1,20. A C tem overhead relativo maior. Ainda não há explicação; ver se o padrão se repete nas próximas rodadas C.
  - Análise pendente para depois das 7 rodadas: o tempo dos jobs rejeitados nos `.worker.log` da C.
- **`006-ec2-B-adjacent-r2` (18/12, 03:15 UTC):**
  - 600 `DONE` e 0 `FAIL`; 192 duplicatas por race e 0 por retry. Pares sobrepostos: 534.
  - Latência: mínima 100 ms, média 200 ms, máxima 300 ms. Fator de overhead: 34,54 ÷ 28,55 ≈ 1,21, quase igual ao da r1.
  - Gaps ≥ 0: 4, todos entre workers diferentes e com `attempt` 1: notificações 428 (15,963 ms), 445 (16,327), 477 (17,652) e 523 (22,374).
  - Nas rodadas B r1 e r2 juntas, os 9 gaps positivos ficam entre 6,4 e 22,4 ms, e 6 deles entre 16 e 18 ms. O agrupamento sugere um mecanismo sistemático (duração das escritas?), mais do que pausas aleatórias de CPU. É só observação, não conclusão.
  - Notificações com 1 envio: 431, 531, 533, 535, 546, 548, 557 e 586. Seis das oito estão entre 531 e 557, um agrupamento que a r1 não teve. Pode ser acaso, já que são só 8 pontos. Observar na B r3.
  - `CPUCreditBalance`: ~530 (estimado a partir de 532,96 às 03:05).
  - Sem previsão registrada.
- **`006-ec2-C-adjacent-r2` (18/12, 03:33 UTC):**
  - 600 `DONE` e 0 `FAIL`; 200 envios, 400 rejeições e 0 duplicatas.
  - Latência: mínima 100 ms, média 200,6 ms, máxima 297 ms.
  - `CPUCreditBalance`: 536,33 no ponto de 03:15 UTC (o período de 03:15 a 03:20 inclui a B r2).
  - Fator de overhead: 14,74 ÷ 10,03 ≈ 1,47. **Repetiu a C r1 (1,48)**: o overhead maior da C é da versão, não acaso. A análise do tempo dos jobs rejeitados nos `.worker.log` passa a ser importante.
- **`006-ec2-B-adjacent-r3` (18/12, 03:43 UTC), a última rodada:**
  - 600 `DONE` e 0 `FAIL`; 196 duplicatas por race e 0 por retry. Pares sobrepostos: 527.
  - Latência: mínima 100 ms, média 197,9 ms, máxima 300 ms. Fator de overhead: 33,80 ÷ 28,25 ≈ 1,20.
  - Gaps ≥ 0: 10 (1 de 0 a 1 ms, 5 de 1 a 10 ms e 4 de 10 a 100 ms). É o dobro das outras B, e aparece pela primeira vez um gap abaixo de 1 ms.
  - `CPUCreditBalance`: 541,64 no ponto de 03:30 UTC.
  - Mesmo total de envios da r2 (571) com distribuição diferente: mais notificações com 2 envios (21) e menos com 1 (4).
- **Para o post (decidido em conversa, 18/12):** narrativa pessoal, "voltei ao projeto, a solução ruim de antes e a de agora, medidas numa EC2".
  - Base no Git: `0e8cfe1` (novembro) checava o `status` em memória e seguia, o padrão "ler e depois agir". `fead8d5` (24/11) passou ao `UPDATE` condicional.
  - Ajuste de honestidade: a versão B da EC2 foi recriada de propósito para medir o padrão antigo; não é o código literal de novembro.

## 6. Onde paramos

- **Passo 6 concluído** (EC2 configurada, ver seção 3).
- **Passo 7 concluído: piloto `006-ec2-pilot-B-adjacent`** (B juntas, 10 pedidos, 4 workers). Passou nos 3 critérios.
  - `lab:reset` apagou o pedido da validação de 13/12.
  - `lab:prepare-run`: 30 jobs, `adjacent`, fila começando em `2, 2, 2, 3, 3, 3…`. Isso confirma que o `DELETE` preservou o `AUTO_INCREMENT` e que o Nginx com PHP-FPM gravou no mesmo banco e na mesma fila.
  - Workers rodaram: 4 × `EXITED`, 30 `DONE`, 0 `FAIL`. `vmstat` salvo em `storage/logs/006-ec2-pilot-B-adjacent.vmstat.log`.
  - **Previsão do usuário (registrada antes do relatório, 17/12):** de 8 a 10 notificações duplicadas e de 12 a 20 envios a mais.
    - Notificação 2: os 3 workers leem `pending` juntos, então os 3 enviam.
    - Notificação 3: ~75% de chance de duplicar (o D só rejeita a 2ª cópia se for o mais rápido dos 4) e ~50% de ter 3 envios (o D fora dos 2 mais rápidos).
    - Notificações seguintes: os workers se dessincronizam, um fica livre a cada ~50 ms, e as 3 cópias são pegas dentro da janela de 100 a 300 ms do primeiro envio.
  - **Resultado (17/12; não entra nos resultados):** 4 workers e conferência OK. 27 envios: 9 notificações duplicadas, 17 envios a mais, todas por jobs distintos e 0 por retry. A previsão acertou as duas faixas. JSON salvo em `storage/logs/006-ec2-pilot-B-adjacent.report.json`.
    - 8 notificações tiveram 3 envios, todos sobrepostos entre si (24 pares).
    - A notificação 3 teve 1 envio só: foi o caso de 1 em 4 da previsão (o worker da 1ª cópia foi o mais rápido).
    - A notificação 11, a última da fila, teve 2 envios sem sobreposição: o 2º começou 10,093 ms depois de o 1º terminar (PIDs 2539 → 2541, `attempt` 1 nos dois).
  - **Limitação do instrumento, aprendida no piloto:** um `gap_ms` positivo não separa duas causas, porque o horário da leitura do status não é gravado.
    - Causa (a): a leitura caiu na segunda janela, entre o `finished_at` do primeiro envio e o `UPDATE` para `sent`, que inclui o `INSERT` do envio.
    - Causa (b): a leitura caiu durante o primeiro envio, mas o processo ficou sem CPU por mais de 10 ms antes de gravar o `started_at`.
    - O instrumento continua congelado: isso entra como limitação no documento final.
- **Coleta encerrada em 18/12.** 5 rodadas oficiais válidas, dados em `docs/experiments/006-data/`.
  - **Próximos passos (locais, sem EC2):**
    1. Análise do tempo dos jobs rejeitados nos `.worker.log` da C (o overhead de 1,47–1,48).
    2. Documento final do #006, corrigindo também "3 rodadas locais" na tabela da linha de chegada.
    3. Post 1.
  - A EC2 fica com `.env` e cache da última rodada (`read_then_write`, `006-ec2-B-adjacent-r3`); não há nada a restaurar para o #006. O backup original está em `.env.backup`.
- **Passo 8 (histórico): rodadas oficiais. Rodadas 1 a 4 (`B-adjacent-r1`, `C-adjacent-r1`, `B-adjacent-r2`, `C-adjacent-r2`) concluídas e válidas** (resultados na seção 5). Próxima: `006-ec2-B-adjacent-r3`, a última.
  - **Decisão do usuário (18/12): encerrar a coleta depois da B r3, com 3 B adjacentes e 2 C adjacentes.**
    - C r3 cortada: as duas C deram 0 duplicatas e a mesma duração.
    - B espalhadas cortada: vira trabalho futuro, em uma frase do documento final. O risco aceito na seção 1 deixa de existir, porque a rodada não acontece.
    - Motivo: o resultado central já se repetiu e é suficiente para o post. A decisão respeita a linha de chegada.
  - Decidido: `vmstat -t 1 90` em todas as rodadas oficiais, iniciado na mesma linha do `supervisorctl start` (`vmstat … & sudo supervisorctl start 'order-lab-worker:*'`).
  - Feito na EC2 (17/12):
    - `LAB_RUN_ID=006-ec2-B-adjacent-r1` no `.env`, `NOTIFICATION_STRATEGY=read_then_write` e `config:cache`.
    - `lab:reset`: 10 pedidos, 30 itens e 10 notificações apagados; `notification_deliveries` preservada com 27 linhas, todas do piloto.
    - Log dos workers do piloto arquivado em `storage/logs/006-ec2-pilot-B-adjacent.worker.log`; `lab-worker.log` zerado com `sudo truncate`.
  - A instância foi desligada na noite de 17/12 e religada às 19:29:41, com MySQL, Nginx, PHP-FPM 8.4 e Supervisor rodando. Depois do boot, os workers aparecem como `STOPPED  Not started` (equivale a parados).
  - `lab:prepare-run` feito: 600 jobs, `adjacent`, fila começando em `12, 12, 12, 13…`. O `AUTO_INCREMENT` sobreviveu ao restart do MySQL.
  - Instância: `t3.small` (2 vCPUs), crédito `standard`. `CPUCreditBalance` de 361,58 às 19:30 UTC, antes da rodada 1. Com o modo `standard`, a CPU seria limitada a 20% por vCPU se o saldo zerasse; anotar o saldo antes de cada rodada.
  - Ao retomar, conferir antes se a sessão SSH nova tem o mesmo estado: `grep -E '^(NOTIFICATION_STRATEGY|LAB_RUN_ID)=' .env` e `sudo supervisorctl status` (os 4 em `EXITED`).
