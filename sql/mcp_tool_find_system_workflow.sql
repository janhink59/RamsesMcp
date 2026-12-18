execute dropni 'mcp_tool_find_system_workflow'
GO
CREATE PROCEDURE [dbo].[mcp_tool_find_system_workflow]
	@keywords NVARCHAR(1000),
	@top_n    INT = 3
AS
/*
=========================================================================================
* RamsesMcp - mcp_tool_find_system_workflow (Agentic Workflow Navigator)
*
* ARCHITEKTONICKÝ KONTEXT (PRO AI):
* Toto je hlavní "navigační" nástroj pro LLM modely (Ollama).
* Slouží jako JIT (Just-In-Time) RAG. Místo toho, aby měla AI v kontextovém okně
* načtené všechny manuály, zavolá tuto proceduru a ta jí vrátí ty nejrelevantnější.
*
* EXEKUCE A ROUTING:
* Procedura plně zapadá do jmenné konvence "mcp_tool_*".
* Volá se dynamicky z PHP skriptu McpGenericStoredProc, který si sám vezme její
* výsledek (SELECT) a naformátuje ho do tokenově úsporného TSV pro umělou inteligenci.
*
* KLÍČOVÉ PRINCIPY:
* 1. Šetření tokenů: Procedura NIKDY nevrací sloupec "instructions" (plný manuál).
*    Vrací pouze metadata, aby si AI mohla vybrat a následně zavolat konkrétní nástroj.
* 2. Full-Text Optimalizace: Používá FREETEXTTABLE s ošetřeným parametrem @top_n.
=========================================================================================
*/
BEGIN
	-- Vypnutí vracení počtu ovlivněných řádků (šetří síťový traffic a brání zmatení PDO/sqlsrv ovladače)
	SET NOCOUNT ON;

	-- 1. Ochrana proti halucinacím a prázdným dotazům
	SET @keywords = LTRIM(RTRIM(ISNULL(@keywords, N'')));

	IF @keywords = N''
	BEGIN
		RETURN;
	END

	-- Ochrana proti @top_n <= 0 nebo NULL (FREETEXTTABLE jinak vyhodí Msg 7645)
	IF ISNULL(@top_n, 0) < 1
	BEGIN
		SET @top_n = 3;
	END

	-- 2. Nativní Full-Text Vyhledávání nad metadaty scénáře (bez sloupce instructions)
	SELECT
		m.scenario_code,
		m.title,
		m.intent,
		m.when_to_use,
		m.when_not_to_use,
		ft.[RANK] AS [rank]
	FROM [dbo].[mcp_scenario] AS m
	INNER JOIN FREETEXTTABLE([dbo].[mcp_scenario], *, @keywords, @top_n) AS ft
		ON ft.[KEY] = m.scenario_code
	ORDER BY ft.[RANK] DESC;
END;
GO
--debuglogin 'hink'
--execute mcp_tool_find_system_workflow 'chci číselníků dopadů'
GO