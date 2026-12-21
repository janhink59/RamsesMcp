/* =========================================================================================
 * RamsesMcp - create_table_mcp_embedding.sql
 * Verze: 1.0 (21.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Perzistentní úložiště textových chunků a jejich L2-normalizovaných embedding vektorů
 * pro on-premise hybridní vyhledávání (RRF = MSSQL Full-Text + kosinová podobnost v PHP).
 *
 * ZÁVISLOSTI:
 * - MSSQL 2019 (CL 150), on-premise.
 * - Procedura p_create_fulltext_index (katalog + stoplist [cz]).
 *
 * POZNÁMKA K DEPLOYI:
 * Tabulka drží výpočetně nákladné vektory z Ollamy, proto se při deployi NEMAŽE (žádný DROP).
 * ========================================================================================= */

IF OBJECT_ID('dbo.mcp_embedding', 'U') IS NULL
BEGIN
	CREATE TABLE dbo.mcp_embedding (
		embedding_id   INT              IDENTITY(1,1) NOT NULL CONSTRAINT pk_mcp_embedding PRIMARY KEY CLUSTERED,

		-- Identifikace zdrojové entity (jednotná pro aktiva, předpisy, hrozby i dokumenty)
		entity_type    VARCHAR(50)      NOT NULL CONSTRAINT chk_mcp_embedding_entity_type CHECK (entity_type NOT LIKE '%[^a-z0-9_]%'),
		entity_key     VARCHAR(64)      NOT NULL,                           -- Kanonický klíč entity jako text (BIGINT / UUID / kód)
		entity_bigint  AS TRY_CONVERT(BIGINT, entity_key) PERSISTED,        -- Rychlý typový JOIN na BIGINT tabulky Ramsesu
		entity_uuid    AS TRY_CONVERT(UNIQUEIDENTIFIER, entity_key) PERSISTED, -- Rychlý typový JOIN na UUID tabulky (např. repo_regulation)

		-- Bezpečnostní a jazykový scope pro rychlé zúžení kandidátů před čtením vektorů
		organization   BIGINT           NULL,                               -- NULL = sdílená/globální entita (např. norma, profil)
		crr_review     BIGINT           NULL,                               -- NULL = entita mimo konkrétní analýzu
		[language]     VARCHAR(10)      NOT NULL CONSTRAINT df_mcp_embedding_language DEFAULT '',

		-- Pozice a text úryvku (pro 1:1 entity jako aktivum je chunk_index = 0)
		chunk_index    INT              NOT NULL CONSTRAINT df_mcp_embedding_chunk_index DEFAULT 0,
		heading        NVARCHAR(500)    NOT NULL CONSTRAINT df_mcp_embedding_heading DEFAULT N'',
		content        NVARCHAR(MAX)    NOT NULL,                           -- Souhrnný text entity nebo text chunku (indexováno ve Full-Textu)
		content_hash   VARBINARY(32)    NOT NULL,                           -- SHA-256 hash vstupního textu pro inkrementální re-indexaci

		-- Metadata embedding modelu a samotný vektor
		model_name     VARCHAR(100)     NOT NULL,                           -- Název modelu v Ollamě (např. 'bge-m3', 'mxbai-embed-large:latest')
		dimensions     SMALLINT         NOT NULL CONSTRAINT df_mcp_embedding_dimensions DEFAULT 0,
		embedding      VARBINARY(MAX)   NULL,                               -- L2-normalizované 32bit floaty (pack('f*', ...)); NULL = čeká na přepočet
		token_count    INT              NULL,                               -- Orientační velikost chunku pro diagnostiku a rozpočet kontextu AI
		updated_at     DATETIME2(0)     NOT NULL CONSTRAINT df_mcp_embedding_updated_at DEFAULT SYSDATETIME(),

		-- Unikátnost chunku v rámci modelu a entity (umožňuje i paralelní testování dvou modelů)
		CONSTRAINT uq_mcp_embedding_source UNIQUE NONCLUSTERED (
			model_name,
			entity_type,
			entity_key,
			[language],
			chunk_index
		)
	);

	-- Index pro rychlé vyfiltrování scope dotazu (model + typ + organizace + analýza + jazyk)
	CREATE NONCLUSTERED INDEX ix_mcp_embedding_scope
		ON dbo.mcp_embedding (model_name, entity_type, organization, crr_review, [language])
		INCLUDE (entity_key, chunk_index, dimensions);

	-- Filtrovaný index pro rychlou frontu nezpracovaných / zneplatněných chunků pro CLI indexer
	CREATE NONCLUSTERED INDEX ix_mcp_embedding_pending
		ON dbo.mcp_embedding (model_name, entity_type, embedding_id)
		WHERE embedding IS NULL;
END;
GO

-- Full-Text index nad nadpisem a obsahem chunku (slouží pro lexikální část RRF vyhledávání)
-- Využívá stávající proceduru a primární klíč pk_mcp_embedding
EXECUTE dbo.p_create_fulltext_index
	@tabname     = 'mcp_embedding',
	@column_list = 'heading, content',
	@force       = 0;
GO
