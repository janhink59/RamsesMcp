/* První řádek je zde kvůli detekci UTF-8 */

--drop table if exists mcp_tool_param
--drop table if exists mcp_tool
--drop table if exists mcp_log
--drop table if exists mcp_scenario

execute p_drop_excel_tables
GO
-- Zde se odstraní tabulky, které byly změměny
if not exists(select * from v_syscolumns where tabname = 'mcp_tool_param' and colname='sort_order')
	or not exists(select * from v_syscolumns where tabname = 'mcp_report' and colname='more_results')

begin
	execute dropni 'mcp_tool_param'
	execute dropni 'mcp_tool'
	execute dropni 'mcp_report_param'
	execute dropni 'mcp_report'
end
GO

-- Tabulka nástrojů
if object_id('mcp_tool') is null
CREATE TABLE mcp_tool (
	mcp_tool UNIQUEIDENTIFIER PRIMARY KEY DEFAULT NEWID(),
	name VARCHAR(100) NOT NULL UNIQUE,
	title varchar(100) default '' not null,
	is_generic bit default 1 not null,
	more_results bit default 0 not null,
	description VARCHAR(MAX) NOT NULL
);

-- Tabulka parametrů
if object_id('mcp_tool_param') is null
CREATE TABLE mcp_tool_param (
	mcp_tool UNIQUEIDENTIFIER NOT NULL /* references mcp_tool on delete cascade */,
	param_name VARCHAR(100) NOT NULL,
	sort_order INT DEFAULT 0 NOT NULL, -- <--- PRO VIZUÁLNÍ ŘAZENÍ PARAMETRŮ V UI
	param_title varchar(100) default '' not null,
	param_type VARCHAR(50) NOT NULL, -- "string", "number", "uuid"
	description VARCHAR(MAX),
	is_required BIT DEFAULT 1,
	primary key (mcp_tool, param_name)
);

-- Tabulka pro logování MCP requestů a odpovědí
if object_id('mcp_log') is null
CREATE TABLE mcp_log (
	log_id BIGINT IDENTITY(1,1) PRIMARY KEY,
	created_at DATETIME2 DEFAULT SYSDATETIME(),
	request_id VARCHAR(100),
	method VARCHAR(100),
	payload_in NVARCHAR(MAX),
	payload_out NVARCHAR(MAX),
	duration_ms INT,
	error_flag BIT DEFAULT 0
);

if object_id('mcp_scenario') is null
CREATE TABLE mcp_scenario (
	scenario_code VARCHAR(50) constraint pk_scenario_code PRIMARY KEY,
	title NVARCHAR(200) NOT NULL,
	intent NVARCHAR(500) NOT NULL,
	keywords NVARCHAR(500) NOT NULL,
	when_to_use NVARCHAR(500) NULL,
	when_not_to_use NVARCHAR(500) NULL,
	instructions NVARCHAR(MAX) NOT NULL
);
GO

-- Odstranění původní tabulky mcp_filter, aby nezůstávala v DB
IF OBJECT_ID('mcp_filter', 'U') is not null
	DROP TABLE mcp_filter;
GO

if not exists(select * from v_syscolumns where tabname='mcp_select' and colname='order_by')
	or not exists(select * from v_syscolumns where tabname='mcp_select' and colname='title')
	or not exists(select * from v_syscolumns where tabname='mcp_select' and colname='keywords')
	execute dropni 'mcp_select'
GO
IF OBJECT_ID('mcp_select', 'U') is null
/*
	Tabulka mcp_select
	Slouží jako číselník a metadata pro chytré výběry (Smart Tools / nástroj select).
	Data se plní primárně importem z Excelu (list mcp_select).
*/
CREATE TABLE dbo.mcp_select (
	select_code           VARCHAR(50)    NOT NULL,
	title                 NVARCHAR(200)  NULL,     -- Stručný název výběru (neindexuje se ve fulltextu)
	description           NVARCHAR(255)  NULL,
	keywords              NVARCHAR(500)  NULL,     -- Synonyma pro fulltextové hledání (nevrací se do AI)
	use_free_text         BIT            NOT NULL CONSTRAINT DF_mcp_select_use_free_text DEFAULT 0,
	free_text_description NVARCHAR(1000) NULL,
	procedure_name        VARCHAR(128)   NULL,
	select_columns        NVARCHAR(MAX)  NULL,     -- Nový sloupec pro explicitní definici sloupců
	order_by              NVARCHAR(MAX)  NULL,     -- Nový sloupec pro výchozí řazení

	CONSTRAINT pk_mcp_select PRIMARY KEY CLUSTERED (select_code)
);
GO
