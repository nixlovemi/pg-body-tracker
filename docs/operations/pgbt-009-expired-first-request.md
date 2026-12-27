# PGBT-009 — recuperação do primeiro pedido expirado

O run 52045586893 avançou `deploy-requests/production` para
`24d4f56ac23d1a2a072ae3aaa16fcbc7108811eb` e falhou na confirmação. O pedido
`ec6fce5e-479a-4731-a45c-37d1baba5769`, sequência 1, expirou em
2026-12-27 03:40:36 UTC. A instalação anterior ainda atende a URL de status
pelo fallback que renderiza `site.404` com HTTP 200 e HTML. A release
499079892 contém a rota de status no pacote original. A confirmação HTTP
continua exigindo 200, JSON autenticado e a identidade exata do recibo.

A [recuperação da PR #50](../deployment-recovery-beta-4.2.0.md) tratou a
release publicada com a ref ainda no bootstrap. Esta intervenção se aplica
somente à ref com o pedido expirado acima. Uma divergência em qualquer gate
encerra esta intervenção e exige revisão do incidente.

## Preparar a janela

1. Revisar e integrar a PR pelo fluxo normal. Aguardar o CI de main. Conferir
   novamente as proteções de main, tag, ref e environment `production`,
   inclusive revisão humana, main como única branch e sem bypass
   administrativo. Manter `PGBT_DEPLOY_PUBLICATION_ENABLED` ausente durante
   revisão e CI.
2. Verificar disponibilidade do artefato **17947768338**, do run
   **52041273791**, com expiração registrada pela API em
   **2026-12-28 02:00:02 UTC**. Se estiver expirado, indisponível ou sem
   comprovação de integridade, parar. Este procedimento exige os bytes do
   artefato original, além de comparar os dois assets publicados. Qualquer
   recuperação após a expiração exige revisão separada.
3. Repetir as seções A e B do
   [runbook supervisionado](pgbt-009-first-supervised-deploy.md) aplicáveis à
   janela, incluindo inventário, configuração de status, backup fresco
   restaurado, schema, quota, PHP e preparação para drenar os crons legados.
   Usar a ref, tag, release e ledger existentes.
4. Antes da janela, configurar um environment dedicado
   `production-confirmation`, restrito a main, com aprovação humana e sem
   bypass. Replicar somente o secret `PGBT_DEPLOY_STATUS_TOKEN` e configurar
   a variável `PGBT_DEPLOY_STATUS_URL` com
   `https://pgbodytracker.com.br/api/v1/deploy/status`. Configurar
   `PGBT_DEPLOY_SIGNING_PUBLIC_KEY` com o PEM da chave pública de produção,
   conferido com o arquivo privado `control/deploy-signing-public.pem` do
   host. Conservar a chave privada de assinatura somente no environment
   `production` e no armazenamento aprovado.

## Reconfirmar que o host nunca recebeu o pedido

Registrar a revisão em local privado, em UTC, com operador, fonte de cada
observação e identificador opaco de evidência. Fazer a inspeção em modo
somente leitura, com polling, prepare manual, apply e FTP concorrente
suspensos. Confirmar a exclusão mútua pelo lock de deploy existente e revisar
os logs e registros desde a publicação original.

- Exigir o ledger completo com `schema=1`, `status=idle`,
  `highest_sequence=0` e identidade toda nula.
- Confirmar ausência de tentativa de recepção (logs, `state/poll-ref.json`,
  tombstone em `state/seen-requests` e `staging/incoming`), de staging
  `staging/verified-<UUID antigo>` e de evidência de execução (lifecycle,
  journal/backup de overlay, histórico ou recibo de release).
- Confirmar ausência de `control/poll.enabled`, de agenda de polling ou
  recepção, de processo concorrente e de `control/execute.enabled`.
  Preservar essa condição até verificar o novo pedido no GitHub.

Falha de leitura, evidência incompleta, indício de uso anterior, ledger
diferente ou atividade concorrente bloqueiam a publicação. Preservar todo
o estado para investigação. O job valida a estrutura, a identidade e a
idade do atestado operacional. A constatação no host e a revisão do registro
privado são responsabilidade do operador e do aprovador do environment.

## Publicar somente o pedido substituto

Dentro da janela, despachar **Publish existing verified tag** em main com
`tag=beta.4.2.0`, `sequence=1`, `backup_confirmed=true`,
`recover_expired_first_request=true` e `recover_partial_release=false`.
Preencher `expired_request_evidence` com o JSON abaixo, substituindo
`record` e `checked_at` pelos valores reais. O timestamp UTC precisa ter
no máximo 15 minutos quando o job protegido validar a evidência, inclusive
na checagem final antes do push. Manter o registro original e os detalhes
do host em local privado.

```json
{
  "record": "IDENTIFICADOR-DO-REGISTRO-PRIVADO",
  "checked_at": "AAAA-MM-DDTHH:MM:SSZ",
  "previous_ref": "24d4f56ac23d1a2a072ae3aaa16fcbc7108811eb",
  "previous_request_id": "ec6fce5e-479a-4731-a45c-37d1baba5769",
  "ledger": {
    "schema": 1,
    "highest_sequence": 0,
    "request_id": null,
    "status": "idle",
    "manifest_sha256": null,
    "commit": null
  },
  "no_receipt": true,
  "no_staging": true,
  "no_execution": true,
  "polling_disarmed": true
}
```

Após o job de pacote, revisar o atestado e as proteções, reconfirmar que o
host segue desarmado e o ledger idle/0, habilitar a flag de publicação na
janela e aprovar manualmente `production`. Se o atestado ficar velho,
cancelar antes da aprovação e recomeçar com evidência atual somente após
constatar que a ref continua exatamente no pedido expirado. Em caso de
falha ou resultado incerto, conferir a ref antes de qualquer ação.

O job valida CI do SHA original, artefato, release e bytes, autentica o pedido
expirado e faz um push fast-forward cujo único pai é o commit do pedido
expirado. O substituto tem novo UUID, emissão e expiração de uma hora. A saída
registra o SHA da ref e o UUID novos. O sucesso desse job registra somente a
publicação. Conferir o SHA, UUID, sequência, tag, commit e manifesto na ref e
remover a flag após a publicação supervisionada.

## Preparar, aplicar e confirmar

Com autorização operacional própria e o novo pedido ainda válido, usar a
recepção única da seção C do runbook, seguida da revisão de overlay e
migrations da seção D e do apply único da seção E. Manter polling recorrente
desarmado. Usar o novo UUID em todos os registros e aprovações. Após expiração,
divergência ou falha de recepção/apply, interromper e preservar o estado.
Esta intervenção permite uma única substituição e deixa intactos os gates
de expiração e de replay do host.

Após o apply, despachar **Confirm first deployment recovery** em main com
`request_commit` e `request_id` publicados acima. O job somente leitura
confere a ref, a assinatura e o pai exato, e consulta o endpoint autenticado
para validar UUID, sequência, tag, commit e manifesto do recibo. A consulta
pode confirmar um apply já concluído depois que o pedido expirar. Ela não
autoriza prepare ou apply após a expiração.

- Com **Exact release receipt confirmed**, conferir o status privado e fazer
  os checks funcionais da seção E antes de encerrar o incidente.
- HTTP 404 após o apply pode indicar rota ausente, configuração ausente ou
  token rejeitado. Verificar configuração e token em local privado.
- HTTP 200 com HTML, JSON inválido e identidade divergente são falhas.
  O timeout identifica a última observação, como recibo pendente, HTTP
  429/503 ou falha de transporte. Os diagnósticos omitem token e corpo.
  Investigar e repetir somente a confirmação de leitura após a correção
  operacional. Uma falha de confirmação não é autorização para outro apply.

Pedidos posteriores continuam bloqueados até o fluxo normal obter pelo
endpoint um recibo exato do pedido anterior. Acompanhar separadamente o
aceite funcional e a decisão de habilitar polling recorrente.
