# Experimento #005 — Redis Distributed Lock com Laravel

## 1. Objetivo

Investigar o funcionamento de locks distribuídos utilizando Redis em uma aplicação Laravel com processamento assíncrono de notificações.

O experimento busca verificar:

- Como dois processos disputam a aquisição do mesmo lock.
- O comportamento quando um lock expira antes do término do processamento.
- A proteção contra a liberação de um lock pertencente a outro processo.
- Como dois workers Laravel coordenam o processamento de uma mesma notificação.
- O comportamento do reenfileiramento quando um worker encontra o lock ocupado.
- Como evitar processamento desnecessário de notificações já enviadas.

Também buscamos comparar o Redis Lock com as estratégias de concorrência estudadas nos experimentos anteriores.

## 2. Ambiente

- Aplicação: Order Service, desenvolvido em Laravel.
- Laravel: 13.38.0.
- PHP: 8.4.
- Redis Server: 5.0.14.1, executado localmente pelo Laragon.
- Cliente PHP para Redis: Predis 3.8.0.
- Banco de dados: MySQL 8.0.30 com InnoDB.
- Banco experimental: `order_service_race_lab`.
- Ambiente Laravel: `race`.
- Driver da fila: `database`.
- Armazenamento dos locks: Redis.
- Job utilizado: `App\Jobs\SendOrderNotification`.
- Registro experimental: notificação `id = 1`.
- Branch: `lab/redis-locking`.
- Data dos testes: 06 e 07/12/2026, conforme os horários registrados pelo Laravel.

A comunicação entre Laravel e Redis foi validada por meio de um comando Tinker, que retornou `PONG`.

A dependência Predis foi registrada no commit `d7c9b48`.

## 3. Implementação experimental

O método `handle()` do Job `SendOrderNotification` foi modificado para utilizar um lock Redis identificado pelo ID da notificação.

A implementação utiliza:

```php
$lock = Cache::store('redis')
    ->lock("race-lab:notification:{$notificationId}", 30);
```

O lock possui validade configurada de 30 segundos.

Quando um worker não consegue adquiri-lo, registra o evento e solicita o reenfileiramento do Job:

```php
$this->release(15);
```

Quando consegue adquirir o lock, o worker entra na região crítica e executa o processamento.

A implementação mantém o `UPDATE` condicional no MySQL, atualizando a notificação somente quando seu status é `pending` ou `failed`.

A liberação normal do lock ocorre dentro de um bloco `finally`, mesmo quando há um retorno antecipado ou uma exceção durante o processamento.

Para simular operações demoradas, foi utilizado `sleep(10)`, exclusivamente no laboratório.

Posteriormente, foi adicionada uma otimização: após adquirir o lock, o worker consulta o status atual da notificação. Caso ela já esteja processada, registra o evento e encerra sem executar o `sleep(10)`.

A implementação foi preservada no commit `ba10ba1`.

O uso do Redis Lock não substitui a atualização condicional do MySQL e não garante, isoladamente, processamento exatamente uma vez ou entrega externa de notificações.


## 4. Experimentos manuais com Redis Lock

Antes de integrar os locks ao Job Laravel, foram realizados testes isolados utilizando o Laravel Tinker e dois ou três processos independentes.

O objetivo foi compreender o funcionamento dos locks antes de aplicá-los ao processamento assíncrono de notificações.

### 4.1. Teste 1 — Disputa pela mesma chave

Foi utilizada a chave Redis:

`race-lab:notification:1`

O Processo A adquiriu um lock com validade de 30 segundos e executou um `sleep(20)` para simular um processamento demorado.

Enquanto o Processo A mantinha o lock, o Processo B tentou adquirir a mesma chave.

Resultados observados:

- Processo A: `LOCK ADQUIRIDO`.
- Processo B: `LOCK OCUPADO`.

Após o Processo A finalizar e liberar o lock, o comando do Processo B foi executado novamente.

Dessa vez, o resultado foi:

`B: LOCK ADQUIRIDO`

**Interpretação:**

O teste demonstrou que dois processos independentes não conseguiram adquirir simultaneamente a mesma chave enquanto o primeiro lock estava válido.

Após a liberação, outro processo conseguiu adquirir a chave.

O segundo processo utilizou uma tentativa imediata, sem aguardar a liberação do lock.

