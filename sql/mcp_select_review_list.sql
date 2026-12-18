execute dropni 'mcp_filter_review_list'
execute dropni 'mcp_select_review_list'
GO
/*
	Výběr dostupných analýz pro aktuální organizaci a uživatele (@@SPID).
	Používá se jak přes nástroj select (select_code = 'review_list'),
	tak jako zdroj pro generický report 'review_list' (volaný bez parametrů).
*/
CREATE PROCEDURE dbo.mcp_select_review_list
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

	;WITH ReviewData AS (
		SELECT
			r.crr_review,
			r.[name],
			r.descrip                                                        AS [description],
			CASE WHEN r.crr_review = s.crr_review THEN 1 ELSE 0 END          AS is_current,
			COALESCE(ru.right_revedit, 0)                                    AS right_revedit,
			COALESCE(r.readonly, 0)                                          AS is_readonly,
			te.[name]                                                        AS rev_stat_info,
			CASE
				WHEN @free_text = N'' THEN CAST(1.0 AS FLOAT)
				ELSE (
					SELECT MAX(v)
					FROM (VALUES
						(dbo.f_fuzzy_match(@free_text, ISNULL(r.[name], N''))),
						(dbo.f_fuzzy_match(@free_text, ISNULL(r.descrip, N'')) * 0.9)
					) AS val(v)
				)
			END                                                              AS match_score
		FROM dbo.dbsession AS s
		INNER JOIN dbo.crr_review AS r
			ON r.organization = s.organization
		LEFT OUTER JOIN dbo.review_user AS ru
			ON ru.crr_review = r.crr_review
			AND ru.ramses_user = s.ramses_user
		LEFT OUTER JOIN dbo.v_tabvalue_explain AS te
			ON te.tabname = 'crr_review'
			AND te.colname = 'rev_stat'
			AND te.[value] = r.rev_stat
		WHERE s.spid = @@SPID
	)
	SELECT TOP (@top_n)
		crr_review,
		[name],
		[description],
		is_current,
		right_revedit,
		is_readonly,
		rev_stat_info
	FROM ReviewData
	WHERE @free_text = N''
		OR match_score > 0
	ORDER BY
		match_score DESC,
		is_current DESC,
		[name] ASC;
END;
GO
--debuglogin 'hink'
--execute mcp_select_review_list
GO