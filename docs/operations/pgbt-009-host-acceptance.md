# PGBT-009 — 3G: bootstrap desarmado e aceite do servidor

**Limite:** preparar e provar o controle; não publicar, aplicar ou agendar release.
O host não tem SSH; usar o File Manager e um cron temporário executado pelo
mesmo usuário dos crons atuais. Não deixar comandos permanentes de teste.
Usar paths físicos confirmados pelo operador, nunca inferidos a partir de URLs.

## 1. Antes de qualquer mudança no host

- Exportar os seis crons (horários, comandos, timezone IANA, logs); mantê-los
  inalterados durante 3G. Confirmar PHP CLI absoluto 8.3 / PHP web 8.3.
- Congelar alterações FTP; guardar cópia integral (incluindo ocultos, vendor,
  storage, fotos, uploads, regras Apache e permissões) e dump consistente de
  MariaDB em armazenamento externo privado. Restaurar em sandbox sem acesso a
  SMTP real, endpoints externos ou banco de produção; conferir SHA-256,
  arquivos, dados, login e PDF sintético. Não registrar dados reais no GitHub.
- Conferir quota da conta, tamanho real e filesystem de app e controle;
  4 GiB é teto lógico máximo do deploy, não capacidade garantida pelo host.
  Não usar backup externo como parte da quota de staging.
- Confirmar document root fixo igual à raiz do app. O isolamento por regras
  Apache é uma exceção de hospedagem; não ocultar o bloqueador no preflight v2.
  Qualquer outro bloqueador ou divergência de regras exige revisão.

## 2. Empacotar e instalar somente ferramentas privadas

No checkout revisado da PR (após CI verde), em máquina de desenvolvimento:

```sh
python3 scripts/build-bootstrap-control.py --out /tmp/pgbt-3g-control
```

A saída é o SHA-256 do inventário, obtido independentemente do host. O diretório
contém somente os arquivos listados no bootstrap, SQL de metadata e suas somas;
não contém aplicação/runtime, credenciais, fixtures, backup ou chaves. Enviar
os arquivos em modo binário (preservar LF) para `<PRIVATE>/control` via painel.
O ZIP, se usado como transporte, deve ser extraído **fora** da web root; não
deixar o ZIP no control. PRIVATE e control devem existir, 0700, pertencentes
ao usuário cron; cada arquivo 0600, inclusive os .sh (executados por Bash).
Pode reutilizar a raiz privada planejada se as subpastas operacionais estiverem
vazias. Se já existir estado, logs de incidente, backup ou staging, não apagar
nada: parar e revisar o inventário privado. Guardar logs antigos fora do
novo controle, sem alterar os originais. Não instalar a chave privada no host.
O bootstrap não exige chave pública/token ainda e rejeita arquivos extras.

Cron temporário (substituir todos os placeholders; não copiar literalmente):

```sh
umask 077; bash '<PRIVATE>/control/bootstrap-host.sh' init '<APP>' '<DOCUMENT_ROOT>' '<PRIVATE>' '<PHP_CLI>' '<CONTROL_SHA256>' > '<PRIVATE>/3g-bootstrap.log' 2>&1
```

Usar um cron de execução única, remover após a primeira execução; não reenviar
init após erro. Em caso de queda durante criação, preservar o estado parcial e
pedir revisão. Init rejeita estado existente, nunca recria inodes ou zera ledger.
O script compara o inventário/hash do controle e os dois .htaccess efetivos,
valida PHP 8.3, cria só diretórios privados e locks 0600 e ledger idle sequência
zero; testa locks com descritores herdados PHP reais, status privado idle e
rename de canário dentro do filesystem privado. Não escreve no app nem altera
o banco, cron, manutenção, GitHub ou aprovações. Arquivos PHP são validados
com -l. A mensagem final indica **controle local**, não aceite do host.

Cron temporário seguinte, somente depois de init aprovado (pode repetir verify):

```sh
umask 077; bash '<PRIVATE>/control/bootstrap-host.sh' verify '<APP>' '<DOCUMENT_ROOT>' '<PRIVATE>' '<PHP_CLI>' '<CONTROL_SHA256>' > '<PRIVATE>/3g-verify.log' 2>&1
```

O log esperado contém `BOOTSTRAP LOCAL CHECK PASSED (disarmed; host acceptance still pending)`.
A verificação não reseta o estado; cria/remove apenas canário privado de rename.
Enviar somente as linhas OK/FAIL e o resumo, não caminhos, tokens ou logs brutos.

## 3. Aceite do host (pendente de execução pelo operador)