### 4.2. Teste 2 — Expiração antecipada do lock

Foi utilizada a chave:

`race-lab:expiry:notification:1`

O Processo A adquiriu um lock com validade de 5 segundos, mas permaneceu trabalhando por 15 segundos.

O Processo B tentou adquirir a mesma chave após o prazo de expiração.

**Evidências observadas — 06/12/2026**

| Horário | Evento |
|---|---|
| 22:10:47 | Processo A adquiriu o lock |
| Aproximadamente 22:10:52 | Prazo de validade do lock A terminou |
| 22:10:59 | Processo B adquiriu a mesma chave |
| 22:11:02 | Processo A finalizou |

O Processo B adquiriu o lock aproximadamente três segundos antes de o Processo A terminar seu processamento.

**Interpretação:**

O teste demonstrou que um lock pode expirar antes do término da operação protegida.

Após a expiração, outro processo pode adquirir a mesma chave, mesmo que o primeiro continue executando código.

Portanto, o TTL de um Redis Lock não garante, isoladamente, exclusão mútua durante toda a execução quando o processamento ultrapassa sua validade.

O teste não executou uma entrega externa de notificação nem demonstrou efeitos externos duplicados.

### 4.3. Teste 3 — Proteção de propriedade do lock

Foi utilizada a chave:

`race-lab:owner:notification:1`

O objetivo foi investigar o que acontece quando um processo termina depois de seu lock expirar e outro processo já adquiriu a mesma chave.

A configuração foi:

- Processo A: lock com TTL de 5 segundos e `sleep(15)`.
- Processo B: tentativa após a expiração do lock A, com TTL de 60 segundos e `sleep(30)`.
- Processo C: tentativa de adquirir a mesma chave após a conclusão de A, enquanto B ainda estava trabalhando.

**Evidências observadas — 06/12/2026**

| Horário | Evento |
|---|---|
| 22:17:51 | Processo A adquiriu o lock |
| Aproximadamente 22:17:56 | Lock A expirou |
| 22:18:04 | Processo B adquiriu a mesma chave |
| 22:18:06 | Processo A finalizou |
| Após a conclusão de A | Processo C recebeu `OCUPADO` |
| 22:18:34 | Processo B finalizou |

**Interpretação:**

O Processo A terminou depois de o Processo B adquirir a mesma chave.

Mesmo assim, o Processo C não conseguiu adquirir o lock enquanto B ainda estava trabalhando.

O comportamento observado é consistente com a proteção de propriedade dos locks implementada pelo Laravel, que utiliza identificadores de proprietário para evitar que a liberação normal de um lock antigo remova o lock de outro processo.

Entretanto, o teste não demonstra que a expiração do lock impede a execução simultânea de operações de negócio.

### 4.4. Conclusão dos testes manuais

Os três testes permitiram observar:

1. A aquisição exclusiva de uma chave durante a validade do lock.
2. A possibilidade de outro processo adquirir a chave após a expiração, mesmo com o processo original ainda trabalhando.
3. Um comportamento consistente com a proteção contra liberação de locks pertencentes a outro processo.

Esses resultados mostram que os Redis Locks são úteis para coordenação entre processos, mas possuem limites importantes.

A validade do lock, a duração do processamento e a proteção das operações de negócio precisam ser consideradas em conjunto.

Os testes foram executados em ambiente local e não representam uma avaliação completa de confiabilidade em sistemas distribuídos.


## 5. Experimento com dois workers Laravel

### 5.1. Objetivo

Investigar como dois workers Laravel se comportam quando tentam processar a mesma notificação utilizando Redis Lock e fila `database`.

O objetivo foi verificar se:

- Apenas um worker consegue adquirir o lock por vez.
- O worker que encontra o lock ocupado solicita o reenfileiramento.
- A atualização condicional do MySQL continua protegendo o estado da notificação.
- O Job reenfileirado consegue ser executado posteriormente.

### 5.2. Primeiro teste — Execução sem sobreposição do lock

Inicialmente, foram criados dois Jobs para a notificação `id = 1`, identificados pelos IDs `16` e `17`.

Os workers foram iniciados manualmente em dois terminais.

**Evidências observadas — 06/12/2026**

