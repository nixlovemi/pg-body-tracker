# PGBT-009 — 3H: primeiro deploy supervisionado

Status: preparação. PR #49; não é autorização para aplicar um release.
O operador optou por dispensar o ensaio de publicação em repo descartável.
Risco aceito: a cadeia GitHub → request assinado → overlay/DB → recibo ainda
não foi ensaiada ponta a ponta no host. Qualquer erro interrompe a sequência.
Não pressupor ausência de usuários. Executar durante janela curta acordada.

## A. Proteções, antes de registrar o workflow

- Configuração observada no painel em 26/12/2026: environment `production`
  com required reviewer nixlovemi, bypass administrativo desabilitado e
  somente main permitida. Como o operador é mantenedor único, autoaprovação
  permanece permitida: exige ação humana, mas não segregação de funções.
  Main exige PR, os quatro checks GitHub Actions, branch atualizada,
  resolução de conversas e sem bypass, force push ou exclusão; revisão
  independente de PR não é obrigatória. Ruleset ativo para todas as tags
  impede updates/deletions/force push e permite criação. Ruleset ativo
  para `deploy-requests/production` impede exclusão e force push, permite
  criação e avanços fast-forward; sem bypass. A identidade GITHUB_TOKEN
  do workflow não tem exclusividade de avanço nessa regra: autoridade
  de aplicação depende da assinatura do pedido, sequência e aprovações
  privadas; outro escritor autorizado pode causar bloqueio operacional
  ao avançar a ref sem assinatura. Não afrouxar as proteções para resolver
  uma falha; verificar o avanço pelo job real supervisionado.
- Verificar os pins de Actions do candidato e revisar explicitamente o diff.
  Manter `PGBT_DEPLOY_PUBLICATION_ENABLED` ausente. Não armar o servidor.
- Criar a chave RSA dedicada (3072–8192 bits) e token 64 hex aleatório em
  máquina confiável, em diretório privado, sem eco, shell tracing, commits ou
  chat. Guardar chave privada somente no armazenamento aprovado e no secret
  do environment; instalar apenas chave pública em control/deploy-signing-public.pem
  e token em control/status-token (0600, token com LF, owner cron/web correto).
  Não reutilizar chave/token OCITARE. Secrets de production:
  `PGBT_DEPLOY_SIGNING_PRIVATE_KEY`, `PGBT_DEPLOY_STATUS_TOKEN`.
  Variable de production: `PGBT_DEPLOY_STATUS_URL=https://pgbodytracker.com.br/api/v1/deploy/status`.
- Inicializar uma única vez a branch de pedidos com commit órfão contendo
  APENAS bootstrap.json, bytes `{"schema":1,"sequence":0}` + LF; verificar a
  ref não existente antes e conferir o conteúdo publicado. Não derivar de main
  e não recriar ref ou ledger existentes. Nunca iniciar polling sobre bootstrap.
- Depois de verificar proteções, registrar exatamente o candidato
  docs/operations/package-tag.yml.example em .github/workflows/package-tag.yml
  na PR #49, revisar CI, retirar draft, fazer merge com SHA esperado,
  aguardar CI **push main** do SHA resultante (todos quatro jobs/steps
  exigidos por verify-deploy-ci.py). CI de PR não substitui esse gate.
  Definir tag nova e imutável nesse SHA; confirmar ausência de release/tag
  colidente. Não publicar até B ser validada.

## B. Preparação do host, ainda sem execução

- Revalidar 3G: controle privado instalado/inventário exato e desarmado,
  ledger idle/sequence 0, locks permanentes, PHP real, regras Apache, quota
  suficiente e exceção conhecida de document root. Verificar identidade e
  esquema MariaDB com a referência conciliada: 30 migrations únicas no baseline.
  Qualquer divergência: parar. Não executar DDL para resolver um gate.
- Backup FTP completo (incluindo ocultos, storage, vendor, uploads, permissões)
  e DB consistente, externo/privado, com SHA-256 reais e restauração testada.
  Congelar FTP manual e janela com acesso às ferramentas de recuperação.
  Backup fresco é obrigatório; não usar somente o backup anterior à janela.
- Exportar seis crons, confirmar timezone IANA e que nenhum job de aplicação
  contorna a pausa. Preparar desativação temporária e drenar processos antigos
  antes do apply. Não presumir que a trava protege crons legados não guardados.
  Não reabilitar cron antigo junto ao novo Scheduler.
- Configurar, no .env privado, PGBT_DEPLOY_STATUS_PRIVATE_ROOT com o path
  físico confirmado do controle privado (raiz, não /control); garantir que
  o PHP web consiga ler o estado (mesmo owner/permissões, não relaxá-las).
  Manter PG_SCHEDULER_ENABLED=false durante primeiro deploy. Confirmar
  APP_ENV=production e APP_DEBUG=false. Não divulgar .env.
- Verificar que a janela comporta a aprovação do overlay, drenagem, aplicação
  e recibo. O pedido expira em 3600 s e o job aguarda recibo por 2700 s; não
  iniciar enquanto a revisão humana não estiver pronta. Se expirar, parar e
  preservar estado, não disparar novamente.

## C. Publicação e preparação do pedido (supervisionadas)

Somente com A/B concluídas, confirmar sequência 1 e tag/commit exatos.
Habilitar PGBT_DEPLOY_PUBLICATION_ENABLED=true no environment e rodar
workflow manual Publish existing verified tag (tag, sequence=1,
backup_confirmed=true); aprovação humana do job protegido. Revisar gate,
build e release. A publicação cria request assinado, não aplica runtime.
Não iniciar cron permanente. Confirmar ref contém request.json/request.sig
e é o pedido esperado antes de recepção única via cron temporário do host:

```sh
umask 077; '<PHP_CLI>' '<PRIVATE>/control/prepare-release.php' --private-root '<PRIVATE>' --app-root '<APP>' --fetch > '<PRIVATE>/3h-prepare.log' 2>&1
```

Substituir placeholders com os paths reais comprovados no cron. Remover
cron após primeira execução. Exigir estado prepared e UUID/manifesto do
pedido exato. Não apagar incoming, ledger, cursor, locks ou staging em
caso de erro. Não usar --local-input em produção.

## D. Revisão do primeiro overlay e aprovações

Usar o UUID, SHA do manifesto e SHA do commit do pedido autenticado,
mantidos privados. Primeiro gerar plano sem bootstrap-review:

```sh
umask 077; '<PHP_CLI>' '<PRIVATE>/control/plan-ftp-overlay.php' --app-root '<APP>' --stage-root '<PRIVATE>/staging/verified-<UUID>/runtime' --manifest '<PRIVATE>/staging/verified-<UUID>/manifest.json' --manifest-sha256 '<MANIFEST_SHA256>' --expected-sha '<COMMIT_SHA>' > '<PRIVATE>/3h-overlay-initial.json' 2>&1
```

Revisar create/replace/unchanged, conflitos, unmanaged_review e
unmanaged_root_review no próprio ambiente privado. Não encaminhar lista de
nomes, fotos ou dados de usuários. Para todo desconhecido, classificar
manualmente: preserve para recursos locais legítimos (exceto vendor);
quarantine somente arquivo gerenciado conhecido e hash SHA-256 verificado.
Não remover desconhecidos por padrão, bloquear conflitos. Criar
control/bootstrap-review.json 0600 com schema=1, review_sha256 exato do plano,
backup_sha256 real do FTP e decisions com path/action (e sha256 para
quarantine). Não inventar aprovações ou hashes. Sem previous-manifest no
primeiro release.

```sh
umask 077; '<PHP_CLI>' '<PRIVATE>/control/prepare-approvals.php' '<APP>' '<PRIVATE>' > '<PRIVATE>/3h-approvals-draft.json' 2> '<PRIVATE>/3h-approvals.err'
```

Conferir proposta e identidade, hashes das migrations, pending, before,
after_schema_sha256 e todos os backups. Se houver migration pendente,
exigir ensaio de DDL/dados e schema final esperado; não presumir que as
30 migrations reconciliadas incluem novas. Validar o overlay e quota.
Copiar APENAS os objetos revisados para control/overlay-approval.json,
control/migration-approval.json, control/execution-approval.json, 0600.
Completar backups reais, drain_seconds (5–600), web_ftp_quiesced somente
após garantir quiescência e max_private_kib aprovado (máx. 4194304).
Não copiar WARNING/overlay_plan como aprovação.

## E. Apply único e verificação funcional

Depois de aprovações e autorização explícita na janela, desativar crons
legados e confirmar drenagem, sem FTP concorrente. Criar
control/execute.enabled 0600 com conteúdo exato supervised-release-v1 + LF.
Executar uma vez por cron temporário; remover cron após execução:

```sh
umask 077; bash '<PRIVATE>/control/execute-release.sh' apply '<APP>' '<PRIVATE>' '<PHP_CLI>' > '<PRIVATE>/3h-apply.log' 2>&1
```

O executor valida locks/aprovações, fecha admissão, aguarda drenagem,
verifica DB/schema, aplica overlay, trata migrations, limpa caches,
verifica saúde e abre gates para health HTTPS, finaliza recibo. A rota
de status autenticada só confirma sucesso após ledger resolved/lifecycle
succeeded. Qualquer falha/timeout: não repetir apply nem remover marcadores
para forçar sucesso. Usar status privado; watchdog fecha admissão conforme
estado, não restaura nem reexecuta. Após falha, preservar artefatos e seguir
recuperação; depois da fronteira DB nunca fazer rollback de código isolado
como se DB estivesse intacto.

```sh
umask 077; bash '<PRIVATE>/control/execute-release.sh' status '<APP>' '<PRIVATE>' '<PHP_CLI>' > '<PRIVATE>/3h-status.log' 2>&1
```

Confirmar CI de publicação e status privado coerentes com tag/UUID/SHA
e sequência 1. Validar home, login, JS/CSS, tag nos três layouts, login
com conta própria, PDF de avaliação em conta autorizada (PGBT-008 —
não confirmar antes de abrir), logs, cache e filas sem exposição de dados.
Manter supervisão do incidente se falhar. Depois do sucesso, cortar crons
para Scheduler único sob lock e drenagem (timezone confirmado, schedule:list,
config cache e guard), validar cadências e não enviar e-mails de teste
para outros usuários. Remover execute.enabled e desabilitar flag de publicação
após primeiro deploy; polling/retention permanentes são decisão posterior.

## Critérios de aceite

- GitHub: proteções confirmadas; PR/CI main/SHA/tag/release/request coerentes.
- Servidor: backups frescos e restauração, request 1 autenticado, overlay e
  migrations aprovados, apply único com recibo e health.
- Aplicação: login, layout/versão, PDF, assets, filas/Scheduler confirmados.
- Recuperação: nenhuma falha não resolvida; guardar registro privado da janela.
- Registrar evidência no backlog, sem credenciais, hashes privados ou dados
  de pacientes. Não marcar PGBT-009 concluída antes dos checks de produção.
