# Experimento #002 — Race Condition no processamento de notificações

## 1. Contexto

Este experimento surgiu durante a revisão de um Order Service desenvolvido com PHP, Laravel e filas.

O objetivo foi investigar problemas na lógica de processamento de notificações, começando pela implementação histórica do projeto e evoluindo até uma estratégia baseada em atualização condicional atômica.

Foram analisadas três versões:

| Versão | Referência Git | Descrição |
|---|---|---|
| A | `0e8cfe1` | Implementação histórica, anterior à intervenção do Codex |
| B | `089d647` | Correção mínima experimental, baseada em leitura, verificação e gravação |
| C | `82d77d4` (`main` na época do teste) | Implementação refatorada pelo Codex, utilizando `UPDATE` condicional |

A versão B foi criada especificamente para o laboratório. Ela não fazia parte do código histórico anterior à intervenção do Codex.

## 2. Ambiente experimental

| Componente | Configuração |
|---|---|
| Aplicação | Laravel / PHP 8.4 |
| Banco de dados | MySQL 8.0.30 |
| Engine | InnoDB |
| Ambiente | Windows com Laragon |
| Banco isolado | `order_service_race_lab` |
| Fila | Laravel Database Queue |
| Execução concorrente | Dois processos PHP independentes |

Os experimentos utilizaram Jobs distintos apontando para a mesma notificação. Não foi necessário fazer dois workers reservarem o mesmo registro da tabela `jobs`.

## 3. Experimento A — Implementação histórica

A implementação inicial verificava se a notificação já estava marcada como `sent`, mas não persistia a alteração de estado ao concluir o processamento.

Foram executados dois Jobs sequenciais para a mesma notificação.

**Resultados observados:**

| Verificação | Resultado |
|---|---|
| Jobs concluídos | 2 |
| Registros de processamento no log | 2 |
| Status final | `pending` |
| `sent_at` | `NULL` |
| Jobs restantes | 0 |

**Conclusão:** o processamento representado pelo log podia ser repetido mesmo após a conclusão bem-sucedida do Job, pois o estado não era atualizado.

Este experimento demonstrou um problema de controle de estado, não uma Race Condition.

## 4. Experimento B — Correção mínima

Foi criada uma implementação intermediária que, após verificar o status e executar o log, atualizava a notificação para `sent`.

Nos testes sequenciais, essa versão evitou um segundo log de processamento.

Em seguida, foram executados dois workers concorrentes, com uma espera artificial de 10 segundos entre a verificação do status e a atualização do banco.

**Evidências da execução concorrente de 02/12/2026:**

| Horário | Processo | Evento |
|---|---|---|
| 20:39:10 | PID 8048 | Passou pela verificação |
| 20:39:13 | PID 12852 | Passou pela verificação |
| 20:39:20 | PID 8048 | Executou o processamento |
| 20:39:23 | PID 12852 | Executou o processamento |

Ambos os processos registraram `status_lido = pending`.

O banco terminou com `status = sent` e `sent_at = 2026-12-02 20:39:23`.

**Conclusão:** dois processos conseguiram executar o efeito representado pelo log utilizando um estado antigo. A separação entre verificar e atualizar permitiu a condição de corrida.

## 5. Experimento C — UPDATE condicional

A versão refatorada utiliza uma atualização condicional na tabela `sent_notifications`.

A operação verifica o identificador e o status permitido na própria instrução SQL, realizando a transição para `sent` apenas quando a condição é atendida.

Foram executados dois workers concorrentes, mantendo uma espera artificial de 10 segundos antes do `UPDATE`.

**Evidências da execução de 04/12/2026:**

| Horário | Processo | Resultado |
|---|---|---|
| 18:05:09 | PID 9536 | Chegou antes do UPDATE |
| 18:05:12 | PID 12896 | Chegou antes do UPDATE |
| 18:05:19 | PID 9536 | `updated_rows = 1` |
| 18:05:22 | PID 12896 | `updated_rows = 0` |

Foi registrado somente um log de sucesso.

A notificação terminou como `sent`, com `sent_at = 2026-12-04 18:05:19`. A fila terminou vazia.

**Conclusão:** neste cenário, apenas um processo realizou a transição de estado. O segundo não encontrou uma linha que atendesse à condição do `UPDATE`.

## 6. Comparação dos resultados

| Comportamento | Versão A | Versão B | Versão C |
|---|---|---|---|
| Persiste o status `sent` | Não | Sim | Sim |
| Evita repetição sequencial do log | Não | Sim | Sim, conforme lógica condicional |
| Evita duas transições concorrentes | Não implementado | Não | Sim, no cenário testado |
| Protege entrega externa exatamente uma vez | Não | Não | Não |

## 7. Limitações

Os efeitos observados foram registros de log. Não foram executadas entregas reais de notificações por HTTP, RabbitMQ ou outro serviço externo.

O `sleep(10)` foi utilizado exclusivamente para ampliar a janela de concorrência. Os testes não mediram a frequência natural do problema nem o desempenho das implementações em produção.

As esperas foram posicionadas em pontos diferentes das versões B e C, de acordo com a operação investigada. Portanto, os tempos de execução não constituem uma comparação de desempenho entre elas.

O `UPDATE` condicional protege a transição de estado, mas não resolve isoladamente problemas de comunicação externa, efeitos duplicados após falhas ou garantias de entrega exatamente uma vez.

## 8. Próximas investigações

Este experimento servirá de base para novas comparações envolvendo `lockForUpdate()`, optimistic locking, Redis locks e comportamentos sob falhas.

Em etapas futuras, o projeto poderá integrar um serviço independente de notificações para investigar retries, timeouts, indisponibilidade, duplicidade de efeitos externos, Dual Write e Transactional Outbox.

O objetivo é comparar garantias, limitações e custos de complexidade de cada abordagem, com evidências reproduzíveis.