execute dropni 'p_xlsx_fulltext_stoplist'
GO
-- ============================================================================
-- Procedura:   dbo.p_xlsx_fulltext_stoplist
-- Popis:       Importuje a synchronizuje fulltextová stop-slova ze staging
--              tabulky [xlsx_stoplist$] do specifikovaného Full-Text stoplistu.
--              Ošetøeno proti Collation konfliktùm pøi ètení systémových pohledù
--              a proti volání uvnitø uživatelské transakce (CREATE/ALTER FULLTEXT
--              STOPLIST nelze v MSSQL spustit pøi @@TRANCOUNT > 0).
-- Parametry:
--   @fsl_name          - Název cílového stoplistu (výchozí 'cz').
--   @fsl_language      - Identifikátor jazyka, tzv. LCID (výchozí 1029 pro èeštinu).
--   @verbose           - 0 = tichý chod (implicitní), 1 = vypisuje prùbìh do zpráv.
--   @import_mode       - Režim importu (kompatibilita s generátorem p_xlsx_*).
--   @commit_outer_tran - 1 = pøi @@TRANCOUNT = 1 doèasnì potvrdí vnìjší transakci
--                        a pøed návratem ji znovu otevøe (nutné pro generované
--                        dávky fillup_*.sql). 0 = pøi otevøené transakci vyhodí chybu.
-- ============================================================================
CREATE OR ALTER PROCEDURE p_xlsx_fulltext_stoplist
	@fsl_name          VARCHAR(20) = 'cz',
	@fsl_language      INT = 1029,
	@verbose           INT = 0,
	@import_mode       VARCHAR(1) = '1',
	@commit_outer_tran BIT = 1
