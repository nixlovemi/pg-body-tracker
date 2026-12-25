# PGBT-001 · Restabelecer e-mails de engajamento

O agendamento diário cria reservas e jobs na conexão `database`, fila `emails`. O consumidor confirma aceitação pelo SMTP antes de atualizar `last_sent_at`, `last_sent_type`, `last_payload` e `trigger_state`. A aceitação indica que o servidor SMTP assumiu a mensagem. Entrega, bounce e pasta de spam são verificados no provedor e na caixa autorizada.

## 1. Pausar e fazer backup

1. No painel de Cron Jobs, anote o executável PHP, o caminho da aplicação, o fuso e o comando atual. Pause o cron `engagement-dispatch.php` das 08:17 e qualquer outro produtor de engajamento. Pause também qualquer consumidor de `emails`. Mantenha o cron `pdf-cache-dispatch.php` a cada minuto.
2. Bloqueie chamadas ao endpoint de disparo durante o corte. Desabilite a integração chamadora e esvazie temporariamente `ENGAGEMENT_ENDPOINT_TOKEN` no arquivo `.env` da hospedagem. Faça backup privado do `.env` e dos arquivos da versão anterior via FTP. Recarregue a configuração após cada alteração de `.env`. Se houver cache, crie e execute uma única vez, pelo painel, o comando `/CAMINHO/PHP /home/pgbody/domains/pgbodytracker.com.br/public_html/artisan config:clear` e remova a entrada temporária. Confirme que o endpoint voltou a responder 403 sem registrar o token ou o corpo da chamada.
3. Confirme que execuções iniciadas antes da pausa terminaram. No phpMyAdmin, exporte estrutura e dados de `jobs`, `user_engagements`, `migrations` e, se existir, `failed_jobs`. Como PDFs continuam em execução, use a exportação de `jobs` como referência e para recuperação seletiva. Guarde exportações e logs em local privado com acesso restrito.

## 2. Aplicar o schema e publicar via FTP

1. No banco selecionado, revise `SHOW CREATE TABLE jobs` e `SHOW CREATE TABLE user_engagements`. Confirme InnoDB, a chave única de `user_engagements.user_id` e o índice de `jobs.queue`. Se `failed_jobs` já existir, confira `SHOW CREATE TABLE failed_jobs` e a compatibilidade com o driver `database-uuids`. A tabela precisa de `uuid` preenchido e único, `connection`, `queue`, `payload`, `exception` e `failed_at`.
2. Execute [pgbt-001-schema.sql](pgbt-001-schema.sql) no phpMyAdmin e confira os dois novos campos nulos e a estrutura de `failed_jobs`. Em uma tabela legada compatível nos demais campos e sem `uuid`, use estes passos durante uma janela que impeça gravações de falha. Pare e revise se a estrutura divergir em outros campos.

   ```sql
   ALTER TABLE failed_jobs ADD COLUMN uuid VARCHAR(255) NULL;
   UPDATE failed_jobs SET uuid = UUID() WHERE uuid IS NULL;
   ALTER TABLE failed_jobs
       MODIFY COLUMN uuid VARCHAR(255) NOT NULL,
       ADD UNIQUE KEY failed_jobs_uuid_unique (uuid);
   ```

3. Se o banco já tem a tabela de controle `migrations`, registre as duas migrations manuais **depois** de conferir o schema. Execute o bloco em uma única submissão.

   ```sql
   START TRANSACTION;
   SET @pgbt_batch = (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations);
   INSERT INTO migrations (migration, batch)
   SELECT '2026_12_25_000001_add_pending_digest_to_user_engagements', @pgbt_batch
   FROM DUAL WHERE NOT EXISTS (
       SELECT 1 FROM migrations WHERE migration = '2026_12_25_000001_add_pending_digest_to_user_engagements'
   );
   INSERT INTO migrations (migration, batch)
   SELECT '2026_12_25_000002_create_failed_jobs_table', @pgbt_batch
   FROM DUAL WHERE NOT EXISTS (
       SELECT 1 FROM migrations WHERE migration = '2026_12_25_000002_create_failed_jobs_table'
   );
   COMMIT;
   ```

   Se a tabela de controle estiver ausente, arquive o registro do SQL aplicado com a versão do deploy. Reconcilie o histórico completo de migrations antes de um futuro deploy via Artisan.

