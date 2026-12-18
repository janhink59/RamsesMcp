execute dropni 'mcp_select_threat_list'
GO
/*
	Výběr hrozeb z aktuálního profilu přes dbo.f_select_threat() (select_code = 'threat_list').
	Používá #ttt pro jednorázové vyhodnocení funkce f_fuzzy_match na řádek.
*/
CREATE PROCEDURE dbo.mcp_select_threat_list
	@free_text NVARCHAR(4000) = N'',
	@top_n     INT = 0
AS
BEGIN
	SET NOCOUNT ON;

	SET @free_text = LTRIM(RTRIM(ISNULL(@free_text, N'')));

	IF ISNULL(@top_n, 0) < 1
	BEGIN
		SET @top_n = 1000;
	END

	IF OBJECT_ID('tempdb..#ttt') IS NOT NULL
	BEGIN
		DROP TABLE #ttt;
	END

	SELECT
		f.threat_id,
		f.[name],
		f.category_name,
		f.descrip                                                            AS [description],
		CASE
			WHEN @free_text = N'' THEN CAST(0.0 AS FLOAT)
			ELSE (
				SELECT MAX(v)
				FROM (VALUES
					(dbo.f_fuzzy_match(@free_text, ISNULL(f.[name], N''))),
					(dbo.f_fuzzy_match(@free_text, ISNULL(f.category_name, N'')) * 0.85),
					(dbo.f_fuzzy_match(@free_text, ISNULL(f.descrip, N'')) * 0.70)
				) AS val(v)
			)
		END                                                                  AS [rank]
	INTO #ttt
	FROM dbo.f_select_threat() AS f;

	SELECT TOP (@top_n)
		threat_id,
		[name],
		category_name,
		[description],
		ROUND([rank], 4)                                                     AS [rank]
	FROM #ttt
	WHERE @free_text = N''
		OR [rank] >= 0.15
	ORDER BY
		[rank] DESC,
		category_name ASC,
		[name] ASC;

	DROP TABLE #ttt;
END;
GO
--debuglogin 'hink'
--execute mcp_select_threat_list N'požár', 20
GO