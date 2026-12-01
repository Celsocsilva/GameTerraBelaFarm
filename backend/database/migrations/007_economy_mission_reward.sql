-- TerraBela Farm backend - migration 007_economy_mission_reward
-- TBF-MVP-04: a carteira do app passa a ser projeção do ledger do servidor. As recompensas de missão do
-- jogo (MissionTracker, 10/15/20 x rodada) viram créditos de cash com o motivo "mission_reward".
-- Publica, em cada ambiente, uma nova versão do Remote Config igual à vigente + "mission_reward" na lista
-- economy.client_credit.cash.reasons (tetos por operação e por dia continuam valendo). Não cria objetos.
-- Idempotente: só publica onde o motivo ainda não existe. Rollback: retirar a versão no backoffice.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

INSERT INTO remote_config_versions (environment, version_number, status, min_client_version, max_client_version, payload, checksum, changelog, created_by, created_at, published_at)
SELECT p.environment,
       m.max_version + 1,
       'published',
       p.min_client_version,
       p.max_client_version,
       JSON_ARRAY_APPEND(p.payload, '$.economy.client_credit.cash.reasons', 'mission_reward'),
       SHA2(CONCAT('007|', p.environment, '|', JSON_ARRAY_APPEND(p.payload, '$.economy.client_credit.cash.reasons', 'mission_reward')), 256),
       'MVP-04: recompensa de missão (mission_reward) como crédito de cash permitido ao app',
       'migration',
       UTC_TIMESTAMP(6),
       UTC_TIMESTAMP(6)
  FROM remote_config_versions p
  JOIN (SELECT environment, MAX(version_number) AS max_version FROM remote_config_versions GROUP BY environment) m
    ON m.environment = p.environment
 WHERE p.status = 'published'
   AND p.version_number = (SELECT MAX(x.version_number) FROM remote_config_versions x WHERE x.environment = p.environment AND x.status = 'published')
   AND JSON_EXTRACT(p.payload, '$.economy.client_credit.cash.reasons') IS NOT NULL
   AND JSON_CONTAINS(JSON_EXTRACT(p.payload, '$.economy.client_credit.cash.reasons'), '"mission_reward"') = 0;

INSERT INTO schema_migrations (version) VALUES ('007_economy_mission_reward');
