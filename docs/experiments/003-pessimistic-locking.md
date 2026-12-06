# Experimento #003 — Pessimistic Locking com Laravel e MySQL

## 1. Objetivo

Investigar como o bloqueio pessimista (`SELECT ... FOR UPDATE`) controla o acesso concorrente a uma mesma notificação e comparar seu comportamento com o `UPDATE` condicional estudado no Experimento #002.

A hipótese foi que o segundo worker precisaria aguardar o primeiro concluir sua transação antes de consultar o estado da notificação.

## 2. Ambiente

- PHP 8.4 e Laravel
- MySQL 8.0.30 com InnoDB
- Laragon no Windows
- Banco experimental: `order_service_race_lab`
- Fila: Laravel Database Queue
- Dois workers PHP independentes
- Branch: `lab/pessimistic-locking`
- Commit da implementação: `4c47e04`

## 3. Implementação experimental

A implementação utilizou `DB::transaction()` para delimitar uma transação e `lockForUpdate()` para solicitar um bloqueio na linha da notificação.

```php
$processed = DB::transaction(function (): bool {
    $notification = SentNotification::query()
        ->whereKey($this->notification->getKey())
        ->lockForUpdate()
        ->firstOrFail();

    if ($notification->status === 'sent') {
        return false;
    }

    sleep(10);

    $notification->status = 'sent';
    $notification->sent_at = now();
    $notification->save();

    return true;
});
```

O `sleep(10)` foi utilizado exclusivamente para manter a transação aberta durante o experimento e tornar a espera pelo bloqueio observável.

Foram adicionados logs contendo o PID, o status encontrado após a aquisição do bloqueio e o resultado do processamento.

## 4. Experimento manual com MySQL

Antes da implementação no Laravel, foram utilizadas duas conexões independentes ao MySQL.

A primeira conexão executou `START TRANSACTION` e `SELECT ... FOR UPDATE` sobre a notificação #1.

A segunda conexão tentou adquirir o mesmo bloqueio e ficou aguardando.

Quando a primeira transação executou `ROLLBACK`, a segunda consulta conseguiu prosseguir.

As duas transações foram encerradas com `ROLLBACK`.

**Resultado:** observamos diretamente o comportamento de espera e liberação de um bloqueio de linha no InnoDB.

## 5. Experimento com dois workers Laravel

Foram enfileirados dois Jobs distintos, identificados como #11 e #12, ambos apontando para a notificação #1, inicialmente com status `pending`.

Os workers foram iniciados em processos PHP separados.

### Evidências observadas — 04/12/2026

| Horário | Processo | Evento |
|---|---|---|
| 19:20:43 | PID 6164 | Adquiriu o bloqueio e encontrou `pending` |
| 19:20:46 | Worker B | Iniciou a execução do Job |
| 19:20:53 | PID 6164 | Concluiu a transação com `processed = true` |
| 19:20:53 | PID 11460 | Adquiriu o bloqueio e encontrou `sent` |
| 19:20:53 | PID 11460 | Retornou `processed = false` |

O segundo Job levou aproximadamente sete segundos para concluir, resultado compatível com a espera pela liberação do bloqueio.

### Estado final no MySQL

| Campo | Resultado |
|---|---|
| Notificação | #1 |
| Status | `sent` |
| `sent_at` | `2026-12-04 19:20:53` |
| Jobs restantes | 0 |
| Processamentos efetivados pela lógica | 1 |

## 6. Interpretação

A execução demonstrou que o primeiro worker adquiriu o bloqueio e manteve a transação aberta enquanto atualizava o estado da notificação.

O segundo worker aguardou até conseguir adquirir o bloqueio e encontrou o estado atualizado, evitando repetir a operação.

A consulta da notificação dentro da transação foi importante para utilizar o estado obtido após a aquisição do bloqueio, em vez de confiar em um modelo Eloquent previamente carregado.

## 7. Comparação com o UPDATE condicional

No Experimento #002, o `UPDATE` condicional protegeu a transição de estado em uma única instrução SQL: um worker atualizou uma linha e o outro atualizou zero.

Neste experimento, o bloqueio pessimista protegeu uma sequência de operações dentro de uma transação.

As duas estratégias impediram a duplicação da transição nos cenários testados.

O `UPDATE` condicional apresenta uma alternativa mais simples para a transição atual do Order Service. Já `lockForUpdate()` pode ser adequado quando é necessário proteger múltiplas leituras, verificações e escritas dependentes.

## 8. Limitações

- A espera de 10 segundos foi introduzida artificialmente.
- Não houve medição precisa do tempo de espera pelo bloqueio.
- Não realizamos um benchmark de desempenho entre as estratégias.
- Os efeitos de processamento foram simulados por operações locais; não houve entrega externa de notificações.
- O uso de `lockForUpdate()` não garante, isoladamente, entrega exatamente uma vez.
- Transações prolongadas podem aumentar a contenção e o risco de deadlocks.

## 9. Conclusão

O experimento confirmou que o bloqueio pessimista pode impedir que dois workers executem simultaneamente uma sequência protegida de leitura e atualização sobre a mesma notificação.

Entretanto, para uma transição simples como `pending` para `sent`, o `UPDATE` condicional já oferece a proteção necessária sobre essa mudança de estado, com menor complexidade.

O próximo objetivo será compreender outras estratégias de concorrência e avaliar suas vantagens, custos e limitações em cenários mais complexos.