| Horário | Evento |
|---|---|
| 23:37:08 | Job #16 adquiriu o lock — PID 11008 |
| 23:37:18 | Job #16 atualizou uma linha |
| 23:37:18 | Job #16 liberou o lock |
| 23:37:19 | Job #17 adquiriu o lock — PID 11092 |
| 23:37:29 | Job #17 atualizou zero linhas e liberou o lock |

O segundo worker começou depois que o primeiro já havia liberado o lock.

Portanto, esse teste não reproduziu uma disputa simultânea pela aquisição do Redis Lock.

Entretanto, demonstrou que a atualização condicional do MySQL impediu que a notificação já marcada como `sent` fosse atualizada novamente.

### 5.3. Segundo teste — Concorrência entre dois workers

A notificação foi restaurada para `status = pending` e `sent_at = NULL`.

Foram criados dois novos Jobs, identificados pelos IDs `18` e `19`, apontando para a mesma notificação.

Os workers foram iniciados em terminais separados utilizando:

```bash
php artisan --env=race queue:work database --once -v
```

Dessa vez, o segundo worker foi iniciado enquanto o primeiro ainda estava executando o processamento simulado.

**Evidências observadas — 06/12/2026**

| Horário | Evento |
|---|---|
| 23:44:22 | Worker A — PID 19872 — adquiriu o lock |
| 23:44:25 | Worker B — PID 15840 — encontrou o lock ocupado |
| 23:44:32 | Worker A realizou o UPDATE, com `updated_rows = 1` |
| 23:44:32 | Worker A liberou o lock, com `released = true` |

O segundo worker iniciou aproximadamente três segundos depois do primeiro.

Como o Worker A ainda mantinha o lock, o Worker B não conseguiu adquiri-lo.

O código do Worker B executou `$this->release(15)` para solicitar o reenfileiramento do Job.

O Worker A concluiu a atualização da notificação no MySQL e liberou normalmente o Redis Lock.

### 5.4. Verificação do reenfileiramento

Após a execução dos dois workers, foi consultada a tabela `jobs`.

O MySQL apresentou um Job identificado pelo ID `20`:

| Campo | Valor observado |
|---|---|
| `id` | `20` |
| `queue` | `default` |
| `attempts` | `1` |
| `reserved_at` | `NULL` |

O Job reenfileirado recebeu um novo ID na tabela.

O valor `attempts = 1` confirmou que a primeira tentativa havia sido contabilizada, mesmo sem o worker conseguir adquirir o lock.

O campo `reserved_at = NULL` indicava que o Job não estava reservado naquele momento.

A consulta também confirmou que a notificação estava com `status = sent` e `sent_at = 2026-12-06 23:44:32`.

O MySQL exibiu um horário de disponibilidade três horas diferente do horário registrado nos logs Laravel, indicando uma provável diferença de configuração de fuso horário entre as ferramentas. Essa diferença não foi investigada detalhadamente neste teste.

### 5.5. Reprocessamento do Job #20

Posteriormente, o Job #20 foi executado utilizando novamente o worker Laravel.

**Evidências observadas — 06/12/2026**

| Horário | Evento |
|---|---|
| 23:51:02 | Worker — PID 27360 — adquiriu o Redis Lock |
| 23:51:12 | Tentativa de atualização retornou `updated_rows = 0` |
| 23:51:12 | Redis Lock liberado com `released = true` |

O Job conseguiu adquirir o lock, pois o primeiro worker já havia terminado.

Entretanto, a notificação já estava marcada como `sent`.

A atualização condicional do MySQL impediu uma segunda alteração do registro.

O processamento simulado ainda executou `sleep(10)`, mesmo sem haver uma atualização necessária.

### 5.6. Estado final no MySQL

Após o reprocessamento do Job #20, o MySQL apresentou:

| Campo | Valor |
|---|---|
| `id` | `1` |
| `order_id` | `1` |
| `status` | `sent` |
| `sent_at` | `2026-12-06 23:44:32` |
| `version` | `2` |
| Jobs pendentes | `0` |

O horário de envio permaneceu igual ao registrado pelo Worker A.

Portanto, o Job reenfileirado não realizou uma nova atualização de estado.

### 5.7. Interpretação

O experimento demonstrou que o Redis Lock conseguiu impedir a aquisição simultânea da mesma chave durante sua validade.

O worker que encontrou o lock ocupado solicitou o reenfileiramento, e o Job foi executado posteriormente.

