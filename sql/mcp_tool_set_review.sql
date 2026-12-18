execute dropni 'mcp_tool_set_review'
GO
/*
	Nástroj: set_review
	Název:   Nastavení kontextu analýzy
	Popis:   Nastaví kontext analýzy (crr_review) pro aktuálního uživatele v aktuální organizaci.
	         Podporuje primární parametr @crr_review i zpětně kompatibilní @review_guid z Excelu.
*/
CREATE PROCEDURE dbo.mcp_tool_set_review
	@crr_review  BIGINT = NULL, -- [Povinný] ID analýzy (crr_review z výběru review_list)
	@review_guid BIGINT = NULL  -- [Zpětná kompatibilita] Původní název parametru v XLSX_mcp_tool_param$
AS
BEGIN
	SET NOCOUNT ON;

	-- Sjednocení vstupního identifikátoru analýzy
	SET @crr_review = COALESCE(@crr_review, @review_guid);

	-- 1. Zjištění aktuálního uživatele a organizace z dbsession
	DECLARE @ramses_user BIGINT = NULL;
	DECLARE @current_org BIGINT = NULL;

	SELECT
		@ramses_user = ramses_user,
		@current_org = organization
	FROM dbo.dbsession
	WHERE spid = @@SPID;

	IF @ramses_user IS NULL
	BEGIN
		SELECT
			'Status' AS __block_name,
			N'Chyba' AS Status,
			N'Nelze identifikovat přihlášeného uživatele pro aktuální SPID.' AS Message;
		RETURN;
	END

	IF @crr_review IS NULL
	BEGIN
		SELECT
			'Status' AS __block_name,
			N'Chyba' AS Status,
			N'Nebyl zadán identifikátor analýzy (crr_review).' AS Message;
		RETURN;
	END

	-- 2. Ověření existence analýzy a příslušnosti k aktuální organizaci před voláním wwwr_setreview
	DECLARE @review_org  BIGINT = NULL;
	DECLARE @review_name NVARCHAR(255) = NULL;
	DECLARE @is_readonly BIT = 0;

	SELECT
		@review_org  = r.organization,
		@review_name = r.[name],
		@is_readonly = COALESCE(r.readonly, 0)
	FROM dbo.crr_review AS r
	WHERE r.crr_review = @crr_review;

	IF @review_org IS NULL
	BEGIN
		SELECT
			'Status' AS __block_name,
			N'Nenalezeno' AS Status,
			N'Analýza s zadaným identifikátorem nebyla nalezena.' AS Message;
		RETURN;
	END

	IF @current_org IS NULL OR @review_org <> @current_org
	BEGIN
		SELECT
			'Status' AS __block_name,
			N'Chyba' AS Status,
			N'Analýza "' + ISNULL(@review_name, N'') + N'" patří do jiné organizace, než je aktuálně nastavena v kontextu. Nejprve přepněte organizaci.' AS Message;
		RETURN;
	END

	-- 3. Přepnutí kontextu analýzy přes standardní proceduru Ramses
	BEGIN TRY
		EXEC dbo.wwwr_setreview
			@r        = @crr_review,
			@noresult = 1;

		SELECT
			'Status' AS __block_name,
			N'OK' AS Status,
			N'Kontext úspěšně přepnut na analýzu: ' + ISNULL(@review_name, N'')
				+ CASE WHEN @is_readonly = 1 THEN N' (pouze pro čtení)' ELSE N'' END AS Message;
	END TRY
	BEGIN CATCH
		SELECT
			'Status' AS __block_name,
			N'Chyba' AS Status,
			N'Nepodařilo se nastavit kontext analýzy: ' + ERROR_MESSAGE() AS Message;
	END CATCH
END;
GO
--debuglogin 'hink'
--begin tran
--execute mcp_tool_set_review @crr_review = 871758636352423779
--rollback
GO