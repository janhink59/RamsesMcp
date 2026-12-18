execute dropni 'p_xlsx_mcp_tools'
GO
/*
	Standardní import dat z Excelu (Knowledge Base)
	Zajišťuje plný import nástrojů, reportů, agentických scénářů a výběrů z jednoho zdroje.

	execute p_drop_excel_tables

*/
create procedure p_xlsx_mcp_tools
	@import_mode varchar(1)='1'
as

--execute debuglogin 'mcp_server'

-- Smazání původních dat (zajištění idempotence pro bezpečné opakované spouštění)
delete from mcp_report_columns
delete from mcp_select
delete from mcp_tool_param
delete from mcp_tool
delete from mcp_scenario
delete from mcp_report_param
delete from mcp_report

-- =====================================================================
-- 1. IMPORT NÁSTROJŮ (MCP TOOLS)
-- =====================================================================
insert into mcp_tool(mcp_tool,name,title,description,is_generic,more_results)
select hashbytes('MD5',N'mcp_tool.'+t.name)
	,t.name
	,t.title
	,t.description
	,coalesce(t.is_generic,0)
	,coalesce(t.more_results,0)
from XLSX_mcp_tool$ t

insert into mcp_tool_param(mcp_tool,param_name,sort_order,param_title,param_type,description,is_required)
select hashbytes('MD5',N'mcp_tool.'+p.name)
	,p.param_name
	,coalesce(p.sort_order,0) -- <--- NAČTENÍ HODNOTY DO SORT_ORDER
	,p.param_title
	,p.param_type
	,p.description
	,p.is_required
from XLSX_mcp_tool_param$ p
	join mcp_tool t on t.mcp_tool=hashbytes('MD5',N'mcp_tool.'+p.name)

-- Přidání globálního parametru 'save_as' ke všem generickým nástrojům
INSERT INTO mcp_tool_param (mcp_tool, param_name, sort_order, param_title, param_type, description, is_required)
SELECT 
	t.mcp_tool, 
	'save_as', 
	98, -- <--- PEVNÉ SEŘAZENÍ NA KONEC
	'Uložit výsledek (Alias)', 
	'string', 
	'Volitelný parametr. Zadejte textový alias (pouze malá písmena, číslice a podtržítko), pokud chcete získaná data uložit do dočasné paměti místo jejich vypsání. Použijte, pokud se chystáte předat data jinému nástroji.', 
	0
FROM 
	mcp_tool t
WHERE 
	t.is_generic = 1
	AND NOT EXISTS (
		-- Ochrana proti duplicitnímu vložení
		SELECT 1 
		FROM mcp_tool_param p 
		WHERE p.mcp_tool = t.mcp_tool AND p.param_name = 'save_as'
	);

-- PŘIDÁNÍ GLOBÁLNÍHO PARAMETRU 'save_only' KE VŠEM GENERICKÝM NÁSTROJŮM
INSERT INTO mcp_tool_param (mcp_tool, param_name, sort_order, param_title, param_type, description, is_required)
SELECT 
	t.mcp_tool, 
	'save_only', 
	99, -- <--- PEVNÉ SEŘAZENÍ ÚPLNĚ NA KONEC AŽ ZA SAVE_AS
	'Pouze uložit (bez detailního výpisu dat)', 
	'int', 
	'Volitelný parametr (0 nebo 1). Pokud pošleš 1, nástroj ti nevrátí obsáhlá data, ale pouze potvrdí jejich uložení na pozadí. Pokud pošleš 0, vrátí ti detailní seznam záznamů k prozkoumání.', 
	0
FROM 
	mcp_tool t
WHERE 
	t.is_generic = 1
	AND NOT EXISTS (
		-- Ochrana proti duplicitnímu vložení
		SELECT 1 
		FROM mcp_tool_param p 
		WHERE p.mcp_tool = t.mcp_tool AND p.param_name = 'save_only'
	);

-- =====================================================================
-- 2. IMPORT REPORTŮ (MCP REPORTS)
-- =====================================================================
insert into mcp_report(report_code, title, procedure_name, description, is_generic, more_results, select_columns, order_by)
select r.report_code
	,r.title
	,r.procedure_name
	,r.description
	,coalesce(r.is_generic,0)
	,coalesce(r.more_results,0)
	,r.select_columns
	,r.order_by
from XLSX_mcp_report$ r

insert into mcp_report_param(report_code, param_name, param_title, param_type, is_array, description, is_required)
select p.report_code
	,p.param_name
	,p.param_title
	,p.param_type
	,p.is_array
	,p.description
	,p.is_required
from XLSX_mcp_report_param$ p
	join mcp_report r on r.report_code = p.report_code -- Ochrana referenční integrity

-- =====================================================================
-- 3. IMPORT SCÉNÁŘŮ (MCP SCENARIOS)
-- =====================================================================
insert into mcp_scenario(scenario_code, title, intent, keywords, when_to_use, when_not_to_use, instructions)
select s.scenario_code
	,s.title
	,s.intent
	,s.keywords
	,s.when_to_use
	,s.when_not_to_use
	,s.instructions
from XLSX_mcp_scenario$ s

-- =====================================================================
-- 4. IMPORT VÝBĚRŮ (MCP SELECT)
-- =====================================================================
insert into mcp_select(select_code, title, description, keywords, use_free_text, free_text_description, procedure_name, select_columns, order_by)
select s.select_code
	,s.title
	,s.description
	,s.keywords
	,coalesce(s.use_free_text,0)
	,s.free_text_description
	,s.procedure_name
	,s.select_columns
	,s.order_by
from XLSX_mcp_select$ s

-- =====================================================================
-- 5. IMPORT ALIASŮ SLOUPCŮ (MCP REPORT COLUMNS)
-- =====================================================================
insert into mcp_report_columns(report_code, column_name, header_title)
select coalesce(c.report_code, '')  -- Pokud není kód zadán, stane se prázdným řetězcem (globální default)
	,c.name
	,c.header
from XLSX_mcp_report_columns$ c

GO
--begin tran

--execute p_xlsx_mcp_tools '1'

--rollback
GO
