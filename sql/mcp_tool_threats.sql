execute dropni 'mcp_tool_threats'
GO
CREATE PROCEDURE mcp_tool_threats
AS
BEGIN
	SET NOCOUNT ON;

	SELECT
		f.threat_id,
		f.[name],
		f.category_name,
		f.descrip AS [description]
	FROM dbo.f_select_threat() AS f;
END;
GO