A atualização condicional no MySQL também foi importante, pois impediu uma segunda alteração de estado após a liberação do lock.

O resultado mostra que Redis Lock e UPDATE condicional podem funcionar como mecanismos complementares.

Entretanto, o reenfileiramento consome tentativas do Job, e o mecanismo não garante, isoladamente, que uma operação externa seja executada exatamente uma vez.

O teste também revelou uma oportunidade de otimização: verificar o status da notificação após adquirir o lock, evitando processamento demorado quando o registro já estiver em estado final.


## 6. Otimização do processamento de notificações

### 6.1. Problema identificado

Durante o reprocessamento do Job #20, observamos que o worker executou o `sleep(10)` mesmo quando a notificação já estava marcada como `sent`.

Embora o UPDATE condicional impedisse uma segunda atualização, o worker ainda consumia aproximadamente 10 segundos realizando um processamento simulado desnecessário.

Isso revelou uma oportunidade de otimização no fluxo do Job.

### 6.2. Alteração implementada

Foi adicionada uma consulta ao MySQL após a aquisição do Redis Lock e antes do `sleep(10)`.

O código passou a verificar o estado atual da notificação:

```php
$status = SentNotification::query()
    ->findOrFail($notificationId)
    ->status;

if (! in_array($status, ['pending', 'failed'], true)) {
    Log::info('REDIS LOCK LAB - processamento ignorado', [
        'pid' => getmypid(),
        'notification_id' => $notificationId,
        'status' => $status,
    ]);

    return;
}
```

Quando a notificação já está em um estado que não permite processamento, o Job registra o motivo e encerra antecipadamente.

Como o retorno acontece dentro de um bloco `try`, o bloco `finally` continua responsável pela liberação do Redis Lock.

O UPDATE condicional foi mantido para proteger a transição de estado no MySQL.

### 6.3. Teste da otimização — 07/12/2026

Foi criado o Job #21 para a notificação `id = 1`, que já estava marcada como `sent`.

O worker foi executado utilizando:

```bash
php artisan --env=race queue:work database --once -v
```

**Evidências observadas**

Às `00:41:56`, o Worker de PID `31352` registrou:

```text
REDIS LOCK LAB - lock adquirido
REDIS LOCK LAB - processamento ignorado
REDIS LOCK LAB - liberacao
```

O log `processamento ignorado` apresentou `status = sent`.

A liberação do lock retornou `released = true`.

O Laravel informou que o Job #21 terminou em `98.88ms`.

Não houve execução do `sleep(10)` nesse caminho, nem tentativa de UPDATE após a verificação antecipada.

### 6.4. Comparação antes e depois

| Critério | Antes — Job #20 | Depois — Job #21 |
|---|---|---|
| Estado inicial | `sent` | `sent` |
| Redis Lock adquirido | Sim | Sim |
| Verificação antecipada do status | Não | Sim |
| Execução do `sleep(10)` | Sim | Não |
| Duração observada | Aproximadamente 10s | 98,88ms |
| Nova atualização de estado | Não | Não |
| Redis Lock liberado | Sim | Sim |

A diferença observada decorre principalmente da eliminação da espera artificial de 10 segundos.

Esse resultado não deve ser interpretado como um benchmark de desempenho em produção.

### 6.5. Estado final no MySQL

Após o Job #21, uma consulta confirmou:

| Campo | Valor |
|---|---|
| `id` | `1` |
| `order_id` | `1` |
| `status` | `sent` |
| `sent_at` | `2026-12-06 23:44:32` |
| `version` | `2` |
| Jobs pendentes | `0` |

A notificação manteve o estado e o horário da atualização anterior.

### 6.6. Interpretação

O teste demonstrou que verificar o estado atual da notificação após adquirir o Redis Lock permite evitar processamento desnecessário quando o registro já está em estado final.

A consulta antecipada representa uma otimização, não uma substituição do UPDATE condicional.

Entre a consulta e o UPDATE, outra operação ainda poderia modificar o registro. Portanto, a condição no UPDATE continua necessária.

A implementação atual também não demonstra entrega externa de notificações ou garantias de processamento exatamente uma vez.

O resultado evidencia a importância de combinar controle de concorrência, validação de estado e decisões adequadas sobre o ciclo de vida dos Jobs.


## 7. Comparação com as estratégias anteriores

