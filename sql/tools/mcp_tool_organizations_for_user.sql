execute dropni 'mcp_tool_organizations_for_user'
GO
CREATE PROCEDURE mcp_tool_organizations_for_user
	@login NVARCHAR(MAX)
AS
BEGIN
	SET NOCOUNT ON;

	SELECT
		o.organization_uuid AS organization_guid,
		ru.[login],
		o.[name],
		ou.right_orgadmin,
		ou.right_reader,
		o.disabled          AS organization_is_disabled
	FROM dbo.ramses_user AS ru
	INNER JOIN dbo.org_user AS ou
		ON ou.ramses_user = ru.ramses_user
		AND ou.disabled = 0
	INNER JOIN dbo.organization AS o
		ON o.organization = ou.organization
	WHERE ru.[login] = @login
	ORDER BY 1, 2;
END;
GO