execute dropni 'mcp_filter_soa'
execute dropni 'mcp_filter_soa_builtin_code'
execute dropni 'mcp_select_soa_builtin_code'
GO
/*
	Nástroj: mcp_select_soa_builtin_code
	Popis:   Vyhledá dostupný SoA předpis v pohledu v_repo_regulation.
	         ČISTÁ DATOVÁ VRSTVA: Pouze vrací data, veškerou logiku kolem
	         ukládání identifikátorů a zpráv pro LLM řeší PHP orchestrátor.
	Oprava:  Ořez TOP (@top_n) se provádí až PO kontrole práv (my_access = 1),
	         nikoli už uvnitř FREETEXTTABLE. Prázdný @free_text vrátí seznam
	         všech přístupných předpisů.
*/
CREATE PROCEDURE mcp_select_soa_builtin_code
	@free_text NVARCHAR(4000) = NULL,
	@top_n     INT = 10
AS
BEGIN
	SET NOCOUNT ON;

	-- 1. Validace vstupů
	SET @free_text = LTRIM(RTRIM(ISNULL(@free_text, N'')));

	IF ISNULL(@top_n, 0) <= 0
	BEGIN
		SET @top_n = 10;
	END

	-- 2. Získání kandidátů z pohledu v_repo_regulation (omezeno na my_access = 1)
	DECLARE @Candidates TABLE (
		builtin_code     VARCHAR(100),
		caption          NVARCHAR(500),
		description_text NVARCHAR(MAX),
		fulltext_rank    INT
	);

	IF @free_text = N''
	BEGIN
		-- Prázdný dotaz: vrátíme dostupné předpisy bez volání FREETEXTTABLE
		INSERT INTO @Candidates (builtin_code, caption, description_text, fulltext_rank)
		SELECT TOP (@top_n)
			v.builtin_code,
			v.caption,
			v.description_text,
			0 AS fulltext_rank
		FROM dbo.v_repo_regulation AS v
		WHERE v.my_access = 1
		ORDER BY v.caption ASC;
	END
	ELSE
	BEGIN
		-- Bez omezení @top_n uvnitř FREETEXTTABLE, aby nedošlo k ořezu před filtrem my_access = 1
		DECLARE @ft TABLE (
			original uuid PRIMARY KEY,
			[rank]   INT NOT NULL
		);

		INSERT INTO @ft (original, [rank])
		SELECT
			r.original,
			MAX(fr.[RANK]) AS [rank]
		FROM FREETEXTTABLE(dbo.repo_regulation, *, @free_text) AS fr
		INNER JOIN dbo.repo_regulation AS r
			ON r.uuid = fr.[KEY]
		GROUP BY r.original;

		INSERT INTO @Candidates (builtin_code, caption, description_text, fulltext_rank)
		SELECT TOP (@top_n)
			v.builtin_code,
			v.caption,
			v.description_text,
			ft.[rank] AS fulltext_rank
		FROM dbo.v_repo_regulation AS v
		INNER JOIN @ft AS ft
			ON ft.original = v.original
		WHERE v.my_access = 1
		ORDER BY ft.[rank] DESC, v.caption ASC;
	END

	-- 3. Odeslání čistých dat (Orchestrátor už se o zbytek postará)
	-- První sloupec za __block_name (builtin_code) bude orchestrátorem automaticky uložen
	-- do mcp_saved_values a do textové zprávy pro AI.
	SELECT
		'Nabízené předpisy SoA' AS __block_name,
		builtin_code            AS [Kód předpisu],
		caption                 AS [Název normy],
		description_text        AS [Popis/Rozsah],
		fulltext_rank           AS [Relevance]
	FROM @Candidates
	ORDER BY fulltext_rank DESC, caption ASC;
END;
GO
--debuglogin 'hink'
--execute mcp_select_soa_builtin_code 'cloud'
GO