Os Experimentos #002, #003, #004 e #005 permitiram investigar diferentes mecanismos de controle de concorrência no Order Service.

Embora todos possam ajudar a evitar determinadas condições de corrida, cada estratégia apresenta características e limitações próprias.

### 7.1. UPDATE condicional

No Experimento #002, utilizamos um UPDATE condicional para modificar o status da notificação somente quando ela estava em um estado permitido.

Essa abordagem é útil para proteger transições simples de estado diretamente no banco de dados.

No laboratório, dois workers tentaram atualizar a mesma notificação, mas apenas um conseguiu realizar a transição.

O mecanismo não exige um SELECT FOR UPDATE explícito mantido durante todo o processamento.

Entretanto, não garante que operações externas executadas antes da atualização sejam realizadas apenas uma vez.

### 7.2. Pessimistic Locking

No Experimento #003, utilizamos `lockForUpdate()` dentro de uma transação MySQL.

O primeiro worker adquiriu o bloqueio sobre a linha, enquanto o segundo precisou aguardar sua liberação.

Essa estratégia permite proteger uma sequência de operações dependentes dentro da mesma transação.

Entretanto, transações longas e bloqueios prolongados podem aumentar a contenção e gerar problemas como espera excessiva e deadlocks.

### 7.3. Optimistic Locking

No Experimento #004, adicionamos uma coluna `version` à tabela `sent_notifications`.

A atualização passou a depender da correspondência entre a versão armazenada e a versão previamente lida pelo worker.

Conseguimos reproduzir um conflito de versão sem modificar o status da notificação.

Essa abordagem permite detectar modificações concorrentes, desde que as operações relevantes respeitem o versionamento.

Entretanto, detectar um conflito não significa resolvê-lo automaticamente.

No laboratório, um Job terminou como `DONE` mesmo após uma atualização rejeitada, deixando a notificação pendente.

### 7.4. Redis Distributed Lock

No Experimento #005, utilizamos Redis para coordenar processos por meio de uma chave de lock compartilhada.

Diferentemente dos bloqueios associados diretamente às linhas do MySQL, o lock Redis foi utilizado para controlar a entrada dos workers em uma região crítica da aplicação.

Conseguimos observar:

- Aquisição exclusiva durante a validade do lock.
- Expiração antecipada permitindo uma segunda aquisição.
- Proteção contra liberação por um proprietário antigo.
- Reenfileiramento quando o lock estava ocupado.
- Processamento posterior do Job reenfileirado.
- Encerramento antecipado de Jobs referentes a notificações já enviadas.

A implementação também manteve o UPDATE condicional no MySQL.

### 7.5. Comparação resumida

| Estratégia | Mecanismo principal | Limitação importante |
|---|---|---|
| UPDATE condicional | Condição atômica no banco | Não protege automaticamente efeitos externos |
| Pessimistic Locking | Bloqueio de linha durante uma transação | Pode provocar espera e contenção |
| Optimistic Locking | Comparação de versão na atualização | Exige tratamento de conflitos e versionamento consistente |
| Redis Distributed Lock | Lock compartilhado com validade temporal | Pode expirar antes do término do trabalho |

Não existe uma estratégia universalmente superior.

A escolha depende das invariantes de negócio, da frequência de conflitos, do tempo de processamento, do comportamento esperado em caso de falha e dos recursos envolvidos.

O Redis Lock também pode ser combinado com mecanismos do banco de dados, como fizemos neste laboratório.

## 8. Limitações do experimento

### 8.1. Expiração antecipada do lock

Demonstramos que um lock Redis pode expirar enquanto seu proprietário ainda está executando uma operação.

Após a expiração, outro processo pode adquirir a mesma chave.

Portanto, a validade do lock precisa ser considerada em relação à duração do processamento.

Mesmo um TTL aparentemente suficiente não elimina completamente riscos relacionados a atrasos inesperados, pausas de processos e falhas de comunicação.

### 8.2. Reenfileiramento e limite de tentativas

A implementação utiliza `$this->release(15)` quando um worker encontra o lock ocupado.

Essa operação solicita que o Job seja disponibilizado novamente depois de 15 segundos.

Entretanto, a tentativa de execução já é contabilizada.

No laboratório, o Job reenfileirado apareceu com `attempts = 1`.