4. No `.env`, defina `QUEUE_FAILED_DRIVER=database-uuids`, `ENGAGEMENT_DISPATCH_ENABLED=false`, `ENGAGEMENT_PILOT_USER_ID=` e `ENGAGEMENT_JOB_MAX_AGE_MINUTES=120`. Use o SMTP configurado nas variáveis `MAIL_*` da instalação. O digest usa o mailer `smtp` explicitamente. Mantenha o restante da configuração de filas e e-mail da aplicação.
5. Publique via FTP todos os arquivos de runtime alterados em `app/`, `config/` e `scripts/`. Mantenha as migrations no release versionado. Recarregue o cache de configuração conforme o passo 1. Use o mesmo executável PHP compatível com a aplicação e as dependências instaladas. Confirme que o usuário do cron tem escrita em `storage/framework` e acesso ao banco de filas. O script cria `storage/framework/email-queue.lock`. Mantenha esse arquivo no mesmo diretório e inode enquanto houver possibilidade de um worker em execução.
6. Execute uma vez o comando abaixo via Cron Jobs. Remova a entrada temporária após a execução. Substitua `/CAMINHO/PHP` pelo binário anotado e `/CAMINHO/PRIVADO` por um diretório gravável fora de `public_html`.

   ```sh
   /CAMINHO/PHP /home/pgbody/domains/pgbodytracker.com.br/public_html/scripts/email-queue-dispatch.php --check >> /CAMINHO/PRIVADO/email-queue.log 2>&1
   ```

   Confirme `Email queue preflight passed.`. A verificação cobre a configuração e as colunas, sem reservar jobs nem testar as credenciais do SMTP. Se o PHP CLI não tiver PCNTL, execute os comandos do consumidor com o prefixo `/CAMINHO/timeout --signal=KILL 55s` (GNU Coreutils) e acrescente `--external-timeout` aos argumentos do script, antes da redireção. O limite externo é obrigatório nesse modo. Se ambos estiverem indisponíveis, mantenha o consumidor pausado até o provedor disponibilizar um deles.

## 3. Limpar somente o backlog legado revisado

Use o timestamp Unix do **instante em que os produtores antigos foram pausados**, incluindo o fuso correto, no lugar de `0`. O valor `0` torna a consulta inerte. A seleção exige a classe exata nos dois campos JSON padrão do Laravel, a fila `emails`, zero tentativas e ausência de reserva. Primeiro rode o bloco como está e confira a lista de IDs, total e faixa de datas. Os 888 jobs são a contagem informada antes do corte. Investigue qualquer divergência e mantenha o restante da fila intacto.

```sql
SET @cutoff = 0;
SET @digest_job = CONCAT_WS(CHAR(92), 'App', 'Jobs', 'SendEngagementDigestEmailJob');

SELECT id, created_at
FROM jobs
WHERE queue = 'emails'
  AND attempts = 0 AND reserved_at IS NULL
  AND created_at < @cutoff
  AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(payload), payload, '{}'), '$.displayName')) = BINARY @digest_job
  AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(payload), payload, '{}'), '$.data.commandName')) = BINARY @digest_job
ORDER BY id;
```

