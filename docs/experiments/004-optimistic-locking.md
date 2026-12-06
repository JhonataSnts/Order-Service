# Experimento #004 — Optimistic Locking com Laravel e MySQL

## 1. Objetivo

Investigar o funcionamento do Optimistic Locking utilizando controle de versão em uma aplicação Laravel com MySQL/InnoDB.

O experimento busca verificar se uma atualização condicional consegue identificar quando outro processo modificou um registro depois de sua leitura, evitando que uma operação baseada em dados desatualizados seja aplicada.

Também buscamos comparar essa estratégia com as abordagens anteriormente estudadas:

- Atualização condicional baseada no status da notificação (Experimento #002).
- Bloqueio pessimista com `lockForUpdate()` (Experimento #003).

## 2. Ambiente

- Aplicação: Order Service, desenvolvido em Laravel.
- PHP: 8.4.
- Banco de dados: MySQL 8.0.30, utilizando InnoDB.
- Banco experimental: `order_service_race_lab`.
- Ambiente Laravel: `race`.
- Fila: driver `database`.
- Job: `App\Jobs\SendOrderNotification`.
- Tabela analisada: `sent_notifications`.
- Registro experimental: notificação `id = 1`, vinculada ao pedido `order_id = 1`.
- Branch Git: `lab/optimistic-locking`.
- Data dos testes: 06/12/2026.

## 3. Implementação experimental

Foi criada uma migration para adicionar a coluna `version` à tabela `sent_notifications`, utilizando um inteiro sem sinal e valor padrão `1`.

O método `handle()` do Job foi modificado para:

1. Buscar a notificação no banco e armazenar a versão lida.
2. Verificar se o status permite o processamento.
3. Executar `sleep(10)` para ampliar artificialmente a janela de concorrência.
4. Tentar atualizar o registro somente se a versão e o status ainda atenderem às condições.
5. Incrementar `version` na mesma instrução SQL que altera o status para `sent`.
6. Registrar o PID, a versão esperada e a quantidade de linhas atualizadas.

A operação principal utiliza as condições `WHERE version = ?` e `WHERE status IN ('pending', 'failed')`, com incremento de `version + 1`.

O `sleep(10)` foi utilizado exclusivamente para reproduzir situações de concorrência no laboratório e não representa uma recomendação para produção.

A implementação experimental foi preservada no commit `70424a7`.

## 4. Experimento com dois workers concorrentes

### 4.1. Preparação

A notificação `id = 1` foi preparada com os seguintes valores:

- `status = pending`
- `sent_at = NULL`
- `version = 1`

Foram enfileirados dois Jobs distintos, identificados pelos IDs `13` e `14`, ambos referentes à mesma notificação.

Dois processos Laravel foram iniciados utilizando o comando:

```bash
php artisan --env=race queue:work database --once -v
```

O método `handle()` continha um `sleep(10)` após a leitura da notificação para ampliar artificialmente a janela de concorrência.

### 4.2. Evidências observadas — 06/12/2026

**Worker A — Job #13 — PID 15220**

```text
19:10:56 — Leitura: status=pending, version=1
19:11:06 — Resultado: expected_version=1, updated_rows=1
```

**Worker B — Job #14 — PID 5148**

```text
19:10:58 — Leitura: status=pending, version=1
19:11:08 — Resultado: expected_version=1, updated_rows=0
```

Os registros demonstram que os dois workers leram a notificação com a mesma versão inicial antes de ocorrer a primeira atualização.

O Worker A conseguiu atualizar uma linha. O Worker B terminou sua execução sem atualizar nenhuma linha.

### 4.3. Estado final no MySQL

Após a execução dos dois Jobs, foi realizada uma consulta à tabela `sent_notifications`.

Resultado observado:

| Campo | Valor |
|---|---|
| `id` | `1` |
| `order_id` | `1` |
| `status` | `sent` |
| `sent_at` | `2026-12-06 19:11:06` |
| `version` | `2` |
| Jobs pendentes | `0` |

### 4.4. Interpretação do primeiro teste

O resultado confirmou que apenas uma das duas tentativas de atualização modificou a notificação, apesar de ambos os processos terem lido o mesmo estado inicial.

Entretanto, o teste não permite atribuir esse resultado exclusivamente à condição de versão.

A implementação utilizava simultaneamente:

- `WHERE version = 1`
- `WHERE status IN ('pending', 'failed')`

Após a primeira atualização, o registro passou para `status = sent` e `version = 2`.

Portanto, ambas as condições deixaram de ser satisfeitas pela segunda tentativa.

Para demonstrar especificamente a detecção de conflitos por versão, foi necessário realizar um segundo teste mantendo o status inalterado.

## 5. Experimento com conflito de versão isolado

### 5.1. Objetivo do segundo teste

O primeiro teste demonstrou que apenas um dos dois workers conseguiu atualizar a notificação.

Entretanto, como o código verificava simultaneamente o status e a versão, não era possível identificar qual condição impediu a segunda atualização.

O segundo teste foi realizado para isolar especificamente a verificação da coluna `version`.

### 5.2. Preparação

A notificação `id = 1` foi restaurada ao seguinte estado:

- `status = pending`
- `sent_at = NULL`
- `version = 1`

Foi enfileirado um único Job, identificado pelo ID `15`.

Uma conexão MySQL independente foi mantida aberta para modificar a versão enquanto o Worker executava o `sleep(10)`.

### 5.3. Execução do teste — 06/12/2026

O Worker foi iniciado utilizando:

```bash
php artisan --env=race queue:work database --once -v
```

Às `19:24:08`, o processo de PID `14924` registrou a leitura:

```text
OPTIMISTIC LAB - leitura realizada
pid=14924
notification_id=1
status=pending
version=1
```

Durante a espera artificial, foi executado manualmente no MySQL:

```sql
UPDATE sent_notifications
SET version = version + 1,
    updated_at = NOW()
WHERE id = 1
  AND order_id = 1
  AND status = 'pending'
  AND version = 1;
```

O MySQL confirmou:

```text
Query OK, 1 row affected
Rows matched: 1  Changed: 1  Warnings: 0
```

Uma consulta realizada após essa alteração mostrou:

| Campo | Valor |
|---|---|
| `status` | `pending` |
| `sent_at` | `NULL` |
| `version` | `2` |

Portanto, a versão foi incrementada sem modificar o status da notificação.

### 5.4. Resultado observado no Worker

Às `19:24:19`, o Worker registrou:

```text
OPTIMISTIC LAB - resultado
pid=14924
notification_id=1
expected_version=1
updated_rows=0
```

O Worker tentou atualizar o registro utilizando a versão `1`, mas a versão armazenada no MySQL já era `2`.

Como o status permanecia `pending`, a condição relacionada ao status continuava satisfeita. A condição de versão foi responsável por impedir a atualização.

### 5.5. Estado final no MySQL

Após a conclusão do Job #15, uma nova consulta confirmou:

| Campo | Resultado |
|---|---|
| `id` | `1` |
| `status` | `pending` |
| `sent_at` | `NULL` |
| `version` | `2` |
| Jobs pendentes | `0` |

A notificação não foi marcada como enviada.

Entretanto, o Laravel apresentou o Job #15 como `DONE`, pois o método `handle()` terminou normalmente, sem lançar uma exceção.

### 5.6. Interpretação do segundo teste

O resultado demonstrou que uma atualização baseada em uma versão desatualizada pode ser rejeitada por uma condição otimista.

A alteração manual da versão simulou uma modificação concorrente no registro, sem modificar o status.

O experimento também revelou uma limitação da implementação:

**Detectar o conflito não significa resolver o processamento pendente.**

Embora o Job tenha identificado que nenhuma linha foi atualizada, ele terminou normalmente. Assim, a notificação permaneceu `pending` e não houve nova tentativa automática.

Em uma implementação de produção, seria necessário definir uma política de tratamento para conflitos, como reler o estado atual, avaliar se a operação ainda é necessária e realizar uma nova tentativa quando apropriado.

Este teste demonstra a detecção do conflito de versão. Não demonstra recuperação automática, garantias de entrega externa ou processamento exatamente uma vez.

## 6. Interpretação dos resultados

Os dois testes demonstraram comportamentos complementares.

No primeiro teste, dois workers leram a mesma notificação com `status = pending` e `version = 1`. Apenas um conseguiu realizar a atualização, enquanto o segundo recebeu `updated_rows = 0`.

Entretanto, esse resultado não isolou o mecanismo de versionamento, pois a implementação também verificava o status da notificação.

No segundo teste, uma conexão MySQL alterou a versão de `1` para `2`, mantendo o status `pending`. O Worker, que havia lido a versão anterior, tentou atualizar o registro e recebeu `updated_rows = 0`.

Esse segundo resultado demonstrou especificamente a detecção de uma versão desatualizada.

O mecanismo utilizado é uma atualização condicional baseada na versão previamente lida, semelhante ao conceito de *compare-and-swap*.

A atualização só é aceita quando a versão armazenada corresponde à versão esperada. Quando aceita, a versão é incrementada atomicamente na mesma instrução SQL.

É importante distinguir a detecção de um conflito de sua resolução. O laboratório demonstrou a detecção, mas não implementou uma política de recuperação.

## 7. Comparação com as estratégias anteriores

### 7.1. UPDATE condicional por status

No Experimento #002, foi utilizado um `UPDATE` que verificava o status da notificação antes de alterá-lo para `sent`.

Essa abordagem é simples e adequada quando a operação depende de uma transição específica de estado.

A condição sobre o status pode impedir que duas tentativas realizem a mesma transição.

Entretanto, verificar apenas o status não detecta necessariamente outras modificações concorrentes que mantenham esse valor inalterado.

### 7.2. Pessimistic Locking

No Experimento #003, foi utilizado `lockForUpdate()` dentro de uma transação.

O primeiro worker adquiriu o bloqueio sobre a linha. O segundo precisou aguardar até que a transação anterior liberasse o bloqueio para prosseguir com sua leitura bloqueante.

Essa estratégia permite proteger uma sequência de operações dependentes dentro de uma transação.

Por outro lado, manter bloqueios por períodos prolongados pode aumentar a contenção e o tempo de espera, além de exigir atenção a deadlocks e transações longas.

### 7.3. Optimistic Locking

No Experimento #004, os workers puderam ler o registro sem adquirir antecipadamente um bloqueio pessimista com `SELECT ... FOR UPDATE`.

O conflito foi verificado na tentativa de atualização, comparando a versão atual do banco com a versão previamente lida.

A abordagem permite identificar modificações concorrentes, inclusive quando o status não muda, desde que as operações relevantes atualizem corretamente a coluna de versão.

O próprio `UPDATE` ainda utiliza mecanismos internos de bloqueio do InnoDB. Optimistic Locking não significa ausência completa de bloqueios.

### 7.4. Comparação resumida

| Estratégia | Mecanismo principal | Característica |
|---|---|---|
| UPDATE condicional | Verificação de estado no `WHERE` | Simples para transições específicas |
| Pessimistic Locking | Bloqueio explícito da linha em uma transação | Protege operações dependentes durante a transação |
| Optimistic Locking | Comparação de versão no `UPDATE` | Detecta alterações ocorridas desde a leitura |

Nenhuma dessas estratégias é universalmente superior.

A escolha depende das regras de negócio, da frequência de conflitos, da duração das operações e do comportamento esperado quando duas tentativas concorrem pelo mesmo registro.

## 8. Limitações do experimento

### 8.1. Espera artificial

O `sleep(10)` foi utilizado para ampliar a janela de concorrência e tornar os testes reproduzíveis.

Os tempos observados não representam métricas de desempenho ou frequência real de conflitos em produção.

### 8.2. Ausência de recuperação automática

Quando `updated_rows = 0`, a implementação registra o resultado e termina normalmente.

No segundo teste, o Laravel marcou o Job #15 como `DONE`, embora a notificação tenha permanecido `pending`.

Portanto, não foi implementada uma política de recuperação, reprocessamento ou resolução automática de conflitos.

### 8.3. Versionamento incompleto

Para que a coluna `version` represente adequadamente as alterações relevantes do registro, outras operações de escrita também precisam respeitar o mecanismo de versionamento.

A implementação experimental não garante isso em todos os caminhos, incluindo o método `failed()` existente.

### 8.4. Ausência de efeitos externos reais

O laboratório modificou estados no banco e registrou logs.

Não houve envio de notificação por HTTP, integração com um serviço externo ou confirmação real de entrega.

Consequentemente, os resultados não demonstram garantias de processamento exatamente uma vez nem ausência de efeitos externos duplicados.

### 8.5. Escopo experimental

Os resultados foram obtidos em ambiente local, utilizando MySQL/InnoDB e fila `database`.

Não foram realizados benchmarks, testes de carga, medições de contenção em escala ou avaliação de estratégias de retry.

A alteração manual da versão no segundo teste simulou uma escrita concorrente controlada, sem representar um fluxo completo de negócio.

## 9. Conclusão

O Experimento #004 demonstrou o funcionamento do controle otimista de concorrência baseado em uma coluna de versão.

O primeiro teste confirmou que duas tentativas concorrentes, partindo da mesma versão inicial, não conseguiram atualizar simultaneamente a mesma notificação.

O segundo teste isolou o mecanismo de versionamento: mesmo mantendo o status `pending`, a alteração da versão de `1` para `2` impediu que um Worker atualizasse o registro utilizando a versão anterior.

Também identificamos que detectar um conflito não é suficiente para garantir que a operação de negócio seja concluída.

A implementação experimental precisa de uma política adequada de tratamento de conflitos e de versionamento consistente nas operações de escrita antes de ser considerada uma solução completa.

Em conjunto, os Experimentos #002, #003 e #004 permitiram comparar três abordagens de controle de concorrência no Laravel com MySQL, identificando seus comportamentos, vantagens e limitações.

A principal conclusão é que a estratégia de concorrência deve ser escolhida de acordo com as invariantes e necessidades reais do sistema, e não apenas pela capacidade de impedir uma atualização duplicada em um teste isolado.