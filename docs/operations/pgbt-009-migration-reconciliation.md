# PGBT-009 — Reconciliação controlada das migrations

## Estado e regras

Esta etapa prepara a referência e a auditoria somente leitura; **não é autorização para executar DDL ou alterar o histórico de produção**. Uma migration sem registro pode ter sido aplicada integralmente, parcialmente ou por SQL manual. A presença de uma tabela/coluna não prova equivalência de tipos/defaults, constraints, índices, comentários, views, dados transformados ou efeitos colaterais.

Não adicionar automaticamente as migrations ao histórico, nem executar `migrate` sobre o banco legado não reconciliado. Não modificar arquivos de migration históricos para esconder divergências. Correções reais devem ser projetadas como mudanças forward, testadas em schema fresh e clone legado; exceções intencionais requerem revisão de compatibilidade e registro privado. Nunca importar dump real no runner ou GitHub, publicar nomes de bancos/servidores, dados ou schema observado em logs, releases e artefatos públicos.

## Etapa 1 — Referência sintética

CI existente MySQL 8.0/PHP 8.2 permanece. Novo job **MariaDB 10.6 / PHP 8.3** usa um banco vazio e somente fixtures sintéticas. O job executa todas as migrations do commit e captura `reference-schema.jsonl` antes dos testes alterarem fixtures. Executa testes do comparador e toda a suite PHPUnit, sem filtros. Somente após sucesso disponibiliza o artefato `mariadb-10.6-reference-schema`. O número exato da versão MariaDB é registrado no inventário. Na execução de um futuro deploy, fixar a versão/imagem validada e o commit da tag.

A referência não é um backup nem uma fonte de DDL de produção. É a estrutura resultante das migrations do commit em revisão.

## Etapa 2 — Inventário observado, sem escritas

No phpMyAdmin, selecionar o banco correto e executar o conteúdo de [migration-schema-audit.sql](../../scripts/migration-schema-audit.sql) via aba SQL. A consulta única lê INFORMATION_SCHEMA e retorna uma coluna `schema_record`. Exportar **todos** os resultados como CSV (nomes de coluna, campos entre aspas duplas, escape por duplicação de aspas) para arquivo privado. O inventário inclui tabelas, colunas, tipos/defaults/charset/collation/comentários, índices, foreign keys, checks e views; inventaria somente nomes de triggers/routines/events para sinalizar objetos adicionais que exigem revisão. Não seleciona linhas clínicas, filas, usuários ou credenciais; não exporta definers.

Executar também, separadamente e apenas em leitura, para registrar o histórico atual:

```sql
SELECT migration, batch FROM migrations ORDER BY batch, migration;
```

Compartilhar o resultado com o responsável pela reconciliação por canal privado. Um dump estrutural existente ajuda no diagnóstico, mas a consulta atual confirma a estrutura e detecta alterações desde o snapshot. Limitar acesso da auditoria ao usuário autorizado; ausência de metadados devido a permissões ou export truncado significa evidência insuficiente.

## Etapa 3 — Comparar offline

Baixar o artefato sintético da execução exata do CI e extrair localmente. Nenhum arquivo de produção é enviado ao GitHub. Comparar na máquina privada:

```bash
python3 scripts/compare-migration-schema.py reference-schema.jsonl observed-schema.csv
```

Exit 0: metadados iguais no escopo exportado; exit 1: diferenças; exit 64: export inválido/incompleto/versão incompatível. O comparador não acessa banco, não gera SQL e não autoriza registros de migrations, mesmo em comparação igual. Retorna identidades/nomes de campos divergentes, não valores das definições. Chaves/nomes de índices e FKs diferentes são sinalizados para revisão semântica (não exigem automaticamente renomear objetos). Snapshot deve cobrir todas as tabelas e objetos esperados; detectar schema parcial, checks e views não legíveis; triggers/routines/events adicionais exigem inspeção privada separada dos corpos. Comparação textual não prova equivalência de efeitos sobre dados, nem collation/SQL mode idênticos em todas as sessões. Registrar limitações e diferenças entre patches MariaDB.

## Etapa 4 — Classificar e aprovar individualmente

1. Inventariar todos os arquivos versionados e seus hashes no SHA de referência, cruzar com o histórico atual e reler `up()` de cada migration. Para migrations que se sobrepõem, avaliar o estado **final** esperado, considerando alterações posteriores; não voltar o schema temporariamente a um estado anterior.
2. Classificar cada migration sem registro como: equivalente já aplicada (evidência suficiente), parcialmente aplicada, ausente, divergente ou indeterminada. Registrar tabelas/colunas/views, semântica das constraints e efeitos não estruturais. Não converter automaticamente presença em equivalência.
3. Revisar cada diferença: mudança intencional e compatível com a aplicação/upgrade ou correção forward específica. Em campos com alteração de tipo/JSON/timestamps, verificar apenas contagem agregada de linhas incompatíveis, sem expor dados; definir transformação aprovada sem perda. Em views, comparar semântica/filtro e segurança; preservar dependências corretas. Testar constraints/colunas no clone legado; não executar DDL destrutiva no banco real.
4. Criar baseline de reconciliação aprovado com SHA, hash dos snapshots, relação de migrations individualmente verificadas, diferenças conhecidas e plano explícito de correções. Bloquear se qualquer entrada estiver indeterminada ou se a aplicação futura depender de diferença não resolvida. Planejar teste do fluxo completo em banco legado isolado com mesma estrutura e dados sintéticos; testar fresh e upgrade, além de PHPUnit integral.
5. Somente em janela aprovada de produção: backup completo restaurável e verificado, manutenção, drenagem de todos os cron jobs e backup imediato do ledger; nova comparação/meta e histórico sob bloqueio para assegurar que o plano ainda corresponde ao banco. Aplicar somente mudanças revisadas e ensaiadas. Registrar apenas migrations comprovadas em um batch dedicado e documentado de baseline, em transação, com checagem exata do estado anterior e sem alterar batches anteriores; nenhuma inserção automática pelo comparador. Não usar um SQL com lista indiscriminada das migrations ausentes; preparar e revisar o SQL específico somente após a aprovação das evidências. Se qualquer guarda falhar, abortar. Nunca executar rollback automático do banco.
6. Repetir leitura do ledger e schema após reconciliação, validar app e rotinas. `artisan migrate:status` deve mostrar somente migrations genuinamente pendentes. Ensaiar `artisan migrate --force` obrigatório no fluxo forward; falhas bloqueiam a publicação. Só após confirmação do operador prosseguir para ativar deploy automático.

Nenhuma operação do passo 5 é executada neste PR. O procedimento/escrita específico depende do inventário atual comparado com a referência, recuperação ensaiada e autorização humana separada.