Após revisar a seleção e confirmar o backup, rode **o mesmo bloco em uma única submissão**, substituindo `SELECT id, created_at` por `DELETE`, removendo `ORDER BY id` e acrescentando `SELECT ROW_COUNT() AS jobs_removed;` ao final. Confira se o total removido corresponde ao revisado e repita a consulta somente leitura para confirmar que o recorte ficou vazio. Registros com tentativas, reserva, outro tipo ou JSON inválido exigem revisão individual. Preserve `last_sent_at` e `trigger_state` históricos. Os valores gravados pelo código antigo representam enfileiramento e podem adiar novos envios até decorrer o cooldown vigente.

## 4. Piloto com um único usuário autorizado

1. Escolha uma conta de teste autorizada, ativa, com papel `MANAGER` ou `ROOT`, caixa sob controle do operador e dados sintéticos. Confira que opt-out, preferências, regras e cooldown permitem o digest. Use o ID interno em `ENGAGEMENT_PILOT_USER_ID`, defina `ENGAGEMENT_DISPATCH_ENABLED=true` e recarregue a configuração. Mantenha os crons regulares de engajamento e o endpoint desabilitados. Confirme que `SELECT COUNT(*) FROM jobs WHERE queue = 'emails';` retorna zero antes do piloto. Se houver outros jobs na fila, mantenha o consumidor pausado até esclarecer o recorte.
2. Execute uma vez o comando abaixo via Cron Jobs, com `ID_AUTORIZADO` substituído pelo mesmo inteiro. Confira `Emails that would be queued: 1`. Se o resultado for zero, verifique elegibilidade e use uma conta que satisfaça as regras vigentes.

   ```sh
   /CAMINHO/PHP /home/pgbody/domains/pgbodytracker.com.br/public_html/scripts/engagement-dispatch.php --user_id=ID_AUTORIZADO --dry-run >> /CAMINHO/PRIVADO/engagement-dispatch.log 2>&1
   ```

3. Execute esse comando uma vez sem `--dry-run`. Confira `Emails queued: 1`, um único job em `emails` e `pending_digest_token` preenchido para a conta do piloto. Compare `last_sent_at` com o valor anotado antes do piloto. Remova a entrada temporária.
4. Execute uma vez o consumidor sem `--check`, usando o modo de timeout verificado. Confira a saída do worker, o evento `engagement.digest.transport_accepted`, a fila vazia, a reserva limpa, `last_sent_at` atualizado e ausência de novas falhas relacionadas. Confira a caixa do piloto separadamente. Em caso de erro, mantenha o piloto e revise os passos de recuperação.

## 5. Ativar e acompanhar

Limpe `ENGAGEMENT_PILOT_USER_ID`, mantenha `ENGAGEMENT_DISPATCH_ENABLED=true` e recarregue a configuração. Restaure o token do endpoint apenas se a integração ainda for utilizada. Configure os dois crons abaixo no fuso do painel (a primeira linha consome; a segunda enfileira).

```cron
* * * * * /CAMINHO/PHP /home/pgbody/domains/pgbodytracker.com.br/public_html/scripts/email-queue-dispatch.php >> /CAMINHO/PRIVADO/email-queue.log 2>&1
17 8 * * * /CAMINHO/PHP /home/pgbody/domains/pgbodytracker.com.br/public_html/scripts/engagement-dispatch.php >> /CAMINHO/PRIVADO/engagement-dispatch.log 2>&1
```

Se precisar do watchdog externo, use este comando no primeiro cron.

```cron
* * * * * /CAMINHO/timeout --signal=KILL 55s /CAMINHO/PHP /home/pgbody/domains/pgbodytracker.com.br/public_html/scripts/email-queue-dispatch.php --external-timeout >> /CAMINHO/PRIVADO/email-queue.log 2>&1
```

Após as primeiras execuções, compare profundidade e idade da fila, contagem de falhas e eventos `queued`, `transport_accepted`, `attempt_failed`, `failed` e `discarded_*` no canal Laravel configurado. As linhas do worker incluem o resultado do job na fila. Um job descartado também termina normalmente, então confirme aceitação pelo evento específico.

