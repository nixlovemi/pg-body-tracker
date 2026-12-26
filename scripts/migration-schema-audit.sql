-- Read-only MariaDB 10.6 schema inventory. Select the application database first.
-- Contains only schema metadata, never application rows, credentials, or definers.
-- Export the one-column result (schema_record) as CSV with column names or JSONL.
SELECT JSON_OBJECT('kind','server','version',VERSION()) AS schema_record
UNION ALL
SELECT JSON_OBJECT('kind','table','table',TABLE_NAME,'type',TABLE_TYPE,
                   'engine',ENGINE,'collation',TABLE_COLLATION)
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
UNION ALL
SELECT JSON_OBJECT('kind','column','table',TABLE_NAME,'column',COLUMN_NAME,
                   'position',ORDINAL_POSITION,'type',COLUMN_TYPE,'nullable',IS_NULLABLE,
                   'default',COLUMN_DEFAULT,'extra',EXTRA,'charset',CHARACTER_SET_NAME,
                   'collation',COLLATION_NAME,'comment',COLUMN_COMMENT,
                   'generation',GENERATION_EXPRESSION)
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
UNION ALL
SELECT JSON_OBJECT('kind','index','table',TABLE_NAME,'index',INDEX_NAME,
                   'position',SEQ_IN_INDEX,'column',COLUMN_NAME,'unique',1-NON_UNIQUE,
                   'prefix',SUB_PART,'order',COLLATION,'type',INDEX_TYPE)
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
UNION ALL
SELECT JSON_OBJECT('kind','foreign_key','table',k.TABLE_NAME,'constraint',k.CONSTRAINT_NAME,
                   'position',k.ORDINAL_POSITION,'column',k.COLUMN_NAME,
                   'referenced_schema',IF(k.REFERENCED_TABLE_SCHEMA=DATABASE(),'<current>',k.REFERENCED_TABLE_SCHEMA),
                   'referenced_table',k.REFERENCED_TABLE_NAME,'referenced_column',k.REFERENCED_COLUMN_NAME,
                   'update',r.UPDATE_RULE,'delete',r.DELETE_RULE)
FROM information_schema.KEY_COLUMN_USAGE k
JOIN information_schema.REFERENTIAL_CONSTRAINTS r
  ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME
 AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
UNION ALL
SELECT JSON_OBJECT('kind','check','table',TABLE_NAME,'constraint',CONSTRAINT_NAME,'clause',CHECK_CLAUSE)
FROM information_schema.CHECK_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA=DATABASE()
UNION ALL
SELECT JSON_OBJECT('kind','view','table',TABLE_NAME,
                   'definition',REPLACE(VIEW_DEFINITION,CONCAT('`',DATABASE(),'`.'),''),
                   'check_option',CHECK_OPTION,'updatable',IS_UPDATABLE,'security',SECURITY_TYPE)
FROM information_schema.VIEWS
WHERE TABLE_SCHEMA=DATABASE()
UNION ALL
SELECT JSON_OBJECT('kind','trigger','table',EVENT_OBJECT_TABLE,'name',TRIGGER_NAME)
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA=DATABASE()
UNION ALL
SELECT JSON_OBJECT('kind','routine','name',ROUTINE_NAME,'type',ROUTINE_TYPE)
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA=DATABASE()
UNION ALL
SELECT JSON_OBJECT('kind','event','name',EVENT_NAME)
FROM information_schema.EVENTS
WHERE EVENT_SCHEMA=DATABASE();