- Rodar novamente o preflight v2 com o mesmo PHP e paths. O script está fora do
  bundle para evitar misturar diagnóstico com controle; subir temporariamente
  ao diretório privado superior, nunca à web root. O blocker document-root
  igual a APP permanece visível e exige validação explícita a seguir.
- Executar a sonda privada de DB no contexto cron, em janela revisada (boot
  Laravel pode aquecer cache/log): `umask 077; '<PHP_CLI>' '<PRIVATE>/control/server-probe.php' '<APP>' > '<PRIVATE>/3g-db-snapshot.json' 2> '<PRIVATE>/3g-db-probe.err'`.
  Deve retornar schema 1, fingerprint de identidade e snapshot MariaDB 10.6
  com 30 migrations únicas já reconciliadas, sem DDL ou leitura de dados de
  negócio. Comparar com a auditoria anterior e o banco identificado no painel;
  compartilhar somente contagem/sucesso, manter hashes completos privados.
- Verificar HTTPS canônico sem redirect, login, home, JS/CSS e arquivos
  públicos autorizados. Provar bloqueio HTTP 403/404 usando somente nomes
  sintéticos inexistentes nos prefixos privados (por exemplo
  /scripts/pgbt-3g-canary.txt, /vendor/pgbt-3g-canary.txt,
  /public/.pgbt-3g-canary); nunca solicitar .env, dumps ou fotos privadas.
  Verificar Apache aliases, listagem desabilitada e regras filhas pelo painel.
- Em **sandbox separado**, com document root e DB restaurados/testados,
  exercitar 503 GET/POST/assets e retorno, lock real, concorrência com guard,
  suspensão e drenagem de jobs, identidade de DB, caches, PHP web/OPcache,
  Laravel Scheduler desabilitado por padrão, PDF com binário real,
  falha/recuperação. Usar exclusivamente dados sintéticos para testes
  funcionais e impedir SMTP/envios reais. Não criar marker de manutenção
  no site ativo durante 3G. Não afirmar que o teste de fixture prova Apache
  ou quota do provedor.
- Testar download HTTPS e redirecionamento CDN com um asset público
  descartável revisado, sem credenciais, usando as mesmas regras de
  fetch-release.php; verificar assinatura, extração e overlay somente em fixture,
  sem armar o controle do host ativo. O ensaio de publicação de Actions deve
  ocorrer em repositório/ambiente descartável, com IDs/endpoints/credenciais
  exclusivos de teste e proteção revisada; não copiar o controlador de produção
  alterando somente um secret. O gate atual é fixado a repo/workflow de produção.
  Nenhuma criação de tag/release/ref em PG para esse ensaio.
- Verificar proteção de main, tags, environment production, ref de requests
  e restrição de aprovação. A flag PGBT_DEPLOY_PUBLICATION_ENABLED continua
  ausente; sem workflow de publicação instalado, sem sequências ou pedidos.
  Antes do primeiro polling, revisar a inicialização da ref bootstrap e o
  cursor: não iniciar prepare --fetch --poll contra a ref inicial que não
  contém request.json/request.sig. Primeiro pedido válido deve ser sequência 1.
  Não limpar cursor/ledger para resolver download falho.

## 4. Gate de passagem para 3H (checklist de evidências humanas)

| Evidência | Aceite |
|---|---|
| CI do SHA de 3G | Quatro jobs verdes + testes bootstrap PHP real |
| Upload privado | Inventário SHA exato, init/verify sem arms |
| Host PHP, Apache e aliases | CLI/web 8.3, regras exatas, isolamento sintético, 503/retorno sandbox |
| Locks e filesystem | Contenção, herança, rename privado, espaço/quota comprovados |
| MariaDB | Identidade correta, ledger reconciliado e schema conferido |
| Backup | FTP integral/DB consistente, checksums e restauração efetivamente testada |
| Ensaio | Runtime, fetch/CDN, overlay, falhas/recovery, PDF e scheduler em ambiente isolado |
| Publicação | Workflow descartável aprovado e proteções de produção verificadas |
| Operação | Crons atuais preservados, logs privados, janela e recuperação aprovadas |

Somente após evidências e autorização expressa passar a 3H. Em 3H revisar
reconciliação FTP/manifesto do primeiro pacote real, backups frescos, preparar
chave RSA 3072–8192 dedicada (pública no host, privada no environment), token
64 hex privado, configurar endpoint/status após runtime novo, armar
supervisionadamente e cortar os crons sob drenagem. O executor abre o site
somente após health; scheduler único só depois da publicação e verificação,
sem sobrepor os seis crons antigos. Se houver falha, não retornar o ledger a zero
nem reexecutar pedido, preservar evidência e aplicar runbook de recovery.