Como o Job possui `$tries = 3`, disputas repetidas pelo lock podem consumir todas as tentativas disponíveis.

A implementação experimental ainda não possui uma política completa para distinguir contenção temporária, falha de processamento e esgotamento de tentativas.

### 8.3. Ausência de envio externo real

O Job atual simula o processamento de uma notificação por meio de alterações no banco de dados, logs e esperas artificiais.

Não realizamos chamadas HTTP para um serviço externo de notificações.

Consequentemente, os testes não demonstram garantia de entrega externa, ausência de efeitos colaterais duplicados ou processamento exatamente uma vez.

A proteção do estado no MySQL não é equivalente à proteção de uma operação externa.

### 8.4. Atualização condicional preservada

A implementação mantém um UPDATE condicional baseado no status da notificação.

Isso continua sendo importante porque o Redis Lock pode expirar antes de o processamento terminar.

A consulta antecipada ao status, adicionada durante a otimização, também não substitui essa condição.

Entre a leitura do status e a tentativa de atualização, outra operação pode modificar o registro.

### 8.5. Processamento artificial e ausência de benchmarks

Os testes utilizaram `sleep(10)`, `sleep(15)`, `sleep(20)` e `sleep(30)` para reproduzir situações controladas.

Essas esperas não representam operações reais de negócio.

A redução observada de aproximadamente 10 segundos para 98,88 milissegundos aconteceu principalmente porque removemos a execução desnecessária de `sleep(10)`.

Não foram realizados benchmarks de desempenho, throughput, latência sob carga ou consumo de recursos em produção.

### 8.6. Ambiente Redis local

Os testes utilizaram uma única instância Redis 5.0.14.1 executada localmente.

Embora tenhamos coordenado processos PHP independentes utilizando um lock compartilhado, não testamos múltiplos servidores de aplicação, Redis Cluster, failover ou falhas de rede.

Portanto, o laboratório não demonstra o comportamento do sistema diante de falhas de infraestrutura distribuída.

A versão do Redis utilizada também é antiga e não deve ser considerada uma recomendação de versão para produção.

### 8.7. Tratamento de falhas ainda incompleto

O método `failed()` do Job continua atualizando o status da notificação independentemente da aquisição do Redis Lock.

Também não implementamos uma política completa de recuperação para falhas entre o processamento da operação de negócio e sua confirmação.

Ainda precisamos investigar cenários como:

- Falha do worker após realizar um efeito externo.
- Timeout durante a comunicação com outro serviço.
- Reentrega de uma mensagem já processada.
- Expiração do lock durante uma operação externa.
- Esgotamento de tentativas de um Job.
- Necessidade de idempotência no serviço destinatário.

Essas situações exigem mecanismos adicionais e não são resolvidas apenas pela utilização de Redis Locks.

## 9. Conclusão

O Experimento #005 demonstrou o funcionamento de Redis Locks em uma aplicação Laravel com fila database e workers concorrentes.

Inicialmente, reproduzimos a aquisição exclusiva de uma chave Redis e observamos o comportamento de outros processos durante sua ocupação.

Depois, demonstramos que um lock pode expirar antes do término do processamento, permitindo que outro processo adquira a mesma chave.

Também observamos um comportamento consistente com a proteção de propriedade dos locks, evitando que a liberação normal de um proprietário antigo removesse um lock atualmente pertencente a outro processo.

Na integração com o Order Service, conseguimos reproduzir a disputa entre dois workers reais.

Um worker adquiriu o Redis Lock, enquanto o segundo encontrou o recurso ocupado e solicitou seu reenfileiramento.

O Job reenfileirado foi executado posteriormente, e o UPDATE condicional do MySQL impediu uma nova alteração da notificação já enviada.

Por fim, implementamos uma otimização para verificar o status da notificação após adquirir o lock, evitando processamento artificial desnecessário quando o registro já estava em estado final.

A principal conclusão é que Redis Locks são mecanismos úteis de coordenação, mas não substituem as garantias de consistência do banco de dados nem oferecem, isoladamente, entrega exatamente uma vez.

O laboratório reforçou a importância de combinar controle de concorrência, idempotência, tratamento de falhas, gerenciamento de tentativas e regras de negócio.

Os resultados também servem como base para experimentos futuros envolvendo comunicação entre serviços, falhas de rede, retries e processamento de notificações externas.