AS
BEGIN
	SET NOCOUNT ON;

	-- 0. Ošetøení otevøené uživatelské transakce
	-- SQL Server zakazuje CREATE/ALTER FULLTEXT STOPLIST uvnitø uživatelské transakce.
	DECLARE @OuterTranClosed BIT = 0;

	IF XACT_STATE() = -1
	BEGIN
		THROW 50001, N'Chyba p_xlsx_fulltext_stoplist: Vnìjší transakce je již v necommitovatelném stavu (XACT_STATE = -1).', 1;
	END

	IF @@TRANCOUNT > 0
	BEGIN
		IF @commit_outer_tran = 1 AND @@TRANCOUNT = 1
		BEGIN
			-- Doèasnì ukonèíme vnìjší transakci z dávky fillup_fulltext_stoplist.sql.
			-- Pøed návratem z procedury ji znovu otevøeme, aby sedìl @@TRANCOUNT (ochrana proti Msg 266).
			COMMIT TRANSACTION;
			SET @OuterTranClosed = 1;

			IF @verbose = 1
				PRINT N'Info: Vnìjší transakce (@@TRANCOUNT = 1) byla doèasnì potvrzena pro provedení DDL nad Full-Text stoplistem.';
		END
		ELSE
		BEGIN
			THROW 50002, N'Chyba p_xlsx_fulltext_stoplist: CREATE/ALTER FULLTEXT STOPLIST nelze provést uvnitø uživatelské transakce (@@TRANCOUNT > 0).', 1;
		END
	END

	IF @verbose = 1
		PRINT N'Zahajuji proces aktualizace Full-Text stoplistu [' + @fsl_name + N'] ze staging tabulky [xlsx_stoplist$]...';

	DECLARE @Sql            NVARCHAR(MAX);
	DECLARE @StopWord       NVARCHAR(150);
	DECLARE @PocetVlozenych INT = 0;

	BEGIN TRY
		-- 1. Založení stoplistu, pokud v databázi ještì neexistuje
		-- Pøidáno COLLATE DATABASE_DEFAULT pro bezpeèné porovnání názvu
		IF NOT EXISTS (SELECT 1 FROM sys.fulltext_stoplists WHERE name COLLATE DATABASE_DEFAULT = @fsl_name COLLATE DATABASE_DEFAULT)
		BEGIN
			SET @Sql = N'CREATE FULLTEXT STOPLIST ' + QUOTENAME(@fsl_name) + N';';
			EXEC sp_executesql @Sql;

			IF @verbose = 1
				PRINT N'Stoplist [' + @fsl_name + N'] nebyl nalezen a byl úspìšnì vytvoøen.';
		END
		ELSE
		BEGIN
			IF @verbose = 1
				PRINT N'Stoplist [' + @fsl_name + N'] již existuje. Probìhne synchronizace nových slov.';
		END

		-- 2. Definice kurzoru pro prùchod nových slov z excelového importu
		-- OŠETØENÍ CHYBY 468: Ve vnoøeném SELECTu používáme COLLATE DATABASE_DEFAULT
		-- pro fsl.name i fsw.stopword, aby si rozumìly s tabulkou xlsx_stoplist$
		DECLARE StopwordCursor CURSOR LOCAL FAST_FORWARD FOR
		SELECT DISTINCT LTRIM(RTRIM(s.[stopword]))
		FROM dbo.[xlsx_stoplist$] s
		WHERE s.[stopword] IS NOT NULL
			AND LTRIM(RTRIM(s.[stopword])) <> N''
			AND NOT EXISTS (
				SELECT 1
				FROM sys.fulltext_stopwords fsw
				INNER JOIN sys.fulltext_stoplists fsl ON fsw.stoplist_id = fsl.stoplist_id
				WHERE fsl.name COLLATE DATABASE_DEFAULT = @fsl_name COLLATE DATABASE_DEFAULT
					AND fsw.language_id = @fsl_language
					AND fsw.stopword COLLATE DATABASE_DEFAULT = LTRIM(RTRIM(s.[stopword])) COLLATE DATABASE_DEFAULT
			);

		OPEN StopwordCursor;
		FETCH NEXT FROM StopwordCursor INTO @StopWord;

		WHILE @@FETCH_STATUS = 0
		BEGIN
			-- Prefix N' u literálu stop-slova zajistí zachování diakritiky nezávisle na výchozí kódové stránce
			SET @Sql = N'ALTER FULLTEXT STOPLIST ' + QUOTENAME(@fsl_name) +
				N' ADD N''' + REPLACE(@StopWord, N'''', N'''''') +
				N''' LANGUAGE ' + CAST(@fsl_language AS NVARCHAR(10)) + N';';

			BEGIN TRY
				EXEC sp_executesql @Sql;
				SET @PocetVlozenych = @PocetVlozenych + 1;
			END TRY
			BEGIN CATCH
				IF @verbose = 1
					PRINT N'Varování - Chyba pøi vkládání slova [' + @StopWord + N']: ' + ERROR_MESSAGE();
			END CATCH

			FETCH NEXT FROM StopwordCursor INTO @StopWord;
		END

		CLOSE StopwordCursor;
		DEALLOCATE StopwordCursor;
	END TRY
	BEGIN CATCH
		-- Bezpeèný úklid kurzoru pøi neèekané chybì (napø. chybìjící tabulka xlsx_stoplist$)
		IF CURSOR_STATUS('local', 'StopwordCursor') >= 0
			CLOSE StopwordCursor;
		IF CURSOR_STATUS('local', 'StopwordCursor') >= -1
			DEALLOCATE StopwordCursor;

		-- Pokud jsme zavøeli vnìjší transakci, znovu ji otevøeme, aby nedošlo k Msg 266 pøed vyhozením chyby
		IF @OuterTranClosed = 1 AND @@TRANCOUNT = 0
		BEGIN
			BEGIN TRANSACTION;
		END;

		THROW;
	END CATCH

	-- 3. Obnovení vnìjší transakce pro volající dávku (napø. následný INSERT do service_logbook + COMMIT)
	IF @OuterTranClosed = 1 AND @@TRANCOUNT = 0
	BEGIN
		BEGIN TRANSACTION;
	END

	IF @verbose = 1
		PRINT N'Proces úspìšnì dokonèen. Poèet novì naimportovaných stop-slov: ' + CAST(@PocetVlozenych AS NVARCHAR(20));
END
GO