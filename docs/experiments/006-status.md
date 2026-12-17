# Experimento #006 — Estado atual (arquivo de retomada)

Arquivo de trabalho para retomar o experimento. Não é o documento final do #006.

Última atualização: 16/12/2026.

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

### EC2

Mesmo fluxo, com três diferenças:
- um único `.env`;
- `php artisan config:cache` depois de editar o `.env`;
- os 4 workers gerenciados pelo Supervisor (ainda a configurar, no passo 6).

O `lab:report` deve ser salvo com `--json` para arquivamento.

## 4. Regras aprendidas

- **Nunca usar `config:cache` localmente.** O cache é um arquivo único (`bootstrap/cache/config.php`) e faria o Laragon usar a configuração do lab.
- **O servidor web e os workers precisam usar o mesmo banco.** O `lab:prepare-run` confere isso no primeiro POST.
- **No Git Bash, `php` é um apelido para `winpty php.exe`.** Com `&`, o `winpty` fica suspenso e a saída se perde. Em segundo plano, usar `php.exe`.
- **Ao trocar a estratégia ou o `run_id`, reiniciar os workers.** Eles leem a configuração só ao iniciar.
- **Rodar o `lab:report` antes do `lab:reset`.** O reset apaga as notificações da rodada. Os envios ficam.
- **A rodada só vale se "Workers distintos (PID)" for maior que 1 e a conferência fechar.**

## 5. Resultados locais até agora

| Rodada | Situação | Workers | Envios | Duplicatas | Conferência |
|---|---|---|---|---|---|
| `006-local-C-adjacent-r1` | Válida | 2 | 10 | 0 | OK |

- Latência dessa rodada: mínima 119 ms, média 220,7 ms, máxima 284 ms.
- Essa rodada revelou um bug de exibição: o relatório imprimia a latência na ordem mínima/máxima/média com o rótulo mínima/média/máxima. Foi corrigido em `add398d`. Os outros números não foram afetados.
- Na versão C, as rejeições não deixam linha em `notification_deliveries`. As 20 rejeições dessa rodada foram deduzidas de 30 jobs e 10 envios.

## 6. Onde paramos

- **Agora:** passo 6, levar a branch `lab/realistic-race` para a EC2: publicar a branch, fazer o checkout na EC2, rodar a migration de `notification_deliveries`, configurar as variáveis do lab no `.env` e o Supervisor.
- **Depois:** passo 7, piloto B juntas com 10 pedidos. Em seguida, as 7 rodadas oficiais.
