execute dropni 'p_create_fulltext_index'
GO
CREATE PROCEDURE p_create_fulltext_index
	@tabname sysname,
	@column_list NVARCHAR(MAX),
	@key sysname = null,
	@force BIT = 0
AS
BEGIN
	SET NOCOUNT ON;

	-- 1. Kontrola instalace Full-Text komponenty na instanci
	IF SERVERPROPERTY('IsFullTextInstalled') <> 1
	BEGIN
		PRINT 'Full-Text komponenta není na tomto serveru nainstalována.';
		RETURN;
	END

	-- 2. Dohledání názvu klíčového indexu (pokud není předán parametrem @key)
	IF @key IS NULL
	BEGIN
		-- Zjednodušené hledání: vezmeme prostě název primárního klíče z metadat
		SELECT @key = name
		FROM sys.indexes
		WHERE [object_id] = OBJECT_ID(@tabname)
			AND is_primary_key = 1;

		IF @key IS NULL
		BEGIN
			PRINT 'Chyba: Tabulka ' + @tabname + ' nemá primární klíč a parametr @key nebyl zadán.';
			RETURN;
		END
	END

	-- 3. Rozparsování a deduplikace sloupců ještě před případným smazáním existujícího indexu
	DECLARE @cols TABLE (
		ordr INT NOT NULL,
		col_name sysname NOT NULL
	);

	INSERT INTO @cols (ordr, col_name)
	SELECT
		MIN(ordr),
		dbo.f_php_trim(s)
	FROM dbo.f_string_list(@column_list)
	WHERE s IS NOT NULL
		AND dbo.f_php_trim(s) <> ''
	GROUP BY dbo.f_php_trim(s);

	IF NOT EXISTS (SELECT 1 FROM @cols)
	BEGIN
		PRINT 'Chyba: Nebyly předány žádné platné sloupce k indexaci.';
		RETURN;
	END

	-- 4. Zjištění, zda fulltextový index na tabulce již existuje
	DECLARE @IndexExists BIT = 0;

	IF EXISTS (
		SELECT 1
		FROM sys.fulltext_indexes
		WHERE [object_id] = OBJECT_ID(@tabname)
	)
	BEGIN
		SET @IndexExists = 1;
	END

	-- 5. Vyhodnocení podmínek pro zápis
	IF @IndexExists = 1 AND @force = 0
	BEGIN
		RETURN;
	END

	DECLARE @Sql NVARCHAR(MAX);

	-- 6. Odstranění původního indexu (pokud force=1) a úklid případného starého virtuálního sloupce
	IF @IndexExists = 1 AND @force = 1
	BEGIN
		SET @Sql = N'DROP FULLTEXT INDEX ON ' + QUOTENAME(@tabname) + N';';
		EXEC sp_executesql @Sql;
		PRINT 'Původní fulltextový index na tabulce ' + @tabname + ' byl odstraněn (force=1).';
	END

	-- Úklid původního virtuálního sloupce _fts_search_text z předchozí verze procedury
	IF COL_LENGTH(@tabname, '_fts_search_text') IS NOT NULL
	BEGIN
		SET @Sql = N'ALTER TABLE ' + QUOTENAME(@tabname) + N' DROP COLUMN _fts_search_text;';
		EXEC sp_executesql @Sql;
		PRINT 'Odstraněn původní virtuální sloupec _fts_search_text.';
	END

	-- 7. Sestavení nativního seznamu sloupců: [sloupec1] LANGUAGE 1029, [sloupec2] LANGUAGE 1029, ...
	DECLARE @ft_columns NVARCHAR(MAX) = N'';

	SELECT @ft_columns = STUFF((
		SELECT N', ' + QUOTENAME(col_name) + N' LANGUAGE 1029'
		FROM @cols
		ORDER BY ordr
		FOR XML PATH(N''), TYPE).value(N'.', N'NVARCHAR(MAX)'), 1, 2, N'');

	-- 8. Sestavení a spuštění DDL příkazu pro vytvoření vícesloupcového fulltextového indexu
	SET @Sql = N'CREATE FULLTEXT INDEX ON ' + QUOTENAME(@tabname) + N' (' + @ft_columns + N') ' +
		N'KEY INDEX ' + QUOTENAME(@key) + N' WITH (STOPLIST = [cz]);';

	PRINT @Sql;
	EXEC sp_executesql @Sql;
	PRINT 'Fulltextový index na tabulce ' + @tabname + ' byl úspěšně vytvořen.';
END;
GO