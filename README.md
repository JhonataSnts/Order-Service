# Order Service

API Laravel de portfólio para criação de pedidos. O cliente informa os produtos e as quantidades. A API calcula os preços no servidor, grava o pedido em estado `draft` e enfileira uma notificação. Um worker simula a entrega atualizando o banco e registrando a conclusão no log.

## Executar localmente

Use PHP 8.4.1 ou superior compatível com o `composer.lock`, Composer 2 e as extensões PDO SQLite e SQLite3. Os comandos abaixo partem da raiz de um clone novo e funcionam com o SQLite e a fila `database` definidos no `.env.example`.

```sh
composer install
php -r "file_exists('.env') || copy('.env.example', '.env');"
php artisan key:generate
php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');"
php artisan migrate
php artisan serve
```

A API fica em `http://127.0.0.1:8000`. Abra outro terminal para fazer os pedidos. Para acompanhar o primeiro job passo a passo, deixe o worker parado até a etapa de processamento. `GET /health` retorna `{"status":"ok"}`.

## Criar um pedido

`POST /api/orders` é público para a demonstração. Envie `Content-Type: application/json`. O campo `customer_id` representa um cliente externo e aceita um inteiro positivo. Envie pelo menos um item, com `product_id` do catálogo e `quantity` inteira positiva.

| Produto | Preço unitário |
| --- | ---: |
| 101 | 150,00 |
| 205 | 50,00 |
| 310 | 80,00 |

No PowerShell:

```powershell
$pedido = @{
    customer_id = 1
    items = @(
        @{ product_id = 101; quantity = 2 }
        @{ product_id = 205; quantity = 3 }
        @{ product_id = 310; quantity = 1 }
    )
} | ConvertTo-Json -Depth 4
Invoke-RestMethod -Method Post -Uri 'http://127.0.0.1:8000/api/orders' -ContentType 'application/json' -Body $pedido
```

Em um shell com curl:

```sh
curl -i http://127.0.0.1:8000/api/orders \
  -H 'Content-Type: application/json' \
  -d '{"customer_id":1,"items":[{"product_id":101,"quantity":2},{"product_id":205,"quantity":3},{"product_id":310,"quantity":1}]}'
```

O exemplo soma **530,00**. Resposta HTTP `201` para o primeiro pedido em um banco novo:

```json
{"message":"Pedido criado com sucesso!","order_id":1}
```

O valor máximo do pedido é **99.999.999,99**. A API retorna `422` para dados inválidos. Por exemplo, enviar o produto `999` no primeiro item retorna:

```json
{
  "message": "O produto com ID 999 não possui preço cadastrado.",
  "errors": {
    "items.0.product_id": ["O produto com ID 999 não possui preço cadastrado."]
  }
}
```

## Observar o processamento

1. Após criar o pedido, abra `php artisan tinker` e consulte a notificação. Substitua `1` pelo `order_id` da resposta. O estado inicial é `pending`, com `sent_at` nulo.

   ```php
   App\Models\SentNotification::where('order_id', 1)->firstOrFail(['status', 'sent_at']);
   ```

2. Em outro terminal, consuma um job da fila.

   ```sh
   php artisan queue:work database --once
   ```

3. Repita a consulta no Tinker. A notificação agora tem estado `sent` e horário de processamento. Com o log padrão, `storage/logs/laravel.log` contém o ID do pedido e o ID da notificação. Para consumir continuamente, execute `php artisan queue:work database`.

### Garantias e limites

- **Criação e fila.** A demonstração usa `QUEUE_CONNECTION=database` e a mesma conexão SQL para pedidos e jobs. Pedido, itens, notificação e inserção na fila compartilham a transação. Uma falha no enfileiramento desfaz todas as gravações. Deixe `DB_QUEUE_CONNECTION` sem configuração ou use a conexão da aplicação. Com um backend de fila separado, o despacho ocorre após o commit e perde essa garantia de atomicidade.
- **Reentrega.** Existe uma notificação por pedido. O worker atualiza seu estado e horário em uma única operação condicional e só registra sucesso quando essa operação altera a linha. Uma reentrega preserva o primeiro `sent_at`. O estado no banco confirma o processamento simulado. A gravação do log ocorre depois e uma interrupção nesse intervalo pode deixar o registro `sent` sem a mensagem de log.
- **Repetição da requisição.** Cada POST válido cria outro pedido. A idempotência cobre a notificação associada ao mesmo pedido.
- **Falhas.** O job admite três tentativas, com esperas de 10 e 30 segundos. Se as tentativas se esgotarem, a notificação fica `failed` e o Laravel registra a falha em `failed_jobs`. Após corrigir a causa, liste as falhas, use o UUID exibido e mantenha um worker ativo para consumir o job novamente.

  ```sh
  php artisan queue:failed
  php artisan queue:retry UUID
  ```

## Testes

```sh
composer test
```

A suíte usa SQLite em memória. Os testes de pedidos cobrem o contrato HTTP, a persistência dos itens e o limite acumulado. Os testes de notificação usam a fila de banco para verificar rollback, consumo pelo worker, reentrega, backoff, falha definitiva e recuperação manual.

## Organização do código

| Componente | Responsabilidade |
| --- | --- |
| [StoreOrderRequest](app/Http/Requests/StoreOrderRequest.php) | Validar a estrutura da requisição. |
| [OrderController](app/Http/Controllers/OrderController.php) | Receber o pedido e devolver o resultado HTTP. |
| [CreateOrderService](app/Services/CreateOrderService.php) | Calcular valores em centavos, gravar o pedido e despachar a notificação. |
| [SendOrderNotification](app/Jobs/SendOrderNotification.php) | Processar a notificação e registrar seu estado final. |
| [Migrations](database/migrations) | Definir o esquema, as chaves estrangeiras e a unicidade da notificação por pedido. |