```sql
SELECT queue, COUNT(*) AS total, MIN(created_at) AS oldest_unix
FROM jobs WHERE queue = 'emails' GROUP BY queue;

SELECT COUNT(*) AS failures_last_24h
FROM failed_jobs
WHERE queue = 'emails' AND connection = 'database'
  AND failed_at >= NOW() - INTERVAL 1 DAY;
```

Rotacione os logs privados e restrinja acesso às tabelas de fila. Os eventos usam um identificador aleatório por digest. A coluna `failed_jobs.payload` guarda o job serializado, com ID interno e razões agregadas, para diagnóstico restrito.

## 6. Recuperação, limites e rollback

- O consumidor usa lock de arquivo por instalação, processa até dez jobs, para quando a fila esvazia e aplica orçamento de 45 segundos entre jobs. O job em andamento pode consumir até 30 segundos no modo PCNTL. O timeout de socket SMTP é de dez segundos. O watchdog GNU, quando usado, encerra a execução inteira após 55 segundos. A janela de reserva do Laravel de 90 segundos permanece maior que ambos os limites de job. Mantenha um consumidor por instalação e o lock em armazenamento que suporte `flock`.
- Rejeições e exceções tentam novamente até três vezes no cron, com backoff de 60 segundos para exceções tratadas. Uma interrupção abrupta permite nova reserva após `retry_after`. Um descarte por expiração, opt-out ou falta de relevância encerra o job sem enviar. O prazo considera quando a reserva original foi criada. Após falha terminal, a reserva é liberada. Se a limpeza falhar ou a linha da fila sumir, uma nova reserva pode substituir a antiga após o prazo. Um job antigo que reapareça perde a autorização de envio e é descartado.
- Uma falha após o SMTP aceitar a mensagem e antes de o banco confirmar o estado, ou uma desconexão enquanto o cliente espera a confirmação SMTP, pode causar reenvio. SMTP não oferece transação conjunta com o banco nem deduplicação garantida. Após timeout, confirme o estado com o provedor antes de um disparo manual. Uma falha após o commit e antes da remoção da fila é segura para reprocessar porque a reserva já foi liberada. O envio mantém locks nas linhas da conta e de engajamento por até a operação terminar. A alteração de opt-out concluída antes do processamento é respeitada. Uma alteração concorrente pode aguardar o fim de um envio já iniciado.
- Após corrigir a causa de falha terminal, faça um **novo disparo** alvo com `--dry-run` e depois `--user_id=ID_AUTORIZADO`, ou deixe o agendamento diário reavaliar. Evite reintroduzir diretamente jobs de `failed_jobs` ou do backup legado. As antigas reservas não garantem relevância nem segurança para replay. Trate timeouts repetidos, crescimento da fila e falhas no registro como incidentes operacionais.
- Para reverter, pause os dois crons de engajamento, bloqueie o endpoint e aguarde o worker sair. Com o código novo, use `ENGAGEMENT_DISPATCH_ENABLED=false` e limpe o cache. Restaure via FTP os arquivos anteriores e mantenha o cron antigo de engajamento pausado. Preserve as colunas adicionais, `failed_jobs` e o estado dos envios já aceitos. Se houver jobs novos pendentes, deixe-os sem consumo e exporte-os para análise antes de nova ativação. A versão anterior pode enviar esses jobs sem revalidação. Evite rodar `migrate:rollback` ou restaurar a exportação integral de `jobs` sobre a fila viva, pois há trabalhos de PDF e histórico de falhas compartilhados.

## 7. Diagnosticar falha do dry-run depois do preflight

O `--check` do consumidor confere fila, tabelas, colunas e configuração SMTP. O `engagement-dispatch.php --dry-run` carrega o serviço de seleção, os modelos e as preferências. Ele não prepara a mensagem nem chama o SMTP. Um preflight bem-sucedido não verifica esse caminho.

