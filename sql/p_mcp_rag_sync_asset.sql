/*
	RAG synchronizační procedura pro entitu: asset
	Zdroj:  dbo.crr_asset
	Popis:  Naplní / aktualizuje texty v dbo.mcp_embedding přes MERGE a SHA2_256.
	        Při změně obsahu nastaví embedding = NULL, aby jej CLI indexer přepočítal.
*/
EXECUTE dbo.dropni 'p_mcp_rag_sync_asset'
GO

CREATE PROCEDURE dbo.p_mcp_rag_sync_asset
	@model_name     VARCHAR(100) = 'bge-m3', -- Název cílového embedding modelu v Ollamě
	@delete_missing BIT          = 1                    -- 1 = smaže z dbo.mcp_embedding záznamy odstraněné ze zdroje
AS
BEGIN
	SET NOCOUNT ON;
	SET XACT_ABORT ON;

	DECLARE @entity_type VARCHAR(50) = 'asset'; -- Identifikátor entity v dbo.mcp_embedding a search_rag

	SET @model_name = LTRIM(RTRIM(ISNULL(@model_name, '')));
	IF @model_name = ''
	BEGIN
		THROW 50010, N'Parametr @model_name nesmí být prázdný.', 1;
	END

	-- 1. Příprava zdrojových textů (upravte SELECT podle struktury zdrojové tabulky/pohledu)
	IF OBJECT_ID('tempdb..#rag_src') IS NOT NULL
	BEGIN
		DROP TABLE #rag_src;
	END

	CREATE TABLE #rag_src (
		entity_key   VARCHAR(64)   NOT NULL,
		chunk_index  INT           NOT NULL,
		heading      NVARCHAR(300) NOT NULL,
		content      NVARCHAR(MAX) NOT NULL,
		content_hash VARBINARY(32) NOT NULL,
		PRIMARY KEY CLUSTERED (entity_key, chunk_index)
	);

	;WITH RawSource AS (
		SELECT
			CONVERT(VARCHAR(64), s.crr_asset)              AS entity_key, -- TODO: primární klíč entity (shodný s p_mcp_rag_search_candidates)
			0                                              AS chunk_index,
			LEFT(LTRIM(RTRIM(ISNULL(s.[name], N''))), 300) AS heading,    -- TODO: název/nadpis záznamu
			LTRIM(RTRIM(ISNULL(s.descrip, N'')))           AS content     -- TODO: souhrnný text k vektorizaci
		FROM dbo.crr_asset AS s
		WHERE 1 = 1                                                       -- TODO: vyřaďte smazané nebo neaktivní záznamy
	)
	INSERT INTO #rag_src (entity_key, chunk_index, heading, content, content_hash)
	SELECT
		r.entity_key,
		r.chunk_index,
		r.heading,
		r.content,
		HASHBYTES('SHA2_256', r.heading + NCHAR(10) + r.content) AS content_hash
	FROM RawSource AS r
	WHERE r.entity_key <> ''
		AND (r.heading <> N'' OR r.content <> N'');

	-- 2. Inkrementální synchronizace (invaliduje vektor jen při změně content_hash)
	DECLARE @changes TABLE (
		merge_action NVARCHAR(10) NOT NULL
	);

	MERGE dbo.mcp_embedding AS tgt
	USING #rag_src AS src
		ON tgt.model_name  = @model_name
		AND tgt.entity_type = @entity_type
		AND tgt.entity_key  = src.entity_key
		AND tgt.chunk_index = src.chunk_index
	WHEN MATCHED
		AND (tgt.content_hash IS NULL OR tgt.content_hash <> src.content_hash)
	THEN
		UPDATE SET
			tgt.heading      = src.heading,
			tgt.content      = src.content,
			tgt.content_hash = src.content_hash,
			tgt.dimensions   = 0,
			tgt.embedding    = NULL, -- Zneplatnění vektoru -> zařadí řádek do fronty pro rag_indexer.php
			tgt.updated_at   = SYSDATETIME()
	WHEN NOT MATCHED BY TARGET
	THEN
		INSERT (
			model_name,
			entity_type,
			entity_key,
			chunk_index,
			heading,
			content,
			content_hash,
			dimensions,
			embedding,
			updated_at
		)
		VALUES (
			@model_name,
			@entity_type,
			src.entity_key,
			src.chunk_index,
			src.heading,
			src.content,
			src.content_hash,
			0,
			NULL,
			SYSDATETIME()
		)
	WHEN NOT MATCHED BY SOURCE
		AND @delete_missing = 1
		AND tgt.model_name  = @model_name
		AND tgt.entity_type = @entity_type
	THEN
		DELETE
	OUTPUT $action INTO @changes (merge_action);

	DROP TABLE #rag_src;

	-- 3. Souhrn provedených změn
	SELECT
		@entity_type                                                                 AS entity_type,
		@model_name                                                                  AS model_name,
		ISNULL(SUM(CASE WHEN merge_action = N'INSERT' THEN 1 ELSE 0 END), 0)         AS inserted_rows,
		ISNULL(SUM(CASE WHEN merge_action = N'UPDATE' THEN 1 ELSE 0 END), 0)         AS invalidated_rows,
		ISNULL(SUM(CASE WHEN merge_action = N'DELETE' THEN 1 ELSE 0 END), 0)         AS deleted_rows
	FROM @changes;
END;
GO

-- Volitelný popis entity pro dashboard (mode=info) a dynamické schéma v McpRegistry.php:
EXEC sys.sp_addextendedproperty
	@name       = N'MS_Description',
	@value      = N'Aktiva organizace',
	@level0type = N'SCHEMA',    @level0name = N'dbo',
	@level1type = N'PROCEDURE', @level1name = N'p_mcp_rag_sync_asset';
GO