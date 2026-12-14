execute dropni 'mcp_tool_set_filter'
execute dropni 'mcp_tool_select'
GO

/*
	Nástroj: select (Generický MCP Tool - Dispečer / Fasáda)
	Účel:    Přijímá požadavek od LLM a dynamicky volá specifické agendy/výběry.
	         Parametry @save_as a @save_only řeší orchestrátor v PHP.

	         POZNÁMKA PRO AI: Metadata z Excelu nemají NULL hodnoty, prázdná
	         pole jsou importována jako prázdné řetězce ('').
	         Parametr @top_n je u Views/TVF svázán s use_free_text; u SP se
	         předává podle reálné signatury z sys.parameters.
*/
CREATE PROCEDURE mcp_tool_select
	@select_code	VARCHAR(100),
	@free_text		NVARCHAR(MAX) = NULL,
	@top_n			INT = NULL
AS
BEGIN
	SET NOCOUNT ON;

	SET @select_code = LTRIM(RTRIM(ISNULL(@select_code, '')));
	SET @free_text   = LTRIM(RTRIM(ISNULL(@free_text, N'')));

	IF @select_code = ''
	BEGIN
		SELECT 'CHYBA: Parametr select_code (kód entity) je povinný.' AS result;
		RETURN;
	END

	-- 1. Inicializace a načtení metadat (whitelist proti dbo.mcp_select)
	DECLARE @procedure_name NVARCHAR(128) = N'';
	DECLARE @use_free_text  BIT = 0;
	DECLARE @select_columns NVARCHAR(MAX) = N'';
	DECLARE @order_by       NVARCHAR(MAX) = N'';

	SELECT
		@procedure_name = LTRIM(RTRIM(ISNULL(procedure_name, N''))),
		@use_free_text  = ISNULL(use_free_text, 0),
		@select_columns = LTRIM(RTRIM(ISNULL(select_columns, N''))),
		@order_by       = LTRIM(RTRIM(ISNULL(order_by, N'')))
	FROM dbo.mcp_select
	WHERE select_code = @select_code;

	IF @@ROWCOUNT = 0
	BEGIN
		SELECT 'CHYBA: Neznámý select_code ''' + @select_code + '''. Platné kódy získáte voláním select_code = ''mcp_select''.' AS result;
		RETURN;
	END

	-- Pokud název objektu v konfiguraci chybí (prázdný řetězec), použije se výchozí konvence
	IF @procedure_name = N''
	BEGIN
		SET @procedure_name = N'mcp_select_' + @select_code;
	END

	-- Pokud sloupce nejsou definovány, vracíme všechny (*)
	IF @select_columns = N''
	BEGIN
		SET @select_columns = N'*';
	END

	-- 2. Zjištění typu a kanonického názvu databázového objektu ze systémového katalogu
	DECLARE @obj_id   INT = OBJECT_ID(@procedure_name);
	DECLARE @obj_type CHAR(2) = NULL;
	DECLARE @safe_obj NVARCHAR(300) = NULL;

	SELECT
		@obj_type = RTRIM([type]),
		@safe_obj = QUOTENAME(SCHEMA_NAME([schema_id])) + N'.' + QUOTENAME([name])
	FROM sys.objects
	WHERE [object_id] = @obj_id;

	IF @obj_type IS NULL
	BEGIN
		SELECT 'CHYBA: Entita s kódem ''' + @select_code + ''' (očekávaný objekt ' + @procedure_name + ') aktuálně není na serveru k dispozici.' AS result;
		RETURN;
	END

	-- 3. Sestavení dynamického T-SQL dotazu podle typu cílového objektu
	DECLARE @sql        NVARCHAR(MAX) = N'';
	DECLARE @params_def NVARCHAR(MAX) = N'@free_text NVARCHAR(MAX), @top_n INT';

	IF @obj_type = 'P' -- ULOŽENÁ PROCEDURA
	BEGIN
		DECLARE @has_free_text BIT = 0;
		DECLARE @has_top_n     BIT = 0;
		DECLARE @proc_args     NVARCHAR(200) = N'';

		-- Zjištění skutečných parametrů cílové procedury z metadat sys.parameters
		SELECT
			@has_free_text = MAX(CASE WHEN [name] = N'@free_text' THEN 1 ELSE 0 END),
			@has_top_n     = MAX(CASE WHEN [name] = N'@top_n'     THEN 1 ELSE 0 END)
		FROM sys.parameters
		WHERE [object_id] = @obj_id;

		IF @use_free_text = 1 AND @has_free_text = 1
		BEGIN
			SET @proc_args = N'@free_text = @free_text';
		END

		IF @has_top_n = 1 AND @top_n IS NOT NULL AND @top_n > 0
		BEGIN
			SET @proc_args = @proc_args + CASE WHEN @proc_args <> N'' THEN N', ' ELSE N'' END + N'@top_n = @top_n';
		END

		SET @sql = N'EXECUTE ' + @safe_obj + CASE WHEN @proc_args <> N'' THEN N' ' + @proc_args ELSE N'' END + N';';
	END
	ELSE IF @obj_type IN ('IF', 'TF', 'FT') -- TABULKOVÁ FUNKCE (Table-Valued Function)
	BEGIN
		SET @sql = N'SELECT ';

		-- Aplikace TOP N POUZE pokud je use_free_text aktivní
		IF @use_free_text = 1 AND @top_n IS NOT NULL AND @top_n > 0
		BEGIN
			SET @sql = @sql + N'TOP (@top_n) ';
		END

		SET @sql = @sql + @select_columns + N' FROM ' + @safe_obj;

		-- Funkce vyžadují závorky pro parametry
		IF @use_free_text = 1
		BEGIN
			SET @sql = @sql + N'(@free_text)';
		END
		ELSE
		BEGIN
			SET @sql = @sql + N'()';
		END

		IF @order_by <> N''
		BEGIN
			SET @sql = @sql + N' ORDER BY ' + @order_by;
		END
	END
	ELSE -- VIEW ('V') NEBO TABULKA ('U')
	BEGIN
		SET @sql = N'SELECT ';

		-- Aplikace TOP N POUZE pokud je use_free_text aktivní
		IF @use_free_text = 1 AND @top_n IS NOT NULL AND @top_n > 0
		BEGIN
			SET @sql = @sql + N'TOP (@top_n) ';
		END

		SET @sql = @sql + @select_columns + N' FROM ' + @safe_obj;

		IF @order_by <> N''
		BEGIN
			SET @sql = @sql + N' ORDER BY ' + @order_by;
		END
	END

	-- 4. Bezpečné spuštění vygenerovaného dotazu a zachycení případných chyb
	BEGIN TRY
		EXECUTE sp_executesql
			@sql,
			@params_def,
			@free_text = @free_text,
			@top_n     = @top_n;
	END TRY
	BEGIN CATCH
		SELECT 'CHYBA DATABÁZE PŘI ČTENÍ ENTITY: ' + ERROR_MESSAGE() AS result;
	END CATCH
END;
GO