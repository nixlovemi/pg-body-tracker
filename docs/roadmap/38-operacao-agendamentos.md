# Operação e agendamentos padronizados

- **Prioridade:** P3
- **Estado:** planejado
- **Esforço relativo:** M
- **Dependências:** 09, 23 e 24.

## Evidência e objetivo

`app/Console/Kernel.php` não agenda tarefas; scripts separados disparam PDF, check-ins, engajamento e snapshots.

Tornar rotina, fila e recuperação reproduzíveis em produção sem depender de conhecimento tácito.

**PGBT-001 (engajamento).** O consumidor CLI da fila `emails`, as reservas por usuário e o cooldown após aceitação SMTP estão implementados. A ativação controlada e a confirmação do piloto permanecem pendentes. [Runbook de produção](../operations/pgbt-001-engagement.md).

**PGBT-009 (deploy por tag).** Preflight real executado e schema legado reconciliado, com 30 migrations únicas confirmadas pelo operador. Bash + helper PHP sem proc_open; teto inicial de armazenamento privado e política de retenção definidos. Document root não editável: manter layout legado temporariamente e exigir controle de exposição comprovado antes de ativar. A automação não está ativa; ensaio, reconciliação do FTP, gate de testes, retenção efetiva e coordenação das filas são pré-requisitos. [Plano operacional e fases](../operations/pgbt-009-deploy-preflight.md).

## Arquivos e componentes

`app/Console/Kernel.php`, `app/Console/Commands/*`, `scripts/*`, `config/queue.php`, arquivos de deploy.

## Implementação

1. Inventariar scripts, frequência, duração, entradas e dono operacional de cada rotina.
2. PGBT-009 define um guard privado estável de cron (lock compartilhado, marcador de pausa, drain sob lock exclusivo); novos jobs rastreados em scripts/cron/<nome>.php entram automaticamente no pacote. Agendar pelo mesmo guard sem mudar a CI; migrar todos os comandos existentes uma única vez em janela aprovada. Decisão aprovada: Laravel Scheduler único com callbacks Artisan in-process (sem proc_open), lock individual e guard externo; seis horários versionados no Kernel, scheduler desativado por padrão até corte planejado, fuso IANA do cron legado explícito. Novos jobs entram no Scheduler, sem editar o cron externo nem a CI. Manter wrappers antigos apenas para recuperação. Medir latência da execução síncrona e verificar não sobreposição no host antes da ativação.
3. Definir processos permanentes de fila, reinício após deploy, alertas de jobs falhos e retenção dos registros.
4. Criar runbook de backup, restauração, reprocessamento, rotação de segredo e incidente de dados.
5. Expor health check operacional que confirme última execução e idade da fila sem revelar dados de pacientes.

## Critérios de aceite

- [ ] Todas as rotinas têm frequência, responsável, alerta e reprocessamento documentados.
- [ ] Deploy reinicia workers e não interrompe jobs de forma silenciosa.
- [ ] Restauração de backup foi ensaiada em ambiente isolado.

## Verificação

- Simular parada do worker e atraso de rotina em homologação.
- Executar ensaio de restauração e registrar tempo/resultado.
