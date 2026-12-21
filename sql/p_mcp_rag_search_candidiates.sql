/* =========================================================================================
 * RamsesMcp - p_mcp_rag_search_candidates.sql
 * Verze: 1.0 (21.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Bezpečnostní brána pro hybridní RRF vyhledávání. Spouští se vždy pod aktuálním @@SPID.
 * Nejprve vyfiltruje povolené klíče entit přes oprávněné pohledy/funkce Ramsesu,
 * poté připojí skóre z MSSQL Full-Textu a vrátí POUZE oprávněné vektory do PHP.
 * Sloupec content (NVARCHAR(MAX)) zde záměrně nevrací — PHP ho dotáhne až pro Top K vítězů.
 *
 * POZNÁMKA K NASAZENÍ:
 * Sekce pro jednotlivé entity_type upravte podle toho, které agendy budete indexovat.
 * Klíče v #auth_keys musí odpovídat hodnotám v dbo.mcp_embedding.entity_key.
 * ========================================================================================= */

EXECUTE dbo.dropni 'p_mcp_rag_search_candidates'
GO

CREATE PROCEDURE dbo.p_mcp_rag_search_candidates
	@model_name  VARCHAR(100),
	@entity_type VARCHAR(50)    = NULL,
	@query_text  NVARCHAR(1000) = N''
AS
BEGIN
	SET NOCOUNT ON;

	SET @model_name  = LTRIM(RTRIM(ISNULL(@model_name, '')));
	SET @entity_type = NULLIF(LTRIM(RTRIM(ISNULL(@entity_type, ''))), '');
	SET @query_text  = LTRIM(RTRIM(ISNULL(@query_text, N'')));

	IF @model_name = ''
	BEGIN
		RETURN;
	END

	-- 1. Načtení kontextu aktuálně přihlášeného uživatele (@@SPID)
	DECLARE @organization BIGINT = NULL;
	DECLARE @crr_review   BIGINT = NULL;

	SELECT
		@organization = s.organization,
		@crr_review   = s.crr_review
	FROM dbo.dbsession AS s
	WHERE s.spid = @@SPID;

	IF @organization IS NULL
	BEGIN
		RETURN;
	END

	-- 2. Sestavení seznamu oprávněných klíčů entit pod aktuálním @@SPID
	CREATE TABLE #auth_keys (
		entity_type VARCHAR(50) NOT NULL,
		entity_key  VARCHAR(64) NOT NULL,
		PRIMARY KEY CLUSTERED (entity_type, entity_key)
	);

	-- A) Předpisy / normy (v_repo_regulation kontroluje my_access = 1 pod @@SPID)
	IF @entity_type IS NULL OR @entity_type = 'regulation'
	BEGIN
		INSERT INTO #auth_keys (entity_type, entity_key)
		SELECT DISTINCT
			'regulation',
			CONVERT(VARCHAR(64), v.original)
		FROM dbo.v_repo_regulation AS v
		WHERE v.my_access = 1
			AND v.original IS NOT NULL;
	END

	-- B) Hrozby v aktuálním profilu (f_select_threat respektuje @@SPID)
	IF @entity_type IS NULL OR @entity_type = 'threat'
	BEGIN
		INSERT INTO #auth_keys (entity_type, entity_key)
		SELECT DISTINCT
			'threat',
			CONVERT(VARCHAR(64), f.threat_id)
		FROM dbo.f_select_threat() AS f
		WHERE f.threat_id IS NOT NULL;
	END

	-- C) Aktiva v aktuální analýze / organizaci
	-- POZNÁMKA: Zkontrolujte filtraci proti vašemu produkčnímu view aktiv (např. crr_review / organization)
	IF @entity_type IS NULL OR @entity_type = 'asset'
	BEGIN
		INSERT INTO #auth_keys (entity_type, entity_key)
		SELECT DISTINCT
			'asset',
			CONVERT(VARCHAR(64), a.crr_asset)
		FROM dbo.crr_asset AS a
		WHERE @crr_review IS NOT NULL
			AND a.crr_review = @crr_review;
	END

	-- 3. Lexikální Full-Text žebříček (pouze pokud byl zadán vyhledávací dotaz)
	CREATE TABLE #ft_ranks (
		embedding_id INT NOT NULL PRIMARY KEY CLUSTERED,
		ft_rank      INT NOT NULL
	);

	IF @query_text <> N''
	BEGIN
		INSERT INTO #ft_ranks (embedding_id, ft_rank)
		SELECT
			ft.[KEY]  AS embedding_id,
			ft.[RANK] AS ft_rank
		FROM FREETEXTTABLE(dbo.mcp_embedding, (heading, content), @query_text) AS ft;
	END

	-- 4. Vrácení výhradně oprávněných kandidátů s jejich vektorem a Full-Text skóre
	SELECT
		e.embedding_id,
		e.entity_type,
		e.entity_key,
		e.chunk_index,
		e.dimensions,
		e.embedding,
		ISNULL(ft.ft_rank, 0) AS ft_rank
	FROM dbo.mcp_embedding AS e
	INNER JOIN #auth_keys AS a
		ON a.entity_type = e.entity_type
		AND a.entity_key = e.entity_key
	LEFT OUTER JOIN #ft_ranks AS ft
		ON ft.embedding_id = e.embedding_id
	WHERE e.model_name = @model_name
		AND e.embedding IS NOT NULL
		AND e.dimensions > 0;
END;
GO