Com os crons regulares de engajamento pausados, repita somente o dry-run alvo pelo painel. Use o mesmo binário PHP e diretório absoluto do preflight. No canal privado do Laravel, procure `engagement.digest.dispatch_failed` no horário da tentativa. O evento inclui `phase`, `failure_kind`, `error_class`, `error_file`, `error_line`, versões de PHP e Laravel e `config_cached`. Quando o erro vem de uma dependência, `caller_file` e `caller_line` identificam a chamada em `app/`, se disponível. Os caminhos são relativos à aplicação. Mensagens de exceção, argumentos do comando e stack traces ficam fora do evento.

| Sinal | O que conferir |
| --- | --- |
| `load_config` | Confirme `config/engagement.php` no diretório efetivo e execute `artisan config:clear` com o PHP do cron se o cache estiver ativo. Restaure a restrição de piloto antes de repetir o dry-run. |
| `class_not_found` em `resolve_service` ou `dispatch_due_users` | Verifique a presença e a capitalização dos arquivos no FTP, além do namespace na linha indicada. Confirme o caminho da aplicação usado no cron. Em ambiente com classmap autoritativo, reconstrua o autoload no artefato completo da mesma versão, com o Composer e o lockfile usados no release. |
| `check_service_version` | O serviço carregado não expõe `pendingDigestExpired`, introduzido na PGBT-001. Republique `EngagementDigestService.php` a partir do mesmo release do comando e confirme o arquivo que o PHP efetivamente carrega. |
| `method_not_found`, `constant_not_found` ou `function_not_found` | Compare a chamada na linha indicada com os arquivos da mesma versão. No dry-run, confira o modelo `UserEngagement`, as relações e papéis de `User` e o Laravel instalado. A versão fixada no lockfile, 8.83.29, inclui `lazyById()`. Para função ausente, confira também as extensões do PHP CLI. |
| `invalid_method_receiver` | Confira o tipo do valor na linha indicada. Se o erro estiver em `pendingDigestExpired()`, verifique se o modelo `UserEngagement.php` publicado define o cast `datetime` de `pending_digest_at`. |
| `php_parse_error` | Compare o arquivo indicado com o release, confira o modo binário de transferência e a compatibilidade do PHP CLI. |
| `database_query` | Use o SQLSTATE e a linha indicada para revisar o schema no phpMyAdmin. |
| Nenhum evento do comando | Revise o arquivo de saída do cron e confirme o binário PHP, `vendor/autoload.php`, `bootstrap/app.php` e o caminho de `app/Console/Commands/DispatchEngagementDigest.php`. Uma falha antes de iniciar o comando não gera o evento. |

Se o release PGBT-001 já estiver completo, a correção de diagnóstico exige republicar **somente** `app/Console/Commands/DispatchEngagementDigest.php`. Para reconciliar um FTP parcial, publique os arquivos abaixo juntos, a partir da mesma revisão, com o cron de engajamento ainda pausado.

- `app/Console/Commands/DispatchEngagementDigest.php`
- `app/Http/Controllers/Engagement.php`
- `app/Jobs/SendEngagementDigestEmailJob.php`
- `app/Models/UserEngagement.php`
- `app/Services/Engagement/EngagementDigestService.php`
- `app/Services/Engagement/EngagementDigestDelivery.php`
- `app/Services/Engagement/EngagementDigestTransport.php`
- `config/engagement.php`
- `scripts/engagement-dispatch.php`
- `scripts/email-queue-dispatch.php`

Depois, recarregue a configuração se houver cache e valide novamente o preflight e o dry-run do piloto. Com `ENGAGEMENT_DISPATCH_ENABLED=false`, o dry-run retorna zero usuários por design. Se o dry-run continuar falhando, use os campos sanitizados do novo evento para localizar a dependência antes de habilitar o consumidor regular. Este ajuste de diagnóstico não requer alteração de schema.
