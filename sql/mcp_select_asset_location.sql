execute dropni 'mcp_select_asset_location'
GO
/*
	Výběr umístění aktiv pomocí fuzzy vyhledávání přes f_crr_asset_location().
	Používá #ttt pro jednorázové vyhodnocení funkce f_fuzzy_match na řádek.
*/
CREATE PROCEDURE mcp_select_asset_location
	@free_text NVARCHAR(4000) = N'',
	@top_n     INT = 0
AS
BEGIN
	SET NOCOUNT ON;

	IF ISNULL(@top_n, 0) < 1
	BEGIN
		SET @top_n = 1000;
	END

	SET @free_text = COALESCE(dbo.f_php_trim_html(@free_text), N'');

	IF OBJECT_ID('tempdb..#ttt') IS NOT NULL
	BEGIN
		DROP TABLE #ttt;
	END

	SELECT
		f.[name],
		f.physical_name,
		f.room_name,
		f.building_name,
		f.site_name,
		f.org_name,
		CASE
			WHEN @free_text = N'' THEN CAST(0.0 AS FLOAT)
			ELSE dbo.f_fuzzy_match(@free_text, ISNULL(f.[name], N''))
				+ dbo.f_fuzzy_match(@free_text, ISNULL(f.physical_name, N''))
				+ dbo.f_fuzzy_match(@free_text, ISNULL(f.room_name, N''))
				+ dbo.f_fuzzy_match(@free_text, ISNULL(f.building_name, N''))
				+ dbo.f_fuzzy_match(@free_text, ISNULL(f.site_name, N''))
		END AS [rank]
	INTO #ttt
	FROM dbo.f_crr_asset_location() AS f;

	SELECT TOP (@top_n)
		[name],
		physical_name,
		room_name,
		building_name,
		site_name,
		[rank]
	FROM #ttt
	WHERE [rank] > 0 OR @free_text = N''
	ORDER BY
		[rank] DESC,
		org_name,
		site_name,
		building_name,
		room_name,
		physical_name,
		[name];

	DROP TABLE #ttt;
END;
GO
--execute mcp_select_asset_location 'internet', 0
--select dbo.f_fuzzy_match('Táborská', ' moje budova')
GO