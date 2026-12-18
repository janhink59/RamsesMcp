execute dropni 'mcp_select_mcp_select'
GO
/*
	Nástroj pro získání dostupných selectů.
	Vrací pouze sloupce relevantní pro rozhodování LLM (šetří tokeny).
	Po doplnění sloupců title/keywords do dbo.mcp_select lze přidat ms.title do SELECTu.
*/
CREATE PROCEDURE mcp_select_mcp_select
	@free_text NVARCHAR(4000) = N'',
	@top_n     INT = 20
AS
BEGIN
	SET NOCOUNT ON;

	SET @free_text = LTRIM(RTRIM(ISNULL(@free_text, N'')));
	IF ISNULL(@top_n, 0) < 1
	BEGIN
		SET @top_n = 20;
	END

	-- Prázdný dotaz: vrátíme seznam všech dostupných výběrů bez volání FREETEXTTABLE
	IF @free_text = N''
	BEGIN
		SELECT TOP (@top_n)
			ms.select_code,
			ms.[description],
			ms.use_free_text,
			ms.free_text_description,
			0 AS [rank]
		FROM dbo.mcp_select AS ms
		ORDER BY ms.select_code ASC;
		RETURN;
	END

	-- Fulltextové vyhledávání nad všemi indexovanými sloupci tabulky dbo.mcp_select
	SELECT TOP (@top_n)
		ms.select_code,
		ms.[description],
		ms.use_free_text,
		ms.free_text_description,
		ft.[RANK] AS [rank]
	FROM dbo.mcp_select AS ms
	INNER JOIN FREETEXTTABLE(dbo.mcp_select, *, @free_text) AS ft
		ON ft.[KEY] = ms.select_code
	ORDER BY ft.[RANK] DESC, ms.select_code ASC;
END;
GO